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
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;

function holdFor(User $user, Product $product, Client $client, Branch $branch, int $quantity, string $type = 'hold'): TestResponse
{
    return test()->actingAs($user)->post(route('credits.store'), [
        'type' => $type, 'client_id' => $client->id, 'branch_id' => $branch->id,
        'due_date' => $type === 'due_date' ? now()->addMonth()->toDateString() : null,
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

    it('writes nothing when the third line of a Separado cannot be delivered', function () {
        $category = Category::factory()->create();
        [$a, $b, $c] = collect(['A', 'B', 'C'])->map(fn ($name) => Product::factory()->create([
            'branch_id' => $this->branch->id, 'category_id' => $category->id, 'name' => "Atomic {$name}", 'sale_price' => 9000, 'stock' => 5, 'reserved_stock' => 0, 'tax' => 0, 'status' => true, 'type' => 'producto',
        ]))->all();
        $this->actingAs($this->admin)->post(route('credits.store'), [
            'type' => 'layaway', 'client_id' => $this->client->id, 'branch_id' => $this->branch->id,
            'items' => collect([$a, $b, $c])->map(fn ($p) => ['product_id' => $p->id, 'quantity' => 2, 'unit_price' => 9000, 'subtotal' => 18000])->all(),
        ])->assertSessionHasNoErrors();
        $credit = CreditSale::firstOrFail();
        $c->forceFill(['stock' => 1])->save();
        $movements = StockMovement::count();

        $this->actingAs($this->admin)->post(route('credits.payments.store', $credit), ['amount' => 54000, 'payment_method' => 'cash'])->assertSessionHasErrors();

        expect(errorsOf())->toContain('Atomic C')
            ->and(Sale::count())->toBe(0)
            ->and(StockMovement::count())->toBe($movements)
            ->and([$a->fresh()->stock, $b->fresh()->stock, $c->fresh()->stock])->toBe([5, 5, 1])
            ->and([$a->fresh()->reserved_stock, $b->fresh()->reserved_stock])->toBe([2, 2])
            ->and($credit->fresh()->status)->toBe(CreditSale::STATUS_ACTIVE);
    });

    it('locks the products in id order whatever order the request lists them', function () {
        $category = Category::factory()->create();
        $low = Product::factory()->create(['branch_id' => $this->branch->id, 'category_id' => $category->id, 'sale_price' => 9000, 'stock' => 5, 'tax' => 0, 'status' => true, 'type' => 'producto']);
        $high = Product::factory()->create(['branch_id' => $this->branch->id, 'category_id' => $category->id, 'sale_price' => 9000, 'stock' => 5, 'tax' => 0, 'status' => true, 'type' => 'producto']);
        $lockOrder = function (callable $request): array {
            $recording = false;
            $ids = [];
            Event::listen(TransactionBeginning::class, function () use (&$recording) {
                $recording = true;
            });
            DB::listen(function ($query) use (&$recording, &$ids) {
                if ($recording && preg_match('/from "products" where "id" in \(([^)]*)\)/', $query->sql) && str_contains($query->sql, 'order by "id"')) {
                    $ids[] = $query->bindings;
                }
            });
            $request();

            return $ids;
        };
        $items = fn (array $products) => array_map(fn ($p) => ['product_id' => $p->id, 'quantity' => 1, 'unit_price' => 9000, 'subtotal' => 9000], $products);

        $creditLocks = $lockOrder(fn () => $this->actingAs($this->admin)->post(route('credits.store'), [
            'type' => 'hold', 'client_id' => $this->client->id, 'branch_id' => $this->branch->id, 'items' => $items([$high, $low]),
        ])->assertSessionHasNoErrors());
        $saleLocks = $lockOrder(fn () => $this->actingAs($this->admin)->post(route('sales.store'), [
            'branch_id' => $this->branch->id, 'client_id' => $this->client->id, 'seller_id' => $this->admin->id, 'net' => 0, 'total' => 0, 'amount_paid' => 18000, 'change_amount' => 0,
            'payment_method' => 'cash', 'date' => now()->format('Y-m-d H:i'), 'status' => 'completed', 'discount_type' => 'none', 'discount_value' => 0,
            'products' => [['id' => $high->id, 'quantity' => 1, 'price' => 9000, 'subtotal' => 9000], ['id' => $low->id, 'quantity' => 1, 'price' => 9000, 'subtotal' => 9000]],
        ])->assertSessionHasNoErrors());

        expect($creditLocks)->not->toBeEmpty()->and($saleLocks)->not->toBeEmpty();
        foreach ([...$creditLocks, ...$saleLocks] as $bindings) {
            expect($bindings)->toBe([$low->id, $high->id]);
        }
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
            ->and($rows[$held->id]['held_stock'])->toBe(6)
            ->and($rows[$held->id])->not->toHaveKey('reserved_stock')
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

        expect(errorsOf())->toContain('No se puede dejar el stock en 5: hay 6 unidades apartadas en créditos; cancela o entrega esos créditos antes.')
            ->and($this->product->fresh()->stock)->toBe(10);
    })->with(['out', 'write_off', 'supplier_return']);

    it('lets the free units go', function () use ($withdraw) {
        $withdraw('out', 4)->assertSessionHasNoErrors();

        expect($this->product->fresh()->stock)->toBe(6);
    });

    it('refuses a count or an adjustment that leaves fewer units than are held, and accepts one that covers them', function () use ($withdraw) {
        $withdraw('adjustment', 3)->assertSessionHasErrors('quantity');
        expect(errorsOf())->toContain('hay 6 unidades apartadas en créditos')->and($this->product->fresh()->stock)->toBe(10);

        $withdraw('adjustment', 6)->assertSessionHasNoErrors();
        expect($this->product->fresh()->stock)->toBe(6);
    });

    it('refuses to set the stock below what is held from the product page', function () {
        $this->actingAs($this->admin)->post(route('products.update-stock', $this->product), ['stock' => 3, 'operation' => 'set'])->assertSessionHasErrors('stock');
        expect($this->product->fresh()->stock)->toBe(10);

        $this->actingAs($this->admin)->post(route('products.update-stock', $this->product), ['stock' => 7, 'operation' => 'set'])->assertSessionHasNoErrors();
        expect($this->product->fresh()->stock)->toBe(7);
    });

    it('never blocks an entry', function () use ($withdraw) {
        $withdraw('ingreso', 5)->assertSessionHasNoErrors();

        expect($this->product->fresh()->stock)->toBe(15);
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

        expect(errorsOf())->toContain('cancela o entrega esos créditos antes');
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

        expect(errorsOf())->toContain('No se puede dejar el stock en 5: hay 6 unidades apartadas');
        app(TenantManager::class)->runAs($this->tenant, fn () => expect($product->fresh()->stock)->toBe(8));
    });

    it('lets the expired units go while the good ones cover what is held, and refuses a withdrawal that takes good units', function (string $how) {
        [$product, , , $credit] = lotsWorld($this->admin, $this->tenant, ['G' => [today()->addYear()->toDateString(), 8], 'E' => [today()->addDay()->toDateString(), 6]], 14, 6);
        app(TenantManager::class)->runAs($this->tenant, fn () => ProductBatch::query()->where('batch_number', 'E')->update(['expires_at' => today()->subMonth()->toDateString()]));
        $expired = app(TenantManager::class)->runAs($this->tenant, fn () => ProductBatch::query()->where('batch_number', 'E')->firstOrFail());
        $good = app(TenantManager::class)->runAs($this->tenant, fn () => ProductBatch::query()->where('batch_number', 'G')->firstOrFail());

        $writeOff = fn (ProductBatch $lot, int $quantity) => $this->actingAs($this->admin)->post(route('batches.write-off', $lot->id), ['quantity' => $quantity, 'reason' => 'damaged', 'destination' => 'write_off']);
        $manual = fn (string $type, int $quantity) => $this->actingAs($this->admin)->post(route('stock-movements.store'), ['product_id' => $product->id, 'type' => $type, 'quantity' => $quantity, 'movement_date' => now()->format('Y-m-d')]);

        if ($how === 'lot') {
            $writeOff($expired, 6)->assertSessionHasNoErrors();
        } else {
            $manual($how, 6)->assertSessionHasNoErrors();
        }
        app(TenantManager::class)->runAs($this->tenant, fn () => expect($product->fresh()->stock)->toBe(8));

        $writeOff($good, 3)->assertSessionHasErrors('quantity');
        expect(errorsOf())->toContain('hay 6 unidades apartadas');
        app(TenantManager::class)->runAs($this->tenant, fn () => expect($product->fresh()->stock)->toBe(8));
    })->with(['lot', 'write_off', 'supplier_return']);

    it('lets expired units go when the good ones are already short of what is held', function () {
        [$product] = lotsWorld($this->admin, $this->tenant, ['G' => [today()->addYear()->toDateString(), 2], 'E' => [today()->addDay()->toDateString(), 6]], 8, 6);
        app(TenantManager::class)->runAs($this->tenant, fn () => ProductBatch::query()->where('batch_number', 'E')->update(['expires_at' => today()->subMonth()->toDateString()]));
        $expired = app(TenantManager::class)->runAs($this->tenant, fn () => ProductBatch::query()->where('batch_number', 'E')->firstOrFail());

        $this->actingAs($this->admin)->post(route('batches.write-off', $expired->id), ['quantity' => 6, 'reason' => 'damaged', 'destination' => 'write_off'])->assertSessionHasNoErrors();

        app(TenantManager::class)->runAs($this->tenant, fn () => expect($product->fresh()->only(['stock', 'reserved_stock']))->toBe(['stock' => 2, 'reserved_stock' => 6]));
    });

    it('offers the same available units on the credit form as the server accepts', function () {
        [$product] = lotsWorld($this->admin, $this->tenant, ['G' => [today()->addYear()->toDateString(), 4], 'E' => [today()->addDay()->toDateString(), 6]], 10, 2);
        app(TenantManager::class)->runAs($this->tenant, fn () => ProductBatch::query()->where('batch_number', 'E')->update(['expires_at' => today()->subMonth()->toDateString()]));

        $rows = collect($this->actingAs($this->admin)->get(route('credits.create'))->assertOk()->viewData('page')['props']['products'])->keyBy('id');

        expect($rows[$product->id]['available_stock'])->toBe(2)->and($rows[$product->id])->not->toHaveKey('reserved_stock');
    });
});
