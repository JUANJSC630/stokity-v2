<?php

use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\Category;
use App\Models\Client;
use App\Models\CreditSale;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantManager;
use App\Tenancy\TenantProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Testing\TestResponse;

function holdFor(User $user, Product $product, Client $client, Branch $branch, int $quantity, string $type = 'hold'): TestResponse
{
    return test()->actingAs($user)->post(route('credits.store'), [
        'type' => $type, 'client_id' => $client->id, 'branch_id' => $branch->id,
        'items' => [['product_id' => $product->id, 'quantity' => $quantity, 'unit_price' => 9000, 'subtotal' => 9000 * $quantity]],
    ]);
}

function posSaleOf(User $user, Product $product, Client $client, Branch $branch, int $quantity, string $status = 'completed'): TestResponse
{
    return test()->actingAs($user)->post(route('sales.store'), [
        'branch_id' => $branch->id, 'client_id' => $client->id, 'seller_id' => $user->id, 'net' => 0, 'total' => 0,
        'amount_paid' => 9000 * $quantity, 'change_amount' => 0, 'payment_method' => 'cash', 'date' => now()->format('Y-m-d H:i'),
        'status' => $status, 'discount_type' => 'none', 'discount_value' => 0,
        'products' => [['id' => $product->id, 'quantity' => $quantity, 'price' => 9000, 'subtotal' => 9000 * $quantity]],
    ]);
}

function errorsOf(): string
{
    return collect(session('errors')?->getBag('default')->all() ?? [])->implode(' | ');
}

describe('a credit in Reservado holds its units', function () {
    beforeEach(function () {
        $this->branch = Branch::factory()->create();
        $this->admin = adminUser($this->branch);
        $this->client = Client::factory()->create();
        BusinessSetting::factory()->create(['require_cash_session' => false]);
        PaymentMethod::factory()->create(['code' => 'cash', 'name' => 'Efectivo', 'is_active' => true]);
        $this->product = Product::factory()->create([
            'branch_id' => $this->branch->id, 'category_id' => Category::factory()->create()->id,
            'sale_price' => 9000, 'purchase_price' => 1000, 'stock' => 6, 'reserved_stock' => 0, 'tax' => 0, 'status' => true, 'type' => 'producto',
        ]);
    });

    it('records the reservation without touching the stock', function () {
        holdFor($this->admin, $this->product, $this->client, $this->branch, 6)->assertSessionHasNoErrors();

        expect([$this->product->fresh()->stock, $this->product->fresh()->reserved_stock])->toBe([6, 6]);
    });

    it('refuses a sale of units a Reservado credit already holds and says why', function () {
        holdFor($this->admin, $this->product, $this->client, $this->branch, 6);

        posSaleOf($this->admin, $this->product, $this->client, $this->branch, 6)->assertSessionHasErrors();

        expect(errorsOf())->toContain('necesitas 6')->toContain('sin stock')->toContain('6 unidades apartadas en créditos reservados')
            ->and(Sale::count())->toBe(0)
            ->and($this->product->fresh()->stock)->toBe(6);
    });

    it('lets the free units be sold and refuses one more', function () {
        $this->product->update(['stock' => 10]);
        holdFor($this->admin, $this->product, $this->client, $this->branch, 6);

        posSaleOf($this->admin, $this->product, $this->client, $this->branch, 5)->assertSessionHasErrors();
        expect(errorsOf())->toContain('solo hay 4 disponible');

        posSaleOf($this->admin, $this->product, $this->client, $this->branch, 4)->assertSessionHasNoErrors();

        expect($this->product->fresh()->only(['stock', 'reserved_stock']))->toBe(['stock' => 6, 'reserved_stock' => 6]);
    });

    it('does not save a quote of units that are held', function () {
        holdFor($this->admin, $this->product, $this->client, $this->branch, 6);

        posSaleOf($this->admin, $this->product, $this->client, $this->branch, 1, 'pending')->assertSessionHasErrors();

        expect(Sale::count())->toBe(0);
    });

    it('does not charge a saved quote once its units were held', function () {
        $quote = posSaleOf($this->admin, $this->product, $this->client, $this->branch, 4, 'pending');
        $quote->assertSessionHasNoErrors();
        $sale = Sale::firstOrFail();
        holdFor($this->admin, $this->product, $this->client, $this->branch, 6);

        $this->actingAs($this->admin)->post(route('sales.complete', $sale), [
            'branch_id' => $this->branch->id, 'client_id' => $this->client->id, 'payment_method' => 'cash', 'amount_paid' => 36000, 'change_amount' => 0,
            'discount_type' => 'none', 'discount_value' => 0,
            'products' => [['id' => $this->product->id, 'quantity' => 4, 'price' => 9000, 'subtotal' => 36000]],
        ])->assertSessionHasErrors();

        expect($sale->fresh()->status)->toBe('pending')->and($this->product->fresh()->stock)->toBe(6);
    });

    it('refuses an immediate credit and a second hold over held units', function () {
        holdFor($this->admin, $this->product, $this->client, $this->branch, 6);

        holdFor($this->admin, $this->product, $this->client, $this->branch, 1, 'due_date')->assertSessionHasErrors('stock');
        expect(errorsOf())->toContain('Stock insuficiente para')->toContain('Disponible: 0')->toContain('6 unidades apartadas');

        holdFor($this->admin, $this->product, $this->client, $this->branch, 1)->assertSessionHasErrors('stock');

        expect(CreditSale::count())->toBe(1)->and($this->product->fresh()->reserved_stock)->toBe(6);
    });

    it('delivers what it held when it is paid, without taking the units twice', function () {
        holdFor($this->admin, $this->product, $this->client, $this->branch, 6);
        $credit = CreditSale::firstOrFail();

        $this->actingAs($this->admin)->post(route('credits.payments.store', $credit), ['amount' => 54000, 'payment_method' => 'cash'])->assertSessionHasNoErrors();

        expect($credit->fresh()->status)->toBe(CreditSale::STATUS_COMPLETED)
            ->and($this->product->fresh()->only(['stock', 'reserved_stock']))->toBe(['stock' => 0, 'reserved_stock' => 0])
            ->and(Sale::where('credit_sale_id', $credit->id)->count())->toBe(1)
            ->and(StockMovement::where('product_id', $this->product->id)->where('type', 'out')->sum('quantity'))->toBe(6);
    });

    it('delivers a held credit even while other free units are sold', function () {
        $this->product->update(['stock' => 10]);
        holdFor($this->admin, $this->product, $this->client, $this->branch, 6);
        posSaleOf($this->admin, $this->product, $this->client, $this->branch, 4)->assertSessionHasNoErrors();
        $credit = CreditSale::firstOrFail();

        $this->actingAs($this->admin)->post(route('credits.payments.store', $credit), ['amount' => 54000, 'payment_method' => 'cash'])->assertSessionHasNoErrors();

        expect($this->product->fresh()->only(['stock', 'reserved_stock']))->toBe(['stock' => 0, 'reserved_stock' => 0]);
    });

    it('frees the units when the credit is cancelled', function () {
        holdFor($this->admin, $this->product, $this->client, $this->branch, 6);
        $credit = CreditSale::firstOrFail();

        posSaleOf($this->admin, $this->product, $this->client, $this->branch, 6)->assertSessionHasErrors();
        $this->actingAs($this->admin)->post(route('credits.cancel', $credit))->assertSessionHasNoErrors();

        expect($this->product->fresh()->reserved_stock)->toBe(0);
        posSaleOf($this->admin, $this->product, $this->client, $this->branch, 6)->assertSessionHasNoErrors();
        expect($this->product->fresh()->stock)->toBe(0);
    });

    it('says there is no stock, not expired lots, when the held units are gone', function () {
        holdFor($this->admin, $this->product, $this->client, $this->branch, 6);
        $credit = CreditSale::firstOrFail();
        $this->product->forceFill(['stock' => 2])->save();

        $this->actingAs($this->admin)->post(route('credits.payments.store', $credit), ['amount' => 54000, 'payment_method' => 'cash'])->assertSessionHasErrors();

        expect(errorsOf())->toContain('Stock insuficiente para')->toContain('Disponible: 2')->not->toContain('vencid')
            ->and($credit->fresh()->status)->toBe(CreditSale::STATUS_ACTIVE)
            ->and($this->product->fresh()->only(['stock', 'reserved_stock']))->toBe(['stock' => 2, 'reserved_stock' => 6])
            ->and(Sale::count())->toBe(0);
    });

    it('does not let a service be held back by reserved_stock', function () {
        $service = Product::factory()->create([
            'branch_id' => $this->branch->id, 'category_id' => Category::factory()->create()->id,
            'sale_price' => 9000, 'stock' => 0, 'reserved_stock' => 0, 'tax' => 0, 'status' => true, 'type' => 'servicio',
        ]);

        posSaleOf($this->admin, $service, $this->client, $this->branch, 2)->assertSessionHasNoErrors();
    });

    it('counts both lines of the same product against the same units', function () {
        $this->actingAs($this->admin)->post(route('credits.store'), [
            'type' => 'hold', 'client_id' => $this->client->id, 'branch_id' => $this->branch->id,
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 4, 'unit_price' => 9000, 'subtotal' => 36000],
                ['product_id' => $this->product->id, 'quantity' => 4, 'unit_price' => 9000, 'subtotal' => 36000],
            ],
        ])->assertSessionHasErrors('stock');

        expect($this->product->fresh()->reserved_stock)->toBe(0);
    });
});

describe('what the search of the POS offers', function () {
    it('offers the units net of what credits hold, and the plain stock for a service', function () {
        $branch = Branch::factory()->create();
        $admin = adminUser($branch);
        $category = Category::factory()->create();
        $held = Product::factory()->create(['branch_id' => $branch->id, 'category_id' => $category->id, 'name' => 'Zeta held', 'stock' => 10, 'reserved_stock' => 6, 'type' => 'producto', 'status' => true]);
        $service = Product::factory()->create(['branch_id' => $branch->id, 'category_id' => $category->id, 'name' => 'Zeta service', 'stock' => 0, 'reserved_stock' => 0, 'type' => 'servicio', 'status' => true]);

        $rows = collect($this->actingAs($admin)->getJson(route('api.products.search', ['q' => 'Zeta']))->assertOk()->json())->keyBy('id');

        expect($rows[$held->id]['available_stock'])->toBe(4)
            ->and($rows[$held->id]['stock'])->toBe(10)
            ->and($rows[$service->id]['available_stock'])->toBeNull();
    });
});

describe('units that credits hold cannot be withdrawn by hand', function () {
    beforeEach(function () {
        $this->branch = Branch::factory()->create();
        $this->admin = adminUser($this->branch);
        $this->product = Product::factory()->create([
            'branch_id' => $this->branch->id, 'category_id' => Category::factory()->create()->id,
            'stock' => 10, 'reserved_stock' => 6, 'tax' => 0, 'status' => true, 'type' => 'producto',
        ]);
    });

    $withdraw = fn (string $type, int $quantity) => test()->actingAs(test()->admin)->post(route('stock-movements.store'), [
        'product_id' => test()->product->id, 'type' => $type, 'quantity' => $quantity, 'movement_date' => now()->format('Y-m-d'),
    ]);

    it('refuses a withdrawal that would dig into them', function (string $type) use ($withdraw) {
        $withdraw($type, 5)->assertSessionHasErrors('quantity');

        expect(errorsOf())->toContain('6 están apartadas en créditos reservados')->toContain('solo puedes retirar 4')
            ->and($this->product->fresh()->stock)->toBe(10);
    })->with(['out', 'write_off', 'supplier_return']);

    it('lets the free units go', function () use ($withdraw) {
        $withdraw('out', 4)->assertSessionHasNoErrors();

        expect($this->product->fresh()->stock)->toBe(6);
    });

    it('keeps the physical count as the truth for an adjustment', function () use ($withdraw) {
        $withdraw('adjustment', 3)->assertSessionHasNoErrors();

        expect($this->product->fresh()->stock)->toBe(3);
    });

    it('refuses the same when subtracting from the product page', function () {
        $this->actingAs($this->admin)->post(route('products.update-stock', $this->product), ['stock' => 5, 'operation' => 'subtract'])->assertSessionHasErrors('stock');

        expect($this->product->fresh()->stock)->toBe(10);

        $this->actingAs($this->admin)->post(route('products.update-stock', $this->product), ['stock' => 4, 'operation' => 'subtract'])->assertSessionHasNoErrors();
        expect($this->product->fresh()->stock)->toBe(6);
    });

    it('tells how to free them when nothing is free', function () use ($withdraw) {
        $this->product->update(['stock' => 6]);

        $withdraw('out', 1)->assertSessionHasErrors('quantity');

        expect(errorsOf())->toContain('Cancela o cobra el crédito primero');
    });
});

describe('a Reservado credit with the optional lots module', function () {
    beforeEach(function () {
        $this->seed(PermissionSeeder::class);
        $this->tenant = app(TenantProvisioner::class)->create([
            'business_name' => 'Hold Lots', 'admin_name' => 'Hold Admin', 'admin_email' => 'hold@lots.test', 'admin_password' => 'password123',
        ]);
        $this->tenant->forceFill(['features' => ['batches' => true, 'batches.fefo' => true, 'batches.block_expired' => true, 'batches.write_off' => true]])->save();
        $this->admin = User::allTenants()->where('tenant_id', $this->tenant->id)->where('role', 'administrador')->firstOrFail();
    });

    afterEach(fn () => app(TenantManager::class)->forget());

    function lotsWorld(User $admin, Tenant $tenant, array $lots, int $stock, int $held): array
    {
        return app(TenantManager::class)->runAs($tenant, function () use ($admin, $lots, $stock, $held) {
            BusinessSetting::getSettings()->update(['require_cash_session' => false]);
            $branch = Branch::findOrFail($admin->branch_id);
            $product = Product::factory()->create([
                'branch_id' => $branch->id, 'category_id' => Category::factory()->create()->id,
                'sale_price' => 9000, 'purchase_price' => 1000, 'stock' => $stock, 'tax' => 0, 'status' => true, 'type' => 'producto',
            ]);
            foreach ($lots as $number => [$expires, $units]) {
                ProductBatch::factory()->create([
                    'product_id' => $product->id, 'batch_number' => $number, 'expires_at' => $expires,
                    'quantity_received' => $units, 'quantity_remaining' => $units, 'received_at' => now()->subDay(),
                ]);
            }
            $client = Client::query()->firstOrFail();
            holdFor($admin, $product, $client, $branch, $held)->assertSessionHasNoErrors();

            return [$product, $client, $branch, CreditSale::latest('id')->firstOrFail()];
        });
    }

    it('says there is no stock when the held lot units are gone and no lot is expired', function () {
        [$product, , , $credit] = lotsWorld($this->admin, $this->tenant, ['L1' => [today()->addYear()->toDateString(), 6]], 6, 6);
        app(TenantManager::class)->runAs($this->tenant, function () use ($product) {
            $product->forceFill(['stock' => 0])->save();
            ProductBatch::query()->where('product_id', $product->id)->update(['quantity_remaining' => 0]);
        });

        $this->actingAs($this->admin)->post(route('credits.payments.store', $credit), ['amount' => 54000, 'payment_method' => 'cash'])->assertSessionHasErrors();

        expect(errorsOf())->toContain('Stock insuficiente para')->not->toContain('vencid');
    });

    it('still names the expired lots when they are the reason', function () {
        [$product, , , $credit] = lotsWorld($this->admin, $this->tenant, ['L1' => [today()->addYear()->toDateString(), 2], 'L2' => [today()->addDay()->toDateString(), 4]], 6, 6);
        app(TenantManager::class)->runAs($this->tenant, fn () => ProductBatch::query()->where('batch_number', 'L2')->update(['expires_at' => today()->subMonth()->toDateString()]));

        $this->actingAs($this->admin)->post(route('credits.payments.store', $credit), ['amount' => 54000, 'payment_method' => 'cash'])->assertSessionHasErrors();

        expect(errorsOf())->toContain('solo hay 2 sin vencer')->toContain('lotes vencidos');
    });

    it('refuses a sale of the held units and delivers them to the credit', function () {
        [$product, $client, $branch, $credit] = lotsWorld($this->admin, $this->tenant, ['L1' => [today()->addYear()->toDateString(), 8]], 8, 6);

        posSaleOf($this->admin, $product, $client, $branch, 3)->assertSessionHasErrors();
        expect(errorsOf())->toContain('solo hay 2 disponible')->toContain('6 unidades apartadas');

        posSaleOf($this->admin, $product, $client, $branch, 2)->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post(route('credits.payments.store', $credit), ['amount' => 54000, 'payment_method' => 'cash'])->assertSessionHasNoErrors();

        app(TenantManager::class)->runAs($this->tenant, function () use ($product) {
            expect($product->fresh()->only(['stock', 'reserved_stock']))->toBe(['stock' => 0, 'reserved_stock' => 0])
                ->and((int) ProductBatch::query()->where('product_id', $product->id)->sum('quantity_remaining'))->toBe(0);
        });
    });

    it('does not let a lot write-off take the held units', function () {
        [$product] = lotsWorld($this->admin, $this->tenant, ['L1' => [today()->addYear()->toDateString(), 8]], 8, 6);
        $lot = app(TenantManager::class)->runAs($this->tenant, fn () => ProductBatch::query()->where('product_id', $product->id)->firstOrFail());

        $this->actingAs($this->admin)->post(route('batches.write-off', $lot->id), ['quantity' => 3, 'reason' => 'damaged', 'destination' => 'write_off'])->assertSessionHasErrors('quantity');

        expect(errorsOf())->toContain('solo puedes retirar 2');
        app(TenantManager::class)->runAs($this->tenant, fn () => expect($product->fresh()->stock)->toBe(8));
    });
});
