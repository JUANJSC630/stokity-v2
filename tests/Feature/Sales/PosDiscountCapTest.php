<?php

use App\Authorization\DefaultRoleProvisioner;
use App\Authorization\PermissionCatalog;
use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\Category;
use App\Models\Client;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantManager;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * What a user may discount in the POS: Vendedor up to 10%, Encargado up to 30%, Administrador without a cap, and no
 * sale of a fixed-price product ever ends at $0. Every route of the POS that takes a discount is covered: charging,
 * saving a quote, editing a quote and charging a quote.
 */
beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->tenant = Tenant::create(['name' => 'Acme', 'slug' => 'acme', 'status' => 'active']);
    app(DefaultRoleProvisioner::class)->seedFor($this->tenant);
    app(TenantManager::class)->set($this->tenant);

    $this->branch = Branch::factory()->create();
    $this->client = Client::factory()->create();
    BusinessSetting::factory()->create(['require_cash_session' => false]);
    PaymentMethod::factory()->create(['code' => 'cash', 'name' => 'Efectivo', 'is_active' => true]);
    $category = Category::factory()->create();

    $this->product = Product::factory()->create([
        'branch_id' => $this->branch->id, 'category_id' => $category->id,
        'sale_price' => 10000, 'purchase_price' => 5000, 'stock' => 50, 'tax' => 0,
        'status' => true, 'type' => 'producto', 'variable_price' => false,
    ]);

    $this->vendedor = capUser(DefaultRoleProvisioner::VENDEDOR);
    $this->encargado = capUser(DefaultRoleProvisioner::ENCARGADO);
    $this->administrador = capUser(DefaultRoleProvisioner::ADMINISTRADOR);
});

afterEach(fn () => app(TenantManager::class)->forget());

/**
 * @param  string|list<string>  $role  a default role name, or the permissions of a custom role
 */
function capUser(string|array $role): User
{
    $user = User::factory()->create(['role' => 'vendedor', 'branch_id' => test()->branch->id, 'status' => true]);

    if (is_array($role)) {
        $custom = Role::findOrCreate('Custom '.uniqid(), 'web');
        $custom->forceFill(['data_scope' => 'branch', 'is_system' => false, 'is_default' => false])->save();
        $role = $custom->syncPermissions(PermissionCatalog::expandWithDependencies($role));
    }

    return $user->assignRole($role);
}

/**
 * @param  list<array{id: int, quantity: int, price: float|int, subtotal: float|int}>|null  $lines
 * @return array<string, mixed>
 */
function capSale(string $type = 'none', float|string $value = 0, array $overrides = [], ?array $lines = null): array
{
    $lines ??= [['id' => test()->product->id, 'quantity' => 2, 'price' => 10000, 'subtotal' => 20000]];

    return array_merge([
        'source' => 'pos', 'branch_id' => test()->branch->id, 'client_id' => test()->client->id,
        'seller_id' => test()->vendedor->id, 'net' => 20000, 'total' => 20000, 'amount_paid' => 20000, 'change_amount' => 0,
        'payment_method' => 'cash', 'status' => 'completed', 'date' => now()->format('Y-m-d\TH:i'),
        'discount_type' => $type, 'discount_value' => $value, 'products' => $lines,
    ], $overrides);
}

function capSalesCount(): int
{
    return Sale::query()->count();
}

describe('the cap of each role when charging', function () {
    it('lets each role discount up to its cap and no more', function (string $actor, float $percent, bool $allowed) {
        $response = $this->actingAs($this->{$actor})->post(route('sales.store'), capSale('percentage', $percent));

        if ($allowed) {
            $response->assertSessionHasNoErrors();
            expect(capSalesCount())->toBe(1)
                ->and((float) Sale::firstOrFail()->total)->toBe(round(20000 * (1 - $percent / 100)));
        } else {
            $response->assertSessionHasErrors('discount_value');
            expect(capSalesCount())->toBe(0)
                ->and($this->product->fresh()->stock)->toBe(50);
        }
    })->with([
        'vendedor 10' => ['vendedor', 10, true],
        'vendedor 10.01' => ['vendedor', 10.01, false],
        'vendedor 11' => ['vendedor', 11, false],
        'vendedor 50' => ['vendedor', 50, false],
        'encargado 10' => ['encargado', 10, true],
        'encargado 30' => ['encargado', 30, true],
        'encargado 31' => ['encargado', 31, false],
        'administrador 31' => ['administrador', 31, true],
        'administrador 99' => ['administrador', 99, true],
    ]);

    it('caps a fixed discount by the share of the sale it takes off', function (string $actor, float $amount, bool $allowed) {
        $response = $this->actingAs($this->{$actor})->post(route('sales.store'), capSale('fixed', $amount));

        $allowed ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors('discount_value');
        expect(capSalesCount())->toBe($allowed ? 1 : 0);
    })->with([
        'vendedor 2.000 is 10%' => ['vendedor', 2000, true],
        'vendedor 2.001' => ['vendedor', 2001, false],
        'encargado 6.000 is 30%' => ['encargado', 6000, true],
        'encargado 6.001' => ['encargado', 6001, false],
        'administrador 19.999' => ['administrador', 19999, true],
    ]);

    it('says in Spanish what the cap is and how to go past it', function () {
        $response = $this->actingAs($this->vendedor)->post(route('sales.store'), capSale('percentage', 25));
        $message = session('errors')->first('discount_value');

        $response->assertSessionHasErrors('discount_value');
        expect($message)->toContain('Tu rol permite descuentos de hasta 10%')->and($message)->toContain('alguien con un tope más alto');

        $this->actingAs($this->vendedor)->post(route('sales.store'), capSale('fixed', 5000));
        expect(session('errors')->first('discount_value'))->toContain('hasta 10% ($2.000 en esta venta)');

        $this->actingAs($this->encargado)->post(route('sales.store'), capSale('percentage', 45));
        expect(session('errors')->first('discount_value'))->toContain('hasta 30%');
    });

    it('measures the cap on the sale with its IVA', function () {
        $taxed = Product::factory()->create([
            'branch_id' => $this->branch->id, 'sale_price' => 10000, 'stock' => 5, 'tax' => 19, 'status' => true, 'type' => 'producto', 'variable_price' => false,
        ]);
        $line = [['id' => $taxed->id, 'quantity' => 1, 'price' => 10000, 'subtotal' => 10000]];

        $this->actingAs($this->vendedor)->post(route('sales.store'), capSale('fixed', 1190, lines: $line))->assertSessionHasNoErrors();
        $this->actingAs($this->vendedor)->post(route('sales.store'), capSale('fixed', 1191, lines: $line))->assertSessionHasErrors('discount_value');
        expect(capSalesCount())->toBe(1);
    });

    it('treats a custom role with only "pos.apply_discount" as a base role', function () {
        $custom = capUser(['pos.apply_discount']);

        $this->actingAs($custom)->post(route('sales.store'), capSale('percentage', 10))->assertSessionHasNoErrors();
        $this->actingAs($custom)->post(route('sales.store'), capSale('percentage', 11))->assertSessionHasErrors('discount_value');
        expect(capSalesCount())->toBe(1);
    });

    it('lets a custom role take the steps it is given', function () {
        $extended = capUser(['pos.discount_extended']);
        $unlimited = capUser(['pos.discount_unlimited']);

        $this->actingAs($extended)->post(route('sales.store'), capSale('percentage', 30))->assertSessionHasNoErrors();
        $this->actingAs($extended)->post(route('sales.store'), capSale('percentage', 31))->assertSessionHasErrors('discount_value');
        $this->actingAs($unlimited)->post(route('sales.store'), capSale('percentage', 80))->assertSessionHasNoErrors();
        expect(capSalesCount())->toBe(2);
    });

    it('refuses any discount to a role without the permission, with a clear message and no sale', function () {
        $without = capUser(['pos.access']);

        $this->actingAs($without)->post(route('sales.store'), capSale('percentage', 5))->assertSessionHasErrors('discount_type');
        expect(session('errors')->first('discount_type'))->toBe('No tienes permiso para aplicar descuentos.')
            ->and(capSalesCount())->toBe(0);

        $this->actingAs($without)->post(route('sales.store'), capSale())->assertSessionHasNoErrors();
        expect(capSalesCount())->toBe(1);
    });

    it('answers 403, not an error page, to a role that cannot sell at all', function () {
        $cannotSell = capUser(['products.view']);

        $this->actingAs($cannotSell)->post(route('sales.store'), capSale('percentage', 5))->assertForbidden();
        expect(capSalesCount())->toBe(0);
    });

    it('never answers 500 to strange discounts', function (string $type, float|string $value) {
        $response = $this->actingAs($this->administrador)->post(route('sales.store'), capSale($type, $value));

        expect($response->getStatusCode())->toBeLessThan(500)
            ->and(capSalesCount())->toBe(0);
    })->with([
        'text' => ['percentage', 'abc'],
        'negative' => ['percentage', -5],
        'huge fixed' => ['fixed', 1.0e15],
        'huge percentage' => ['percentage', 1.0e15],
        'unknown type' => ['bogus', 10],
        'a hundred and a bit' => ['percentage', 100.01],
    ]);
});

describe('what a discount may never do', function () {
    it('refuses a fixed discount above the sale, whoever gives it', function (string $actor) {
        $this->actingAs($this->{$actor})->post(route('sales.store'), capSale('fixed', 5000000))->assertSessionHasErrors('discount_value');

        expect(capSalesCount())->toBe(0);
    })->with(['vendedor', 'encargado', 'administrador']);

    it('says the fixed discount is above the sale to someone who has no cap', function () {
        $this->actingAs($this->administrador)->post(route('sales.store'), capSale('fixed', 25000));

        expect(session('errors')->first('discount_value'))->toBe('El descuento ($25.000) no puede ser mayor al total de la venta ($20.000).');
    });

    it('refuses a discount that leaves the sale at $0, even to the administrator', function (string $type, float $value) {
        $this->actingAs($this->administrador)->post(route('sales.store'), capSale($type, $value))->assertSessionHasErrors('discount_value');

        expect(session('errors')->first('discount_value'))->toContain('deja la venta en $0')
            ->and(capSalesCount())->toBe(0)
            ->and($this->product->fresh()->stock)->toBe(50);
    })->with([
        '100%' => ['percentage', 100],
        'all of it in pesos' => ['fixed', 20000],
        'a rounding away from nothing' => ['percentage', 99.999],
    ]);

    it('keeps refusing a percentage above 100', function () {
        $this->actingAs($this->administrador)->post(route('sales.store'), capSale('percentage', 150))->assertSessionHasErrors('discount_value');

        expect(session('errors')->first('discount_value'))->toBe('El descuento no puede ser mayor al 100%.');
    });

    it('does not sell a product with no price, and says which one', function () {
        $free = Product::factory()->create([
            'branch_id' => $this->branch->id, 'sale_price' => 0, 'stock' => 5, 'tax' => 0, 'status' => true, 'type' => 'producto', 'variable_price' => false, 'name' => 'Gasa sin precio',
        ]);
        $line = [['id' => $free->id, 'quantity' => 1, 'price' => 0, 'subtotal' => 0]];

        $this->actingAs($this->administrador)->post(route('sales.store'), capSale(lines: $line))->assertSessionHasErrors('products.0.price');

        expect(session('errors')->first('products.0.price'))->toContain('Gasa sin precio no tiene precio de venta')
            ->and(capSalesCount())->toBe(0)
            ->and($free->fresh()->stock)->toBe(5);
    });

    it('does not sell a product with no price inside a bigger sale', function () {
        $free = Product::factory()->create([
            'branch_id' => $this->branch->id, 'sale_price' => 0, 'stock' => 5, 'tax' => 0, 'status' => true, 'type' => 'producto', 'variable_price' => false,
        ]);
        $lines = [
            ['id' => $this->product->id, 'quantity' => 1, 'price' => 10000, 'subtotal' => 10000],
            ['id' => $free->id, 'quantity' => 1, 'price' => 0, 'subtotal' => 0],
        ];

        $this->actingAs($this->vendedor)->post(route('sales.store'), capSale(lines: $lines))->assertSessionHasErrors('products.1.price');
        expect(capSalesCount())->toBe(0);
    });

    it('sells a variable-price service at what the seller types, but never for $0', function () {
        $service = Product::factory()->create([
            'branch_id' => $this->branch->id, 'sale_price' => 0, 'stock' => 0, 'tax' => 0, 'status' => true, 'type' => 'servicio', 'variable_price' => true,
        ]);
        $line = fn (float $price) => [['id' => $service->id, 'quantity' => 1, 'price' => $price, 'subtotal' => $price]];

        $this->actingAs($this->administrador)->post(route('sales.store'), capSale(lines: $line(15000)))->assertSessionHasNoErrors();
        expect(capSalesCount())->toBe(1);

        $this->actingAs($this->administrador)->post(route('sales.store'), capSale(lines: $line(0)))->assertSessionHasErrors('products');
        expect(session('errors')->first('products'))->toContain('La venta no puede quedar en $0')->and(capSalesCount())->toBe(1);

        $this->actingAs($this->administrador)->post(route('sales.store'), capSale('percentage', 100, lines: $line(15000)))->assertSessionHasErrors('discount_value');
        expect(capSalesCount())->toBe(1);
    });

    it('lets a $0 variable-price line ride in a sale that comes to something, and refuses a sale of only $0 lines', function () {
        $service = Product::factory()->create([
            'branch_id' => $this->branch->id, 'sale_price' => 0, 'stock' => 0, 'tax' => 0, 'status' => true, 'type' => 'servicio', 'variable_price' => true,
        ]);
        $mixed = [
            ['id' => $this->product->id, 'quantity' => 1, 'price' => 10000, 'subtotal' => 10000],
            ['id' => $service->id, 'quantity' => 1, 'price' => 0, 'subtotal' => 0],
        ];

        $this->actingAs($this->vendedor)->post(route('sales.store'), capSale(lines: $mixed))->assertSessionHasNoErrors();
        expect(capSalesCount())->toBe(1);

        $other = Product::factory()->create([
            'branch_id' => $this->branch->id, 'sale_price' => 0, 'stock' => 0, 'tax' => 0, 'status' => true, 'type' => 'servicio', 'variable_price' => true,
        ]);
        $this->actingAs($this->vendedor)->post(route('sales.store'), capSale(lines: [$mixed[1], [...$mixed[1], 'id' => $other->id]]))->assertSessionHasErrors('products');
        expect(capSalesCount())->toBe(1);
    });

    it('refuses the $0 service in a quote and in the credit route', function () {
        $service = Product::factory()->create([
            'branch_id' => $this->branch->id, 'sale_price' => 0, 'stock' => 0, 'tax' => 0, 'status' => true, 'type' => 'servicio', 'variable_price' => true,
        ]);
        $zero = [['id' => $service->id, 'quantity' => 1, 'price' => 0, 'subtotal' => 0]];

        $this->actingAs($this->administrador)->post(route('sales.store'), capSale(overrides: ['status' => 'pending'], lines: $zero))->assertSessionHasErrors('products');
        expect(capSalesCount())->toBe(0);

        $quote = Sale::factory()->create(['branch_id' => $this->branch->id, 'client_id' => $this->client->id, 'seller_id' => $this->vendedor->id, 'status' => 'pending']);
        $body = ['payment_method' => 'cash', 'amount_paid' => 0, 'change_amount' => 0, 'net' => 0, 'total' => 0, 'discount_type' => 'none', 'discount_value' => 0, 'products' => $zero];
        $this->actingAs($this->administrador)->patch(route('sales.pending.update', $quote), $body)->assertSessionHasErrors('products');
        $this->actingAs($this->administrador)->post(route('sales.complete', $quote), $body)->assertSessionHasErrors('products');
        expect($quote->fresh()->status)->toBe('pending');

        $this->actingAs($this->administrador)->post(route('credits.store'), [
            'type' => 'layaway', 'client_id' => $this->client->id, 'branch_id' => $this->branch->id,
            'items' => [['product_id' => $service->id, 'quantity' => 1, 'unit_price' => 0, 'subtotal' => 0]],
        ])->assertSessionHasErrors('items');
    });
});

describe('the quote routes', function () {
    function capQuote(array $overrides = [], string $type = 'none', float $value = 0): Sale
    {
        test()->actingAs(test()->administrador)->post(route('sales.store'), capSale($type, $value, ['status' => 'pending', ...$overrides]))->assertSessionHasNoErrors();

        return Sale::query()->latest('id')->firstOrFail();
    }

    /** @return array<string, mixed> */
    function capCharge(string $type = 'none', float|string $value = 0, ?float $total = null): array
    {
        return [
            'payment_method' => 'cash', 'amount_paid' => 20000, 'change_amount' => 0, 'net' => 20000, 'total' => $total ?? 20000,
            'discount_type' => $type, 'discount_value' => $value,
            'products' => [['id' => test()->product->id, 'quantity' => 2, 'price' => 10000, 'subtotal' => 20000]],
        ];
    }

    it('applies the cap when a quote is saved', function () {
        $this->actingAs($this->vendedor)->post(route('sales.store'), capSale('percentage', 15, ['status' => 'pending']))->assertSessionHasErrors('discount_value');
        expect(capSalesCount())->toBe(0);

        $this->actingAs($this->encargado)->post(route('sales.store'), capSale('percentage', 15, ['status' => 'pending']))->assertSessionHasNoErrors();
        expect(capSalesCount())->toBe(1);
    });

    it('applies the cap when a quote is edited', function () {
        $quote = capQuote();

        $this->actingAs($this->vendedor)->patch(route('sales.pending.update', $quote), capCharge('percentage', 15))->assertSessionHasErrors('discount_value');
        expect($quote->fresh()->discount_type)->toBe('none');

        $this->actingAs($this->encargado)->patch(route('sales.pending.update', $quote), capCharge('percentage', 15))->assertSessionHasNoErrors();
        expect((float) $quote->fresh()->total)->toBe(17000.0);
    });

    it('applies the cap when a quote is charged, and leaves it pending when it is refused', function () {
        $quote = capQuote();

        $this->actingAs($this->vendedor)->post(route('sales.complete', $quote), capCharge('percentage', 15))->assertSessionHasErrors('discount_value');
        expect($quote->fresh()->status)->toBe('pending')->and($this->product->fresh()->stock)->toBe(50);

        $this->actingAs($this->administrador)->post(route('sales.complete', $quote), capCharge('percentage', 100))->assertSessionHasErrors('discount_value');
        expect($quote->fresh()->status)->toBe('pending');

        $this->actingAs($this->encargado)->post(route('sales.complete', $quote), capCharge('percentage', 15))->assertSessionHasNoErrors();
        expect($quote->fresh()->status)->toBe('completed');
    });

    it('lets a seller charge the discount a quote already carried, as before', function () {
        $quote = capQuote(type: 'percentage', value: 25);

        $this->actingAs($this->vendedor)->post(route('sales.complete', $quote), capCharge('percentage', 25))->assertSessionHasNoErrors();

        expect($quote->fresh()->status)->toBe('completed')->and((float) $quote->fresh()->total)->toBe(15000.0);
    });

    it('does not let a seller raise the discount a quote carried', function () {
        $quote = capQuote(type: 'percentage', value: 25);

        $this->actingAs($this->vendedor)->post(route('sales.complete', $quote), capCharge('percentage', 26))->assertSessionHasErrors('discount_value');
        expect($quote->fresh()->status)->toBe('pending');
    });
});

describe('the wholesale rate', function () {
    it('is not capped for the client it belongs to, but any other discount is', function () {
        $wholesale = Client::factory()->create(['is_wholesale' => true, 'wholesale_discount_pct' => 15]);

        $this->actingAs($this->vendedor)->post(route('sales.store'), capSale('percentage', 15, ['client_id' => $wholesale->id]))->assertSessionHasNoErrors();
        $this->actingAs($this->vendedor)->post(route('sales.store'), capSale('percentage', 20, ['client_id' => $wholesale->id]))->assertSessionHasErrors('discount_value');
        $this->actingAs($this->vendedor)->post(route('sales.store'), capSale('fixed', 3000, ['client_id' => $wholesale->id]))->assertSessionHasErrors('discount_value');
        $this->actingAs($this->vendedor)->post(route('sales.store'), capSale('percentage', 15))->assertSessionHasErrors('discount_value');

        expect(capSalesCount())->toBe(1);
    });

    it('is applied to the client of a role that cannot discount by hand, which is refused any other discount', function () {
        $wholesale = Client::factory()->create(['is_wholesale' => true, 'wholesale_discount_pct' => 15]);
        $without = capUser(['pos.access']);

        $this->actingAs($without)->post(route('sales.store'), capSale('percentage', 15, ['client_id' => $wholesale->id]))->assertSessionHasNoErrors();
        $this->actingAs($without)->post(route('sales.store'), capSale('percentage', 16, ['client_id' => $wholesale->id]))->assertSessionHasErrors('discount_type');
        $this->actingAs($without)->post(route('sales.store'), capSale('fixed', 3000, ['client_id' => $wholesale->id]))->assertSessionHasErrors('discount_type');
        expect(capSalesCount())->toBe(1);
    });

    it('is accepted up to the rate, not above it', function () {
        $wholesale = Client::factory()->create(['is_wholesale' => true, 'wholesale_discount_pct' => 25]);

        $this->actingAs($this->vendedor)->post(route('sales.store'), capSale('percentage', 20, ['client_id' => $wholesale->id]))->assertSessionHasNoErrors();
        $this->actingAs($this->vendedor)->post(route('sales.store'), capSale('percentage', 25.01, ['client_id' => $wholesale->id]))->assertSessionHasErrors('discount_value');
        expect(capSalesCount())->toBe(1);
    });

    it('never leaves the sale at $0, even if someone raises the rate to 100', function () {
        $wholesale = Client::factory()->create(['is_wholesale' => true, 'wholesale_discount_pct' => 100]);

        $this->actingAs($this->vendedor)->post(route('sales.store'), capSale('percentage', 100, ['client_id' => $wholesale->id]))->assertSessionHasErrors('discount_value');
        expect(session('errors')->first('discount_value'))->toContain('deja la venta en $0')->and(capSalesCount())->toBe(0);
    });

    it('does not apply to a client that is not wholesale, whatever rate was saved for it', function () {
        $retail = Client::factory()->create(['is_wholesale' => false, 'wholesale_discount_pct' => 15]);

        $this->actingAs($this->vendedor)->post(route('sales.store'), capSale('percentage', 15, ['client_id' => $retail->id]))->assertSessionHasErrors('discount_value');
    });
});

describe('the discount of a quote when its lines change', function () {
    function capBigQuote(string $type, float $value): Sale
    {
        test()->actingAs(test()->administrador)->post(route('sales.store'), capSale($type, $value, ['status' => 'pending'], [['id' => test()->product->id, 'quantity' => 10, 'price' => 10000, 'subtotal' => 100000]]))->assertSessionHasNoErrors();

        return Sale::query()->latest('id')->firstOrFail();
    }

    /** @return array<string, mixed> */
    function capLines(int $quantity, string $type, float $value): array
    {
        return [
            'payment_method' => 'cash', 'amount_paid' => 100000, 'change_amount' => 0, 'net' => 1, 'total' => 1,
            'discount_type' => $type, 'discount_value' => $value,
            'products' => [['id' => test()->product->id, 'quantity' => $quantity, 'price' => 10000, 'subtotal' => 1]],
        ];
    }

    it('keeps a fixed discount exempt while the sale is not worth less than when it was saved', function () {
        $quote = capBigQuote('fixed', 25000);

        $this->actingAs($this->vendedor)->patch(route('sales.pending.update', $quote), capLines(10, 'fixed', 25000))->assertSessionHasNoErrors();
        $this->actingAs($this->vendedor)->patch(route('sales.pending.update', $quote), capLines(12, 'fixed', 25000))->assertSessionHasNoErrors();
        expect((float) $quote->fresh()->discount_amount)->toBe(25000.0);
    });

    it('stops exempting a fixed discount when lines are removed and the share it takes off grows', function () {
        $quote = capBigQuote('fixed', 25000);

        $this->actingAs($this->vendedor)->patch(route('sales.pending.update', $quote), capLines(4, 'fixed', 25000))->assertSessionHasErrors('discount_value');
        expect(session('errors')->first('discount_value'))->toContain('hasta 10% ($4.000 en esta venta)')
            ->and((float) $quote->fresh()->discount_value)->toBe(25000.0);

        $this->actingAs($this->vendedor)->post(route('sales.complete', $quote), capLines(4, 'fixed', 25000))->assertSessionHasErrors('discount_value');
        expect($quote->fresh()->status)->toBe('pending');
    });

    it('lets the seller lower the quote to what his cap allows', function () {
        $quote = capBigQuote('fixed', 25000);

        $this->actingAs($this->vendedor)->post(route('sales.complete', $quote), capLines(2, 'fixed', 2000))->assertSessionHasNoErrors();
        expect($quote->fresh()->status)->toBe('completed');
    });

    it('keeps a percentage exempt only while the sale is not worth more than when it was saved', function () {
        $quote = capBigQuote('percentage', 25);

        $this->actingAs($this->vendedor)->patch(route('sales.pending.update', $quote), capLines(10, 'percentage', 25))->assertSessionHasNoErrors();
        $this->actingAs($this->vendedor)->patch(route('sales.pending.update', $quote), capLines(2, 'percentage', 25))->assertSessionHasNoErrors();
        $this->actingAs($this->vendedor)->post(route('sales.complete', $quote), capLines(2, 'percentage', 25))->assertSessionHasNoErrors();
        expect($quote->fresh()->status)->toBe('completed');
    });

    it('goes back to the cap when lines are added to a quote with a percentage', function () {
        $quote = capBigQuote('percentage', 50);

        $this->actingAs($this->vendedor)->patch(route('sales.pending.update', $quote), capLines(11, 'percentage', 50))->assertSessionHasErrors('discount_value');
        expect(session('errors')->first('discount_value'))->toContain('hasta 10%');
        $this->actingAs($this->vendedor)->post(route('sales.complete', $quote), capLines(30, 'percentage', 50))->assertSessionHasErrors('discount_value');
        expect($quote->fresh()->status)->toBe('pending')->and((float) $quote->fresh()->discount_value)->toBe(50.0);

        $this->actingAs($this->administrador)->patch(route('sales.pending.update', $quote), capLines(11, 'percentage', 50))->assertSessionHasNoErrors();
    });
});

describe('a line at $0 already accepted in a quote', function () {
    beforeEach(function () {
        $this->free = Product::factory()->create([
            'branch_id' => $this->branch->id, 'sale_price' => 0, 'stock' => 5, 'tax' => 0, 'status' => true, 'type' => 'producto', 'variable_price' => false,
        ]);
        $this->quote = Sale::factory()->create([
            'branch_id' => $this->branch->id, 'client_id' => $this->client->id, 'seller_id' => $this->vendedor->id, 'status' => 'pending', 'net' => 10000, 'total' => 10000,
        ]);
        $this->quote->saleProducts()->create(['product_id' => $this->product->id, 'quantity' => 1, 'price' => 10000, 'subtotal' => 10000]);
        $this->quote->saleProducts()->create(['product_id' => $this->free->id, 'quantity' => 1, 'price' => 0, 'subtotal' => 0]);
        $this->lines = [
            ['id' => $this->product->id, 'quantity' => 1, 'price' => 10000, 'subtotal' => 1],
            ['id' => $this->free->id, 'quantity' => 1, 'price' => 0, 'subtotal' => 0],
        ];
    });

    it('can still be edited and charged', function () {
        $body = ['payment_method' => 'cash', 'amount_paid' => 10000, 'change_amount' => 0, 'net' => 1, 'total' => 1, 'discount_type' => 'none', 'discount_value' => 0, 'products' => $this->lines];

        $this->actingAs($this->vendedor)->patch(route('sales.pending.update', $this->quote), $body)->assertSessionHasNoErrors();
        $this->actingAs($this->vendedor)->post(route('sales.complete', $this->quote), $body)->assertSessionHasNoErrors();
        expect($this->quote->fresh()->status)->toBe('completed');
    });

    it('does not let a new line at $0 in, and the credit route refuses it', function () {
        $other = Product::factory()->create([
            'branch_id' => $this->branch->id, 'sale_price' => 0, 'stock' => 5, 'tax' => 0, 'status' => true, 'type' => 'producto', 'variable_price' => false,
        ]);
        $body = ['payment_method' => 'cash', 'amount_paid' => 10000, 'change_amount' => 0, 'net' => 1, 'total' => 1, 'discount_type' => 'none', 'discount_value' => 0,
            'products' => [...$this->lines, ['id' => $other->id, 'quantity' => 1, 'price' => 0, 'subtotal' => 0]]];

        $this->actingAs($this->vendedor)->patch(route('sales.pending.update', $this->quote), $body)->assertSessionHasErrors('products.2.price');

        $this->actingAs($this->vendedor)->post(route('credits.store'), [
            'type' => 'layaway', 'client_id' => $this->client->id, 'branch_id' => $this->branch->id,
            'items' => [['product_id' => $this->free->id, 'quantity' => 1, 'unit_price' => 0, 'subtotal' => 0]],
        ])->assertSessionHasErrors('items.0.unit_price');
    });
});

describe('the cap to the peso', function () {
    beforeEach(function () {
        $this->big = Product::factory()->create([
            'branch_id' => $this->branch->id, 'sale_price' => 500000, 'stock' => 20, 'tax' => 0, 'status' => true, 'type' => 'producto', 'variable_price' => false,
        ]);
        $this->bigLine = [['id' => $this->big->id, 'quantity' => 2, 'price' => 500000, 'subtotal' => 1000000]];
    });

    it('accepts exactly the cap and refuses one peso, or a few cents, more', function (float $amount, bool $allowed) {
        $response = $this->actingAs($this->vendedor)->post(route('sales.store'), capSale('fixed', $amount, ['amount_paid' => 2000000], $this->bigLine));

        $allowed ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors('discount_value');
    })->with([
        'exact' => [100000, true],
        'one peso more' => [100001, false],
        'the rounding case' => [100049, false],
        'a few cents' => [100000.5, false],
    ]);

    it('refuses a percentage a hair above the cap', function () {
        $this->actingAs($this->vendedor)->post(route('sales.store'), capSale('percentage', 10.0049, ['amount_paid' => 2000000], $this->bigLine))->assertSessionHasErrors('discount_value');
        $this->actingAs($this->vendedor)->post(route('sales.store'), capSale('percentage', 10, ['amount_paid' => 2000000], $this->bigLine))->assertSessionHasNoErrors();
    });
});

describe('products with a promotion or without a price', function () {
    it('sells a product whose promotion is the largest the catalog allows, but never a sale that comes to $0', function () {
        $promo = Product::factory()->create([
            'branch_id' => $this->branch->id, 'sale_price' => 10000, 'discount_percent' => 99.99, 'stock' => 5, 'tax' => 0, 'status' => true, 'type' => 'producto', 'variable_price' => false,
        ]);
        $line = [['id' => $promo->id, 'quantity' => 1, 'price' => 1, 'subtotal' => 1]];

        $this->actingAs($this->vendedor)->post(route('sales.store'), capSale(lines: $line))->assertSessionHasNoErrors();
        expect((float) Sale::firstOrFail()->total)->toBe(1.0);

        $tiny = Product::factory()->create([
            'branch_id' => $this->branch->id, 'sale_price' => 40, 'discount_percent' => 99.99, 'stock' => 5, 'tax' => 0, 'status' => true, 'type' => 'producto', 'variable_price' => false,
        ]);
        $this->actingAs($this->vendedor)->post(route('sales.store'), capSale(lines: [['id' => $tiny->id, 'quantity' => 1, 'price' => 0, 'subtotal' => 0]]))->assertSessionHasErrors('products');
        expect(capSalesCount())->toBe(1);
    });
});

describe('what the POS page knows about the cap', function () {
    it('shares the cap of the user', function (string $actor, int $cap) {
        $this->actingAs($this->{$actor})->get(route('pos.index'))
            ->assertInertia(fn (Assert $page) => $page->component('pos/index')->where('discountCap', $cap));
    })->with([
        'vendedor' => ['vendedor', 10],
        'encargado' => ['encargado', 30],
        'administrador' => ['administrador', 100],
    ]);

    it('shares 0 with a role that cannot discount', function () {
        $this->actingAs(capUser(['pos.access']))->get(route('pos.index'))
            ->assertInertia(fn (Assert $page) => $page->where('discountCap', 0));
    });

    it('follows the config, the only place the numbers live', function () {
        config(['pos.discount_caps.base' => 5, 'pos.discount_caps.extended' => 20]);

        $this->actingAs($this->vendedor)->get(route('pos.index'))->assertInertia(fn (Assert $page) => $page->where('discountCap', 5));
        $this->actingAs($this->vendedor)->post(route('sales.store'), capSale('percentage', 6))->assertSessionHasErrors('discount_value');
        $this->actingAs($this->encargado)->post(route('sales.store'), capSale('percentage', 20))->assertSessionHasNoErrors();
    });
});

describe('the permissions and their migration', function () {
    it('are in the catalog with Spanish labels that follow the config', function () {
        $catalog = PermissionCatalog::all();

        expect($catalog['pos.apply_discount']['label'])->toBe('Aplicar descuentos en el POS (hasta 10%)')
            ->and($catalog['pos.discount_extended']['label'])->toBe('Aplicar descuentos de hasta 30%')
            ->and($catalog['pos.discount_unlimited']['label'])->toBe('Aplicar descuentos sin tope (nunca deja la venta en $0)')
            ->and(PermissionCatalog::expandWithDependencies(['pos.discount_unlimited']))
            ->toContain('pos.discount_extended', 'pos.apply_discount', 'pos.access');
    });

    it('go to Administrador in full and to Encargado up to 30%, never to Vendedor', function () {
        $has = fn (string $role, string $permission) => in_array($permission, DefaultRoleProvisioner::defaultPermissionsForLegacyRole($role), true);

        expect($has('administrador', 'pos.discount_unlimited'))->toBeTrue()
            ->and($has('encargado', 'pos.discount_extended'))->toBeTrue()
            ->and($has('encargado', 'pos.discount_unlimited'))->toBeFalse()
            ->and($has('vendedor', 'pos.apply_discount'))->toBeTrue()
            ->and($has('vendedor', 'pos.discount_extended'))->toBeFalse();
        $names = fn (string $role) => Role::where('name', $role)->firstOrFail()->permissions->pluck('name');
        expect($names(DefaultRoleProvisioner::ENCARGADO))->toContain('pos.discount_extended')->not->toContain('pos.discount_unlimited')
            ->and($names(DefaultRoleProvisioner::VENDEDOR))->not->toContain('pos.discount_extended');
    });

    it('reach existing businesses additively: custom roles with discounts get 30%, the default Vendedor stays at 10%', function () {
        $role = fn (string $name) => Role::where('name', $name)->firstOrFail();
        $custom = Role::findOrCreate('Cajero', 'web');
        $custom->forceFill(['is_default' => false])->save();
        $custom->syncPermissions(['pos.access', 'pos.apply_discount']);
        $role('Encargado')->revokePermissionTo(['pos.discount_extended', 'expenses.view']);
        $role('Administrador')->revokePermissionTo(['pos.discount_extended', 'pos.discount_unlimited']);
        $role('Vendedor')->givePermissionTo('products.view');
        $noDiscount = Role::findOrCreate('Solo ver', 'web');
        $noDiscount->forceFill(['is_default' => false])->save();
        $noDiscount->syncPermissions(['pos.access']);
        $migration = require database_path('migrations/2026_12_26_130000_grant_discount_cap_permissions_to_default_roles.php');

        $migration->up();
        $migration->up();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        expect($role('Administrador')->hasPermissionTo('pos.discount_unlimited'))->toBeTrue()
            ->and($role('Administrador')->hasPermissionTo('pos.discount_extended'))->toBeTrue()
            ->and($role('Encargado')->hasPermissionTo('pos.discount_extended'))->toBeTrue()
            ->and($role('Encargado')->hasPermissionTo('pos.discount_unlimited'))->toBeFalse()
            ->and($role('Encargado')->hasPermissionTo('expenses.view'))->toBeFalse()
            ->and($role('Vendedor')->hasPermissionTo('pos.discount_extended'))->toBeFalse()
            ->and($custom->fresh()->hasPermissionTo('pos.discount_extended'))->toBeTrue()
            ->and($custom->fresh()->hasPermissionTo('pos.discount_unlimited'))->toBeFalse()
            ->and($noDiscount->fresh()->hasPermissionTo('pos.discount_extended'))->toBeFalse()
            ->and($custom->fresh()->hasPermissionTo('pos.apply_discount'))->toBeTrue()
            ->and(DB::table('permissions')->where('name', 'pos.discount_extended')->count())->toBe(1);

        $migration->down();
        expect(DB::table('permissions')->whereIn('name', ['pos.discount_extended', 'pos.discount_unlimited'])->count())->toBe(0);
    });
});
