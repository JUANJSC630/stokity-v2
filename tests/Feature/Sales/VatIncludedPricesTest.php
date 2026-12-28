<?php

use App\Authorization\DefaultRoleProvisioner;
use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\BusinessSettingChange;
use App\Models\Category;
use App\Models\Client;
use App\Models\CreditSale;
use App\Models\EinvoicingAccount;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleReturnProduct;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Einvoicing\BillPayloadBuilder;
use App\Services\SalePricingService;
use App\Support\VatMath;
use App\Tenancy\TenantManager;
use App\Tenancy\TenantProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->tenant = Tenant::create(['name' => 'Acme', 'slug' => 'acme', 'status' => 'active']);
    app(DefaultRoleProvisioner::class)->seedFor($this->tenant);

    app(TenantManager::class)->set($this->tenant);
    $this->branch = Branch::factory()->create();
    $this->client = Client::factory()->create();
    $this->settings = BusinessSetting::factory()->create(['require_cash_session' => false]);
    PaymentMethod::factory()->create(['code' => 'cash', 'name' => 'Efectivo', 'is_active' => true]);
    $this->category = Category::factory()->create();

    $this->admin = vatUser($this->tenant, $this->branch, DefaultRoleProvisioner::ADMINISTRADOR);
    $this->seller = vatUser($this->tenant, $this->branch, DefaultRoleProvisioner::VENDEDOR);
});

afterEach(fn () => app(TenantManager::class)->forget());

function vatUser(Tenant $tenant, Branch $branch, string $roleName): User
{
    $user = User::create([
        'name' => 'U', 'email' => uniqid().'@acme.test', 'password' => bcrypt('x'),
        'role' => 'vendedor', 'branch_id' => $branch->id, 'status' => true, 'email_verified_at' => now(),
    ]);
    $user->assignRole(Role::where('name', $roleName)->firstOrFail());

    return $user;
}

function vatPricing(bool $includesVat): void
{
    test()->settings->refresh()->update(['prices_include_vat' => $includesVat]);
}

function vatProduct(int $price, int $rate): Product
{
    return Product::factory()->create([
        'branch_id' => test()->branch->id, 'category_id' => test()->category->id,
        'sale_price' => $price, 'purchase_price' => 1, 'stock' => 1000, 'tax' => $rate, 'status' => true, 'type' => 'producto',
    ]);
}

/** @param  list<array{0: Product, 1: int}>  $items */
function vatSale(array $items, string $type = 'none', float $value = 0, array $overrides = []): Sale
{
    test()->actingAs(test()->admin)->post(route('sales.store'), array_merge([
        'source' => 'pos', 'branch_id' => test()->branch->id, 'client_id' => test()->client->id,
        'net' => 0, 'total' => 0, 'amount_paid' => 999_999_999, 'change_amount' => 0,
        'seller_id' => test()->admin->id, 'date' => now()->format('Y-m-d\TH:i'),
        'payment_method' => 'cash', 'status' => 'completed', 'discount_type' => $type, 'discount_value' => $value,
        'products' => array_map(fn (array $item) => [
            'id' => $item[0]->id, 'quantity' => $item[1], 'price' => (float) $item[0]->sale_price, 'subtotal' => 0,
        ], $items),
    ], $overrides))->assertSessionHasNoErrors();

    return Sale::latest('id')->firstOrFail();
}

/** A quote the way the POS saves it: priced now and remembering how. */
function vatNewQuote(Product $product): Sale
{
    test()->actingAs(test()->admin)->post(route('sales.store'), [
        'source' => 'pos', 'branch_id' => test()->branch->id, 'client_id' => test()->client->id, 'net' => 0, 'total' => 0,
        'status' => 'pending', 'discount_type' => 'none', 'discount_value' => 0,
        'products' => [['id' => $product->id, 'quantity' => 1, 'price' => (float) $product->sale_price, 'subtotal' => 0]],
    ])->assertSessionHasNoErrors();

    return Sale::latest('id')->firstOrFail();
}

/** @return array{net: float, discount: float, tax: float, total: float} */
function vatMoney(Sale $sale): array
{
    return ['net' => (float) $sale->net, 'discount' => (float) $sale->discount_amount, 'tax' => (float) $sale->tax, 'total' => (float) $sale->total];
}

function vatTicket(Sale $sale): string
{
    return (string) base64_decode((string) test()->actingAs(test()->admin)->getJson(route('print.receipt', [$sale, 'width' => 80]))->assertOk()->json('data'), true);
}

describe('a business that prices with the IVA included', function () {
    beforeEach(fn () => vatPricing(true));

    it('charges the price as it is written and splits it into base and IVA', function () {
        $sale = vatSale([[vatProduct(54000, 19), 1]]);

        expect(vatMoney($sale))->toBe(['net' => 45378.15, 'discount' => 0.0, 'tax' => 8621.85, 'total' => 54000.0])
            ->and($sale->prices_include_vat)->toBeTrue();
    });

    it('stores the price of each line as written and its base as the subtotal', function () {
        $sale = vatSale([[vatProduct(54000, 19), 2], [vatProduct(1000, 0), 3]]);

        $lines = $sale->saleProducts()->orderBy('id')->get();

        expect((float) $lines[0]->price)->toBe(54000.0)
            ->and((float) $lines[0]->subtotal)->toBe(90756.3)
            ->and((float) $lines[1]->subtotal)->toBe(3000.0)
            ->and(round((float) $lines->sum('subtotal'), 2))->toBe((float) $sale->net);
    });

    it('charges every combination of rate, quantity and discount to the cent and adds up', function (int $rate, int $price, int $quantity, string $type, float $value) {
        $sale = vatSale([[vatProduct($price, $rate), $quantity], [vatProduct(2500, 5), 3]], $type, $value);
        $gross = $price * $quantity + 2500 * 3;
        $money = vatMoney($sale);

        expect(round($money['net'] - $money['discount'] + $money['tax'], 2))->toBe($money['total'])
            ->and(round((float) $sale->saleProducts->sum('subtotal'), 2))->toBe($money['net'])
            ->and($money['total'])->toBeLessThanOrEqual((float) $gross);

        if ($type === 'none') {
            expect($money['total'])->toBe((float) $gross)->and($money['discount'])->toBe(0.0);
        } else {
            expect(fmod($money['total'], 1.0))->toBe(0.0)->and($money['total'])->toBeLessThan((float) $gross);
        }
    })->with(function () {
        foreach ([0, 5, 19] as $rate) {
            foreach ([[54000, 1], [9999, 7], [3, 3], [1_234_567, 2]] as [$price, $quantity]) {
                foreach ([['none', 0.0], ['percentage', 10.0], ['percentage', 33.33], ['fixed', 1000.0], ['fixed', 7.0]] as [$type, $value]) {
                    yield "{$rate}% {$price}x{$quantity} {$type} {$value}" => [$rate, $price, $quantity, $type, $value];
                }
            }
        }
    });

    it('takes a percentage discount off the total with IVA and lowers the IVA with it', function () {
        $sale = vatSale([[vatProduct(54000, 19), 1]], 'percentage', 10);

        expect(vatMoney($sale))->toBe(['net' => 45378.15, 'discount' => 4537.81, 'tax' => 7759.66, 'total' => 48600.0]);
    });

    it('charges the promotion price of a product as the price with its IVA', function () {
        $product = vatProduct(54000, 19);
        $product->update(['discount_percent' => 10]);

        $sale = vatSale([[$product->fresh(), 1]], overrides: ['products' => [['id' => $product->id, 'quantity' => 1, 'price' => 48600, 'subtotal' => 0]]]);

        expect(vatMoney($sale))->toBe(['net' => 40840.34, 'discount' => 0.0, 'tax' => 7759.66, 'total' => 48600.0])
            ->and((float) $sale->saleProducts()->firstOrFail()->list_price)->toBe(54000.0);
    });

    it('takes a fixed discount off the total with IVA', function () {
        $sale = vatSale([[vatProduct(54000, 19), 1]], 'fixed', 4000);

        expect((float) $sale->total)->toBe(50000.0)
            ->and(round((float) $sale->net - (float) $sale->discount_amount + (float) $sale->tax, 2))->toBe(50000.0);
    });

    it('keeps the cap of the role measured on the total with IVA', function () {
        $product = vatProduct(54000, 19);

        $this->actingAs($this->seller)->post(route('sales.store'), [
            'source' => 'pos', 'branch_id' => $this->branch->id, 'client_id' => $this->client->id, 'net' => 0, 'total' => 0,
            'amount_paid' => 999_999, 'change_amount' => 0, 'payment_method' => 'cash', 'status' => 'completed',
            'discount_type' => 'fixed', 'discount_value' => 5401, 'products' => [['id' => $product->id, 'quantity' => 1, 'price' => 54000, 'subtotal' => 0]],
        ])->assertSessionHasErrors('discount_value');

        expect(Sale::count())->toBe(0);
    });

    it('refuses a discount above the value of the sale', function () {
        $product = vatProduct(54000, 19);

        $this->actingAs($this->admin)->post(route('sales.store'), [
            'source' => 'pos', 'branch_id' => $this->branch->id, 'client_id' => $this->client->id, 'net' => 0, 'total' => 0,
            'amount_paid' => 999_999, 'change_amount' => 0, 'payment_method' => 'cash', 'status' => 'completed',
            'discount_type' => 'fixed', 'discount_value' => 54001, 'products' => [['id' => $product->id, 'quantity' => 1, 'price' => 54000, 'subtotal' => 0]],
        ])->assertSessionHasErrors('discount_value');
    });

    it('asks for no more cash than the price', function () {
        $product = vatProduct(54000, 19);

        $this->actingAs($this->admin)->post(route('sales.store'), [
            'source' => 'pos', 'branch_id' => $this->branch->id, 'client_id' => $this->client->id, 'net' => 0, 'total' => 0,
            'amount_paid' => 54000, 'change_amount' => 0, 'payment_method' => 'cash', 'status' => 'completed',
            'discount_type' => 'none', 'discount_value' => 0, 'products' => [['id' => $product->id, 'quantity' => 1, 'price' => 54000, 'subtotal' => 0]],
        ])->assertSessionHasNoErrors();

        expect(Sale::count())->toBe(1);
    });

    it('prices and charges a quote in the same way', function () {
        $product = vatProduct(54000, 19);
        $quote = vatNewQuote($product);
        $body = [
            'net' => 0, 'total' => 0, 'amount_paid' => 54000, 'change_amount' => 0, 'payment_method' => 'cash', 'discount_type' => 'none', 'discount_value' => 0,
            'products' => [['id' => $product->id, 'quantity' => 1, 'price' => 54000, 'subtotal' => 0]],
        ];

        $this->actingAs($this->admin)->patch(route('sales.pending.update', $quote), $body)->assertSessionHasNoErrors();
        expect(vatMoney($quote->fresh()))->toBe(['net' => 45378.15, 'discount' => 0.0, 'tax' => 8621.85, 'total' => 54000.0]);

        $this->actingAs($this->admin)->post(route('sales.complete', $quote), $body)->assertSessionHasNoErrors();
        expect(vatMoney($quote->fresh()))->toBe(['net' => 45378.15, 'discount' => 0.0, 'tax' => 8621.85, 'total' => 54000.0])
            ->and($quote->fresh()->prices_include_vat)->toBeTrue();
    });

    it('hands the quote back to the POS with the line worth what it costs and how it was priced', function () {
        $product = vatProduct(54000, 19);
        $quote = vatNewQuote($product);
        $this->actingAs($this->admin)->patch(route('sales.pending.update', $quote), [
            'net' => 0, 'total' => 0, 'discount_type' => 'none', 'discount_value' => 0,
            'products' => [['id' => $product->id, 'quantity' => 2, 'price' => 54000, 'subtotal' => 0]],
        ])->assertSessionHasNoErrors();

        $quotes = $this->actingAs($this->admin)->getJson(route('sales.pending'))->json();

        expect($quotes[0]['prices_include_vat'])->toBeTrue()
            ->and((float) $quotes[0]['products'][0]['subtotal'])->toBe(108000.0);
    });

    it('gives back exactly what was charged, however the return is split', function () {
        $product = vatProduct(54000, 19);
        $other = vatProduct(1234, 5);
        $sale = vatSale([[$product, 3], [$other, 2]], 'percentage', 7.5);

        $refunded = 0.0;
        foreach ([[$product, 1], [$other, 2], [$product, 2]] as [$returned, $quantity]) {
            $this->actingAs($this->admin)->post(route('sales.returns.store', $sale), [
                'products' => [['product_id' => $returned->id, 'quantity' => $quantity]],
            ])->assertRedirect();
            $refunded += (float) SaleReturnProduct::latest('id')->firstOrFail()->refund_amount;
        }

        expect(round($refunded, 2))->toBe((float) $sale->total);
    });

    it('refunds one unit of a line for what the customer paid for it', function () {
        $product = vatProduct(54000, 19);
        $sale = vatSale([[$product, 2]]);

        $this->actingAs($this->admin)->post(route('sales.returns.store', $sale), ['products' => [['product_id' => $product->id, 'quantity' => 1]]])->assertRedirect();

        expect((float) SaleReturnProduct::firstOrFail()->refund_amount)->toBe(54000.0);
    });

    it('says the same on the ticket as in the sale', function () {
        $bytes = vatTicket(vatSale([[vatProduct(54000, 19), 1]]));

        expect($bytes)->toContain('Base sin IVA:')->toContain('45.378')
            ->toContain('IVA incluido:')->toContain('8.622')
            ->toContain('TOTAL:')->toContain('54.000')
            ->not->toContain('Subtotal:')->not->toContain('64.260');
    });

    it('prints the line of the ticket for what it costs', function () {
        $bytes = vatTicket(vatSale([[vatProduct(54000, 19), 2]]));

        expect(substr_count($bytes, '108.000'))->toBeGreaterThanOrEqual(2);
    });

    it('gives the page of the sale the way it was priced', function () {
        $sale = vatSale([[vatProduct(54000, 19), 1]]);

        $this->actingAs($this->admin)->get(route('sales.show', $sale))
            ->assertInertia(fn ($page) => $page->where('sale.prices_include_vat', true)->where('sale.total', '54000.00')->where('sale.net', '45378.15'));
    });

    it('invoices the unit at its base and what the rounding leaves goes in the cash rounding', function () {
        $sale = vatSale([[vatProduct(54000, 19), 3]]);

        ['payload' => $payload, 'total' => $total] = app(BillPayloadBuilder::class)->build($sale, EinvoicingAccount::factory()->make(), 1, 'REF');

        expect($payload['items'][0]['price'])->toBe('45378.15')
            ->and($total)->toBe('162000.00')
            ->and(abs((float) $payload['cash_rounding_amount']))->toBeLessThan(1.0);
    });

    it('invoices a sale with discount for what the customer paid', function () {
        $sale = vatSale([[vatProduct(2000, 19), 3], [vatProduct(540, 0), 2], [vatProduct(1333, 5), 7]], 'percentage', 7.5);

        ['payload' => $payload, 'total' => $total] = app(BillPayloadBuilder::class)->build($sale, EinvoicingAccount::factory()->make(), 1, 'REF');

        expect((float) $total)->toBe((float) $sale->total)
            ->and(abs((float) $payload['cash_rounding_amount']))->toBeLessThan(1.0);
    });
});

describe('a business that prices with the IVA on top', function () {
    beforeEach(fn () => vatPricing(false));

    it('keeps charging the IVA on top of the price, as before', function () {
        $sale = vatSale([[vatProduct(54000, 19), 1]]);

        expect(vatMoney($sale))->toBe(['net' => 54000.0, 'discount' => 0.0, 'tax' => 10260.0, 'total' => 64260.0])
            ->and($sale->prices_include_vat)->toBeFalse();
    });

    it('keeps the subtotal of the line as the price times the units', function () {
        $sale = vatSale([[vatProduct(54000, 19), 2]]);

        expect((float) $sale->saleProducts()->firstOrFail()->subtotal)->toBe(108000.0);
    });

    it('keeps the ticket as it was', function () {
        $bytes = vatTicket(vatSale([[vatProduct(54000, 19), 1]]));

        expect($bytes)->toContain('Subtotal:')->toContain('Impuesto:')->toContain('64.260')->not->toContain('Base sin IVA');
    });

    it('returns the same as before', function () {
        $product = vatProduct(54000, 19);
        $sale = vatSale([[$product, 1]]);

        $this->actingAs($this->admin)->post(route('sales.returns.store', $sale), ['products' => [['product_id' => $product->id, 'quantity' => 1]]])->assertRedirect();

        expect((float) SaleReturnProduct::firstOrFail()->refund_amount)->toBe(64260.0);
    });
});

describe('changing how the business prices its catalog', function () {
    it('does not touch the sales already made', function () {
        vatPricing(false);
        $product = vatProduct(54000, 19);
        $before = vatSale([[$product, 1]]);

        vatPricing(true);
        $after = vatSale([[$product, 1]]);

        expect(vatMoney($before->fresh()))->toBe(['net' => 54000.0, 'discount' => 0.0, 'tax' => 10260.0, 'total' => 64260.0])
            ->and($before->fresh()->prices_include_vat)->toBeFalse()
            ->and((float) $before->fresh()->saleProducts()->firstOrFail()->subtotal)->toBe(54000.0)
            ->and(vatMoney($after))->toBe(['net' => 45378.15, 'discount' => 0.0, 'tax' => 8621.85, 'total' => 54000.0]);
    });

    it('returns an old sale by the way it was priced, after the business changed', function () {
        vatPricing(false);
        $product = vatProduct(54000, 19);
        $old = vatSale([[$product, 1]]);
        vatPricing(true);

        $this->actingAs($this->admin)->post(route('sales.returns.store', $old), ['products' => [['product_id' => $product->id, 'quantity' => 1]]])->assertRedirect();

        expect((float) SaleReturnProduct::firstOrFail()->refund_amount)->toBe(64260.0);
    });

    it('prints an old sale as it was, after the business changed', function () {
        vatPricing(false);
        $old = vatSale([[vatProduct(54000, 19), 1]]);
        vatPricing(true);

        expect(vatTicket($old))->toContain('Subtotal:')->toContain('64.260');
    });

    it('lets the administrator change it and nobody who cannot edit the business', function () {
        $this->actingAs($this->seller)->post(route('settings.business.update'), ['name' => 'Acme', 'prices_include_vat' => true])->assertForbidden();
        expect($this->settings->fresh()->prices_include_vat)->toBeFalse();

        $this->actingAs($this->admin)->post(route('settings.business.update'), ['name' => 'Acme', 'prices_include_vat' => true])->assertSessionHasNoErrors();
        expect($this->settings->fresh()->prices_include_vat)->toBeTrue();

        $this->actingAs($this->admin)->post(route('settings.business.update'), ['name' => 'Acme', 'prices_include_vat' => false])->assertSessionHasNoErrors();
        expect($this->settings->fresh()->prices_include_vat)->toBeFalse();
    });

    it('is left as it was when a save does not mention it', function () {
        vatPricing(true);

        $this->actingAs($this->admin)->post(route('settings.business.update'), ['name' => 'Acme 2'])->assertSessionHasNoErrors();

        expect($this->settings->fresh()->prices_include_vat)->toBeTrue();
    });

    it('rejects a value that is not a yes or a no', function () {
        $this->actingAs($this->admin)->post(route('settings.business.update'), ['name' => 'Acme', 'prices_include_vat' => 'quizá'])->assertSessionHasErrors('prices_include_vat');
    });

    it('reaches the pages through the shared business', function () {
        vatPricing(true);

        $this->actingAs($this->admin)->get(route('pos.index'))->assertInertia(fn ($page) => $page->where('business.prices_include_vat', true));
    });

    it('treats a business from before the setting as pricing with the IVA on top', function () {
        $other = Tenant::create(['name' => 'Old', 'slug' => 'old', 'status' => 'active']);
        $legacy = app(TenantManager::class)->runAs($other, fn () => BusinessSetting::create(['name' => 'Old', 'currency_symbol' => '$']));

        expect($legacy->fresh()->prices_include_vat)->toBeFalse();
    });
});

describe('credits', function () {
    function vatCredit(string $type, Product $product, int $quantity): CreditSale
    {
        test()->actingAs(test()->admin)->post(route('credits.store'), [
            'type' => $type, 'client_id' => test()->client->id, 'branch_id' => test()->branch->id, 'due_date' => now()->addMonth()->toDateString(),
            'items' => [['product_id' => $product->id, 'quantity' => $quantity, 'unit_price' => (float) $product->sale_price, 'subtotal' => 0]],
        ])->assertSessionHasNoErrors();

        return CreditSale::latest('id')->firstOrFail();
    }

    it('owes the price as written and sells it with the IVA split out of it', function () {
        vatPricing(true);
        $credit = vatCredit('due_date', vatProduct(54000, 19), 2);
        $sale = Sale::firstOrFail();

        expect((float) $credit->total_amount)->toBe(108000.0)->and($credit->prices_include_vat)->toBeTrue()
            ->and(vatMoney($sale))->toBe(['net' => 90756.3, 'discount' => 0.0, 'tax' => 17243.7, 'total' => 108000.0])
            ->and($sale->prices_include_vat)->toBeTrue()
            ->and((float) $sale->saleProducts()->firstOrFail()->subtotal)->toBe(90756.3);
    });

    it('completes a layaway with the way it was priced when it began', function () {
        vatPricing(true);
        $credit = vatCredit('layaway', vatProduct(54000, 19), 1);
        vatPricing(false);

        $this->actingAs($this->admin)->post(route('credits.payments.store', $credit), ['amount' => 54000, 'payment_method' => 'cash'])->assertSessionHasNoErrors();

        expect(vatMoney(Sale::firstOrFail()))->toBe(['net' => 45378.15, 'discount' => 0.0, 'tax' => 8621.85, 'total' => 54000.0])
            ->and($credit->fresh()->status)->toBe('completed');
    });

    it('does not change a credit of a business that prices with the IVA on top', function () {
        vatPricing(false);
        $credit = vatCredit('due_date', vatProduct(54000, 19), 1);

        expect((float) $credit->total_amount)->toBe(54000.0)->and($credit->prices_include_vat)->toBeFalse()
            ->and(vatMoney(Sale::firstOrFail()))->toBe(['net' => 54000.0, 'discount' => 0.0, 'tax' => 10260.0, 'total' => 64260.0]);
    });
});

describe('a business that is created now', function () {
    it('prices with the IVA included from the start', function () {
        $tenant = app(TenantProvisioner::class)->create([
            'business_name' => 'Nuevo', 'admin_name' => 'Ana', 'admin_email' => 'ana@nuevo.test', 'admin_password' => 'secret-pass-123',
        ]);

        expect(app(TenantManager::class)->runAs($tenant, fn () => BusinessSetting::getSettings()->prices_include_vat))->toBeTrue();
    });

    it('leaves the businesses that already existed pricing with the IVA on top once the migration ran', function () {
        $migration = require base_path('database/migrations/2026_12_28_100000_add_prices_include_vat_to_sales_settings.php');

        $migration->up();

        expect($this->settings->fresh()->prices_include_vat)->toBeFalse()
            ->and(Schema::hasColumn('sales', 'prices_include_vat'))->toBeTrue()
            ->and(Schema::hasColumn('credit_sales', 'prices_include_vat'))->toBeTrue();
    });

    it('can be migrated twice without harm', function () {
        $migration = require base_path('database/migrations/2026_12_28_100000_add_prices_include_vat_to_sales_settings.php');

        $migration->up();
        $migration->up();

        expect(Schema::hasColumn('business_settings', 'prices_include_vat'))->toBeTrue();
    });
});

describe('SalePricingService', function () {
    it('reads the way of pricing from the business of the request', function () {
        vatPricing(true);
        expect(app(SalePricingService::class)->pricesIncludeVat())->toBeTrue();

        vatPricing(false);
        expect(app(SalePricingService::class)->pricesIncludeVat())->toBeFalse();
    });

    it('works out the same figures as VatMath for a line', function () {
        $product = vatProduct(54000, 19);
        $lines = [['id' => $product->id, 'quantity' => 3, 'price' => 54000.0, 'subtotal' => 136134.45]];

        $totals = app(SalePricingService::class)->totals($lines, 'none', 0, true);
        $split = VatMath::split(16_200_000, 19);

        expect($totals['net'])->toBe($split['base_cents'] / 100)->and($totals['tax'])->toBe($split['tax_cents'] / 100)->and($totals['total'])->toBe(162000.0);
    });
});

describe('the figures the screen shows', function () {
    it('are the ones of the server, case by case (the same table is checked in resources/js/lib/__tests__/sale-totals.test.ts)', function (array $lines, string $type, float $value, float $net, float $tax, float $discount, float $total) {
        $priced = array_map(function (array $line): array {
            $product = vatProduct($line[0], $line[2]);

            return ['id' => $product->id, 'quantity' => $line[1], 'price' => (float) $line[0], 'subtotal' => 0.0];
        }, $lines);

        $totals = app(SalePricingService::class)->totals($priced, $type, $value, true);

        expect([$totals['net'], $totals['tax'], $totals['discount_amount'], $totals['total']])->toEqual([$net, $tax, $discount, $total]);
    })->with([
        'one product' => [[[54000, 1, 19]], 'none', 0.0, 45378.15, 8621.85, 0.0, 54000.0],
        'ten percent' => [[[54000, 1, 19]], 'percentage', 10.0, 45378.15, 7759.66, 4537.81, 48600.0],
        'mixed rates, percentage' => [[[2000, 3, 19], [540, 2, 0], [1333, 7, 5]], 'percentage', 7.5, 15008.69, 1297.12, 1125.81, 15180.0],
        'mixed rates, fixed' => [[[2000, 3, 19], [540, 2, 0], [1333, 7, 5]], 'fixed', 777.0, 15008.69, 1335.93, 710.62, 15634.0],
        'a third off' => [[[9999, 7, 19], [2500, 3, 5]], 'percentage', 33.33, 65960.51, 7688.78, 21984.29, 51665.0],
        'pesos of a peso' => [[[1, 3, 19]], 'none', 0.0, 2.52, 0.48, 0.0, 3.0],
        'a large sale' => [[[1234567, 2, 19], [3, 1, 0]], 'fixed', 100000.0, 2074905.52, 378265.11, 84033.63, 2369137.0],
        'nothing taxed' => [[[1500, 4, 0]], 'percentage', 12.5, 6000.0, 0.0, 750.0, 5250.0],
    ]);
});

describe('a quote with a discount somebody else gave', function () {
    it('can be charged by a seller at the same value while the business prices with the IVA included', function () {
        vatPricing(true);
        $product = vatProduct(54000, 19);
        $quote = vatNewQuote($product);
        $body = [
            'net' => 0, 'total' => 0, 'amount_paid' => 48600, 'change_amount' => 0, 'payment_method' => 'cash', 'discount_type' => 'percentage', 'discount_value' => 10,
            'products' => [['id' => $product->id, 'quantity' => 1, 'price' => 54000, 'subtotal' => 0]],
        ];
        $this->actingAs($this->admin)->patch(route('sales.pending.update', $quote), $body)->assertSessionHasNoErrors();

        $this->actingAs($this->seller)->post(route('sales.complete', $quote), $body)->assertSessionHasNoErrors();

        expect((float) $quote->fresh()->total)->toBe(48600.0)->and($quote->fresh()->status)->toBe('completed');
    });

    it('is refused to a seller when it is worth more than when it was saved', function () {
        vatPricing(true);
        $product = vatProduct(54000, 19);
        $quote = vatNewQuote($product);
        $this->actingAs($this->admin)->patch(route('sales.pending.update', $quote), [
            'net' => 0, 'total' => 0, 'discount_type' => 'percentage', 'discount_value' => 30,
            'products' => [['id' => $product->id, 'quantity' => 1, 'price' => 54000, 'subtotal' => 0]],
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->seller)->post(route('sales.complete', $quote), [
            'amount_paid' => 999999, 'change_amount' => 0, 'payment_method' => 'cash', 'net' => 0, 'total' => 0, 'discount_type' => 'percentage', 'discount_value' => 30,
            'products' => [['id' => $product->id, 'quantity' => 2, 'price' => 54000, 'subtotal' => 0]],
        ])->assertSessionHasErrors('discount_value');
    });
});

describe('the ticket on paper says what the ticket on screen says', function () {
    function vatDiscountedSale(): Sale
    {
        return vatSale([[vatProduct(11900, 19), 1], [vatProduct(5000, 0), 2]], 'fixed', 1000);
    }

    it('prints each line for what it costs and then the saving, the base and the IVA, in both widths', function (int $width) {
        vatPricing(true);
        $sale = vatDiscountedSale();

        $bytes = (string) base64_decode((string) test()->actingAs(test()->admin)->getJson(route('print.receipt', [$sale, 'width' => $width]))->assertOk()->json('data'), true);

        expect($sale->total)->toEqual(20900)
            ->and($bytes)->toContain('11.900')->toContain('10.000')
            ->toContain('Descuento:')->toContain('1.000')
            ->toContain('Base sin IVA:')->toContain((string) number_format((float) $sale->total - (float) $sale->tax, 0, ',', '.'))
            ->toContain('IVA incluido:')->toContain('TOTAL:')->toContain('20.900')
            ->not->toContain('Subtotal:')->not->toContain('Impuesto:');
    })->with([58, 80]);

    it('lets the lines add up to the total, with the saving, when the tax is not shown', function (int $width) {
        vatPricing(true);
        $this->settings->refresh()->update(['ticket_config' => ['show_tax' => false]]);
        $sale = vatDiscountedSale();

        $bytes = (string) base64_decode((string) test()->actingAs(test()->admin)->getJson(route('print.receipt', [$sale, 'width' => $width]))->assertOk()->json('data'), true);

        expect($bytes)->toContain('11.900')->toContain('10.000')->toContain('Descuento:')->toContain('1.000')->toContain('20.900')
            ->not->toContain('Base sin IVA')->not->toContain('IVA incluido')->not->toContain('Subtotal:');
    })->with([58, 80]);

    it('keeps the ticket of a business that prices with the IVA on top as it was', function (int $width) {
        vatPricing(false);
        $sale = vatDiscountedSale();

        $bytes = (string) base64_decode((string) test()->actingAs(test()->admin)->getJson(route('print.receipt', [$sale, 'width' => $width]))->assertOk()->json('data'), true);

        expect($bytes)->toContain('Subtotal:')->toContain('Impuesto:')->toContain('Descuento:')->not->toContain('Base sin IVA');
    })->with([58, 80]);
});

describe('a quote keeps the way it was priced', function () {
    function vatQuote(Product $product, int $quantity = 1, string $type = 'none', float $value = 0): Sale
    {
        $quote = vatNewQuote($product);
        test()->actingAs(test()->admin)->patch(route('sales.pending.update', $quote), [
            'net' => 0, 'total' => 0, 'discount_type' => $type, 'discount_value' => $value,
            'products' => [['id' => $product->id, 'quantity' => $quantity, 'price' => (float) $product->sale_price, 'subtotal' => 0]],
        ])->assertSessionHasNoErrors();

        return $quote->fresh();
    }

    function vatCharge(Sale $quote, Product $product, User $by, int $quantity = 1, string $type = 'none', float $value = 0): void
    {
        test()->actingAs($by)->post(route('sales.complete', $quote), [
            'net' => 0, 'total' => 0, 'amount_paid' => 999_999_999, 'change_amount' => 0, 'payment_method' => 'cash', 'discount_type' => $type, 'discount_value' => $value,
            'products' => [['id' => $product->id, 'quantity' => $quantity, 'price' => (float) $product->sale_price, 'subtotal' => 0]],
        ])->assertSessionHasNoErrors();
    }

    it('charges what was quoted with the IVA on top after the business moved to the IVA included', function () {
        vatPricing(false);
        $product = vatProduct(54000, 19);
        $quote = vatQuote($product);
        expect((float) $quote->total)->toBe(64260.0);

        vatPricing(true);
        vatCharge($quote, $product, $this->admin);

        expect(vatMoney($quote->fresh()))->toBe(['net' => 54000.0, 'discount' => 0.0, 'tax' => 10260.0, 'total' => 64260.0])
            ->and($quote->fresh()->prices_include_vat)->toBeFalse()
            ->and((float) $quote->fresh()->saleProducts()->firstOrFail()->subtotal)->toBe(54000.0);
    });

    it('charges what was quoted with the IVA included after the business moved to the IVA on top', function () {
        vatPricing(true);
        $product = vatProduct(54000, 19);
        $quote = vatQuote($product);

        vatPricing(false);
        vatCharge($quote, $product, $this->admin);

        expect(vatMoney($quote->fresh()))->toBe(['net' => 45378.15, 'discount' => 0.0, 'tax' => 8621.85, 'total' => 54000.0])
            ->and($quote->fresh()->prices_include_vat)->toBeTrue();
    });

    it('edits a quote in the way it was saved', function () {
        vatPricing(false);
        $product = vatProduct(54000, 19);
        $quote = vatQuote($product);

        vatPricing(true);
        $edited = vatQuote($product, 2);
        $this->actingAs($this->admin)->patch(route('sales.pending.update', $quote), [
            'net' => 0, 'total' => 0, 'discount_type' => 'none', 'discount_value' => 0,
            'products' => [['id' => $product->id, 'quantity' => 2, 'price' => 54000, 'subtotal' => 0]],
        ])->assertSessionHasNoErrors();

        expect(vatMoney($quote->fresh()))->toBe(['net' => 108000.0, 'discount' => 0.0, 'tax' => 20520.0, 'total' => 128520.0])
            ->and($quote->fresh()->prices_include_vat)->toBeFalse()
            ->and($edited->prices_include_vat)->toBeTrue();
    });

    it('measures the cap and the exemption of the discount on the same base it charges', function () {
        vatPricing(false);
        $product = vatProduct(54000, 19);
        $quote = vatQuote($product, 1, 'percentage', 10);

        vatPricing(true);
        vatCharge($quote, $product, $this->seller, 1, 'percentage', 10);

        expect((float) $quote->fresh()->total)->toBe(57834.0)->and($quote->fresh()->status)->toBe('completed');
    });
});

describe('changing how the business prices', function () {
    it('asks for an explicit confirmation when the business already sold, and does not change without it', function () {
        vatSale([[vatProduct(54000, 19), 1]]);

        $this->actingAs($this->admin)->post(route('settings.business.update'), ['name' => 'Acme', 'prices_include_vat' => true])->assertSessionHasErrors('prices_include_vat');
        expect($this->settings->fresh()->prices_include_vat)->toBeFalse();

        $this->actingAs($this->admin)->post(route('settings.business.update'), ['name' => 'Acme', 'prices_include_vat' => true, 'confirm_price_mode_change' => false])->assertSessionHasErrors('prices_include_vat');
        expect($this->settings->fresh()->prices_include_vat)->toBeFalse();

        $this->actingAs($this->admin)->post(route('settings.business.update'), ['name' => 'Acme', 'prices_include_vat' => true, 'confirm_price_mode_change' => true])->assertSessionHasNoErrors();
        expect($this->settings->fresh()->prices_include_vat)->toBeTrue();
    });

    it('needs no confirmation to repeat the value it already has, nor when nothing was sold', function () {
        $this->actingAs($this->admin)->post(route('settings.business.update'), ['name' => 'Acme', 'prices_include_vat' => false])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post(route('settings.business.update'), ['name' => 'Acme', 'prices_include_vat' => true])->assertSessionHasNoErrors();

        expect($this->settings->fresh()->prices_include_vat)->toBeTrue()
            ->and(BusinessSettingChange::count())->toBe(1);
    });

    it('logs who changed it, when and from what to what, and shows it on the page', function () {
        vatSale([[vatProduct(54000, 19), 1]]);

        $this->actingAs($this->admin)->post(route('settings.business.update'), ['name' => 'Acme', 'prices_include_vat' => true, 'confirm_price_mode_change' => true]);
        $this->actingAs($this->admin)->post(route('settings.business.update'), ['name' => 'Acme', 'prices_include_vat' => false, 'confirm_price_mode_change' => true]);
        $this->actingAs($this->admin)->post(route('settings.business.update'), ['name' => 'Otro nombre', 'prices_include_vat' => false]);

        $changes = BusinessSettingChange::orderBy('id')->get();

        expect($changes)->toHaveCount(2)
            ->and([$changes[0]->user_id, $changes[0]->old_value, $changes[0]->new_value, $changes[0]->field])->toBe([$this->admin->id, '0', '1', 'prices_include_vat'])
            ->and([$changes[1]->old_value, $changes[1]->new_value])->toBe(['1', '0']);

        $this->actingAs($this->admin)->get(route('settings.business'))
            ->assertInertia(fn ($page) => $page->has('priceModeChanges', 2)->where('priceModeChanges.0.to_included', false)->where('priceModeChanges.0.user', $this->admin->name));
    });

    it('does not log a save that leaves it as it was', function () {
        $this->actingAs($this->admin)->post(route('settings.business.update'), ['name' => 'Acme', 'prices_include_vat' => false]);

        expect(BusinessSettingChange::count())->toBe(0);
    });
});

describe('the electronic invoice of a price with the IVA included', function () {
    it('is worth the net of the sale to the cent, line by line, however many units there are', function () {
        vatPricing(true);
        $sale = vatSale([[vatProduct(9999, 19), 300], [vatProduct(1234, 5), 77], [vatProduct(333, 0), 9], [vatProduct(10001, 19), 13]]);

        ['payload' => $payload] = app(BillPayloadBuilder::class)->build($sale, EinvoicingAccount::factory()->make(), 1, 'REF');

        $baseCents = 0;
        foreach ($payload['items'] as $item) {
            $baseCents += (int) round(((float) $item['price'] * (float) $item['quantity'] - (float) ($item['discount_amount'] ?? 0)) * 100);
        }

        expect($baseCents)->toBe((int) round((float) $sale->net * 100))
            ->and(abs((float) $payload['cash_rounding_amount']))->toBeLessThan(0.1);
    });

    it('keeps the credit within its tolerance with many units', function () {
        vatPricing(true);
        $credit = vatCredit('due_date', vatProduct(9999, 19), 300);

        ['payload' => $payload] = app(BillPayloadBuilder::class)->build(Sale::firstOrFail(), EinvoicingAccount::factory()->make(), 1, 'REF');

        expect((float) $credit->total_amount)->toBe(2999700.0)->and($payload['payment_details'][0]['amount'])->toBe('2999700.00');
    });
});

describe('a credit sold at once with the IVA included', function () {
    it('adds up to the cent, net + IVA = total, with several lines', function () {
        vatPricing(true);
        $products = [vatProduct(9999, 19), vatProduct(1234, 5), vatProduct(333, 0), vatProduct(10001, 19)];
        $this->actingAs($this->admin)->post(route('credits.store'), [
            'type' => 'installments', 'client_id' => $this->client->id, 'branch_id' => $this->branch->id, 'installments_count' => 2, 'due_date' => now()->addMonth()->toDateString(),
            'items' => array_map(fn (Product $product, int $quantity) => ['product_id' => $product->id, 'quantity' => $quantity, 'unit_price' => (float) $product->sale_price, 'subtotal' => 0], $products, [3, 7, 11, 13]),
        ])->assertSessionHasNoErrors();
        $sale = Sale::firstOrFail();

        expect((int) round((float) $sale->net * 100) + (int) round((float) $sale->tax * 100))->toBe((int) round((float) $sale->total * 100))
            ->and((float) $sale->total)->toBe((float) CreditSale::firstOrFail()->total_amount)
            ->and(round((float) $sale->saleProducts->sum('subtotal'), 2))->toBe((float) $sale->net);
    });
});

describe('what a business starts with', function () {
    it('is the IVA included only for the businesses the provisioner creates', function () {
        $provisioned = app(TenantProvisioner::class)->create(['business_name' => 'Nuevo', 'admin_name' => 'Ana', 'admin_email' => 'ana2@nuevo.test', 'admin_password' => 'secret-pass-123']);

        expect(app(TenantManager::class)->runAs($provisioned, fn () => BusinessSetting::getSettings()->prices_include_vat))->toBeTrue()
            ->and(BusinessSetting::defaultsForNewTenant())->toBe(['currency_symbol' => '$', 'prices_include_vat' => true]);
    });

    it('keeps the IVA on top for a business that had no settings row and gets one lazily, sold or not', function () {
        $lazy = Tenant::create(['name' => 'Perezoso', 'slug' => 'perezoso', 'status' => 'active']);
        $old = Tenant::create(['name' => 'Viejo', 'slug' => 'viejo', 'status' => 'active']);
        app(TenantManager::class)->runAs($old, fn () => Sale::factory()->create(['branch_id' => Branch::factory()->create()->id, 'client_id' => Client::factory()->create()->id, 'seller_id' => User::factory()->create()->id]));

        expect(app(TenantManager::class)->runAs($lazy, fn () => BusinessSetting::getSettings()->prices_include_vat))->toBeFalse()
            ->and(app(TenantManager::class)->runAs($old, fn () => BusinessSetting::getSettings()->prices_include_vat))->toBeFalse();
    });

    it('decides nothing and creates nothing from the console or the super admin, without a business', function () {
        app(TenantManager::class)->forget();
        $before = BusinessSetting::withoutGlobalScopes()->count();

        $settings = BusinessSetting::getSettings();

        expect((bool) $settings->prices_include_vat)->toBeFalse()
            ->and(BusinessSetting::withoutGlobalScopes()->count())->toBe($before);
    });

    it('does not touch a business whose settings already exist', function () {
        expect($this->settings->fresh()->prices_include_vat)->toBeFalse()
            ->and(BusinessSetting::getSettings()->prices_include_vat)->toBeFalse();
    });
});

describe('the return of an old sale that stored no refund', function () {
    it('is worked out like a new one, with the discount, in a sale priced with the IVA included', function () {
        vatPricing(true);
        $product = vatProduct(54000, 19);
        $other = vatProduct(1234, 5);
        $sale = vatSale([[$product, 3], [$other, 2]], 'percentage', 7.5);
        $this->actingAs($this->admin)->post(route('sales.returns.store', $sale), ['products' => [['product_id' => $product->id, 'quantity' => 1]]])->assertRedirect();
        $this->actingAs($this->admin)->post(route('sales.returns.store', $sale), ['products' => [['product_id' => $product->id, 'quantity' => 2], ['product_id' => $other->id, 'quantity' => 1]]])->assertRedirect();
        $returns = $sale->saleReturns()->orderBy('id')->get();
        $stored = SaleReturnProduct::orderBy('id')->get()->map(fn ($line) => (float) $line->refund_amount)->all();
        SaleReturnProduct::query()->update(['refund_amount' => null]);

        $second = app(App\Services\SaleRefunds::class)->refundsOfStoredReturns($sale->fresh())[$returns[1]->id];
        $bytes = (string) base64_decode((string) $this->actingAs($this->admin)->getJson(route('print.return-receipt', $returns[1]))->assertOk()->json('data'), true);

        expect((float) $second[$product->id])->toBe($stored[1])->and((float) $second[$other->id])->toBe($stored[2])
            ->and($bytes)->toContain(number_format($stored[1] + $stored[2], 0, ',', '.'));

        $this->actingAs($this->admin)->get(route('sales.show', $sale))
            ->assertInertia(fn ($page) => $page->where('sale.saleReturns.1.products.0.pivot.refund_amount', fn ($amount) => (float) $amount === $stored[1]));
    });
});

describe('the reports of a business that changed how it prices', function () {
    it('add up by product and by category to the net of the sales, with both ways of pricing in the same period', function () {
        $product = vatProduct(54000, 19);
        $cheap = vatProduct(1234, 5);
        $free = vatProduct(500, 0);
        vatPricing(false);
        vatSale([[$product, 2], [$cheap, 3]], 'percentage', 5);
        vatPricing(true);
        vatSale([[$product, 1], [$cheap, 7], [$free, 4]], 'fixed', 900);
        vatSale([[$free, 3]]);

        $filters = ['date_from' => now('America/Bogota')->toDateString(), 'date_to' => now('America/Bogota')->toDateString(), 'branch_id' => null, 'seller_id' => null, 'category_id' => null, 'status' => 'completed', 'tenant_id' => $this->tenant->id];
        $service = app(App\Services\ReportQueryService::class);

        $net = $service->getSalesSummary($filters)['current']['net_amount'];

        expect(round((float) $service->getTopProducts($filters, 50)->sum('total_amount'), 2))->toBe(round($net, 2))
            ->and(round((float) $service->getProductsByCategory($filters)->sum('total_amount'), 2))->toBe(round($net, 2))
            ->and(round((float) $service->getProductsPerformance($filters)->sum('sold_amount'), 2))->toBe(round($net, 2));
    });
});

describe('a return that happened before the refund was stored', function () {
    it('keeps the figure it gave back at the time, in a sale with the IVA on top and a discount', function () {
        vatPricing(false);
        $product = vatProduct(54000, 19);
        $sale = vatSale([[$product, 2]], 'percentage', 10);
        $this->actingAs($this->admin)->post(route('sales.returns.store', $sale), ['products' => [['product_id' => $product->id, 'quantity' => 1]]])->assertRedirect();
        $return = $sale->saleReturns()->firstOrFail();
        SaleReturnProduct::query()->update(['refund_amount' => null]);
        vatPricing(true);

        $bytes = (string) base64_decode((string) $this->actingAs($this->admin)->getJson(route('print.return-receipt', $return))->assertOk()->json('data'), true);

        expect($bytes)->toContain('64.260')->not->toContain('57.834');

        $this->actingAs($this->admin)->get(route('sales.show', $sale))
            ->assertInertia(fn ($page) => $page->where('sale.saleReturns.0.products.0.pivot.refund_amount', fn ($amount) => abs((float) $amount - 64260.0) < 0.001));
    });

    it('works the returns of a sale out in one pass, not one query per return', function () {
        vatPricing(true);
        $product = vatProduct(54000, 19);
        $sale = vatSale([[$product, 4]]);
        foreach ([1, 2] as $units) {
            $this->actingAs($this->admin)->post(route('sales.returns.store', $sale), ['products' => [['product_id' => $product->id, 'quantity' => $units]]])->assertRedirect();
        }
        SaleReturnProduct::query()->update(['refund_amount' => null]);
        $admin = $this->admin;

        DB::enableQueryLog();
        $this->actingAs($admin)->get(route('sales.show', $sale))->assertOk();
        $withThree = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'sale_return'))->count();
        DB::disableQueryLog();

        expect($withThree)->toBeLessThanOrEqual(4);
    });
});

describe('the credit note of a price with the IVA included', function () {
    it('keeps the unit price of the invoice it corrects and closes to the cent with what goes back', function () {
        vatPricing(true);
        $sale = vatSale([[vatProduct(100, 19), 3]]);
        $account = EinvoicingAccount::factory()->make();
        $builder = app(BillPayloadBuilder::class);

        $invoice = $builder->build($sale, $account, 1, 'REF')['payload']['items'][0];
        $note = $builder->buildCreditNote($sale, $account, 1, 'NC', 'SETP1', 1, [$sale->saleProducts()->firstOrFail()->product_id => 1], 10000, 'Devolución')['payload']['items'][0];

        expect($invoice['price'])->toBe('84.04')
            ->and($note['price'])->toBe('84.04')
            ->and($note['discount_amount'])->toBe('0.01')
            ->and(round((float) $note['price'] * (float) $note['quantity'] - (float) $note['discount_amount'], 2))->toBe(84.03);
    });
});
