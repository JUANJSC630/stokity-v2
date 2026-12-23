<?php

use App\Enums\FeatureModule;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Client;
use App\Models\EinvoicingAccount;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleProduct;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Einvoicing\BillPayloadBuilder;
use App\Services\Einvoicing\EinvoicingException;
use App\Services\Einvoicing\FactusClient;
use App\Tenancy\TenantManager;
use App\Tenancy\TenantProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * M6 foundation: the optional "einvoicing" module (Factus) stays unreleased;
 * these tests cover the account, the Factus client and the invoice body.
 */
beforeEach(fn () => $this->seed(PermissionSeeder::class));

afterEach(fn () => app(TenantManager::class)->forget());

/**
 * @return array{tenant: Tenant, admin: User, branch: Branch, category: Category, account: EinvoicingAccount}
 */
function invoiceWorld(string $name = 'Droguería Factura', array $account = []): array
{
    $tenant = app(TenantProvisioner::class)->create([
        'business_name' => $name,
        'admin_name' => "{$name} Admin",
        'admin_email' => str($name)->slug().'@invoice.test',
        'admin_password' => 'password123',
    ]);
    $admin = User::allTenants()->where('tenant_id', $tenant->id)->where('role', 'administrador')->firstOrFail();

    return app(TenantManager::class)->runAs($tenant, fn () => [
        'tenant' => $tenant,
        'admin' => $admin,
        'branch' => Branch::findOrFail($admin->branch_id),
        'category' => Category::factory()->create(),
        'account' => EinvoicingAccount::factory()->connected()->create($account),
    ]);
}

/**
 * @param  list<array{price: float|int, quantity: int, rate: float|int|null, vat?: string}>  $lines
 */
function invoiceSale(array $world, array $lines, float $total, array $attributes = [], ?Client $client = null): Sale
{
    return app(TenantManager::class)->runAs($world['tenant'], function () use ($world, $lines, $total, $attributes, $client) {
        $sale = Sale::factory()->create(array_merge([
            'branch_id' => $world['branch']->id,
            'client_id' => ($client ?? Client::where('document', '0000000000')->firstOrFail())->id,
            'seller_id' => $world['admin']->id,
            'code' => 'V-'.fake()->unique()->numerify('######'),
            'tax' => 0,
            'net' => $total,
            'total' => $total,
            'payment_method' => 'cash',
            'status' => 'completed',
        ], $attributes));

        foreach ($lines as $index => $line) {
            $product = Product::factory()->create([
                'name' => "Producto {$index}",
                'code' => "P-{$index}",
                'sale_price' => $line['price'],
                'tax' => $line['rate'] ?? 0,
                'vat_treatment' => $line['vat'] ?? null,
                'category_id' => $world['category']->id,
                'branch_id' => $world['branch']->id,
            ]);
            SaleProduct::create([
                'sale_id' => $sale->id,
                'product_id' => $product->id,
                'quantity' => $line['quantity'],
                'price' => $line['price'],
                'subtotal' => $line['price'] * $line['quantity'],
            ])->forceFill(['tax_rate' => $line['rate']])->save();
        }

        return $sale->fresh();
    });
}

function buildBill(array $world, Sale $sale): array
{
    return app(TenantManager::class)->runAs($world['tenant'], fn () => (new BillPayloadBuilder)->build($sale, $world['account']->fresh(), 389, 'STK-T-1'));
}

/** What Factus charges for the items: each line's tax rounded to the cent. */
function factusTotal(array $payload): float
{
    $cents = 0;
    foreach ($payload['items'] as $item) {
        $base = (int) round((float) $item['price'] * 100) * (int) $item['quantity'] - (int) round((float) ($item['discount_amount'] ?? 0) * 100);
        $rate = (int) ($item['taxes'][0]['rate'] ?? 0);
        $cents += $base + intdiv($base * $rate + 50, 100);
    }

    return $cents / 100;
}

describe('module', function () {
    it('stays unreleased: a stored "einvoicing" flag turns nothing on', function () {
        $world = invoiceWorld();
        $world['tenant']->forceFill(['features' => ['einvoicing' => true]])->save();

        expect(FeatureModule::ElectronicInvoicing->isReleased())->toBeFalse()
            ->and($world['tenant']->fresh()->hasFeature('einvoicing'))->toBeFalse()
            ->and(FeatureModule::releasedKeys())->not->toContain('einvoicing');
    });

    it('keeps the credentials encrypted at rest and out of any array or JSON', function () {
        $world = invoiceWorld();
        $account = $world['account']->fresh();

        $raw = DB::table('einvoicing_accounts')->where('id', $account->id)->first();
        expect($raw->client_secret)->not->toBe($account->client_secret)
            ->and($raw->password)->not->toBe($account->password)
            ->and($account->toArray())->not->toHaveKeys(['client_id', 'client_secret', 'username', 'password'])
            ->and($account->toJson())->not->toContain($account->password);
    });

    it('keeps each tenant on its own account', function () {
        $first = invoiceWorld('Primera');
        $second = invoiceWorld('Segunda');

        $seen = app(TenantManager::class)->runAs($first['tenant'], fn () => EinvoicingAccount::pluck('id')->all());

        expect($seen)->toBe([$first['account']->id])->not->toContain($second['account']->id);
    });
});

<<<<<<< HEAD
describe('who the invoice goes to', function () {
    function customerOf(array $world, Sale $sale, ?array $given = null): array
    {
        return app(TenantManager::class)->runAs($world['tenant'], fn () => (new BillPayloadBuilder)->build($sale->fresh(), $world['account']->fresh(), 389, 'STK-T-9', $given))['payload']['customer'];
    }

    it('sends the address only together with its municipality, because the DIAN warns about half of it', function (?string $address, ?string $municipality, bool $sent) {
        $world = invoiceWorld();
        $client = app(TenantManager::class)->runAs($world['tenant'], function () use ($address, $municipality) {
            $client = Client::factory()->create(['name' => 'Ana Pérez', 'document' => '1020304050', 'address' => $address, 'email' => 'ana@cliente.test']);
            $client->forceFill(['municipality_code' => $municipality])->save();

            return $client;
        });
        $sale = invoiceSale($world, [['price' => 1000, 'quantity' => 1, 'rate' => 0]], 1000, [], $client);

        $customer = customerOf($world, $sale);

        expect(array_key_exists('address', $customer))->toBe($sent)->and(array_key_exists('municipality_code', $customer))->toBe($sent)->and($customer['email'])->toBe('ana@cliente.test');
    })->with([
        'both' => ['Calle 1', '68679', true],
        'address only' => ['Calle 1', null, false],
        'municipality only' => [null, '68679', false],
        'neither' => [null, null, false],
    ]);

    it('invoices to what was written at the counter, not to the client of the sale', function () {
        $world = invoiceWorld();
        $sale = invoiceSale($world, [['price' => 1000, 'quantity' => 1, 'rate' => 0]], 1000);

        $person = customerOf($world, $sale, ['identification_type' => '13', 'identification' => '1020304050', 'name' => 'Ana Pérez', 'email' => 'ana@cliente.test']);
        $company = customerOf($world, $sale, ['identification_type' => '31', 'identification' => '900123456-8', 'name' => 'Aliada SAS', 'email' => null]);

        expect($person)->toBe(['identification_document_code' => '13', 'legal_organization_code' => '2', 'tribute_code' => 'ZZ', 'identification' => '1020304050', 'names' => 'Ana Pérez', 'email' => 'ana@cliente.test'])
            ->and($company)->toBe(['identification_document_code' => '31', 'legal_organization_code' => '1', 'tribute_code' => 'ZZ', 'identification' => '900123456', 'dv' => '8', 'company' => 'Aliada SAS']);
    });

    it('goes to consumidor final when nothing was written, keeping only an e-mail if one was given', function () {
        $world = invoiceWorld();
        $sale = invoiceSale($world, [['price' => 1000, 'quantity' => 1, 'rate' => 0]], 1000);

        expect(customerOf($world, $sale, ['identification' => null, 'identification_type' => null, 'name' => null, 'email' => null]))->toBe(['identification_document_code' => '13', 'identification' => '222222222222', 'names' => 'Consumidor final', 'legal_organization_code' => '2', 'tribute_code' => 'ZZ'])
            ->and(customerOf($world, $sale, ['identification' => '', 'email' => 'ana@cliente.test']))->toHaveKey('email', 'ana@cliente.test')->toHaveKey('names', 'Consumidor final');
    });

    it('takes a NIT for a company and a cédula for a person when the type was not written', function () {
        $world = invoiceWorld();
        $sale = invoiceSale($world, [['price' => 1000, 'quantity' => 1, 'rate' => 0]], 1000);

        expect(customerOf($world, $sale, ['identification' => '900123456-8', 'name' => 'Aliada SAS']))->toMatchArray(['identification_document_code' => '31', 'legal_organization_code' => '1', 'company' => 'Aliada SAS'])
            ->and(customerOf($world, $sale, ['identification' => '1020304050', 'name' => 'Ana Pérez']))->toMatchArray(['identification_document_code' => '13', 'legal_organization_code' => '2', 'names' => 'Ana Pérez']);
    });
});

describe('the establishment that issues the invoice', function () {
    function withBranch(array $world, array $fields): void
    {
        $world['branch']->forceFill($fields)->save();
    }

    it('names the branch that sold, with its address, phone, e-mail and municipality', function () {
        $world = invoiceWorld();
        withBranch($world, ['name' => 'Barrio Bolívar', 'address' => 'Calle 5 # 6-7', 'phone' => '(300) 123-4567', 'email' => 'bolivar@farmacia.test', 'municipality_code' => '68679']);
        $sale = invoiceSale($world, [['price' => 1000, 'quantity' => 1, 'rate' => 0]], 1000);

        expect(buildBill($world, $sale->fresh())['payload']['establishment'])->toBe([
            'name' => 'Barrio Bolívar', 'address' => 'Calle 5 # 6-7', 'phone_number' => '3001234567', 'email' => 'bolivar@farmacia.test', 'municipality_code' => '68679',
        ]);
    });

    it('leaves out what the branch does not have, but needs an address and a municipality to be sent at all', function (array $fields, bool $sent) {
        $world = invoiceWorld();
        withBranch($world, $fields);
        $sale = invoiceSale($world, [['price' => 1000, 'quantity' => 1, 'rate' => 0]], 1000);

        $payload = buildBill($world, $sale->fresh())['payload'];

        expect(array_key_exists('establishment', $payload))->toBe($sent);
    })->with([
        'complete' => [['name' => 'Sede', 'address' => 'Calle 1', 'phone' => '3001112233', 'email' => 'a@b.co', 'municipality_code' => '68679'], true],
        'without phone and e-mail' => [['name' => 'Sede', 'address' => 'Calle 1', 'phone' => '', 'email' => '', 'municipality_code' => '68679'], true],
        'without municipality' => [['name' => 'Sede', 'address' => 'Calle 1', 'municipality_code' => null], false],
        'without address' => [['name' => 'Sede', 'address' => '', 'municipality_code' => '68679'], false],
    ]);

    it('does not send empty phone or e-mail', function () {
        $world = invoiceWorld();
        withBranch($world, ['name' => 'Sede', 'address' => 'Calle 1', 'phone' => '', 'email' => '', 'municipality_code' => '68679']);
        $sale = invoiceSale($world, [['price' => 1000, 'quantity' => 1, 'rate' => 0]], 1000);

        expect(buildBill($world, $sale->fresh())['payload']['establishment'])->toBe(['name' => 'Sede', 'address' => 'Calle 1', 'municipality_code' => '68679']);
    });
});

=======
>>>>>>> origin/master
describe('IVA of the products at zero', function () {
    function taxesOf(array $bill): array
    {
        return array_map(fn (array $item) => $item['taxes'], $bill['items']);
    }

    it('invoices a product at 0 % as excluded unless the business says exempt', function () {
        $world = invoiceWorld();
        $sale = invoiceSale($world, [['price' => 5000, 'quantity' => 2, 'rate' => 0], ['price' => 10000, 'quantity' => 1, 'rate' => 19]], 21900);

        $bill = buildBill($world, $sale)['payload'];

        expect(taxesOf($bill))->toBe([[['is_excluded' => true]], [['code' => '01', 'rate' => '19.00']]])
            ->and(factusTotal($bill))->toBe(21900.0);
    });

    it('invoices them as exempt, at 0 %, when the business decided so', function () {
        $world = invoiceWorld(account: ['zero_rate_vat' => 'exempt']);
        $sale = invoiceSale($world, [['price' => 5000, 'quantity' => 2, 'rate' => 0], ['price' => 10000, 'quantity' => 1, 'rate' => 5]], 20500);

        $bill = buildBill($world, $sale)['payload'];

        expect(taxesOf($bill))->toBe([[['code' => '01', 'rate' => '0.00']], [['code' => '01', 'rate' => '5.00']]])
            ->and(factusTotal($bill))->toBe(20500.0);
    });

    it('lets a product differ from what the business decided, in both directions', function (string $business, string $product, array $expected) {
        $world = invoiceWorld(account: ['zero_rate_vat' => $business]);
        $sale = invoiceSale($world, [['price' => 5000, 'quantity' => 1, 'rate' => 0, 'vat' => $product], ['price' => 3000, 'quantity' => 1, 'rate' => 0]], 8000);

        $bill = buildBill($world, $sale)['payload'];

        expect(taxesOf($bill))->toBe($expected)->and(factusTotal($bill))->toBe(8000.0);
    })->with([
        'excluded business, exempt product' => ['excluded', 'exempt', [[['code' => '01', 'rate' => '0.00']], [['is_excluded' => true]]]],
        'exempt business, excluded product' => ['exempt', 'excluded', [[['is_excluded' => true]], [['code' => '01', 'rate' => '0.00']]]],
    ]);

    it('never lets a product at 0 % change what a taxed one pays', function () {
        $world = invoiceWorld();
        $sale = invoiceSale($world, [['price' => 10000, 'quantity' => 1, 'rate' => 19, 'vat' => 'excluded']], 11900);

        expect(taxesOf(buildBill($world, $sale)['payload']))->toBe([[['code' => '01', 'rate' => '19.00']]]);
    });

    it('invoices everything as excluded for a business that is not responsible for IVA', function () {
        $world = invoiceWorld(account: ['is_vat_responsible' => false, 'zero_rate_vat' => 'exempt']);
        $sale = invoiceSale($world, [['price' => 5000, 'quantity' => 2, 'rate' => 0, 'vat' => 'exempt']], 10000);

        $bill = buildBill($world, $sale)['payload'];

        expect(taxesOf($bill))->toBe([[['is_excluded' => true]]])->and(factusTotal($bill))->toBe(10000.0);
    });

    it('keeps what a line was when it was sold, even if the business or the product change later', function () {
        $world = invoiceWorld();
        $sale = invoiceSale($world, [['price' => 5000, 'quantity' => 1, 'rate' => 0]], 5000);
        SaleProduct::allTenants()->where('sale_id', $sale->id)->update(['vat_treatment' => 'exempt']);
        app(TenantManager::class)->runAs($world['tenant'], fn () => $world['account']->forceFill(['zero_rate_vat' => 'excluded'])->save());
        Product::allTenants()->where('category_id', $world['category']->id)->update(['vat_treatment' => 'excluded']);

        expect(taxesOf(buildBill($world, $sale->fresh())['payload']))->toBe([[['code' => '01', 'rate' => '0.00']]]);
    });
});

describe('invoice body', function () {
    it('adds up to the sale with mixed VAT rates and a final consumer', function () {
        $world = invoiceWorld();
        $sale = invoiceSale($world, [
            ['price' => 10000, 'quantity' => 2, 'rate' => 19],
            ['price' => 3333.33, 'quantity' => 3, 'rate' => 5],
            ['price' => 146, 'quantity' => 100, 'rate' => 0],
        ], 23800 + 10500 + 14600);

        $bill = buildBill($world, $sale)['payload'];

        expect($bill['customer'])->toBe([
            'identification_document_code' => '13',
            'identification' => '222222222222',
            'names' => 'Consumidor final',
            'legal_organization_code' => '2',
            'tribute_code' => 'ZZ',
        ])
            ->and($bill['items'][0]['taxes'])->toBe([['code' => '01', 'rate' => '19.00']])
            ->and($bill['items'][1]['price'])->toBe('3333.33')
            ->and($bill['items'][2]['taxes'])->toBe([['is_excluded' => true]])
            ->and($bill['payment_details'])->toBe([['payment_form' => '1', 'payment_method_code' => '10', 'amount' => '48900.00']])
            ->and(factusTotal($bill) + (float) $bill['cash_rounding_amount'])->toBe(48900.0)
            ->and($bill['send_email'])->toBeFalse()
            ->and($bill['reference_code'])->toBe('STK-T-1')
            ->and($bill['numbering_range_id'])->toBe(389);
    });

    it('spreads the sale discount over the lines so the invoice adds up to what was paid', function (float $total) {
        $world = invoiceWorld();
        $sale = invoiceSale($world, [
            ['price' => 12605.04, 'quantity' => 1, 'rate' => 19],
            ['price' => 4761.9, 'quantity' => 2, 'rate' => 5],
            ['price' => 1990, 'quantity' => 3, 'rate' => 0],
        ], $total, ['discount_type' => 'fixed']);

        $bill = buildBill($world, $sale)['payload'];

        expect(factusTotal($bill) + (float) $bill['cash_rounding_amount'])->toBe($total)
            ->and(abs((float) $bill['cash_rounding_amount']))->toBeLessThan(1)
            ->and($bill['payment_details'][0]['amount'])->toBe(number_format($total, 2, '.', ''))
            ->and(collect($bill['items'])->every(fn ($item) => isset($item['discount_amount'])))->toBeTrue();
    })->with([
        'small discount' => [29999.99],
        'large discount' => [10000.0],
        'one peso' => [30968.99],
    ]);

    it('marks every item as excluded when the business is not responsible for VAT', function () {
        $world = invoiceWorld(account: ['is_vat_responsible' => false]);
        $sale = invoiceSale($world, [['price' => 5000, 'quantity' => 2, 'rate' => 0]], 10000);

        $bill = buildBill($world, $sale)['payload'];

        expect($bill['items'][0]['taxes'])->toBe([['is_excluded' => true]])
            ->and(factusTotal($bill))->toBe(10000.0);
    });

    it('describes an identified customer: NIT with its check digit, company and email', function () {
        $world = invoiceWorld();
        $client = app(TenantManager::class)->runAs($world['tenant'], function () {
            $client = Client::factory()->create([
                'name' => 'Distribuidora Andina SAS',
                'document' => '900123456-7',
                'email' => 'compras@andina.test',
                'phone' => '3001234567',
                'address' => 'Calle 1 # 2-3',
            ]);
            $client->forceFill(['identification_type' => '31', 'legal_organization' => '1', 'tribute_code' => '01', 'municipality_code' => '11001'])->save();

            return $client;
        });
        $sale = invoiceSale($world, [['price' => 1000, 'quantity' => 1, 'rate' => 19]], 1190, ['payment_method' => 'nequi'], $client);

        $bill = buildBill($world, $sale)['payload'];

        expect($bill['customer'])->toBe([
            'identification_document_code' => '31',
            'legal_organization_code' => '1',
            'tribute_code' => '01',
            'identification' => '900123456',
            'dv' => '7',
            'company' => 'Distribuidora Andina SAS',
            'email' => 'compras@andina.test',
            'phone' => '3001234567',
            'address' => 'Calle 1 # 2-3',
            'municipality_code' => '11001',
            'country_code' => 'CO',
        ])
            ->and($bill['send_email'])->toBeTrue()
            ->and($bill['payment_details'][0]['payment_method_code'])->toBe('47');
    });

    it('defaults an identified customer without invoicing data to a person with a cédula', function () {
        $world = invoiceWorld();
        $client = app(TenantManager::class)->runAs($world['tenant'], fn () => Client::factory()->create(['name' => 'Ana Pérez', 'document' => '1.020.304', 'email' => null]));
        $sale = invoiceSale($world, [['price' => 1000, 'quantity' => 1, 'rate' => 0]], 1000, [], $client);

        expect(buildBill($world, $sale)['payload']['customer'])->toMatchArray([
            'identification_document_code' => '13',
            'identification' => '1020304',
            'legal_organization_code' => '2',
            'names' => 'Ana Pérez',
        ])->not->toHaveKey('company');
    });

    it('refuses what it cannot invoice correctly, instead of guessing', function (array $line, array $sale, string $message, array $account = []) {
        $world = invoiceWorld(account: $account);
        $model = invoiceSale($world, [$line], $line['price'] * $line['quantity'] * (1 + ($line['rate'] ?? 0) / 100), $sale);

        expect(fn () => buildBill($world, $model))->toThrow(EinvoicingException::class, $message);
    })->with([
        'no tax rate saved' => [['price' => 1000, 'quantity' => 1, 'rate' => null], [], 'no tiene guardada la tarifa de IVA'],
        'unsupported rate' => [['price' => 1000, 'quantity' => 1, 'rate' => 8], [], 'no es válida para la factura'],
        'pending sale' => [['price' => 1000, 'quantity' => 1, 'rate' => 0], ['status' => 'pending'], 'Solo se facturan ventas completadas'],
        'VAT without being responsible' => [['price' => 1000, 'quantity' => 1, 'rate' => 19], [], 'no responsable de IVA', ['is_vat_responsible' => false]],
    ]);

    it('refuses a total that does not match the lines by more than Factus allows', function () {
        $world = invoiceWorld();
        $sale = invoiceSale($world, [['price' => 1000, 'quantity' => 1, 'rate' => 0]], 2000);

        expect(fn () => buildBill($world, $sale))->toThrow(EinvoicingException::class, 'no cuadran');
    });

    it('maps the payment method codes of the business to DIAN codes', function (string $code, string $dian) {
        expect(BillPayloadBuilder::paymentMethodCode($code))->toBe($dian);
    })->with([
        ['cash', '10'], ['efectivo', '10'], ['credit_card', '48'], ['debit_card', '49'],
        ['bank_transfer', '47'], ['nequi', '47'], ['daviplata', '47'], ['bono', 'ZZZ'],
    ]);
});

describe('Factus client', function () {
    it('asks for a token once, caches it encrypted and sends it as a bearer token', function () {
        $world = invoiceWorld();
        Http::fake([
            '*/oauth/token' => Http::response(['access_token' => 'token-abc', 'expires_in' => 3600]),
            '*/v2/companies' => Http::response(['data' => ['nit' => '900123456']]),
        ]);
        $client = new FactusClient($world['account']->fresh());

        expect($client->company())->toBe(['nit' => '900123456'])
            ->and($client->company())->toBe(['nit' => '900123456']);

        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/v2/companies') && $request->hasHeader('Authorization', 'Bearer token-abc'));
        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://api-sandbox.factus.com.co/'));

        $cached = collect(DB::table('cache')->pluck('value'))->implode('');
        expect($cached)->not->toContain('token-abc');
    });

    it('uses the production URL for a production account', function () {
        $world = invoiceWorld();
        $world['account']->forceFill(['environment' => 'production'])->save();
        Http::fake(['*' => Http::response(['access_token' => 't', 'data' => []])]);

        (new FactusClient($world['account']->fresh()))->company();

        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://api.factus.com.co/'));
    });

    it('asks for a new token once when Factus answers 401', function () {
        $world = invoiceWorld();
        Http::fake([
            '*/oauth/token' => Http::sequence()->push(['access_token' => 'old'])->push(['access_token' => 'new']),
            '*/v2/companies' => Http::sequence()->push([], 401)->push(['data' => ['nit' => '1']]),
        ]);

        expect((new FactusClient($world['account']->fresh()))->company())->toBe(['nit' => '1']);
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer new'));
    });

    it('explains rejected credentials and marks an unreachable Factus as retryable', function () {
        $world = invoiceWorld();
        Http::fake(['*/oauth/token' => Http::response(['error' => 'invalid_grant'], 400)]);
        $client = new FactusClient($world['account']->fresh());

        expect(fn () => $client->company())->toThrow(EinvoicingException::class, 'rechazó las credenciales');

        Http::fake(['*' => fn () => throw new ConnectionException('timeout')]);
        Cache::flush();
        try {
            (new FactusClient($world['account']->fresh()))->company();
            $this->fail('Expected an exception');
        } catch (EinvoicingException $e) {
            expect($e->retryable)->toBeTrue();
        }
    });

    it('needs credentials to exist', function () {
        $world = invoiceWorld();
        $account = app(TenantManager::class)->runAs($world['tenant'], fn () => EinvoicingAccount::factory()->make(['tenant_id' => $world['tenant']->id]));

        expect(fn () => new FactusClient($account))->toThrow(EinvoicingException::class, 'no tiene credenciales');
    });
});
