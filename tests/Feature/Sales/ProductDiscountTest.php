<?php

use App\Authorization\DefaultRoleProvisioner;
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
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->tenant = Tenant::create(['name' => 'Acme', 'slug' => 'acme', 'status' => 'active']);
    app(DefaultRoleProvisioner::class)->seedFor($this->tenant);

    app(TenantManager::class)->runAs($this->tenant, function () {
        $this->branch = Branch::factory()->create();
        $this->client = Client::factory()->create();
        BusinessSetting::factory()->create(['require_cash_session' => false]);
        PaymentMethod::factory()->create(['code' => 'efectivo', 'name' => 'Efectivo', 'is_active' => true]);
        $this->category = Category::factory()->create();

        $this->product = Product::factory()->create([
            'branch_id' => $this->branch->id, 'category_id' => $this->category->id,
            'sale_price' => 50000, 'purchase_price' => 30000, 'stock' => 10, 'tax' => 0,
            'status' => true, 'type' => 'producto', 'variable_price' => false,
            'discount_percent' => 10, 'discount_ends_on' => null,
        ]);
    });

    $this->seller = promoUser($this->tenant, $this->branch, DefaultRoleProvisioner::VENDEDOR);
    $this->admin = promoUser($this->tenant, $this->branch, DefaultRoleProvisioner::ADMINISTRADOR);
});

afterEach(fn () => app(TenantManager::class)->forget());

function promoUser(Tenant $tenant, Branch $branch, string $roleName): User
{
    return app(TenantManager::class)->runAs($tenant, function () use ($branch, $roleName) {
        $user = User::create([
            'name' => 'U', 'email' => uniqid().'@acme.test', 'password' => bcrypt('x'),
            'role' => 'vendedor', 'branch_id' => $branch->id, 'status' => true, 'email_verified_at' => now(),
        ]);
        $user->assignRole(Role::where('name', $roleName)->firstOrFail());

        return $user;
    });
}

function promoSale(array $lines, array $overrides = []): array
{
    $net = collect($lines)->sum('subtotal');

    return array_merge([
        'source' => 'pos',
        'branch_id' => test()->branch->id,
        'client_id' => test()->client->id,
        'seller_id' => test()->seller->id,
        'net' => $net, 'total' => $net, 'amount_paid' => $net, 'change_amount' => 0,
        'payment_method' => 'efectivo', 'status' => 'completed',
        'date' => now('America/Bogota')->format('Y-m-d\TH:i'),
        'discount_type' => 'none', 'discount_value' => 0,
        'products' => $lines,
    ], $overrides);
}

function setPromo(?float $percent, ?string $endsOn = null): void
{
    Product::withoutGlobalScopes()->whereKey(test()->product->id)->update(['discount_percent' => $percent, 'discount_ends_on' => $endsOn]);
}

function promoProduct(): Product
{
    return Product::withoutGlobalScopes()->findOrFail(test()->product->id);
}

function promoLine(float $price, int $quantity = 2): array
{
    return [['id' => test()->product->id, 'quantity' => $quantity, 'price' => $price, 'subtotal' => $price * $quantity]];
}

describe('the price the catalog charges today', function () {
    it('takes the percentage off the list price', function () {
        expect(promoProduct()->effectivePrice())->toBe(45000.0)
            ->and(promoProduct()->activeDiscountPercent())->toBe(10.0);
    });

    it('is the list price when there is no promotion', function (?float $percent) {
        setPromo($percent);

        expect(promoProduct()->effectivePrice())->toBe(50000.0)->and(promoProduct()->activeDiscountPercent())->toBe(0.0);
    })->with([null, 0.0]);

    it('rounds to cents', function () {
        Product::withoutGlobalScopes()->whereKey($this->product->id)->update(['sale_price' => 100, 'discount_percent' => 33.33]);

        expect(promoProduct()->effectivePrice())->toBe(66.67);
    });

    it('counts the last day of the promotion in Bogotá and stops the day after', function () {
        $today = now('America/Bogota')->toDateString();

        setPromo(10, $today);
        expect(promoProduct()->effectivePrice())->toBe(45000.0);

        setPromo(10, now('America/Bogota')->subDay()->toDateString());
        expect(promoProduct()->effectivePrice())->toBe(50000.0);

        setPromo(10, now('America/Bogota')->addDays(3)->toDateString());
        expect(promoProduct()->effectivePrice())->toBe(45000.0);
    });

    it('never discounts a service priced at each sale', function () {
        Product::withoutGlobalScopes()->whereKey($this->product->id)->update(['type' => 'servicio', 'variable_price' => true]);

        expect(promoProduct()->effectivePrice())->toBe(50000.0);
    });

    it('does not touch the list price kept in the catalog', function () {
        expect((float) promoProduct()->sale_price)->toBe(50000.0);
    });
});

describe('a sale at the promotion price', function () {
    it('charges the promotion price and remembers the list price', function () {
        $this->actingAs($this->seller)->post(route('sales.store'), promoSale(promoLine(45000)))->assertSessionHasNoErrors();

        $line = app(TenantManager::class)->runAs($this->tenant, fn () => Sale::firstOrFail()->saleProducts()->firstOrFail());
        expect((float) $line->price)->toBe(45000.0)
            ->and((float) $line->list_price)->toBe(50000.0)
            ->and((float) $line->subtotal)->toBe(90000.0);
    });

    it('rejects the list price while the promotion is running', function () {
        $this->actingAs($this->seller)->post(route('sales.store'), promoSale(promoLine(50000)))->assertSessionHasErrors('products.0.price');

        expect(app(TenantManager::class)->runAs($this->tenant, fn () => Sale::count()))->toBe(0);
    });

    it('rejects a price below the promotion', function () {
        $this->actingAs($this->seller)->post(route('sales.store'), promoSale(promoLine(40000)))->assertSessionHasErrors('products.0.price');
    });

    it('charges the list price once the promotion is over and keeps no list price on the line', function () {
        setPromo(10, now('America/Bogota')->subDay()->toDateString());

        $this->actingAs($this->seller)->post(route('sales.store'), promoSale(promoLine(45000)))->assertSessionHasErrors('products.0.price');
        $this->actingAs($this->seller)->post(route('sales.store'), promoSale(promoLine(50000)))->assertSessionHasNoErrors();

        $line = app(TenantManager::class)->runAs($this->tenant, fn () => Sale::firstOrFail()->saleProducts()->firstOrFail());
        expect((float) $line->price)->toBe(50000.0)->and($line->list_price)->toBeNull();
    });

    it('keeps no list price for a product without promotion', function () {
        setPromo(null);

        $this->actingAs($this->seller)->post(route('sales.store'), promoSale(promoLine(50000)))->assertSessionHasNoErrors();

        $line = app(TenantManager::class)->runAs($this->tenant, fn () => Sale::firstOrFail()->saleProducts()->firstOrFail());
        expect($line->list_price)->toBeNull();
    });

    it('applies the sale discount on top of the promotion', function () {
        $lines = promoLine(45000);
        $payload = promoSale($lines, ['discount_type' => 'percentage', 'discount_value' => 10, 'total' => 81000, 'amount_paid' => 81000]);

        $this->actingAs($this->admin)->post(route('sales.store'), $payload)->assertSessionHasNoErrors();

        $sale = app(TenantManager::class)->runAs($this->tenant, fn () => Sale::firstOrFail());
        expect((float) $sale->net)->toBe(90000.0)->and((float) $sale->discount_amount)->toBe(9000.0)->and((float) $sale->total)->toBe(81000.0);
    });
});

describe('a quote saved during the promotion', function () {
    function promoQuote(): Sale
    {
        test()->actingAs(test()->seller)->post(route('sales.store'), promoSale(promoLine(45000), ['status' => 'pending']))->assertSessionHasNoErrors();

        return app(TenantManager::class)->runAs(test()->tenant, fn () => Sale::firstOrFail());
    }

    it('can still be completed at its saved price after the promotion ended', function () {
        $quote = promoQuote();
        setPromo(10, now('America/Bogota')->subDay()->toDateString());

        $this->actingAs($this->seller)
            ->post(route('sales.complete', $quote), [
                'payment_method' => 'efectivo', 'amount_paid' => 90000, 'change_amount' => 0,
                'net' => 90000, 'total' => 90000, 'products' => promoLine(45000),
            ])
            ->assertSessionHasNoErrors();

        expect($quote->fresh()->status)->toBe('completed')->and((float) $quote->fresh()->total)->toBe(90000.0);
    });
});

describe('what the POS search shows', function () {
    it('shows the promotion price as the sale price and keeps the list price and percentage', function () {
        $response = $this->actingAs($this->seller)->getJson(route('api.products.search', ['q' => $this->product->code]))->assertOk();

        expect((float) $response->json('0.sale_price'))->toBe(45000.0)
            ->and((float) $response->json('0.list_price'))->toBe(50000.0)
            ->and((float) $response->json('0.discount_percent'))->toBe(10.0);
    });

    it('shows no promotion when there is none or it is over', function (?string $endsOn, ?float $percent) {
        setPromo($percent, $endsOn);

        $response = $this->actingAs($this->seller)->getJson(route('api.products.search', ['q' => $this->product->code]))->assertOk();

        expect((float) $response->json('0.sale_price'))->toBe(50000.0)
            ->and($response->json('0.list_price'))->toBeNull()
            ->and($response->json('0.discount_percent'))->toBeNull();
    })->with([
        'no percentage' => [null, null],
        'ended yesterday' => [fn () => now('America/Bogota')->subDay()->toDateString(), 10.0],
    ]);
});

describe('what the credit sale page shows', function () {
    it('lists the product at the promotion price with its list price', function () {
        $this->actingAs($this->admin)->get(route('credits.create'))->assertOk()->assertInertia(fn ($page) => $page
            ->where('products.0.sale_price', fn ($price) => (float) $price === 45000.0)
            ->where('products.0.list_price', fn ($price) => (float) $price === 50000.0)
            ->where('products.0.discount_percent', fn ($percent) => (float) $percent === 10.0));
    });

    it('lists the product at the list price when there is no promotion', function () {
        setPromo(null);

        $this->actingAs($this->admin)->get(route('credits.create'))->assertOk()->assertInertia(fn ($page) => $page
            ->where('products.0.sale_price', fn ($price) => (float) $price === 50000.0)
            ->where('products.0.list_price', null)
            ->where('products.0.discount_percent', null));
    });
});

describe('setting the promotion on a product', function () {
    function promoPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Producto promo', 'code' => test()->product->code, 'sale_price' => 50000, 'tax' => 0,
            'stock' => 10, 'min_stock' => 1, 'category_id' => test()->category->id, 'branch_id' => test()->branch->id,
            'status' => true, 'type' => 'producto',
        ], $overrides);
    }

    it('saves the percentage and the last day', function () {
        $ends = now('America/Bogota')->addDays(7)->toDateString();

        $this->actingAs($this->admin)->put(route('products.update', $this->product), promoPayload(['discount_percent' => 25, 'discount_ends_on' => $ends]))
            ->assertSessionHasNoErrors();

        expect((float) promoProduct()->discount_percent)->toBe(25.0)->and(promoProduct()->discount_ends_on->toDateString())->toBe($ends);
    });

    it('clears the promotion when the fields are left empty', function () {
        $this->actingAs($this->admin)->put(route('products.update', $this->product), promoPayload(['discount_percent' => null, 'discount_ends_on' => null]))
            ->assertSessionHasNoErrors();

        expect(promoProduct()->discount_percent)->toBeNull();
    });

    it('rejects a percentage that is not valid', function (mixed $percent) {
        $this->actingAs($this->admin)->put(route('products.update', $this->product), promoPayload(['discount_percent' => $percent]))
            ->assertSessionHasErrors('discount_percent');

        expect((float) promoProduct()->discount_percent)->toBe(10.0);
    })->with([-1, 100, 150, 'abc']);
});
