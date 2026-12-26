<?php

use App\Authorization\DefaultRoleProvisioner;
use App\Models\Branch;
use App\Models\Client;
use App\Models\ControlledDispensing;
use App\Models\CreditSale;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductControl;
use App\Models\Role;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\User;
use App\Tenancy\TenantManager;
use App\Tenancy\TenantProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;

/*
 * With "controlled_drugs" on, a controlled product only leaves with an identified client and the number of the
 * prescription, and every unit that leaves is written in a register. With the module off nothing changes.
 */
beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->world = dispensingWorld();
});

afterEach(fn () => app(TenantManager::class)->forget());

const PRESCRIPTION = ['dispensing' => ['prescription_number' => 'RX-2026-001', 'prescriber_name' => 'Dra. Ficticia']];

function dispensingWorld(array $features = ['controlled_drugs' => true]): array
{
    $tenant = app(TenantProvisioner::class)->create(['business_name' => 'Droguería '.uniqid(), 'admin_name' => 'Admin', 'admin_email' => uniqid().'@disp.test', 'admin_password' => 'password123']);
    $tenant->forceFill(['features' => $features])->save();

    return app(TenantManager::class)->runAs($tenant->fresh(), function () use ($tenant) {
        $admin = User::query()->where('role', 'administrador')->firstOrFail();
        App\Models\BusinessSetting::getSettings()->forceFill(['require_cash_session' => false])->save();
        $make = fn (string $name) => Product::factory()->create(['name' => $name, 'branch_id' => $admin->branch_id, 'stock' => 20, 'sale_price' => 1000, 'tax' => 0, 'status' => true, 'type' => 'producto']);
        $controlled = $make('Tramadol 50 mg');
        ProductControl::factory()->create(['product_id' => $controlled->id, 'is_controlled' => true, 'requires_prescription' => true]);
        $prescription = $make('Amoxicilina 500 mg');
        ProductControl::factory()->create(['product_id' => $prescription->id, 'is_controlled' => false, 'requires_prescription' => true]);

        return [
            'tenant' => $tenant->fresh(), 'admin' => $admin, 'controlled' => $controlled, 'prescription' => $prescription, 'plain' => $make('Crema dental'),
            'patient' => Client::factory()->create(['name' => 'Paciente Ficticio', 'document' => '1020304050']),
            'walkin' => Client::where('document', '0000000000')->firstOrFail(),
        ];
    });
}

function linesOf(array $quantities): array
{
    return collect($quantities)->map(fn (int $quantity, string $key) => ['id' => test()->world[$key]->id, 'quantity' => $quantity, 'price' => 1000, 'subtotal' => 1000 * $quantity])->values()->all();
}

function sellThem(array $quantities, array $over = [], ?User $as = null): TestResponse
{
    $world = test()->world;
    $total = 1000 * array_sum($quantities);

    return test()->actingAs($as ?? $world['admin'])->from('/pos')->post(route('sales.store'), [
        'source' => 'pos', 'branch_id' => $world['admin']->branch_id, 'client_id' => $world['patient']->id, 'net' => $total, 'total' => $total,
        'amount_paid' => $total, 'change_amount' => 0, 'payment_method' => 'cash', 'status' => 'completed', 'discount_type' => 'none', 'discount_value' => 0,
        'products' => linesOf($quantities), ...$over,
    ]);
}

function completeQuote(Sale $quote, array $quantities, array $over = []): TestResponse
{
    $total = 1000 * array_sum($quantities);

    return test()->actingAs(test()->world['admin'])->from('/pos')->post(route('sales.complete', $quote), [
        'payment_method' => 'cash', 'amount_paid' => $total, 'change_amount' => 0, 'net' => $total, 'total' => $total,
        'discount_type' => 'none', 'discount_value' => 0, 'products' => linesOf($quantities), ...$over,
    ]);
}

function onCredit(string $type, array $quantities, array $over = []): TestResponse
{
    $world = test()->world;

    return test()->actingAs($world['admin'])->from('/pos')->post(route('credits.store'), [
        'type' => $type, 'client_id' => $world['patient']->id, 'branch_id' => $world['admin']->branch_id, 'due_date' => now()->addMonth()->toDateString(), 'installments_count' => 2,
        'items' => collect(linesOf($quantities))->map(fn (array $line) => ['product_id' => $line['id'], 'quantity' => $line['quantity'], 'unit_price' => 1000, 'subtotal' => $line['subtotal']])->all(), ...$over,
    ]);
}

function inWorld(callable $do): mixed
{
    return app(TenantManager::class)->runAs(test()->world['tenant'], $do);
}

/** Someone with exactly these permissions, limited to a branch. */
function dispensingUser(array $permissions, ?int $branchId = null): User
{
    return inWorld(function () use ($permissions, $branchId) {
        $user = User::factory()->create(['role' => 'vendedor', 'status' => true, 'branch_id' => $branchId ?? test()->world['admin']->branch_id]);
        $role = Role::findOrCreate('Custom '.uniqid(), 'web');
        $role->forceFill(['data_scope' => 'branch', 'is_system' => false])->save();
        $user->assignRole($role->syncPermissions($permissions));

        return $user;
    });
}

$sold = fn () => inWorld(fn () => Sale::query()->count());

describe('selling a controlled product', function () use ($sold) {
    it('is refused without the patient or the prescription, and nothing leaves', function (array $over, string $field) use ($sold) {
        $over = array_map(fn ($value) => $value === 'walkin' ? $this->world['walkin']->id : $value, $over);

        sellThem(['controlled' => 2, 'plain' => 1], $over)->assertRedirect('/pos')->assertSessionHasErrors($field);

        expect($sold())->toBe(0)->and($this->world['controlled']->fresh()->stock)->toBe(20)->and(ControlledDispensing::allTenants()->count())->toBe(0);
    })->with([
        'nothing about it' => [[], 'dispensing.prescription_number'],
        'a blank number' => [['dispensing' => ['prescription_number' => '  ']], 'dispensing.prescription_number'],
        'Consumidor Final' => [['client_id' => 'walkin', ...PRESCRIPTION], 'client_id'],
        'a number that is too long' => [['dispensing' => ['prescription_number' => str_repeat('9', 51)]], 'dispensing.prescription_number'],
    ]);

    it('is written in the register, only for the controlled line', function () {
        sellThem(['controlled' => 2, 'plain' => 1, 'prescription' => 1], PRESCRIPTION)->assertSessionHasNoErrors();

        $sale = inWorld(fn () => Sale::query()->sole());
        expect(ControlledDispensing::allTenants()->sole())
            ->tenant_id->toBe($this->world['tenant']->id)
            ->branch_id->toBe($this->world['admin']->branch_id)
            ->sale_id->toBe($sale->id)
            ->sale_code->toBe($sale->code)
            ->product_id->toBe($this->world['controlled']->id)
            ->product_name->toBe('Tramadol 50 mg')
            ->quantity->toBe(2)
            ->client_id->toBe($this->world['patient']->id)
            ->patient_name->toBe('Paciente Ficticio')
            ->patient_document->toBe('1020304050')
            ->prescription_number->toBe('RX-2026-001')
            ->prescriber_name->toBe('Dra. Ficticia')
            ->user_id->toBe($this->world['admin']->id)
            ->returned_quantity->toBe(0)
            ->annulled_at->toBeNull();
    });

    it('asks for nothing when the product only needs a prescription or is not controlled', function () {
        sellThem(['prescription' => 1, 'plain' => 1], ['client_id' => $this->world['walkin']->id])->assertSessionHasNoErrors();

        expect(ControlledDispensing::allTenants()->count())->toBe(0);
    });

    it('keeps the lots it left from', function () {
        $this->world = dispensingWorld(['controlled_drugs' => true, 'batches' => true, 'batches.fefo' => true]);
        inWorld(function () {
            foreach (['L-1' => [3, now()->addMonth()], 'L-2' => [17, now()->addYear()]] as $number => [$units, $expires]) {
                ProductBatch::factory()->create(['product_id' => $this->world['controlled']->id, 'batch_number' => $number, 'expires_at' => $expires, 'quantity_received' => $units, 'quantity_remaining' => $units]);
            }
        });

        sellThem(['controlled' => 5], PRESCRIPTION)->assertSessionHasNoErrors();

        expect(collect(ControlledDispensing::allTenants()->sole()->lots)->map(fn (array $lot) => [$lot['batch_number'], $lot['quantity']])->all())->toEqualCanonicalizing([['L-1', 3], ['L-2', 2]]);
    });

    it('keeps what was written when the client or the product change later', function () {
        sellThem(['controlled' => 1], PRESCRIPTION);
        inWorld(function () {
            $this->world['patient']->update(['name' => 'Otro Nombre', 'document' => '999']);
            $this->world['controlled']->update(['name' => 'Otro producto']);
        });

        expect(ControlledDispensing::allTenants()->sole())->patient_name->toBe('Paciente Ficticio')->product_name->toBe('Tramadol 50 mg');
    });
});

describe('a quote', function () {
    beforeEach(function () {
        sellThem(['controlled' => 1], ['status' => 'pending', 'payment_method' => null, 'client_id' => $this->world['walkin']->id])->assertSessionHasNoErrors();
        $this->quote = inWorld(fn () => Sale::query()->sole());
    });

    it('needs no prescription to be saved, only to be charged', function () {
        expect(ControlledDispensing::allTenants()->count())->toBe(0);

        completeQuote($this->quote, ['controlled' => 1])->assertSessionHasErrors('dispensing.prescription_number');
        completeQuote($this->quote, ['controlled' => 1], PRESCRIPTION)->assertSessionHasErrors('client_id');
        expect($this->quote->fresh()->status)->toBe('pending');

        completeQuote($this->quote, ['controlled' => 1], [...PRESCRIPTION, 'client_id' => $this->world['patient']->id])->assertSessionHasNoErrors();

        expect($this->quote->fresh())->status->toBe('completed')->client_id->toBe($this->world['patient']->id)
            ->and(ControlledDispensing::allTenants()->sole()->sale_id)->toBe($this->quote->id);
    });

    it('tells the POS which of its products are controlled', function () {
        $this->actingAs($this->world['admin'])->getJson(route('sales.pending'))->assertJsonPath('0.products.0.control.is_controlled', true);
    });

    it('cannot be completed by editing the sale', function () {
        $this->actingAs($this->world['admin'])->put(route('sales.update', $this->quote), [
            'branch_id' => $this->quote->branch_id, 'client_id' => $this->world['patient']->id, 'seller_id' => $this->world['admin']->id, 'tax' => 0, 'net' => 1000, 'total' => 1000,
            'payment_method' => 'cash', 'date' => $this->quote->date->format('Y-m-d\TH:i'), 'status' => 'completed',
        ])->assertSessionHasErrors('status');

        expect($this->quote->fresh()->status)->toBe('pending');
    });
});

describe('on credit', function () {
    it('is registered when it is delivered at once', function () {
        onCredit('due_date', ['controlled' => 2])->assertSessionHasErrors('dispensing.prescription_number');
        expect(inWorld(fn () => CreditSale::query()->count()))->toBe(0);

        onCredit('due_date', ['controlled' => 2], PRESCRIPTION)->assertSessionHasNoErrors();

        expect(ControlledDispensing::allTenants()->sole())->quantity->toBe(2)->prescription_number->toBe('RX-2026-001')
            ->sale_id->toBe(inWorld(fn () => Sale::query()->sole()->id));
    });

    it('cannot be put aside: the prescription is asked for when it is handed over', function (string $type) {
        onCredit($type, ['controlled' => 1], PRESCRIPTION)->assertSessionHasErrors('dispensing.prescription_number');

        expect(inWorld(fn () => CreditSale::query()->count()))->toBe(0);
    })->with(['layaway', 'hold']);

    it('is not handed over by the last payment of a layaway made before the product was controlled', function () {
        onCredit('layaway', ['plain' => 2])->assertSessionHasNoErrors();
        $credit = inWorld(function () {
            ProductControl::factory()->create(['product_id' => $this->world['plain']->id, 'is_controlled' => true]);

            return CreditSale::query()->sole();
        });
        $pay = fn (int $amount) => $this->post("/credits/{$credit->id}/payments", ['amount' => $amount, 'payment_method' => 'cash']);

        $pay(500)->assertSessionHasNoErrors();
        $pay(1500)->assertSessionHasErrors();

        expect((float) $credit->fresh()->balance)->toBe(1500.0)->and(inWorld(fn () => Sale::query()->count()))->toBe(0);
    });
});

describe('after the sale', function () {
    it('notes what came back without erasing the entry', function () {
        sellThem(['controlled' => 3], PRESCRIPTION);
        $sale = inWorld(fn () => Sale::query()->sole());

        $this->post(route('sales.returns.store', $sale), ['products' => [['product_id' => $this->world['controlled']->id, 'quantity' => 2]]])->assertSessionHasNoErrors();

        expect(ControlledDispensing::allTenants()->sole())->quantity->toBe(3)->returned_quantity->toBe(2)->annulled_at->toBeNull();
    });

    it('notes that the sale was deleted without erasing the entry', function () {
        sellThem(['controlled' => 3], PRESCRIPTION);
        $sale = inWorld(fn () => Sale::query()->sole());

        $this->delete(route('sales.destroy', $sale))->assertSessionHas('success');

        expect(ControlledDispensing::allTenants()->sole())->quantity->toBe(3)->annulled_at->not->toBeNull();
    });
});

describe('the register', function () {
    beforeEach(fn () => sellThem(['controlled' => 2], PRESCRIPTION));

    it('lists the entries and finds them by patient, prescription, product or sale', function () {
        $code = inWorld(fn () => Sale::query()->sole()->code);
        $open = fn (array $query = []) => $this->actingAs($this->world['admin'])->get(route('controlled-drugs.register', $query))->assertOk();

        $open()->assertInertia(fn (AssertableInertia $page) => $page->component('controlled-drugs/register')
            ->has('entries.data', 1)
            ->where('entries.data.0.product', 'Tramadol 50 mg')
            ->where('entries.data.0.patient', 'Paciente Ficticio')
            ->where('entries.data.0.quantity', 2)
            ->where('entries.data.0.sale.code', $code));
        foreach (['Paciente', '1020304050', 'RX-2026', 'Tramadol', $code] as $search) {
            $open(['search' => $search])->assertInertia(fn (AssertableInertia $page) => $page->where('entries.total', 1));
        }
        $open(['search' => 'nada de esto'])->assertInertia(fn (AssertableInertia $page) => $page->where('entries.total', 0));
        $open(['date_from' => now()->addDay()->toDateString()])->assertInertia(fn (AssertableInertia $page) => $page->where('entries.total', 0));
    });

    it('is exported with the same filters', function () {
        $csv = fn (array $query = []) => $this->actingAs($this->world['admin'])->get(route('controlled-drugs.register.export', $query))->assertOk()->streamedContent();

        expect($csv())->toContain('Tramadol 50 mg')->toContain('RX-2026-001')->toContain('1020304050')
            ->and($csv(['search' => 'nada']))->not->toContain('Tramadol');
    });

    it('needs its own permission, which Administrador and Encargado have from the start and Vendedor does not', function () {
        $user = dispensingUser([]);
        inWorld(fn () => $user->syncRoles(DefaultRoleProvisioner::VENDEDOR));
        $this->actingAs($user)->get(route('controlled-drugs.register'))->assertForbidden();
        $this->actingAs($user)->get(route('controlled-drugs.register.export'))->assertForbidden();

        $manager = dispensingUser([]);
        inWorld(fn () => $manager->syncRoles(DefaultRoleProvisioner::ENCARGADO));
        $this->actingAs($manager)->get(route('controlled-drugs.register'))->assertOk();

        $this->actingAs(dispensingUser(['controlled_drugs.view_register']))->get(route('controlled-drugs.register'))->assertOk();
    });

    it('is limited to the branch of the user and to the business', function () {
        $other = inWorld(fn () => Branch::factory()->create());
        $entries = fn (User $user) => $this->actingAs($user)->get(route('controlled-drugs.register'))->viewData('page')['props']['entries']['total'];

        expect($entries(dispensingUser(['controlled_drugs.view_register'])))->toBe(1)
            ->and($entries(dispensingUser(['controlled_drugs.view_register'], $other->id)))->toBe(0);

        $stranger = dispensingWorld();
        expect($entries($stranger['admin']))->toBe(0);
    });

    it('lets a seller sell without opening the register', function () {
        $seller = dispensingUser(['pos.access', 'sales.create', 'products.view', 'clients.view']);

        sellThem(['controlled' => 1], PRESCRIPTION, $seller)->assertSessionHasNoErrors();

        expect(ControlledDispensing::allTenants()->latest('id')->first()->user_id)->toBe($seller->id);
    });
});

it('never writes the patient in the logs, not even when the register fails', function () {
    $written = [];
    Log::listen(function ($message) use (&$written) {
        $written[] = $message->message.json_encode($message->context).($message->context['exception'] ?? '');
    });
    ControlledDispensing::creating(function (ControlledDispensing $entry) {
        $entry->sale_code = null; // The database refuses it, and its message carries every value.
    });

    $shown = json_encode(sellThem(['controlled' => 1], PRESCRIPTION)->getSession()->get('errors')?->all());

    expect(implode('', $written).$shown)->not->toContain('Paciente Ficticio')->not->toContain('1020304050')->not->toContain('RX-2026-001')
        ->and(inWorld(fn () => Sale::query()->count()))->toBe(0)
        ->and(StockMovement::allTenants()->where('type', 'out')->count())->toBe(0);
});

describe('without the module', function () {
    beforeEach(function () {
        $this->world = dispensingWorld(['batches' => true]);
    });

    it('sells as always and has no register', function () {
        sellThem(['controlled' => 2], ['client_id' => $this->world['walkin']->id])->assertSessionHasNoErrors();
        onCredit('layaway', ['controlled' => 1])->assertSessionHasNoErrors();

        expect(ControlledDispensing::allTenants()->count())->toBe(0);
        $this->actingAs($this->world['admin'])->get('/controlled-drugs/register')->assertNotFound();
        $this->getJson(route('sales.pending'))->assertOk();
    });
});

it('gives the permission to the existing Administrador roles only, without undoing their changes', function () {
    $permissions = fn (string $role) => inWorld(fn () => Role::where('tenant_id', $this->world['tenant']->id)->where('name', $role)->firstOrFail()->permissions()->pluck('name'));
    inWorld(fn () => Role::where('tenant_id', $this->world['tenant']->id)->where('name', 'Administrador')->firstOrFail()->revokePermissionTo(['controlled_drugs.view_register', 'expenses.view']));
    inWorld(fn () => Role::where('tenant_id', $this->world['tenant']->id)->where('name', 'Encargado')->firstOrFail()->revokePermissionTo('controlled_drugs.view_register'));

    $migration = require collect(glob(database_path('migrations/*grant_controlled_register_permission_to_administrators.php')))->sole();
    $migration->up();
    $migration->up();

    expect($permissions('Administrador'))->toContain('controlled_drugs.view_register')->not->toContain('expenses.view')
        ->and($permissions('Encargado'))->not->toContain('controlled_drugs.view_register');
});
