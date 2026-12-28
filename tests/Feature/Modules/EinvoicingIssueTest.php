<?php

use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\Category;
use App\Models\Client;
use App\Models\CreditSale;
use App\Models\EinvoicingAccount;
use App\Models\ElectronicDocument;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleProduct;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Einvoicing\ElectronicInvoiceService;
use App\Tenancy\TenantManager;
use App\Tenancy\TenantProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\Support\FactusSimulator;

/**
 * M6 part 2: asking for the electronic invoice of a sale, against a simulated Factus that behaves like the real
 * sandbox (see FactusSimulator). The business is a pharmacy with the NIT 1113656855-7, a branch with its numbering
 * range and the "einvoicing" module on. Nothing here reaches the internet.
 */
beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    config(['feature_modules.released' => [...config('feature_modules.released'), 'einvoicing']]);
    Cache::flush();
});

afterEach(fn () => app(TenantManager::class)->forget());

/**
 * @return array{tenant: Tenant, admin: User, branch: Branch, category: Category, account: EinvoicingAccount}
 */
function pharmWorld(string $name = 'Farmacia Piloto', bool $moduleOn = true, int $range = 389, bool $pricesIncludeVat = false): array
{
    $tenant = app(TenantProvisioner::class)->create([
        'business_name' => $name,
        'admin_name' => "{$name} Admin",
        'admin_email' => str($name)->slug().'@pharm.test',
        'admin_password' => 'password123',
    ]);
    $tenant->forceFill(['features' => $moduleOn ? ['einvoicing' => true] : null])->save();

    $admin = User::allTenants()->where('tenant_id', $tenant->id)->where('role', 'administrador')->firstOrFail();
    $branch = Branch::allTenants()->findOrFail($admin->branch_id);
    $branch->forceFill(['einvoice_numbering_range_id' => $range])->save();

    return app(TenantManager::class)->runAs($tenant->fresh(), function () use ($tenant, $admin, $branch, $name, $pricesIncludeVat) {
        BusinessSetting::getSettings()->forceFill(['name' => $name, 'nit' => '1113656855-7', 'prices_include_vat' => $pricesIncludeVat])->save();

        return [
            'tenant' => $tenant->fresh(),
            'admin' => $admin,
            'branch' => $branch->fresh(),
            'category' => Category::factory()->create(),
            'account' => tap(EinvoicingAccount::factory()->connected()->create(), fn (EinvoicingAccount $account) => $account->forceFill(['credit_note_range_id' => 1776])->save()),
        ];
    });
}

/**
 * A completed sale whose lines are stamped with their IVA by the sale itself, as the POS does.
 *
 * @param  list<array{price: float|int, quantity: int, rate: int}>  $lines
 */
function pharmSale(array $world, array $lines, ?Client $client = null, array $attributes = []): Sale
{
    return app(TenantManager::class)->runAs($world['tenant'], function () use ($world, $lines, $client, $attributes) {
        $total = array_sum(array_map(fn (array $line) => round($line['price'] * $line['quantity'] * (100 + $line['rate']) / 100, 2), $lines));

        $sale = Sale::factory()->create(array_merge([
            'branch_id' => $world['branch']->id,
            'client_id' => ($client ?? Client::where('document', '0000000000')->firstOrFail())->id,
            'seller_id' => $world['admin']->id,
            'code' => 'V-'.fake()->unique()->numerify('######'),
            'tax' => 0, 'net' => $total, 'total' => $total, 'payment_method' => 'cash', 'status' => 'completed',
        ], $attributes));

        foreach ($lines as $index => $line) {
            $product = Product::factory()->create([
                'name' => "Medicamento {$index}", 'code' => 'MED-'.uniqid(), 'sale_price' => $line['price'], 'tax' => $line['rate'],
                'category_id' => $world['category']->id, 'branch_id' => $world['branch']->id,
            ]);
            SaleProduct::create([
                'sale_id' => $sale->id, 'product_id' => $product->id, 'quantity' => $line['quantity'],
                'price' => $line['price'], 'subtotal' => $line['price'] * $line['quantity'],
            ]);
        }

        return $sale->fresh();
    });
}

function pharmClient(array $world, array $attributes = []): Client
{
    return app(TenantManager::class)->runAs($world['tenant'], fn () => Client::factory()->create(array_merge([
        'name' => 'Droguería Aliada SAS', 'document' => '900123456-8', 'identification_type' => '31', 'legal_organization' => '1',
        'tribute_code' => 'ZZ', 'email' => 'compras@aliada.test', 'address' => 'Calle 1 # 2-3', 'municipality_code' => '68679',
    ], $attributes)));
}

function ask(object $test, array $world, Sale $sale, ?User $as = null)
{
    return $test->actingAs($as ?? $world['admin'])->post(route('einvoicing.sales.store', $sale));
}

function billOf(array $world, Sale $sale): ?ElectronicDocument
{
    return app(TenantManager::class)->runAs($world['tenant'], fn () => ElectronicDocument::where('sale_id', $sale->id)->latest('id')->first());
}

describe('a sale with the module on', function () {
    it('keeps the IVA of each line at the moment of the sale, with the module on or off', function () {
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0], ['price' => 12000, 'quantity' => 1, 'rate' => 19]]);
        $off = pharmWorld('Sin Modulo', moduleOn: false);
        $offSale = pharmSale($off, [['price' => 100, 'quantity' => 1, 'rate' => 19]]);
        Product::allTenants()->where('tax', 19)->update(['tax' => 5]);

        expect($sale->saleProducts->map(fn ($line) => (float) $line->tax_rate)->all())->toBe([0.0, 19.0])
            ->and((float) $offSale->saleProducts->first()->tax_rate)->toBe(19.0)
            ->and($offSale->saleProducts->first()->vat_treatment)->toBeNull();
    });
});

describe('issuing the invoice', function () {
    it('sends a pharmacy sale to a final consumer and keeps the number, the CUFE and the QR', function () {
        $simulator = (new FactusSimulator('1113656855'))->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0], ['price' => 12000, 'quantity' => 1, 'rate' => 19], ['price' => 7800, 'quantity' => 3, 'rate' => 5]]);

        ask($this, $world, $sale)->assertRedirect(route('sales.show', $sale))->assertSessionHas('success');

        $document = billOf($world, $sale);
        $payload = $simulator->accepted()[0];
        expect($document->status)->toBe('validated')
            ->and($document->number)->toStartWith('SETP')
            ->and($document->document_key)->toHaveLength(96)
            ->and($document->qr_url)->toContain('documentkey='.$document->document_key)
            ->and($document->reference_code)->toBe("STK-{$world['tenant']->id}-S{$sale->id}-1")
            ->and($document->environment)->toBe('sandbox')
            ->and($document->total)->toBe($sale->total)
            ->and($document->validated_at)->not->toBeNull()
            ->and($payload['customer']['identification'])->toBe('222222222222')
            ->and(FactusSimulator::totalOf($payload))->toEqualWithDelta((float) $sale->total, 0.5)
            ->and($payload['numbering_range_id'])->toBe(389);
    });

    it('invoices a company customer with its NIT and the check digit separate', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 25000, 'quantity' => 4, 'rate' => 19]], pharmClient($world));

        ask($this, $world, $sale);

        $customer = $simulator->accepted()[0]['customer'];
        expect($customer)->toMatchArray(['identification_document_code' => '31', 'identification' => '900123456', 'dv' => '8', 'company' => 'Droguería Aliada SAS', 'legal_organization_code' => '1', 'email' => 'compras@aliada.test'])
            ->and($simulator->accepted()[0]['send_email'])->toBeTrue();
    });

    it('does not send it twice: asking again for a validated sale changes nothing', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 9000, 'quantity' => 1, 'rate' => 19]]);

        ask($this, $world, $sale);
        $first = billOf($world, $sale);
        ask($this, $world, $sale)->assertSessionHas('success');

        expect($simulator->sent('POST /v2/bills/validate'))->toBe(1)
            ->and(ElectronicDocument::allTenants()->count())->toBe(1)
            ->and(billOf($world, $sale)->number)->toBe($first->number);
    });

    it('settles the sale with the DIAN rules when it is refused, removes it from Factus and lets the business try again', function () {
        $simulator = (new FactusSimulator)->install();
        $simulator->dianRejection = ['message' => 'Documento rechazado por la DIAN', 'errors' => ['FAK24' => 'Regla: FAK24, Rechazo: El NIT del adquirente no es válido.']];
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 15000, 'quantity' => 2, 'rate' => 19]], pharmClient($world, ['document' => '900123456-1']));

        ask($this, $world, $sale)->assertSessionHas('error', 'Documento rechazado por la DIAN');
        $rejected = billOf($world, $sale);
        expect($rejected->status)->toBe('rejected')
            ->and($rejected->last_error['details'])->toHaveKey('FAK24')
            ->and($simulator->bills)->toBeEmpty()
            ->and($simulator->sent('DELETE /v2/bills/destroy/reference/'))->toBe(1);

        $simulator->dianRejection = null;
        app(TenantManager::class)->runAs($world['tenant'], fn () => Client::findOrFail($sale->client_id)->update(['document' => '900123456-8']));
        ask($this, $world, $sale)->assertSessionHas('success');

        $retried = billOf($world, $sale);
        expect($retried->status)->toBe('validated')
            ->and($retried->reference_code)->toEndWith('-2')
            ->and(ElectronicDocument::allTenants()->where('sale_id', $sale->id)->count())->toBe(2);
    });

    it('says what is wrong with a sale instead of sending it', function (array $attributes, string $message) {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 5000, 'quantity' => 1, 'rate' => 0]], null, $attributes);

        ask($this, $world, $sale);

        expect($simulator->requests)->toBeEmpty()
            ->and(billOf($world, $sale)->status)->toBe('rejected')
            ->and(billOf($world, $sale)->last_error['message'])->toContain($message);
    })->with([
        'a quote' => [['status' => 'pending'], 'completadas'],
        'a cancelled sale' => [['status' => 'cancelled'], 'completadas'],
    ]);

    it('refuses a sale made before the module was on, because it has no IVA kept', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 5000, 'quantity' => 1, 'rate' => 19]]);
        SaleProduct::allTenants()->where('sale_id', $sale->id)->update(['tax_rate' => null]);

        ask($this, $world, $sale);

        expect($simulator->requests)->toBeEmpty()
            ->and(billOf($world, $sale)->last_error['message'])->toContain('anterior a la facturación electrónica');
    });
});

describe('when Factus cannot answer', function () {
    it('keeps the invoice waiting while another invoice of the NIT is pending, then sends it', function () {
        $simulator = (new FactusSimulator)->install();
        $simulator->foreignPending = true;
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 6000, 'quantity' => 1, 'rate' => 0]]);

        ask($this, $world, $sale)->assertSessionHas('error');
        expect(billOf($world, $sale)->status)->toBe('queued')
            ->and(billOf($world, $sale)->last_error['message'])->toContain('por confirmar');

        $simulator->foreignPending = false;
        ask($this, $world, $sale)->assertSessionHas('success');

        expect(billOf($world, $sale)->status)->toBe('validated')
            ->and(billOf($world, $sale)->reference_code)->toEndWith('-1')
            ->and(billOf($world, $sale)->attempts)->toBe(2);
    });

    it('takes the result of an invoice Factus validated although the answer was lost', function () {
        $simulator = (new FactusSimulator)->install();
        $simulator->dropNextAnswer = true;
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 18000, 'quantity' => 1, 'rate' => 19]]);

        ask($this, $world, $sale)->assertSessionHas('error');
        expect(billOf($world, $sale)->status)->toBe('queued')
            ->and($simulator->bills)->toHaveCount(1);

        ask($this, $world, $sale)->assertSessionHas('success');

        $document = billOf($world, $sale);
        expect($document->status)->toBe('validated')
            ->and($document->number)->toBe(array_values($simulator->bills)[0]['number'])
            ->and($simulator->bills)->toHaveCount(1)
            ->and(ElectronicDocument::allTenants()->count())->toBe(1);
    });

    it('waits when Factus is down, without calling the invoice a rejection', function () {
        $simulator = (new FactusSimulator)->install();
        $simulator->down = true;
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 3000, 'quantity' => 1, 'rate' => 0]]);

        ask($this, $world, $sale)->assertSessionHas('error');

        expect(billOf($world, $sale)->status)->toBe('queued')
            ->and($simulator->sent('DELETE'))->toBe(0);

        $simulator->down = false;
        ask($this, $world, $sale)->assertSessionHas('success');
        expect(billOf($world, $sale)->status)->toBe('validated');
    });

    it('waits when the credentials of the business are refused, and says whom to tell', function () {
        $simulator = (new FactusSimulator)->install();
        $simulator->badCredentials = true;
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 3000, 'quantity' => 1, 'rate' => 0]]);

        ask($this, $world, $sale)->assertSessionHas('error');

        expect(billOf($world, $sale)->status)->toBe('queued')
            ->and(billOf($world, $sale)->last_error['message'])->toContain('credenciales');
    });

    it('does not start a second send while one holds the NIT', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 3000, 'quantity' => 1, 'rate' => 0]]);
        $lock = Cache::lock('einvoicing:'.$world['tenant']->id, 60);
        $lock->get();

        ask($this, $world, $sale)->assertSessionHas('error', 'Hay otro documento en proceso. Inténtalo de nuevo en unos segundos.');

        expect($simulator->sent('/v2/bills/validate'))->toBe(0);
        $lock->release();
    });
});

describe('who can ask, and for what', function () {
    it('is not there for a business without the module', function () {
        (new FactusSimulator)->install();
        $world = pharmWorld('Sin Modulo', moduleOn: false);
        $sale = pharmSale($world, [['price' => 100, 'quantity' => 1, 'rate' => 0]]);

        ask($this, $world, $sale)->assertNotFound();
        $this->actingAs($world['admin'])->get(route('sales.show', $sale))
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('electronicInvoice'));
    });

    it('needs the permission', function () {
        (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 100, 'quantity' => 1, 'rate' => 0]]);
        $guest = app(TenantManager::class)->runAs($world['tenant'], function () use ($world) {
            $user = User::create([
                'name' => 'Sin permiso', 'email' => 'nada@pharm.test', 'password' => bcrypt('x'), 'role' => 'vendedor',
                'branch_id' => $world['branch']->id, 'status' => true, 'email_verified_at' => now(),
            ]);
            $role = Role::create(['name' => 'Solo ver ventas', 'guard_name' => 'web', 'tenant_id' => $world['tenant']->id]);
            $role->givePermissionTo('sales.view');
            $user->assignRole($role);

            return $user;
        });

        ask($this, $world, $sale, $guest)->assertForbidden();
    });

    it('keeps each business to its own sales and its own account', function () {
        $simulator = (new FactusSimulator)->install();
        $first = pharmWorld('Farmacia Uno');
        $second = pharmWorld('Farmacia Dos');
        $saleOfFirst = pharmSale($first, [['price' => 100, 'quantity' => 1, 'rate' => 0]]);

        ask($this, $second, $saleOfFirst)->assertNotFound();

        expect($simulator->requests)->toBeEmpty()
            ->and(ElectronicDocument::allTenants()->count())->toBe(0);
    });

    it('shows the state of the invoice on the sale and who can ask', function () {
        (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 9000, 'quantity' => 1, 'rate' => 19]]);

        $this->actingAs($world['admin'])->get(route('sales.show', $sale))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('electronicInvoice.can_issue', true)->where('electronicInvoice.status', null));

        ask($this, $world, $sale);

        $this->actingAs($world['admin'])->get(route('sales.show', $sale))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('electronicInvoice.status', 'validated')
                ->where('electronicInvoice.number', billOf($world, $sale)->number)
                ->has('electronicInvoice.qr_url'));
    });

    it('never sends the credentials of the business to the browser', function () {
        (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 9000, 'quantity' => 1, 'rate' => 19]]);

        $html = $this->actingAs($world['admin'])->get(route('sales.show', $sale))->getContent();

        expect($html)->not->toContain($world['account']->password)->and($html)->not->toContain($world['account']->client_secret);
    });

    it('needs the branch to have a numbering range', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $world['branch']->forceFill(['einvoice_numbering_range_id' => null])->save();
        $sale = pharmSale($world, [['price' => 100, 'quantity' => 1, 'rate' => 0]]);

        ask($this, $world, $sale)->assertSessionHas('error', 'La sede de esta venta no tiene un rango de numeración de facturas asignado.');

        expect($simulator->requests)->toBeEmpty();
    });

    it('needs the account to have its credentials', function () {
        (new FactusSimulator)->install();
        $world = pharmWorld();
        $world['account']->forceFill(['client_secret' => null])->save();
        $sale = pharmSale($world, [['price' => 100, 'quantity' => 1, 'rate' => 0]]);

        ask($this, $world, $sale)->assertSessionHas('error');
        expect(billOf($world, $sale))->toBeNull();
    });
});

it('reports the module as on only for the business that has it', function () {
    $on = pharmWorld('Con Modulo');
    $off = pharmWorld('Sin Modulo', moduleOn: false);

    expect(app(TenantManager::class)->runAs($on['tenant'], fn () => app(ElectronicInvoiceService::class)->enabled()))->toBeTrue()
        ->and(app(TenantManager::class)->runAs($off['tenant'], fn () => app(ElectronicInvoiceService::class)->enabled()))->toBeFalse();
});

/** Sends the invoice of the sale and returns the document. */
function pharmInvoiced(object $test, array $world, Sale $sale): ElectronicDocument
{
    ask($test, $world, $sale);
    $document = billOf($world, $sale);
    expect($document->status)->toBe('validated');

    return $document;
}

/** @param  array<int, int>  $units  index of the sale line => units to return */
function giveBack(object $test, array $world, Sale $sale, array $units)
{
    $products = [];
    foreach ($units as $index => $quantity) {
        $products[] = ['product_id' => $sale->saleProducts[$index]->product_id, 'quantity' => $quantity];
    }

    return $test->actingAs($world['admin'])->post(route('sales.returns.store', $sale), ['products' => $products, 'reason' => 'Cambio de opinión']);
}

/** @return list<ElectronicDocument> */
function notesOf(Sale $sale): array
{
    return ElectronicDocument::allTenants()->where('sale_id', $sale->id)->where('kind', 'credit_note')->orderBy('id')->get()->all();
}

describe('credit note of a partial return', function () {
    it('credits the units that came back, for what the customer got back, referring to the invoice', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 4500, 'quantity' => 4, 'rate' => 0], ['price' => 12000, 'quantity' => 2, 'rate' => 19]]);
        $bill = pharmInvoiced($this, $world, $sale);

        giveBack($this, $world, $sale, [1 => 1])->assertSessionHas('success');

        [$note] = notesOf($sale);
        $payload = array_values($simulator->notes)[0]['payload'];
        expect($note->status)->toBe('validated')
            ->and($note->number)->toStartWith('CRTE')
            ->and($note->document_key)->toHaveLength(96)
            ->and($note->parent_id)->toBe($bill->id)
            ->and($note->sale_return_id)->not->toBeNull()
            ->and($note->reference_code)->toBe("STK-{$world['tenant']->id}-R{$note->sale_return_id}-1")
            ->and($note->total)->toBe('14280.00')
            ->and($payload['bill_number'])->toBe($bill->number)
            ->and($payload['correction_concept_code'])->toBe('1')
            ->and($payload['customization_id'])->toBe('20')
            ->and($payload['numbering_range_id'])->toBe(1776)
            ->and($payload['items'])->toHaveCount(1)
            ->and($payload['items'][0]['quantity'])->toBe('1.00')
            ->and(FactusSimulator::totalOf($payload))->toEqualWithDelta(14280.0, 0.5);
    });

    it('adds up to the invoice when a sale with a discount is returned in pieces', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 12605.04, 'quantity' => 3, 'rate' => 19], ['price' => 4761.9, 'quantity' => 4, 'rate' => 5], ['price' => 1990, 'quantity' => 6, 'rate' => 0]], null, ['discount_type' => 'fixed', 'total' => 61500, 'net' => 61500]);
        pharmInvoiced($this, $world, $sale);

        giveBack($this, $world, $sale, [0 => 1, 2 => 2]);
        giveBack($this, $world, $sale, [1 => 4, 2 => 1]);
        giveBack($this, $world, $sale, [0 => 2, 2 => 3]);

        $notes = notesOf($sale);
        $credited = array_sum(array_map(fn ($note) => (float) $note->total, $notes));
        expect($notes)->toHaveCount(3)
            ->and(collect($notes)->every(fn ($note) => $note->status === 'validated'))->toBeTrue()
            ->and($credited)->toBe(61500.0)
            ->and(Sale::find($sale->id)->status)->toBe('cancelled');
    });

    it('does nothing for a sale that was never invoiced', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]);

        giveBack($this, $world, $sale, [0 => 1])->assertSessionHas('success', 'Devolución registrada correctamente.');

        expect($simulator->requests)->toBeEmpty()->and(notesOf($sale))->toBeEmpty();
    });

    it('does nothing for a business without the module', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld('Sin Modulo', moduleOn: false);
        $sale = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]);

        giveBack($this, $world, $sale, [0 => 1])->assertSessionHas('success', 'Devolución registrada correctamente.');

        expect($simulator->requests)->toBeEmpty();
    });

    it('keeps the return when the note is refused, says so, and settles it on the second try', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 9000, 'quantity' => 3, 'rate' => 19]]);
        pharmInvoiced($this, $world, $sale);
        $simulator->noteRejection = ['message' => 'Nota rechazada por la DIAN', 'errors' => ['CAD04' => 'Regla: CAD04, Rechazo: Referencia a factura inválida.']];

        giveBack($this, $world, $sale, [0 => 1])->assertSessionHas('warning');

        [$note] = notesOf($sale);
        expect($note->status)->toBe('rejected')
            ->and($note->last_error['details'])->toHaveKey('CAD04')
            ->and($simulator->notes)->toBeEmpty()
            ->and($simulator->sent('DELETE /v2/credit-notes/reference/'))->toBe(1)
            ->and(app(TenantManager::class)->runAs($world['tenant'], fn () => $sale->saleReturns()->count()))->toBe(1);

        $simulator->noteRejection = null;
        $this->actingAs($world['admin'])->post(route('einvoicing.returns.store', [$sale, $note->sale_return_id]))->assertSessionHas('success');

        $notes = notesOf($sale);
        expect($notes)->toHaveCount(2)
            ->and($notes[0]->status)->toBe('rejected')
            ->and($notes[1]->status)->toBe('validated')
            ->and($notes[1]->reference_code)->toEndWith('-2')
            ->and($simulator->notes)->toHaveCount(1);
    });

    it('waits when Factus is down and takes the note once it is back', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 9000, 'quantity' => 3, 'rate' => 19]]);
        pharmInvoiced($this, $world, $sale);

        $simulator->down = true;
        giveBack($this, $world, $sale, [0 => 2])->assertSessionHas('warning');
        expect(notesOf($sale)[0]->status)->toBe('queued');

        $simulator->down = false;
        $this->actingAs($world['admin'])->post(route('einvoicing.returns.store', [$sale, notesOf($sale)[0]->sale_return_id]))->assertSessionHas('success');

        expect(notesOf($sale)[0]->status)->toBe('validated')->and($simulator->notes)->toHaveCount(1);
    });

    it('takes the note Factus validated although the answer was lost, without crediting twice', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 9000, 'quantity' => 3, 'rate' => 19]]);
        pharmInvoiced($this, $world, $sale);

        $simulator->dropNextAnswer = true;
        giveBack($this, $world, $sale, [0 => 1])->assertSessionHas('warning');
        $this->actingAs($world['admin'])->post(route('einvoicing.returns.store', [$sale, notesOf($sale)[0]->sale_return_id]))->assertSessionHas('success');

        expect(notesOf($sale))->toHaveCount(1)
            ->and(notesOf($sale)[0]->number)->toBe(array_values($simulator->notes)[0]['number'])
            ->and($simulator->notes)->toHaveCount(1);
    });

    it('registers the return and explains it when the business has no credit note range', function () {
        (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 9000, 'quantity' => 3, 'rate' => 19]]);
        pharmInvoiced($this, $world, $sale);
        $world['account']->forceFill(['credit_note_range_id' => null])->save();

        giveBack($this, $world, $sale, [0 => 1])->assertSessionHas('warning');

        expect(session('warning'))->toContain('rango de numeración de notas crédito')
            ->and(app(TenantManager::class)->runAs($world['tenant'], fn () => $sale->saleReturns()->count()))->toBe(1);
    });

    it('does not invoice a sale that already has returns', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 9000, 'quantity' => 3, 'rate' => 19]]);
        giveBack($this, $world, $sale, [0 => 1]);

        ask($this, $world, $sale)->assertSessionHas('error', 'Esta venta ya tiene devoluciones: la factura electrónica se emite antes de devolver productos.');

        expect($simulator->requests)->toBeEmpty();
    });

    it('is closed for another business and for a return of another sale', function () {
        (new FactusSimulator)->install();
        $first = pharmWorld('Farmacia Uno');
        $second = pharmWorld('Farmacia Dos');
        $sale = pharmSale($first, [['price' => 9000, 'quantity' => 3, 'rate' => 19]]);
        $other = pharmSale($first, [['price' => 9000, 'quantity' => 3, 'rate' => 19]]);
        pharmInvoiced($this, $first, $sale);
        giveBack($this, $first, $sale, [0 => 1]);
        $returnId = notesOf($sale)[0]->sale_return_id;

        $this->actingAs($second['admin'])->post(route('einvoicing.returns.store', [$sale, $returnId]))->assertNotFound();
        $this->actingAs($first['admin'])->post(route('einvoicing.returns.store', [$other, $returnId]))->assertNotFound();
    });

    it('lists each return with its note on the sale', function () {
        (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 9000, 'quantity' => 3, 'rate' => 19]]);
        pharmInvoiced($this, $world, $sale);
        giveBack($this, $world, $sale, [0 => 1]);

        $this->actingAs($world['admin'])->get(route('sales.show', $sale))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('electronicInvoice.credit_notes', 1)
                ->where('electronicInvoice.credit_notes.0.status', 'validated')
                ->where('electronicInvoice.credit_notes.0.number', notesOf($sale)[0]->number)
                ->where('electronicInvoice.credit_notes.0.can_issue', false));
    });
});

describe('annulment when an invoiced sale is deleted', function () {
    it('does not delete a sale while a return of it has no validated credit note', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 4500, 'quantity' => 4, 'rate' => 0]]);
        pharmInvoiced($this, $world, $sale);
        $simulator->noteRejection = ['message' => 'Nota rechazada por la DIAN', 'errors' => ['CAD04' => 'x']];
        giveBack($this, $world, $sale, [0 => 1]);

        $this->actingAs($world['admin'])->delete(route('sales.destroy', $sale))->assertSessionHas('error');

        expect(Sale::find($sale->id))->not->toBeNull()->and($simulator->notes)->toBeEmpty();
    });

    it('cancels the whole invoice with a credit note before deleting the sale', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0], ['price' => 12000, 'quantity' => 1, 'rate' => 19]]);
        $bill = pharmInvoiced($this, $world, $sale);

        $this->actingAs($world['admin'])->delete(route('sales.destroy', $sale))->assertRedirect(route('sales.index'));

        [$note] = notesOf($sale);
        $payload = array_values($simulator->notes)[0]['payload'];
        expect($note->status)->toBe('validated')
            ->and($note->sale_return_id)->toBeNull()
            ->and($note->parent_id)->toBe($bill->id)
            ->and($note->reference_code)->toBe("STK-{$world['tenant']->id}-A{$sale->id}-1")
            ->and($payload['correction_concept_code'])->toBe('2')
            ->and($payload['bill_number'])->toBe($bill->number)
            ->and((float) $note->total)->toBe((float) $sale->total)
            ->and(Sale::onlyTrashed()->find($sale->id))->not->toBeNull();
    });

    it('credits only what is left after partial returns, as a return and not as an annulment', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 4500, 'quantity' => 4, 'rate' => 0], ['price' => 12000, 'quantity' => 2, 'rate' => 19]]);
        pharmInvoiced($this, $world, $sale);
        giveBack($this, $world, $sale, [0 => 1]);

        $this->actingAs($world['admin'])->delete(route('sales.destroy', $sale));

        $notes = notesOf($sale);
        expect($notes)->toHaveCount(2)
            ->and(collect($notes)->pluck('status')->unique()->all())->toBe(['validated'])
            ->and(array_sum(array_map(fn ($note) => (float) $note->total, $notes)))->toBe((float) $sale->total)
            ->and(array_values($simulator->notes)[1]['concept'])->toBe('1')
            ->and(Sale::onlyTrashed()->find($sale->id))->not->toBeNull();
    });

    it('does not delete the sale when the credit note does not go through', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]);
        pharmInvoiced($this, $world, $sale);
        $simulator->noteRejection = ['message' => 'Nota rechazada por la DIAN', 'errors' => ['CAD04' => 'x']];

        $this->actingAs($world['admin'])->delete(route('sales.destroy', $sale))->assertSessionHas('error');

        expect(Sale::find($sale->id))->not->toBeNull()->and(notesOf($sale)[0]->status)->toBe('rejected');

        $simulator->noteRejection = null;
        $this->actingAs($world['admin'])->delete(route('sales.destroy', $sale))->assertRedirect(route('sales.index'));

        expect(Sale::onlyTrashed()->find($sale->id))->not->toBeNull()->and(notesOf($sale)[1]->status)->toBe('validated');
    });

    it('does not delete a sale whose invoice is still pending at the DIAN', function () {
        $simulator = (new FactusSimulator)->install();
        $simulator->foreignPending = true;
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]);
        ask($this, $world, $sale);

        $this->actingAs($world['admin'])->delete(route('sales.destroy', $sale))->assertSessionHas('error');

        expect(Sale::find($sale->id))->not->toBeNull();
    });

    it('deletes a sale that was never invoiced, or whose invoice the DIAN refused, without any note', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $plain = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]);
        $refused = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]);
        $simulator->dianRejection = ['message' => 'Rechazada', 'errors' => ['FAK24' => 'x']];
        ask($this, $world, $refused);
        $simulator->requests = [];

        $this->actingAs($world['admin'])->delete(route('sales.destroy', $plain))->assertRedirect(route('sales.index'));
        $this->actingAs($world['admin'])->delete(route('sales.destroy', $refused))->assertRedirect(route('sales.index'));

        expect($simulator->requests)->toBeEmpty()->and(notesOf($plain))->toBeEmpty()->and(notesOf($refused))->toBeEmpty();
    });

    it('does not credit twice a sale already returned in full', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]);
        pharmInvoiced($this, $world, $sale);
        giveBack($this, $world, $sale, [0 => 2]);
        $before = count($simulator->notes);

        $this->actingAs($world['admin'])->delete(route('sales.destroy', $sale))->assertRedirect(route('sales.index'));

        expect(count($simulator->notes))->toBe($before)->and(notesOf($sale))->toHaveCount(1);
    });
});

describe('what the real sandbox taught', function () {
    it('takes the document back when a repeated reference answers with the one already issued', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]);
        $bill = pharmInvoiced($this, $world, $sale);
        ElectronicDocument::allTenants()->where('id', $bill->id)->update(['status' => 'queued', 'number' => null, 'document_key' => null]);

        ask($this, $world, $sale)->assertSessionHas('success');

        expect(billOf($world, $sale)->number)->toBe(array_values($simulator->bills)[0]['number'])->and($simulator->bills)->toHaveCount(1)->and(ElectronicDocument::allTenants()->count())->toBe(1);
    });
});

describe('what the DIAN must never see twice', function () {
    it('adopts the invoice Factus validated even if the sale was changed after the lost answer', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 18000, 'quantity' => 1, 'rate' => 19]]);
        $simulator->dropNextAnswer = true;
        ask($this, $world, $sale);
        Sale::allTenants()->where('id', $sale->id)->update(['status' => 'cancelled']);

        ask($this, $world, $sale)->assertSessionHas('success');

        $documents = ElectronicDocument::allTenants()->where('sale_id', $sale->id)->get();
        expect($documents)->toHaveCount(1)
            ->and($documents[0]->status)->toBe('validated')
            ->and($documents[0]->number)->toBe(array_values($simulator->bills)[0]['number'])
            ->and($simulator->bills)->toHaveCount(1);
    });

    it('removes a refused invoice from Factus before sending the next one, when the first removal failed', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 15000, 'quantity' => 2, 'rate' => 19]]);
        $simulator->dianRejection = ['message' => 'Documento rechazado por la DIAN', 'errors' => ['FAK24' => 'x']];
        $simulator->failDeletes = true;

        ask($this, $world, $sale)->assertSessionHas('error');
        expect(billOf($world, $sale)->last_error['cleanup_pending'])->toBeTrue();

        $simulator->dianRejection = null;
        ask($this, $world, $sale)->assertSessionHas('error');
        expect($simulator->sent('POST /v2/bills/validate'))->toBe(1)
            ->and(billOf($world, $sale)->status)->toBe('rejected');

        $simulator->failDeletes = false;
        ask($this, $world, $sale)->assertSessionHas('success');

        expect(billOf($world, $sale)->status)->toBe('validated')
            ->and($simulator->sent('DELETE /v2/bills/destroy/reference/'))->toBe(3);
    });
});

describe('editing an invoiced sale', function () {
    it('does not let the numbers, the customer, the payment method or the status change once it is invoiced', function (array $change) {
        (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]);
        pharmInvoiced($this, $world, $sale);
        $fields = array_merge([
            'branch_id' => $sale->branch_id, 'client_id' => $sale->client_id, 'seller_id' => $sale->seller_id, 'tax' => $sale->tax, 'net' => $sale->net,
            'total' => $sale->total, 'payment_method' => 'cash', 'date' => now()->toDateString(), 'status' => 'completed',
        ], $change);

        $this->actingAs($world['admin'])->put(route('sales.update', $sale), $fields)->assertSessionHas('error');

        expect(Sale::find($sale->id)->total)->toBe($sale->total)->and(Sale::find($sale->id)->status)->toBe('completed');
    })->with([
        'a lower total' => [['total' => 100]],
        'cancelling it' => [['status' => 'cancelled']],
        'another payment method' => [['payment_method' => 'bank_transfer']],
    ]);

    it('still lets an invoiced sale change what the invoice does not say', function () {
        (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]);
        pharmInvoiced($this, $world, $sale);
        $fields = [
            'branch_id' => $sale->branch_id, 'client_id' => $sale->client_id, 'seller_id' => $sale->seller_id, 'tax' => $sale->tax, 'net' => $sale->net,
            'total' => $sale->total, 'payment_method' => 'cash', 'date' => $sale->date->format('Y-m-d\TH:i'), 'status' => 'completed',
        ];

        $this->actingAs($world['admin'])->put(route('sales.update', $sale), $fields)->assertSessionHas('success');
    });

    it('does not let the date of an invoiced sale change', function () {
        (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]);
        pharmInvoiced($this, $world, $sale);
        $fields = [
            'branch_id' => $sale->branch_id, 'client_id' => $sale->client_id, 'seller_id' => $sale->seller_id, 'tax' => $sale->tax, 'net' => $sale->net,
            'total' => $sale->total, 'payment_method' => 'cash', 'date' => $sale->date->copy()->addHours(5)->format('Y-m-d\TH:i'), 'status' => 'completed',
        ];

        $this->actingAs($world['admin'])->putJson(route('sales.update', $sale), $fields)->assertUnprocessable()->assertJsonValidationErrors('date');
        $this->actingAs($world['admin'])->put(route('sales.update', $sale), $fields)->assertSessionHasErrors('date');

        expect($sale->fresh()->date->equalTo($sale->date))->toBeTrue();
    });
});

describe('the ticket', function () {
    function ticketBytes(object $test, array $world, string $route, mixed $subject, int $width = 58): string
    {
        $response = $test->actingAs($world['admin'])->getJson(route($route, [$subject, 'width' => $width]));
        $response->assertOk();

        return (string) base64_decode((string) $response->json('data'), true);
    }

    it('prints the number, the NIT, the CUFE in lines that fit the paper and the DIAN QR of a validated invoice', function (int $width, int $lineLength) {
        (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]);
        $bill = pharmInvoiced($this, $world, $sale);

        $bytes = ticketBytes($this, $world, 'print.receipt', $sale, $width);

        expect($bytes)->toContain('No. '.$bill->number)
            ->and($bytes)->toContain('CUFE:')
            ->and($bytes)->toContain('NIT 1113656855-7')
            ->and($bytes)->toContain('Validada por la DIAN')
            ->and($bytes)->toContain(substr($bill->document_key, 0, $lineLength)."\n")
            ->and($bytes)->toContain(substr($bill->document_key, $lineLength, $lineLength)."\n")
            ->and(extension_loaded('gd') ? $bytes : "\x1b\x2a\x21")->toContain("\x1b\x2a\x21");
    })->with([
        '58 mm' => [58, 32],
        '80 mm' => [80, 48],
    ]);

    it('prints the NIT that issued the document even if the business edits its NIT afterwards', function () {
        (new FactusSimulator('1113656855'))->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]);
        $bill = pharmInvoiced($this, $world, $sale);
        app(TenantManager::class)->runAs($world['tenant'], fn () => BusinessSetting::getSettings()->forceFill(['nit' => '900999888-1'])->save());

        $bytes = ticketBytes($this, $world, 'print.receipt', $sale);

        expect($bill->fresh()->issuer_nit)->toBe('1113656855-7')
            ->and($bytes)->toContain('NIT 1113656855-7')
            ->and($bytes)->not->toContain('NIT 900999888-1');
    });

    it('leaves no temporary files behind when it prints the DIAN QR', function () {
        (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]);
        pharmInvoiced($this, $world, $sale);
        $before = glob(sys_get_temp_dir().'/stokity_*');

        ticketBytes($this, $world, 'print.receipt', $sale);

        expect(glob(sys_get_temp_dir().'/stokity_*'))->toBe($before);
    });

    it('does not claim an invoice that was refused, is pending or does not exist', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $none = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]);
        $refused = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]);
        $waiting = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]);
        $simulator->dianRejection = ['message' => 'Rechazada', 'errors' => ['FAK24' => 'x']];
        ask($this, $world, $refused);
        $simulator->dianRejection = null;
        $simulator->down = true;
        ask($this, $world, $waiting);

        foreach ([$none, $refused, $waiting] as $sale) {
            expect(ticketBytes($this, $world, 'print.receipt', $sale))->not->toContain('CUFE:')->and(ticketBytes($this, $world, 'print.receipt', $sale))->not->toContain('Validada por la DIAN');
        }
    });

    it('prints nothing electronic for a business without the module, whatever its documents say', function () {
        (new FactusSimulator)->install();
        $world = pharmWorld('Sin Modulo', moduleOn: false);
        $sale = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]);
        app(TenantManager::class)->runAs($world['tenant'], fn () => ElectronicDocument::create([
            'sale_id' => $sale->id, 'kind' => 'bill', 'reference_code' => 'STK-FORGED-1', 'status' => 'validated', 'environment' => 'sandbox', 'total' => 9000,
        ])->forceFill(['number' => 'SETP1', 'document_key' => str_repeat('a', 96)])->save());

        expect(ticketBytes($this, $world, 'print.receipt', $sale))->not->toContain('CUFE:');
    });

    it('prints the CUDE and the number of the credit note on the return ticket', function () {
        (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 9000, 'quantity' => 3, 'rate' => 19]]);
        pharmInvoiced($this, $world, $sale);
        giveBack($this, $world, $sale, [0 => 1]);
        $note = notesOf($sale)[0];

        $bytes = ticketBytes($this, $world, 'print.return-receipt', $note->saleReturn ?? app(TenantManager::class)->runAs($world['tenant'], fn () => \App\Models\SaleReturn::findOrFail($note->sale_return_id)));

        expect($bytes)->toContain('No. '.$note->number)->and($bytes)->toContain('CUDE:')->and($bytes)->toContain(substr($note->document_key, 0, 32)."\n");
    });

    it('gives the page the key and the QR to show on the browser ticket', function () {
        (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 9000, 'quantity' => 3, 'rate' => 19]]);
        $bill = pharmInvoiced($this, $world, $sale);
        giveBack($this, $world, $sale, [0 => 1]);

        $this->actingAs($world['admin'])->get(route('sales.show', $sale))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('electronicInvoice.document_key', $bill->document_key)
                ->where('electronicInvoice.qr_url', $bill->qr_url)
                ->where('electronicInvoice.credit_notes.0.document_key', notesOf($sale)[0]->document_key)
                ->where('electronicInvoice.credit_notes.0.qr_url', notesOf($sale)[0]->qr_url));
    });
});

describe('the customer of the invoice', function () {
    it('goes to the DIAN with what was kept on the client form', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $this->actingAs($world['admin'])->post(route('clients.store'), [
            'name' => 'Droguería Aliada SAS', 'document' => '900123456-8', 'email' => 'compras@aliada.test', 'address' => 'Calle 1 # 2-3', 'phone' => '3001234567',
            'identification_type' => '31', 'legal_organization' => '1', 'tribute_code' => '01', 'municipality_code' => '68679',
        ])->assertSessionHasNoErrors();
        $client = app(TenantManager::class)->runAs($world['tenant'], fn () => Client::where('document', '900123456-8')->firstOrFail());
        $sale = pharmSale($world, [['price' => 25000, 'quantity' => 2, 'rate' => 19]], $client);

        ask($this, $world, $sale);

        expect($simulator->accepted()[0]['customer'])->toMatchArray([
            'identification_document_code' => '31', 'identification' => '900123456', 'dv' => '8', 'company' => 'Droguería Aliada SAS',
            'legal_organization_code' => '1', 'tribute_code' => '01', 'municipality_code' => '68679', 'address' => 'Calle 1 # 2-3', 'email' => 'compras@aliada.test',
        ]);
    });

    it('takes a document written as a NIT with its check digit for a NIT, even if nobody said so', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $nit = pharmClient($world, ['identification_type' => null, 'legal_organization' => null, 'tribute_code' => null, 'municipality_code' => null]);
        $cedula = pharmClient($world, ['name' => 'Ana Pérez', 'document' => '1020304050', 'identification_type' => null, 'legal_organization' => null, 'email' => 'ana@cliente.test']);

        ask($this, $world, pharmSale($world, [['price' => 5000, 'quantity' => 1, 'rate' => 0]], $nit));
        ask($this, $world, pharmSale($world, [['price' => 5000, 'quantity' => 1, 'rate' => 0]], $cedula));

        $noise = pharmClient($world, ['name' => 'Raro', 'document' => '......-9', 'identification_type' => null, 'legal_organization' => null, 'email' => 'raro@cliente.test']);
        ask($this, $world, pharmSale($world, [['price' => 5000, 'quantity' => 1, 'rate' => 0]], $noise));

        [$first, $second, $third] = $simulator->accepted();
        expect($third['customer']['identification_document_code'])->toBe('13');
        expect($first['customer'])->toMatchArray(['identification_document_code' => '31', 'identification' => '900123456', 'legal_organization_code' => '1', 'company' => 'Droguería Aliada SAS'])
            ->and($second['customer'])->toMatchArray(['identification_document_code' => '13', 'identification' => '1020304050', 'legal_organization_code' => '2', 'names' => 'Ana Pérez']);
    });
});

describe('the customer written at the counter', function () {
    function writtenCustomer(array $over = []): array
    {
        return ['customer' => array_merge(['identification_type' => '13', 'identification' => '1020304050', 'name' => 'Ana Pérez', 'email' => 'ana@cliente.test'], $over)];
    }

    function askFor(object $test, array $world, Sale $sale, array $body)
    {
        return $test->actingAs($world['admin'])->post(route('einvoicing.sales.store', $sale), $body);
    }

    it('invoices to what was written, keeps it on the document and leaves the client of the sale alone', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 5000, 'quantity' => 1, 'rate' => 0]]);

        askFor($this, $world, $sale, writtenCustomer())->assertSessionHasNoErrors()->assertSessionHas('success');

        expect($simulator->accepted()[0]['customer'])->toMatchArray(['identification_document_code' => '13', 'identification' => '1020304050', 'names' => 'Ana Pérez', 'email' => 'ana@cliente.test'])
            ->and($simulator->accepted()[0]['customer'])->not->toHaveKey('address')
            ->and(billOf($world, $sale)->customer)->toMatchArray(['identification' => '1020304050', 'name' => 'Ana Pérez'])
            ->and($sale->fresh()->client->document)->toBe('0000000000');
    });

    it('goes to consumidor final when everything is left blank, and without a customer key keeps the client of the sale', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $blank = pharmSale($world, [['price' => 5000, 'quantity' => 1, 'rate' => 0]], pharmClient($world));
        $plain = pharmSale($world, [['price' => 5000, 'quantity' => 1, 'rate' => 0]], pharmClient($world, ['document' => '900999888-1', 'name' => 'Otra SAS', 'email' => 'otra@aliada.test']));

        askFor($this, $world, $blank, ['customer' => ['identification_type' => '13', 'identification' => '', 'name' => '', 'email' => '']])->assertSessionHasNoErrors();
        ask($this, $world, $plain);

        [$first, $second] = $simulator->accepted();
        expect($first['customer'])->toMatchArray(['identification' => '222222222222', 'names' => 'Consumidor final'])
            ->and($second['customer']['company'])->toBe('Otra SAS');
    });

    it('asks for the name when there is a number, and checks the NIT digit and the e-mail', function (array $over, string $field) {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 5000, 'quantity' => 1, 'rate' => 0]]);

        askFor($this, $world, $sale, writtenCustomer($over))->assertSessionHasErrors($field);

        expect($simulator->bills)->toBeEmpty()->and(billOf($world, $sale))->toBeNull();
    })->with([
        'no name' => [['name' => ''], 'customer.name'],
        'wrong NIT digit' => [['identification_type' => '31', 'identification' => '900123456-1', 'name' => 'Aliada SAS'], 'customer.identification'],
        'bad e-mail' => [['email' => 'no-es-un-correo'], 'customer.email'],
        'unknown type' => [['identification_type' => '99'], 'customer.identification_type'],
    ]);

    it('lets a retry keep who it was for, and a new try after a rejection take what is written then', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 5000, 'quantity' => 1, 'rate' => 0]]);
        $simulator->foreignPending = true;
        askFor($this, $world, $sale, writtenCustomer())->assertSessionHas('error');
        $simulator->foreignPending = false;

        ask($this, $world, $sale)->assertSessionHas('success');
        expect($simulator->accepted()[0]['customer']['identification'])->toBe('1020304050');

        $other = pharmSale($world, [['price' => 5000, 'quantity' => 1, 'rate' => 0]]);
        $simulator->dianRejection = ['message' => 'Rechazada por la DIAN', 'errors' => ['FAJ43b' => 'x']];
        askFor($this, $world, $other, writtenCustomer())->assertSessionHas('error');
        expect(billOf($world, $other)->status)->toBe('rejected');

        $simulator->dianRejection = null;
        askFor($this, $world, $other, writtenCustomer(['identification' => '52123456', 'name' => 'Luisa Gómez']))->assertSessionHas('success');
        expect(array_values($simulator->accepted())[1]['customer'])->toMatchArray(['identification' => '52123456', 'names' => 'Luisa Gómez']);
    });

    it('sends the credit note and the annulment to the same customer as the invoice', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]);
        askFor($this, $world, $sale, writtenCustomer())->assertSessionHas('success');

        giveBack($this, $world, $sale, [0 => 1]);
        $this->actingAs($world['admin'])->delete(route('sales.destroy', $sale));

        $notes = array_values($simulator->notes);
        expect($notes)->toHaveCount(2)
            ->and($notes[0]['payload']['customer'])->toMatchArray(['identification' => '1020304050', 'names' => 'Ana Pérez'])
            ->and($notes[1]['payload']['customer'])->toMatchArray(['identification' => '1020304050', 'names' => 'Ana Pérez']);
    });

    it('checks the NIT digit even when the type was not chosen but the number is written as a NIT', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 5000, 'quantity' => 1, 'rate' => 0]]);

        askFor($this, $world, $sale, writtenCustomer(['identification_type' => '', 'identification' => '900123456-1', 'name' => 'Aliada SAS']))->assertSessionHasErrors('customer.identification');

        expect($simulator->bills)->toBeEmpty();
    });

    it('keeps the kind of person and the tax responsibility on file when the one written is the client of the sale', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $client = pharmClient($world, ['legal_organization' => '2', 'tribute_code' => '01', 'name' => 'Pedro Gómez']);
        $same = pharmSale($world, [['price' => 5000, 'quantity' => 1, 'rate' => 0]], $client);
        $other = pharmSale($world, [['price' => 5000, 'quantity' => 1, 'rate' => 0]], $client);

        askFor($this, $world, $same, ['customer' => ['identification_type' => '31', 'identification' => '900123456-8', 'name' => 'Pedro Gómez', 'email' => '']]);
        askFor($this, $world, $other, ['customer' => ['identification_type' => '31', 'identification' => '900777666-4', 'name' => 'Otra SAS', 'email' => '']]);

        [$first, $second] = $simulator->accepted();
        expect($first['customer'])->toMatchArray(['legal_organization_code' => '2', 'tribute_code' => '01', 'names' => 'Pedro Gómez'])
            ->and($second['customer'])->toMatchArray(['legal_organization_code' => '1', 'tribute_code' => 'ZZ', 'company' => 'Otra SAS']);
    });

    it('keeps who a rejected invoice was for when it is tried again without writing anything, and offers that e-mail', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 5000, 'quantity' => 1, 'rate' => 0]], pharmClient($world));
        $simulator->dianRejection = ['message' => 'Rechazada por la DIAN', 'errors' => ['FAJ43b' => 'x']];
        askFor($this, $world, $sale, writtenCustomer())->assertSessionHas('error');
        $simulator->dianRejection = null;

        ask($this, $world, $sale)->assertSessionHas('success');

        expect($simulator->accepted()[0]['customer']['identification'])->toBe('1020304050');
        $this->actingAs($world['admin'])->get(route('sales.show', $sale))->assertInertia(fn (AssertableInertia $page) => $page->where('electronicInvoice.client_email', 'ana@cliente.test'));
    });

    it('keeps who it was for when the invoice cannot even be built, and leaves the e-mail blank if it was left blank', function () {
        (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 5000, 'quantity' => 1, 'rate' => 0]], pharmClient($world), ['status' => 'credit_pending']);

        askFor($this, $world, $sale, writtenCustomer(['email' => '']));

        $document = billOf($world, $sale);
        expect($document?->status)->toBe('rejected')->and($document->customer['identification'])->toBe('1020304050');
        $this->actingAs($world['admin'])->get(route('sales.show', $sale))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('electronicInvoice.customer.name', 'Ana Pérez')->where('electronicInvoice.client_email', null));
    });

    it('offers the client of the sale as what to write, and nothing for the generic client', function () {
        $world = pharmWorld();
        $named = pharmSale($world, [['price' => 5000, 'quantity' => 1, 'rate' => 0]], pharmClient($world));
        $generic = pharmSale($world, [['price' => 5000, 'quantity' => 1, 'rate' => 0]]);

        $this->actingAs($world['admin'])->get(route('sales.show', $named))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('electronicInvoice.customer.identification', '900123456-8')->where('electronicInvoice.customer.name', 'Droguería Aliada SAS')->where('electronicInvoice.customer.email', 'compras@aliada.test'));
        $this->actingAs($world['admin'])->get(route('sales.show', $generic))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('electronicInvoice.customer.identification', '')->where('electronicInvoice.customer.name', ''));
    });
});

describe('the list of electronic invoices', function () {
    /** A user of the business with a default role (Encargado: sees only its branch). */
    function listUser(array $world, string $role, ?Branch $branch = null): User
    {
        return app(TenantManager::class)->runAs($world['tenant'], function () use ($world, $role, $branch) {
            $user = User::create([
                'name' => $role.fake()->unique()->numerify('###'), 'email' => fake()->unique()->safeEmail(), 'password' => bcrypt('x'), 'role' => 'vendedor',
                'branch_id' => ($branch ?? $world['branch'])->id, 'status' => true, 'email_verified_at' => now(),
            ]);
            $user->assignRole(Role::where('tenant_id', $world['tenant']->id)->where('name', $role)->firstOrFail());

            return $user;
        });
    }

    function seeList(object $test, array $world, array $query = [], ?User $as = null)
    {
        return $test->actingAs($as ?? $world['admin'])->get(route('einvoicing.index', $query));
    }

    it('shows each document with its state, newest first, and counts them by state', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $ok = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]);
        $refused = pharmSale($world, [['price' => 9000, 'quantity' => 1, 'rate' => 19]]);
        $waiting = pharmSale($world, [['price' => 3000, 'quantity' => 1, 'rate' => 0]]);
        ask($this, $world, $ok);
        $simulator->dianRejection = ['message' => 'Documento rechazado por la DIAN', 'errors' => ['FAK24' => 'Regla: FAK24, Rechazo: El NIT del adquirente no es válido.']];
        ask($this, $world, $refused);
        $simulator->dianRejection = null;
        $simulator->down = true;
        ask($this, $world, $waiting);

        seeList($this, $world)->assertInertia(fn (AssertableInertia $page) => $page
            ->component('einvoicing/index')
            ->where('counts', ['validated' => 1, 'pending' => 1, 'rejected' => 1])
            ->has('documents.data', 3)
            ->where('documents.data.0.status', 'queued')
            ->where('documents.data.0.sale.code', $waiting->code)
            ->where('documents.data.1.status', 'rejected')
            ->where('documents.data.1.error', 'Documento rechazado por la DIAN')
            ->where('documents.data.1.rules', ['Regla: FAK24, Rechazo: El NIT del adquirente no es válido.'])
            ->where('documents.data.2.status', 'validated')
            ->where('documents.data.2.kind', 'bill')
            ->where('documents.data.2.number', billOf($world, $ok)->number));
    });

    it('puts the key before a rule that does not carry it', function () {
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 1000, 'quantity' => 1, 'rate' => 0]]);
        app(TenantManager::class)->runAs($world['tenant'], fn () => ElectronicDocument::create(['sale_id' => $sale->id, 'kind' => 'bill', 'reference_code' => 'STK-R-1', 'status' => 'rejected', 'environment' => 'sandbox', 'total' => 1000])
            ->forceFill(['last_error' => ['message' => 'x', 'details' => ['customer.identification' => ['El campo es obligatorio.', 'Debe ser numérico.'], 'FAK24' => 'FAK24 ya lo dice']]])->save());

        $rules = seeList($this, $world)->inertiaProps('documents.data.0.rules');

        // MySQL keeps the keys of a JSON column in its own order, so only what each line says is checked.
        expect($rules)->toHaveCount(2)->toContain('customer.identification: El campo es obligatorio. Debe ser numérico.')->toContain('FAK24 ya lo dice');
    });

    it('filters by state group, by kind and by what was typed', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $first = pharmSale($world, [['price' => 4500, 'quantity' => 4, 'rate' => 0]]);
        $second = pharmSale($world, [['price' => 9000, 'quantity' => 1, 'rate' => 19]]);
        pharmInvoiced($this, $world, $first);
        giveBack($this, $world, $first, [0 => 1]);
        $simulator->down = true;
        ask($this, $world, $second);
        $bill = billOf($world, $first);

        seeList($this, $world, ['status' => 'pending'])->assertInertia(fn (AssertableInertia $page) => $page->has('documents.data', 1)->where('documents.data.0.sale.code', $second->code));
        seeList($this, $world, ['status' => 'validated'])->assertInertia(fn (AssertableInertia $page) => $page->has('documents.data', 2));
        seeList($this, $world, ['kind' => 'credit_note'])->assertInertia(fn (AssertableInertia $page) => $page->has('documents.data', 1)->where('documents.data.0.is_annulment', false));
        seeList($this, $world, ['search' => $bill->number])->assertInertia(fn (AssertableInertia $page) => $page->has('documents.data', 1)->where('documents.data.0.number', $bill->number));
        seeList($this, $world, ['search' => $first->code])->assertInertia(fn (AssertableInertia $page) => $page->has('documents.data', 2));
        seeList($this, $world, ['search' => 'no-existe'])->assertInertia(fn (AssertableInertia $page) => $page->has('documents.data', 0));
        seeList($this, $world, ['status' => 'cualquiera'])->assertSessionHasErrors('status');
    });

    it('takes a percent sign or an underscore in the search as plain text', function () {
        (new FactusSimulator)->install();
        $world = pharmWorld();
        pharmInvoiced($this, $world, pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]));

        seeList($this, $world, ['search' => '%'])->assertInertia(fn (AssertableInertia $page) => $page->has('documents.data', 0));
        seeList($this, $world, ['search' => '_'])->assertInertia(fn (AssertableInertia $page) => $page->has('documents.data', 0));
    });

    it('searches for a zero and for a literal percent sign instead of ignoring them', function () {
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 1000, 'quantity' => 1, 'rate' => 0]], null, ['code' => 'V-ABC']);
        app(TenantManager::class)->runAs($world['tenant'], function () use ($sale) {
            foreach (['STK-Z-1', 'STK-Z-0', 'STK-100%-X', 'STK-1000-X', 'STK-A_B'] as $reference) {
                ElectronicDocument::create(['sale_id' => $sale->id, 'kind' => 'bill', 'reference_code' => $reference, 'status' => 'rejected', 'environment' => 'sandbox', 'total' => 1000]);
            }
        });
        $refs = fn (string $term) => collect(seeList($this, $world, ['search' => $term])->inertiaProps('documents.data'))->pluck('reference_code')->sort()->values()->all();

        expect($refs('0'))->toBe(['STK-100%-X', 'STK-1000-X', 'STK-Z-0'])
            ->and($refs('0%'))->toBe(['STK-100%-X'])
            ->and($refs('A_B'))->toBe(['STK-A_B'])
            ->and($refs('A!B'))->toBe([]);
    });

    it('shows nothing to a branch-restricted user who has no branch', function () {
        (new FactusSimulator)->install();
        $world = pharmWorld();
        pharmInvoiced($this, $world, pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]));
        $lost = listUser($world, 'Encargado');
        User::allTenants()->where('id', $lost->id)->update(['branch_id' => null]);

        seeList($this, $world, as: $lost->fresh())->assertInertia(fn (AssertableInertia $page) => $page->has('documents.data', 0)->where('counts', ['validated' => 0, 'pending' => 0, 'rejected' => 0]));
    });

    it('pages the documents twenty at a time', function () {
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 1000, 'quantity' => 1, 'rate' => 0]]);
        app(TenantManager::class)->runAs($world['tenant'], function () use ($sale) {
            foreach (range(1, 25) as $n) {
                ElectronicDocument::create(['sale_id' => $sale->id, 'kind' => 'bill', 'reference_code' => "STK-P-{$n}", 'status' => 'rejected', 'environment' => 'sandbox', 'total' => 1000]);
            }
        });

        seeList($this, $world)->assertInertia(fn (AssertableInertia $page) => $page->has('documents.data', 20)->where('documents.total', 25)->where('documents.last_page', 2));
        seeList($this, $world, ['page' => 2])->assertInertia(fn (AssertableInertia $page) => $page->has('documents.data', 5));
    });

    it('shows a branch-restricted user only the documents of its branch, and never those of another business', function () {
        (new FactusSimulator)->install();
        $world = pharmWorld();
        $other = app(TenantManager::class)->runAs($world['tenant'], fn () => Branch::factory()->create());
        $otherBranchSale = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]], null, ['branch_id' => $other->id]);
        $own = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]);
        app(TenantManager::class)->runAs($world['tenant'], fn () => $other->forceFill(['einvoice_numbering_range_id' => 389])->save());
        pharmInvoiced($this, $world, $own);
        pharmInvoiced($this, $world, $otherBranchSale);
        $stranger = pharmWorld('Otra Farmacia');
        pharmInvoiced($this, $stranger, pharmSale($stranger, [['price' => 100, 'quantity' => 1, 'rate' => 0]]));
        $manager = listUser($world, 'Encargado');

        seeList($this, $world, as: $manager)->assertInertia(fn (AssertableInertia $page) => $page->has('documents.data', 1)->where('documents.data.0.sale.code', $own->code)->where('counts.validated', 1));
        seeList($this, $world)->assertInertia(fn (AssertableInertia $page) => $page->has('documents.data', 2));
    });

    it('is for those with the permission, and only for a business with the module', function () {
        (new FactusSimulator)->install();
        $world = pharmWorld();
        $off = pharmWorld('Sin Modulo', moduleOn: false);

        seeList($this, $world, as: listUser($world, 'Vendedor'))->assertForbidden();
        seeList($this, $world, as: listUser($world, 'Encargado'))->assertOk();
        seeList($this, $off)->assertNotFound();
        auth()->logout();
        $this->get(route('einvoicing.index'))->assertRedirect();
        expect(app(TenantManager::class)->runAs($world['tenant'], fn () => $world['admin']->can('einvoicing.view')))->toBeTrue();
    });

    it('says how to ask again for what is not settled, and for nothing else', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $bill = pharmSale($world, [['price' => 9000, 'quantity' => 3, 'rate' => 19]]);
        pharmInvoiced($this, $world, $bill);
        $simulator->noteRejection = ['message' => 'Nota rechazada por la DIAN', 'errors' => ['CAD04' => 'x']];
        giveBack($this, $world, $bill, [0 => 1]);
        $simulator->noteRejection = null;
        $deleted = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]);
        pharmInvoiced($this, $world, $deleted);
        $this->actingAs($world['admin'])->delete(route('sales.destroy', $deleted));

        seeList($this, $world)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('documents.data.0.kind', 'credit_note')
            ->where('documents.data.0.is_annulment', true)
            ->where('documents.data.0.sale.deleted', true)
            ->where('documents.data.0.retry', null)
            ->where('documents.data.1.status', 'validated')
            ->where('documents.data.1.retry', null)
            ->where('documents.data.2.status', 'rejected')
            ->where('documents.data.2.retry.sale_return_id', notesOf($bill)[0]->sale_return_id)
            ->where('documents.data.2.retry.annulment', false)
            ->where('documents.data.3.status', 'validated')
            ->where('documents.data.3.retry', null));
    });

    it('does not offer to retry to someone who cannot issue', function () {
        $simulator = (new FactusSimulator)->install();
        $simulator->down = true;
        $world = pharmWorld();
        ask($this, $world, pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]));
        app(TenantManager::class)->runAs($world['tenant'], fn () => Role::where('tenant_id', $world['tenant']->id)->where('name', 'Encargado')->firstOrFail()->revokePermissionTo('einvoicing.issue'));

        seeList($this, $world, as: listUser($world, 'Encargado'))->assertInertia(fn (AssertableInertia $page) => $page->where('can_issue', false)->where('documents.data.0.retry', null));
    });

    it('goes back to the list after a retry that started there, and to the sale otherwise', function () {
        $simulator = (new FactusSimulator)->install();
        $simulator->down = true;
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]);
        ask($this, $world, $sale);
        $simulator->down = false;

        $this->actingAs($world['admin'])->post(route('einvoicing.sales.store', [$sale, 'from' => 'list']))->assertRedirect(route('einvoicing.index'))->assertSessionHas('success');
        $this->actingAs($world['admin'])->post(route('einvoicing.sales.store', $sale))->assertRedirect(route('sales.show', $sale));

        $note = pharmSale($world, [['price' => 9000, 'quantity' => 3, 'rate' => 19]]);
        pharmInvoiced($this, $world, $note);
        $simulator->down = true;
        giveBack($this, $world, $note, [0 => 1]);
        $simulator->down = false;
        $returnId = notesOf($note)[0]->sale_return_id;

        $this->actingAs($world['admin'])->post(route('einvoicing.returns.store', [$note, $returnId, 'from' => 'list']))->assertRedirect(route('einvoicing.index'))->assertSessionHas('success');
    });
});

describe('the files of a document and its e-mail', function () {
    function fileRoute(string $what, ElectronicDocument $document): string
    {
        return route("einvoicing.documents.{$what}", $document);
    }

    it('hands over the PDF and the XML of a validated invoice, named after its number', function () {
        (new FactusSimulator)->install();
        $world = pharmWorld();
        $bill = pharmInvoiced($this, $world, pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]));

        $pdf = $this->actingAs($world['admin'])->get(fileRoute('pdf', $bill));
        $xml = $this->actingAs($world['admin'])->get(fileRoute('xml', $bill));

        $pdf->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Content-Disposition', 'attachment; filename="'.$bill->number.'.pdf"');
        $xml->assertOk()->assertHeader('Content-Type', 'application/xml')->assertHeader('Content-Disposition', 'attachment; filename="'.$bill->number.'.xml"');
        expect($pdf->getContent())->toBe(FactusSimulator::pdfOf($bill->number))->and($xml->getContent())->toBe(FactusSimulator::xmlOf($bill->number));
        expect($pdf->headers->get('Cache-Control'))->toContain('no-store');
    });

    it('does the same for the credit note of a return', function () {
        (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 9000, 'quantity' => 3, 'rate' => 19]]);
        pharmInvoiced($this, $world, $sale);
        giveBack($this, $world, $sale, [0 => 1]);
        $note = notesOf($sale)[0];

        $this->actingAs($world['admin'])->get(fileRoute('pdf', $note))->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="'.$note->number.'.pdf"');
        expect($this->actingAs($world['admin'])->get(fileRoute('xml', $note))->getContent())->toBe(FactusSimulator::xmlOf($note->number));
    });

    it('does not hand over what the DIAN has not validated', function () {
        $simulator = (new FactusSimulator)->install();
        $simulator->down = true;
        $world = pharmWorld();
        ask($this, $world, pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]));
        $waiting = ElectronicDocument::allTenants()->firstOrFail();

        $this->actingAs($world['admin'])->get(fileRoute('pdf', $waiting))->assertSessionHas('error', 'Solo se descarga un documento que la DIAN ya validó.');
        $this->actingAs($world['admin'])->post(fileRoute('email', $waiting), ['email' => 'a@b.co'])->assertSessionHas('error', 'Solo se envía por correo un documento que la DIAN ya validó.');

        expect($simulator->emails)->toBe([]);
    });

    it('says so when Factus cannot hand over the file, instead of failing', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $bill = pharmInvoiced($this, $world, pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]));
        $simulator->filesDown = true;

        $this->actingAs($world['admin'])->get(fileRoute('pdf', $bill))->assertRedirect()->assertSessionHas('error', 'Factus no pudo entregar el archivo ahora. Inténtalo de nuevo en unos minutos.');
        $this->actingAs($world['admin'])->get(fileRoute('xml', $bill))->assertRedirect()->assertSessionHas('error');
    });

    it('sends the document to the address written, through Factus', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $bill = pharmInvoiced($this, $world, pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]));
        $sale = pharmSale($world, [['price' => 9000, 'quantity' => 3, 'rate' => 19]]);
        pharmInvoiced($this, $world, $sale);
        giveBack($this, $world, $sale, [0 => 1]);
        $note = notesOf($sale)[0];

        $this->actingAs($world['admin'])->post(fileRoute('email', $bill), ['email' => 'compras@aliada.test'])->assertSessionHas('success', "Enviamos {$bill->number} a compras@aliada.test.");
        $this->actingAs($world['admin'])->post(fileRoute('email', $note), ['email' => 'conta@aliada.test'])->assertSessionHas('success');

        expect($simulator->emails)->toBe([['number' => $bill->number, 'email' => 'compras@aliada.test'], ['number' => $note->number, 'email' => 'conta@aliada.test']]);
    });

    it('asks for a valid address and passes on what Factus says when it refuses one', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $bill = pharmInvoiced($this, $world, pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]));

        $this->actingAs($world['admin'])->post(fileRoute('email', $bill), ['email' => ''])->assertSessionHasErrors(['email' => 'Escribe el correo al que se envía.']);
        $this->actingAs($world['admin'])->post(fileRoute('email', $bill), ['email' => 'no-es-correo'])->assertSessionHasErrors(['email' => 'El correo no es válido.']);

        $simulator->emailRejected = true;
        $this->actingAs($world['admin'])->post(fileRoute('email', $bill), ['email' => 'otro@aliada.test'])->assertSessionHasErrors(['email' => 'El correo no esta autorizado para recibir correos en el entorno sandbox']);

        expect($simulator->emails)->toBe([]);
    });

    it('is closed to other businesses, to other branches, to those without permission and to a business without the module', function () {
        (new FactusSimulator)->install();
        $world = pharmWorld();
        $other = app(TenantManager::class)->runAs($world['tenant'], fn () => Branch::factory()->create());
        $sale = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]], null, ['branch_id' => $other->id]);
        app(TenantManager::class)->runAs($world['tenant'], fn () => $other->forceFill(['einvoice_numbering_range_id' => 389])->save());
        $bill = pharmInvoiced($this, $world, $sale);
        $stranger = pharmWorld('Otra Farmacia');
        $off = pharmWorld('Sin Modulo', moduleOn: false);
        $noPermission = app(TenantManager::class)->runAs($world['tenant'], function () use ($world) {
            $user = User::create(['name' => 'Sin permiso', 'email' => 'sp@pharm.test', 'password' => bcrypt('x'), 'role' => 'vendedor', 'branch_id' => $world['branch']->id, 'status' => true, 'email_verified_at' => now()]);
            $role = Role::create(['name' => 'Solo ver ventas', 'guard_name' => 'web', 'tenant_id' => $world['tenant']->id]);
            $role->givePermissionTo('sales.view');
            $user->assignRole($role);

            return $user;
        });

        $this->actingAs($stranger['admin'])->get(fileRoute('pdf', $bill))->assertNotFound();
        $this->actingAs(listUser($world, 'Encargado'))->get(fileRoute('pdf', $bill))->assertForbidden();
        $this->actingAs(listUser($world, 'Encargado'))->post(fileRoute('email', $bill), ['email' => 'a@b.co'])->assertForbidden();
        $this->actingAs($noPermission)->get(fileRoute('pdf', $bill))->assertForbidden();
        $this->actingAs($off['admin'])->get(fileRoute('pdf', $bill))->assertNotFound();
        auth()->logout();
        $this->get(fileRoute('pdf', $bill))->assertRedirect();
    });

    it('keeps the public link of Factus and gives the pages what they need to offer the files', function () {
        (new FactusSimulator)->install();
        $world = pharmWorld();
        $client = pharmClient($world);
        $sale = pharmSale($world, [['price' => 9000, 'quantity' => 3, 'rate' => 19]], $client);
        $bill = pharmInvoiced($this, $world, $sale);
        giveBack($this, $world, $sale, [0 => 1]);
        $note = notesOf($sale)[0];

        expect($bill->public_url)->toStartWith('https://app-sandbox.factus.com.co/documents/bills/')->and($note->public_url)->toStartWith('https://app-sandbox.factus.com.co/documents/credit-notes/');

        $this->actingAs($world['admin'])->get(route('sales.show', $sale))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('electronicInvoice.id', $bill->id)
            ->where('electronicInvoice.public_url', $bill->public_url)
            ->where('electronicInvoice.client_email', 'compras@aliada.test')
            ->where('electronicInvoice.credit_notes.0.id', $note->id)
            ->where('electronicInvoice.credit_notes.0.public_url', $note->public_url));
        $this->actingAs($world['admin'])->get(route('einvoicing.index'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('documents.data.0.public_url', $note->public_url)
            ->where('documents.data.0.client_email', 'compras@aliada.test'));
    });
});

describe('credit sales', function () {
    /** Creates an installments or due-date credit the way the credits screen does, and returns its sale. */
    function creditSaleOf(object $test, array $world, array $overrides = [], int $rate = 19, ?Client $client = null): Sale
    {
        $client ??= pharmClient($world);
        $product = app(TenantManager::class)->runAs($world['tenant'], fn () => Product::factory()->create([
            'name' => 'Insumo a crédito', 'code' => 'CR-'.uniqid(), 'sale_price' => 10000, 'tax' => $rate, 'stock' => 50, 'status' => true, 'type' => 'producto',
            'category_id' => $world['category']->id, 'branch_id' => $world['branch']->id,
        ]));

        $test->actingAs($world['admin'])->post(route('credits.store'), array_merge([
            'type' => 'installments', 'client_id' => $client->id, 'branch_id' => $world['branch']->id, 'installments_count' => 2,
            'due_date' => now()->addMonths(2)->format('Y-m-d'),
            'items' => [['product_id' => $product->id, 'quantity' => 2, 'unit_price' => 10000, 'subtotal' => 20000]],
        ], $overrides))->assertSessionHasNoErrors();

        return app(TenantManager::class)->runAs($world['tenant'], fn () => CreditSale::latest('id')->firstOrFail()->sale);
    }

    it('invoices a credit of a business that prices with the IVA included for the price it owes', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld(pricesIncludeVat: true);
        $sale = creditSaleOf($this, $world);

        ask($this, $world, $sale)->assertSessionHas('success');

        $payload = $simulator->accepted()[0];
        expect(billOf($world, $sale)->status)->toBe('validated')
            ->and($payload['payment_details'][0]['amount'])->toBe('20000.00')
            ->and($payload['items'][0]['price'])->toBe('8403.36')
            ->and(FactusSimulator::totalOf($payload))->toEqualWithDelta(20000.0, 0.5);
    });

    it('invoices an installments credit as a sale on credit, with its due date', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = creditSaleOf($this, $world);
        $credit = app(TenantManager::class)->runAs($world['tenant'], fn () => CreditSale::firstOrFail());

        ask($this, $world, $sale)->assertSessionHas('success');

        $payload = $simulator->accepted()[0];
        expect(billOf($world, $sale)->status)->toBe('validated')
            ->and($payload['payment_details'])->toBe([['payment_form' => '2', 'payment_method_code' => '1', 'amount' => '23800.00', 'due_date' => $credit->due_date->format('Y-m-d')]])
            ->and($payload['observation'])->toBe("Venta a crédito {$sale->code}")
            ->and(FactusSimulator::totalOf($payload))->toEqualWithDelta(23800.0, 0.5)
            ->and($payload['customer']['identification'])->toBe('900123456');
    });

    it('also invoices a credit that is due on a date', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = creditSaleOf($this, $world, ['type' => 'due_date', 'installments_count' => null], rate: 0);

        ask($this, $world, $sale)->assertSessionHas('success');

        expect($simulator->accepted()[0]['payment_details'][0])->toMatchArray(['payment_form' => '2', 'amount' => '20000.00']);
    });

    it('offers to issue it on the sale page and lists the credit invoice', function () {
        (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = creditSaleOf($this, $world);

        $this->actingAs($world['admin'])->get(route('sales.show', $sale))->assertInertia(fn (AssertableInertia $page) => $page->where('electronicInvoice.can_issue', true));
    });

    it('refuses layaways, holds and wholesale sales with a clear message, sending nothing', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $buyer = pharmClient($world);
        $layaway = app(TenantManager::class)->runAs($world['tenant'], fn () => CreditSale::create([
            'client_id' => $buyer->id, 'branch_id' => $world['branch']->id, 'seller_id' => $world['admin']->id, 'code' => 'AP-1', 'type' => 'layaway',
            'total_amount' => 5000, 'amount_paid' => 0, 'balance' => 5000, 'status' => 'active', 'due_date' => now()->addMonth(),
        ]));
        $apartado = pharmSale($world, [['price' => 5000, 'quantity' => 1, 'rate' => 0]], null, ['credit_sale_id' => $layaway->id]);
        $wholesale = pharmSale($world, [['price' => 5000, 'quantity' => 1, 'rate' => 0]]);
        $order = app(TenantManager::class)->runAs($world['tenant'], fn () => \App\Models\WholesaleSale::create([
            'branch_id' => $world['branch']->id, 'client_id' => $buyer->id, 'seller_id' => $world['admin']->id, 'code' => 'MAY-1', 'total' => 5000,
            'estimated_cost' => 3000, 'payment_method' => 'cash', 'date' => now(), 'status' => 'completed',
        ]));
        Sale::allTenants()->where('id', $wholesale->id)->update(['wholesale_sale_id' => $order->id]);

        ask($this, $world, $apartado);
        ask($this, $world, $wholesale);

        expect(billOf($world, $apartado)->last_error['message'])->toContain('apartados y retenciones')
            ->and(billOf($world, $wholesale)->last_error['message'])->toContain('mayoristas')
            ->and($simulator->requests)->toBeEmpty();
    });

    it('does not invent a discount when the credit total is not what its products add up to', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = creditSaleOf($this, $world);
        Sale::allTenants()->where('id', $sale->id)->update(['total' => 20000]);

        ask($this, $world, $sale);

        expect(billOf($world, $sale)->status)->toBe('rejected')
            ->and(billOf($world, $sale)->last_error['message'])->toContain('sin inventar un descuento')
            ->and($simulator->requests)->toBeEmpty();
    });

    it('does not invoice a cancelled credit or one without a due date', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = creditSaleOf($this, $world);
        $credit = app(TenantManager::class)->runAs($world['tenant'], fn () => CreditSale::firstOrFail());

        CreditSale::allTenants()->where('id', $credit->id)->update(['due_date' => null]);
        ask($this, $world, $sale);
        expect(billOf($world, $sale)->last_error['message'])->toContain('fecha de vencimiento');

        CreditSale::allTenants()->where('id', $credit->id)->update(['due_date' => now()->addMonth(), 'status' => 'cancelled']);
        ask($this, $world, $sale);
        expect(billOf($world, $sale)->last_error['message'])->toContain('cancelado')->and($simulator->requests)->toBeEmpty();
    });

    it('annuls the invoice with a credit note, on credit too, before cancelling the credit', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = creditSaleOf($this, $world);
        pharmInvoiced($this, $world, $sale);
        $credit = app(TenantManager::class)->runAs($world['tenant'], fn () => CreditSale::firstOrFail());

        $this->actingAs($world['admin'])->post(route('credits.cancel', $credit))->assertSessionHasNoErrors();

        $note = array_values($simulator->notes)[0];
        expect(notesOf($sale)[0]->status)->toBe('validated')
            ->and($note['concept'])->toBe('2')
            ->and($note['payload']['payment_details'][0])->toMatchArray(['payment_form' => '2', 'due_date' => $credit->due_date->format('Y-m-d')])
            ->and(CreditSale::find($credit->id)->status)->toBe('cancelled');
    });

    it('does not cancel the credit while the credit note does not go through, and cancels it on the second try', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = creditSaleOf($this, $world);
        pharmInvoiced($this, $world, $sale);
        $credit = app(TenantManager::class)->runAs($world['tenant'], fn () => CreditSale::firstOrFail());
        $simulator->noteRejection = ['message' => 'Nota rechazada por la DIAN', 'errors' => ['CAD04' => 'x']];

        $this->actingAs($world['admin'])->post(route('credits.cancel', $credit))->assertSessionHasErrors('cancel');
        expect(CreditSale::find($credit->id)->status)->toBe('active');

        $simulator->noteRejection = null;
        $this->actingAs($world['admin'])->post(route('credits.cancel', $credit))->assertSessionHasNoErrors();

        expect(CreditSale::find($credit->id)->status)->toBe('cancelled')->and(notesOf($sale))->toHaveCount(2);
    });

    it('does not cancel a credit whose invoice is still pending at the DIAN', function () {
        $simulator = (new FactusSimulator)->install();
        $simulator->foreignPending = true;
        $world = pharmWorld();
        $sale = creditSaleOf($this, $world);
        ask($this, $world, $sale);
        $credit = app(TenantManager::class)->runAs($world['tenant'], fn () => CreditSale::firstOrFail());

        $this->actingAs($world['admin'])->post(route('credits.cancel', $credit))->assertSessionHasErrors('cancel');

        expect(CreditSale::find($credit->id)->status)->toBe('active');
    });

    it('does not let a gap of a hundred pesos go out as a discount', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = creditSaleOf($this, $world);
        Sale::allTenants()->where('id', $sale->id)->update(['total' => 23700]);

        ask($this, $world, $sale);

        expect(billOf($world, $sale)->last_error['message'])->toContain('sin inventar un descuento')->and($simulator->requests)->toBeEmpty();
    });

    it('does not let the due date change once the invoice says it, and lets it before', function () {
        (new FactusSimulator)->install();
        $world = pharmWorld();
        $before = creditSaleOf($this, $world);
        $credit = app(TenantManager::class)->runAs($world['tenant'], fn () => CreditSale::firstOrFail());
        $newDate = now()->addMonths(5)->format('Y-m-d');

        $this->actingAs($world['admin'])->patch(route('credits.installments.update', $credit), ['installments_count' => 3, 'due_date' => $newDate])->assertSessionHasNoErrors();
        expect(CreditSale::find($credit->id)->due_date->format('Y-m-d'))->toBe($newDate);

        pharmInvoiced($this, $world, $before);
        $this->actingAs($world['admin'])->patch(route('credits.installments.update', $credit), ['installments_count' => 4, 'due_date' => now()->addMonths(7)->format('Y-m-d')])->assertSessionHasErrors();

        expect(CreditSale::find($credit->id)->due_date->format('Y-m-d'))->toBe($newDate);
    });

    it('does not cancel a credit, or delete a sale, while another document holds the NIT', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $creditSale = creditSaleOf($this, $world);
        $plain = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]);
        pharmInvoiced($this, $world, $plain);
        $credit = app(TenantManager::class)->runAs($world['tenant'], fn () => CreditSale::firstOrFail());
        $lock = Cache::lock('einvoicing:'.$world['tenant']->id, 60);
        $lock->get();

        $this->actingAs($world['admin'])->post(route('credits.cancel', $credit))->assertSessionHasErrors('cancel');
        $this->actingAs($world['admin'])->delete(route('sales.destroy', $plain))->assertSessionHas('error');
        $lock->release();

        expect(CreditSale::find($credit->id)->status)->toBe('active')->and(Sale::find($plain->id))->not->toBeNull()->and($simulator->notes)->toBeEmpty();

        $this->actingAs($world['admin'])->delete(route('sales.destroy', $plain))->assertRedirect(route('sales.index'));
        expect(Sale::onlyTrashed()->find($plain->id))->not->toBeNull();
    });

    it('cancels a credit that was never invoiced as always, without calling Factus', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        creditSaleOf($this, $world);
        $credit = app(TenantManager::class)->runAs($world['tenant'], fn () => CreditSale::firstOrFail());

        $this->actingAs($world['admin'])->post(route('credits.cancel', $credit))->assertSessionHasNoErrors();

        expect(CreditSale::find($credit->id)->status)->toBe('cancelled')->and($simulator->requests)->toBeEmpty();
    });
});

describe('automatic invoicing', function () {
    /** A business set to automatic since an hour ago. */
    function automaticWorld(string $name = 'Farmacia Automatica', bool $moduleOn = true): array
    {
        $world = pharmWorld($name, moduleOn: $moduleOn);
        app(TenantManager::class)->runAs($world['tenant'], fn () => $world['account']->forceFill(['mode' => 'automatic', 'automatic_since' => now()->subHour()])->save());

        return $world;
    }

    function runAutomatic(array $options = []): string
    {
        Artisan::call('einvoicing:issue-pending', $options);

        return Artisan::output();
    }

    function docsOf(array $world): int
    {
        return ElectronicDocument::allTenants()->where('tenant_id', $world['tenant']->id)->count();
    }

    it('invoices by itself the new sales of a business set to automatic, oldest first', function () {
        $simulator = (new FactusSimulator)->install();
        $world = automaticWorld();
        $first = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]);
        $second = pharmSale($world, [['price' => 9000, 'quantity' => 1, 'rate' => 19]]);

        $output = runAutomatic();

        expect(billOf($world, $first)->status)->toBe('validated')
            ->and(billOf($world, $second)->status)->toBe('validated')
            ->and(billOf($world, $first)->id)->toBeLessThan(billOf($world, $second)->id)
            ->and($simulator->accepted())->toHaveCount(2)
            ->and($output)->toContain('Facturas procesadas: 2');
    });

    it('does nothing for a business on request, without the module, or without credentials', function () {
        $simulator = (new FactusSimulator)->install();
        $onRequest = pharmWorld('A Pedido');
        $noModule = automaticWorld('Sin Modulo', moduleOn: false);
        $noCredentials = automaticWorld('Sin Credenciales');
        app(TenantManager::class)->runAs($noCredentials['tenant'], fn () => $noCredentials['account']->forceFill(['client_secret' => null])->save());
        foreach ([$onRequest, $noModule, $noCredentials] as $world) {
            pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]);
        }

        runAutomatic();

        expect($simulator->requests)->toBeEmpty()->and(ElectronicDocument::allTenants()->count())->toBe(0);
    });

    it('never invoices what was sold before the switch', function () {
        $simulator = (new FactusSimulator)->install();
        $world = automaticWorld();
        $old = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]);
        Sale::allTenants()->where('id', $old->id)->update(['created_at' => now()->subDay()]);
        $new = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]);

        runAutomatic();

        expect(billOf($world, $old))->toBeNull()->and(billOf($world, $new)->status)->toBe('validated')->and($simulator->accepted())->toHaveCount(1);
    });

    it('leaves out quotes, cancelled, credit and wholesale sales, sales with returns, and branches without a range', function () {
        $simulator = (new FactusSimulator)->install();
        $world = automaticWorld();
        $quote = pharmSale($world, [['price' => 1000, 'quantity' => 1, 'rate' => 0]], null, ['status' => 'pending']);
        $cancelled = pharmSale($world, [['price' => 1000, 'quantity' => 1, 'rate' => 0]], null, ['status' => 'cancelled']);
        $returned = pharmSale($world, [['price' => 4000, 'quantity' => 2, 'rate' => 0]]);
        giveBack($this, $world, $returned, [0 => 1]);
        $credit = creditSaleOf($this, $world);
        $noRange = app(TenantManager::class)->runAs($world['tenant'], fn () => Branch::factory()->create());
        $elsewhere = pharmSale($world, [['price' => 1000, 'quantity' => 1, 'rate' => 0]], null, ['branch_id' => $noRange->id]);

        runAutomatic();

        foreach ([$quote, $cancelled, $returned, $credit, $elsewhere] as $sale) {
            expect(billOf($world, $sale))->toBeNull();
        }
        expect($simulator->requests)->toBeEmpty();
    });

    it('does not send again what already has an invoice, even a refused one', function () {
        $simulator = (new FactusSimulator)->install();
        $world = automaticWorld();
        $done = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]);
        pharmInvoiced($this, $world, $done);
        $simulator->dianRejection = ['message' => 'Rechazada', 'errors' => ['FAK24' => 'x']];
        $refused = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]);
        ask($this, $world, $refused);
        $simulator->requests = [];
        $simulator->dianRejection = null;

        runAutomatic();
        runAutomatic();

        expect($simulator->requests)->toBeEmpty()->and(billOf($world, $refused)->status)->toBe('rejected');
    });

    it('takes only as many as the limit in one run and the rest in the next', function () {
        (new FactusSimulator)->install();
        $world = automaticWorld();
        $sales = array_map(fn () => pharmSale($world, [['price' => 1000, 'quantity' => 1, 'rate' => 0]]), range(1, 3));

        runAutomatic(['--limit' => 2]);
        expect(docsOf($world))->toBe(2)->and(billOf($world, $sales[2]))->toBeNull();

        runAutomatic(['--limit' => 2]);
        expect(docsOf($world))->toBe(3)->and(billOf($world, $sales[2])->status)->toBe('validated');
    });

    it('asks again for an invoice left waiting, when its time comes, and gives up after eight tries', function () {
        $simulator = (new FactusSimulator)->install();
        $simulator->down = true;
        $world = automaticWorld();
        $sale = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]);

        runAutomatic();
        expect(billOf($world, $sale)->status)->toBe('queued')->and(billOf($world, $sale)->attempts)->toBe(1);

        $simulator->down = false;
        runAutomatic();
        expect(billOf($world, $sale)->status)->toBe('queued')->and(billOf($world, $sale)->attempts)->toBe(1);

        $this->travel(3)->minutes();
        runAutomatic();
        expect(billOf($world, $sale)->status)->toBe('validated');

        $stuck = pharmSale($world, [['price' => 4500, 'quantity' => 2, 'rate' => 0]]);
        $simulator->down = true;
        ask($this, $world, $stuck);
        ElectronicDocument::allTenants()->where('sale_id', $stuck->id)->update(['attempts' => 8, 'next_attempt_at' => now()->subMinute()]);
        $simulator->down = false;
        $simulator->requests = [];

        runAutomatic();

        expect(billOf($world, $stuck)->status)->toBe('queued')->and($simulator->sent('/v2/bills/validate'))->toBe(0);
    });

    it('goes on with the other businesses when one is busy or broken', function () {
        $simulator = (new FactusSimulator)->install();
        $busy = automaticWorld('Ocupada');
        $broken = automaticWorld('Rota');
        $fine = automaticWorld('Sana');
        foreach ([$busy, $broken, $fine] as $world) {
            pharmSale($world, [['price' => 1000, 'quantity' => 1, 'rate' => 0]]);
        }
        $lock = Cache::lock('einvoicing:'.$busy['tenant']->id, 60);
        $lock->get();
        DB::table('einvoicing_accounts')->where('tenant_id', $broken['tenant']->id)->update(['client_id' => 'no-se-puede-descifrar']);

        runAutomatic();

        expect(docsOf($busy))->toBe(0)->and(docsOf($broken))->toBe(0)->and(docsOf($fine))->toBe(1)->and($simulator->accepted())->toHaveCount(1);
        $lock->release();
    });

    it('is on the schedule', function () {
        Artisan::call('schedule:list');

        expect(Artisan::output())->toContain('einvoicing:issue-pending');
    });
});

function automaticOwner(): User
{
    return User::firstOrCreate(['email' => 'owner@platform.test'], ['name' => 'Owner', 'password' => bcrypt('password123'), 'role' => User::ROLE_SUPER_ADMIN, 'status' => true, 'email_verified_at' => now()]);
}

describe('switching a business to automatic', function () {
    function saveMode(object $test, Tenant $tenant, array $fields = [])
    {
        return $test->actingAs(automaticOwner())->put(route('admin.tenants.einvoicing.update', $tenant), array_merge([
            'environment' => 'sandbox', 'is_vat_responsible' => true, 'credit_note_range_id' => 1776,
        ], $fields));
    }

    it('asks for confirmation, and starts from now', function () {
        $world = pharmWorld();

        saveMode($this, $world['tenant'], ['mode' => 'automatic'])->assertSessionHasErrors('confirm_automatic');
        expect(app(TenantManager::class)->runAs($world['tenant'], fn () => EinvoicingAccount::first()->mode))->toBe('on_request');

        $before = now();
        saveMode($this, $world['tenant'], ['mode' => 'automatic', 'confirm_automatic' => true])->assertSessionHasNoErrors();

        $account = app(TenantManager::class)->runAs($world['tenant'], fn () => EinvoicingAccount::first());
        expect($account->mode)->toBe('automatic')->and($account->automatic_since->greaterThanOrEqualTo($before->copy()->subSecond()))->toBeTrue();
    });

    it('keeps the date while it stays automatic, and clears it when it goes back to on request', function () {
        $world = automaticWorld();
        $since = app(TenantManager::class)->runAs($world['tenant'], fn () => EinvoicingAccount::first()->automatic_since);

        saveMode($this, $world['tenant'], ['mode' => 'automatic'])->assertSessionHasNoErrors();
        expect(app(TenantManager::class)->runAs($world['tenant'], fn () => EinvoicingAccount::first()->automatic_since->equalTo($since)))->toBeTrue();

        saveMode($this, $world['tenant'], ['mode' => 'on_request'])->assertSessionHasNoErrors();
        $account = app(TenantManager::class)->runAs($world['tenant'], fn () => EinvoicingAccount::first());
        expect($account->mode)->toBe('on_request')->and($account->automatic_since)->toBeNull();
    });

    it('rejects a mode that does not exist and leaves the mode alone when none is sent', function () {
        $world = automaticWorld();

        saveMode($this, $world['tenant'], ['mode' => 'siempre'])->assertSessionHasErrors('mode');
        saveMode($this, $world['tenant'])->assertSessionHasNoErrors();

        expect(app(TenantManager::class)->runAs($world['tenant'], fn () => EinvoicingAccount::first()->mode))->toBe('automatic');
    });

    it('shows the mode on the admin page and tells the sale page whether it invoices by itself', function () {
        (new FactusSimulator)->install();
        $auto = automaticWorld();
        $manual = pharmWorld('A Pedido');
        $saleAuto = pharmSale($auto, [['price' => 1000, 'quantity' => 1, 'rate' => 0]]);
        $saleManual = pharmSale($manual, [['price' => 1000, 'quantity' => 1, 'rate' => 0]]);

        $this->actingAs(automaticOwner())->get(route('admin.tenants.einvoicing.show', $auto['tenant']))->assertInertia(fn (AssertableInertia $page) => $page->where('account.mode', 'automatic')->has('account.automatic_since'));
        $this->actingAs($auto['admin'])->get(route('sales.show', $saleAuto))->assertInertia(fn (AssertableInertia $page) => $page->where('electronicInvoice.automatic', true));
        $this->actingAs($manual['admin'])->get(route('sales.show', $saleManual))->assertInertia(fn (AssertableInertia $page) => $page->where('electronicInvoice.automatic', false));
    });
});

describe('IVA treatment of the products', function () {
    function vatProductPayload(array $world, array $overrides = []): array
    {
        return array_merge([
            'name' => 'Producto IVA '.uniqid(), 'code' => 'IVA-'.uniqid(), 'sale_price' => 5000, 'purchase_price' => 3000, 'tax' => 0, 'stock' => 10, 'min_stock' => 1,
            'category_id' => $world['category']->id, 'branch_id' => $world['branch']->id, 'type' => 'producto', 'status' => true,
        ], $overrides);
    }

    function savedVat(array $world, string $code): ?string
    {
        return app(TenantManager::class)->runAs($world['tenant'], fn () => Product::where('code', $code)->value('vat_treatment'));
    }

    it('keeps on the sale line what the product was treated as then, and invoices it that way even if it changes after', function () {
        $simulator = (new FactusSimulator)->install();
        $world = pharmWorld();
        $sale = pharmSale($world, [['price' => 5000, 'quantity' => 1, 'rate' => 0], ['price' => 10000, 'quantity' => 1, 'rate' => 19]]);
        $lines = SaleProduct::allTenants()->where('sale_id', $sale->id)->orderBy('id')->get();

        expect($lines->pluck('vat_treatment')->all())->toBe(['excluded', 'taxed']);

        app(TenantManager::class)->runAs($world['tenant'], fn () => $world['account']->forceFill(['zero_rate_vat' => 'exempt'])->save());
        ask($this, $world, $sale);

        expect($simulator->accepted()[0]['items'][0]['taxes'])->toBe([['is_excluded' => true]])->and($simulator->accepted()[0]['items'][1]['taxes'])->toBe([['code' => '01', 'rate' => '19.00']]);
    });

    it('stamps what the product itself says, and the business default for the rest', function () {
        $world = pharmWorld();
        app(TenantManager::class)->runAs($world['tenant'], fn () => $world['account']->forceFill(['zero_rate_vat' => 'exempt'])->save());
        $sale = pharmSale($world, [['price' => 5000, 'quantity' => 1, 'rate' => 0], ['price' => 3000, 'quantity' => 1, 'rate' => 0]]);
        $first = SaleProduct::allTenants()->where('sale_id', $sale->id)->orderBy('id')->first();
        Product::allTenants()->where('id', $first->product_id)->update(['vat_treatment' => 'excluded']);
        $again = pharmSale($world, [['price' => 5000, 'quantity' => 1, 'rate' => 0]]);
        Product::allTenants()->where('id', SaleProduct::allTenants()->where('sale_id', $again->id)->value('product_id'))->update(['vat_treatment' => 'excluded']);
        $third = app(TenantManager::class)->runAs($world['tenant'], fn () => SaleProduct::create(['sale_id' => $again->id, 'product_id' => $first->product_id, 'quantity' => 1, 'price' => 5000, 'subtotal' => 5000]));

        expect(SaleProduct::allTenants()->where('sale_id', $sale->id)->pluck('vat_treatment')->all())->toBe(['exempt', 'exempt'])
            ->and($third->fresh()->vat_treatment)->toBe('excluded');
    });

    it('leaves the line alone for a business without the module', function () {
        $world = pharmWorld('Sin Modulo', moduleOn: false);
        $sale = pharmSale($world, [['price' => 5000, 'quantity' => 1, 'rate' => 0]]);

        expect(SaleProduct::allTenants()->where('sale_id', $sale->id)->value('vat_treatment'))->toBeNull();
    });

    it('lets the product form choose it for a product at 0 % and clears it for a taxed one', function () {
        $world = pharmWorld();

        $this->actingAs($world['admin'])->post(route('products.store'), vatProductPayload($world, ['code' => 'V-EXE', 'vat_treatment' => 'exempt']))->assertSessionHasNoErrors();
        $this->actingAs($world['admin'])->post(route('products.store'), vatProductPayload($world, ['code' => 'V-EXC', 'vat_treatment' => 'excluded']))->assertSessionHasNoErrors();
        $this->actingAs($world['admin'])->post(route('products.store'), vatProductPayload($world, ['code' => 'V-GRA', 'tax' => 19, 'vat_treatment' => 'exempt']))->assertSessionHasNoErrors();
        $this->actingAs($world['admin'])->post(route('products.store'), vatProductPayload($world, ['code' => 'V-DEF']))->assertSessionHasNoErrors();

        expect(savedVat($world, 'V-EXE'))->toBe('exempt')->and(savedVat($world, 'V-EXC'))->toBe('excluded')->and(savedVat($world, 'V-GRA'))->toBeNull()->and(savedVat($world, 'V-DEF'))->toBeNull();
    });

    it('clears it when a product starts paying IVA and keeps it otherwise on an update', function () {
        $world = pharmWorld();
        $this->actingAs($world['admin'])->post(route('products.store'), vatProductPayload($world, ['code' => 'V-UPD', 'vat_treatment' => 'excluded']));
        $product = app(TenantManager::class)->runAs($world['tenant'], fn () => Product::where('code', 'V-UPD')->firstOrFail());

        $this->actingAs($world['admin'])->put(route('products.update', $product), vatProductPayload($world, ['code' => 'V-UPD', 'name' => $product->name, 'vat_treatment' => 'exempt']))->assertSessionHasNoErrors();
        expect(savedVat($world, 'V-UPD'))->toBe('exempt');

        $this->actingAs($world['admin'])->put(route('products.update', $product), vatProductPayload($world, ['code' => 'V-UPD', 'name' => $product->name, 'tax' => 19, 'vat_treatment' => 'exempt']))->assertSessionHasNoErrors();
        expect(savedVat($world, 'V-UPD'))->toBeNull();
    });

    it('refuses what is not a choice, and ignores it for a business without the module', function () {
        $world = pharmWorld();
        $off = pharmWorld('Sin Modulo', moduleOn: false);

        $this->actingAs($world['admin'])->post(route('products.store'), vatProductPayload($world, ['code' => 'V-BAD', 'vat_treatment' => 'taxed']))->assertSessionHasErrors('vat_treatment');
        $this->actingAs($off['admin'])->post(route('products.store'), vatProductPayload($off, ['code' => 'V-OFF', 'vat_treatment' => 'exempt']))->assertSessionHasNoErrors();

        expect(savedVat($world, 'V-BAD'))->toBeNull()->and(savedVat($off, 'V-OFF'))->toBeNull()
            ->and(app(TenantManager::class)->runAs($off['tenant'], fn () => Product::where('code', 'V-OFF')->exists()))->toBeTrue();
    });
});
