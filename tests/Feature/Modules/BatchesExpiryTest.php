<?php

use App\Authorization\DefaultRoleProvisioner;
use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\Category;
use App\Models\Client;
use App\Models\ExpiryThreshold;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Sale;
use App\Models\SaleProduct;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Batches\ExpiryTrafficLight;
use App\Tenancy\TenantManager;
use App\Tenancy\TenantProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

/**
 * M1b of PLAN-MODULOS-DROGUERIA: the expiry traffic light ("expiry_alerts")
 * and the expired-lot sale block ("block_expired") of the optional
 * "batches" module. Today is pinned so every band is exact.
 */
beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    Carbon::setTestNow('2026-12-11 10:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
    app(TenantManager::class)->forget();
});

const ALL_EXPIRY = ['batches' => true, 'batches.fefo' => true, 'batches.expiry_alerts' => true, 'batches.block_expired' => true];

/**
 * @param  array<string, bool>  $features
 * @return array{tenant: Tenant, admin: User, branch: Branch, category: Category, client: Client}
 */
function expiryWorld(string $name, array $features = ALL_EXPIRY): array
{
    $tenant = app(TenantProvisioner::class)->create([
        'business_name' => $name,
        'admin_name' => "{$name} Admin",
        'admin_email' => str($name)->slug().'@expiry.test',
        'admin_password' => 'password123',
    ]);
    $tenant->forceFill(['features' => $features ?: null])->save();

    $admin = User::allTenants()->where('tenant_id', $tenant->id)->where('role', 'administrador')->firstOrFail();
    [$category, $client] = app(TenantManager::class)->runAs($tenant, function () {
        BusinessSetting::getSettings()->update(['require_cash_session' => false]);

        return [Category::factory()->create(), Client::query()->firstOrFail()];
    });

    return ['tenant' => $tenant->fresh(), 'admin' => $admin, 'branch' => Branch::allTenants()->findOrFail($admin->branch_id), 'category' => $category, 'client' => $client];
}

/**
 * A product with lots: each lot [batch, days until expiry (null = no date), remaining, ?supplier, ?unit cost].
 *
 * @param  list<array{0: string, 1: int|null, 2: int, 3?: Supplier|null, 4?: float|null}>  $lots
 */
function expiryProduct(array $world, string $name, array $lots, array $attributes = []): Product
{
    return app(TenantManager::class)->runAs($world['tenant'], function () use ($world, $name, $lots, $attributes) {
        $product = Product::factory()->create([
            'name' => $name,
            'branch_id' => $attributes['branch_id'] ?? $world['branch']->id,
            'category_id' => $world['category']->id,
            'stock' => ($attributes['unassigned'] ?? 0) + array_sum(array_column($lots, 2)),
            'purchase_price' => $attributes['purchase_price'] ?? 1000,
            'sale_price' => 2000,
            'tax' => 0,
            'status' => true,
        ]);

        foreach ($lots as $i => $lot) {
            ProductBatch::factory()->create([
                'product_id' => $product->id,
                'batch_number' => $lot[0],
                'expires_at' => $lot[1] === null ? null : today()->addDays($lot[1])->toDateString(),
                'quantity_received' => $lot[2],
                'quantity_remaining' => $lot[2],
                'supplier_id' => ($lot[3] ?? null)?->id,
                'unit_cost' => $lot[4] ?? null,
                'received_at' => now()->subDays(30 - $i),
            ]);
        }

        return $product;
    });
}

function soldUnits(array $world, Product $product, int $units, int $daysAgo = 10): void
{
    app(TenantManager::class)->runAs($world['tenant'], function () use ($world, $product, $units, $daysAgo) {
        $sale = Sale::factory()->create([
            'branch_id' => $world['branch']->id, 'client_id' => $world['client']->id, 'seller_id' => $world['admin']->id, 'status' => 'completed',
        ]);
        $sale->forceFill(['created_at' => now()->subDays($daysAgo)])->save();
        SaleProduct::factory()->create(['sale_id' => $sale->id, 'product_id' => $product->id, 'quantity' => $units, 'price' => 2000, 'subtotal' => 2000 * $units]);
    });
}

function expirySupplier(array $world, string $name): Supplier
{
    return app(TenantManager::class)->runAs($world['tenant'], fn () => Supplier::factory()->create(['name' => $name, 'branch_id' => $world['branch']->id]));
}

function expirySell(array $world, Product $product, int $quantity): \Illuminate\Testing\TestResponse
{
    return test()->actingAs($world['admin'])->post(route('sales.store'), [
        'branch_id' => $world['branch']->id, 'client_id' => $world['client']->id, 'seller_id' => $world['admin']->id,
        'net' => 2000 * $quantity, 'total' => 2000 * $quantity, 'amount_paid' => 2000 * $quantity, 'change_amount' => 0,
        'payment_method' => 'cash', 'date' => now()->format('Y-m-d H:i'), 'status' => 'completed',
        'discount_type' => 'none', 'discount_value' => 0, 'notes' => null,
        'products' => [['id' => $product->id, 'quantity' => $quantity, 'price' => 2000, 'subtotal' => 2000 * $quantity]],
    ]);
}

function lotsOfProduct(Product $product): array
{
    return ProductBatch::allTenants()->where('product_id', $product->id)->orderBy('id')->pluck('quantity_remaining', 'batch_number')->all();
}

function pageRows(\Illuminate\Testing\TestResponse $response): \Illuminate\Support\Collection
{
    return collect($response->viewData('page')['props']['rows'])->keyBy('batch_number');
}

describe('options off', function () {
    it('keeps the page, the props and the sale block away while the options are off', function () {
        $world = expiryWorld('Solo Lotes', ['batches' => true]);
        $product = expiryProduct($world, 'Amoxicilina', [['VIEJO', -3, 5], ['NUEVO', 200, 5]]);

        $this->actingAs($world['admin'])->get(route('batches.expiring'))->assertNotFound();
        $this->actingAs($world['admin'])->get(route('dashboard'))->assertInertia(fn (AssertableInertia $page) => $page->missing('expiry'));
        $this->actingAs($world['admin'])->getJson(route('api.products.search', ['q' => 'Amoxi']))->assertJsonMissingPath('0.expiry');
        $this->actingAs($world['admin'])->get(route('products.index', ['expiry' => 'expired']))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('products.data', 1)->missing('products.data.0.expiry')->missing('filters.expiry'));
        $this->actingAs($world['admin'])->get(route('products.show', $product))
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('lots.items.0.band'));

        expirySell($world, $product, 7)->assertSessionHasNoErrors();
        expect(lotsOfProduct($product))->toBe(['VIEJO' => 0, 'NUEVO' => 3]);
    });

    it('adds no expiry query to the dashboard or the POS search of a tenant without the module', function () {
        $world = expiryWorld('Sin Módulo', []);
        app(TenantManager::class)->runAs($world['tenant'], fn () => Product::factory()->create(['name' => 'Jabón', 'branch_id' => $world['branch']->id, 'category_id' => $world['category']->id]));

        $count = 0;
        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $query) use (&$count): void {
            if (str_contains($query->sql, 'product_batches') || str_contains($query->sql, 'expiry_thresholds')) {
                $count++;
            }
        });
        $this->actingAs($world['admin'])->get(route('dashboard'))->assertOk();
        $this->actingAs($world['admin'])->getJson(route('api.products.search', ['q' => 'Jab']))->assertOk();
        $this->actingAs($world['admin'])->get(route('products.index'))->assertOk();

        expect($count)->toBe(0);
    });
});

describe('traffic light', function () {
    it('classifies by days left with the default 60 / 120 rule', function (?int $days, string $band) {
        $world = expiryWorld('Bandas');
        expiryProduct($world, 'Producto', [['L', $days, 3]]);

        expect(pageRows($this->actingAs($world['admin'])->get(route('batches.expiring')))['L']['band'])->toBe($band);
    })->with([
        'yesterday' => [-1, 'expired'],
        'today' => [0, 'red'],
        'day 60' => [60, 'red'],
        'day 61' => [61, 'yellow'],
        'day 120' => [120, 'yellow'],
        'day 121' => [121, 'green'],
        'no date' => [null, 'none'],
    ]);

    it('uses the supplier rule, then the business rule', function () {
        $world = expiryWorld('Reglas');
        $strict = expirySupplier($world, 'Biofarma');
        $other = expirySupplier($world, 'Otro');
        app(TenantManager::class)->runAs($world['tenant'], function () use ($strict) {
            ExpiryThreshold::create(['supplier_id' => null, 'red_days' => 30, 'yellow_days' => 90]);
            ExpiryThreshold::create(['supplier_id' => $strict->id, 'red_days' => 100, 'yellow_days' => null]);
        });
        expiryProduct($world, 'Insulina', [['ESTRICTO', 80, 2, $strict], ['NORMAL', 80, 2, $other], ['NEGOCIO', 40, 2]]);

        $rows = pageRows($this->actingAs($world['admin'])->get(route('batches.expiring')));

        expect($rows['ESTRICTO']['band'])->toBe('red')
            ->and($rows['NORMAL']['band'])->toBe('yellow')
            ->and($rows['NEGOCIO']['band'])->toBe('yellow')
            ->and(app(TenantManager::class)->runAs($world['tenant'], fn () => app(ExpiryTrafficLight::class)->thresholdsFor($strict->id)))
            ->toBe(['red' => 100, 'yellow' => 100, 'return_days' => null]);
    });
});

describe('the Vencimientos page', function () {
    it('totals each band, values lots at their cost and spreads the next 12 months', function () {
        $world = expiryWorld('Totales');
        expiryProduct($world, 'Amoxicilina', [['V1', -2, 4], ['R1', 20, 10, null, 500.0]], ['purchase_price' => 1000]);
        expiryProduct($world, 'Suero', [['A1', 90, 5], ['G1', 300, 8]]);

        $props = $this->actingAs($world['admin'])->get(route('batches.expiring'))->viewData('page')['props'];

        expect($props['summary']['expired'])->toBe(['lots' => 1, 'units' => 4, 'value' => 4000.0, 'returns_due' => 0, 'will_not_sell' => 0])
            ->and($props['summary']['red'])->toBe(['lots' => 1, 'units' => 10, 'value' => 5000.0, 'returns_due' => 0, 'will_not_sell' => 1])
            ->and($props['summary']['yellow']['lots'])->toBe(1)
            ->and($props['summary']['green']['lots'])->toBe(1)
            ->and($props['months'])->toHaveCount(12)
            ->and($props['months'][0]['month'])->toBe('2026-12')
            ->and(collect($props['months'])->sum('value'))->toEqual(5000 + 5000 + 8000)
            ->and($props['thresholds'])->toBe(['red' => 60, 'yellow' => 120, 'return_days' => null]);
    });

    it('estimates what will not sell at the recent pace, lots expiring first taking the sales first', function () {
        $world = expiryWorld('Ritmo');
        $product = expiryProduct($world, 'Loratadina', [['PRIMERO', 20, 10], ['SEGUNDO', 40, 30]]);
        soldUnits($world, $product, 45, daysAgo: 30);

        $rows = pageRows($this->actingAs($world['admin'])->get(route('batches.expiring')));

        // 45 units in 90 days = 0.5 a day: 10 by day 20 (PRIMERO sells out), 20 by day 40.
        expect($rows['PRIMERO']['unsold'])->toBe(0)
            ->and($rows['SEGUNDO']['unsold'])->toBe(20)
            ->and($rows['SEGUNDO']['weekly_pace'])->toEqual(3.5);
    });

    it('turns each lot into a concrete action', function () {
        $world = expiryWorld('Acciones');
        $withWindow = expirySupplier($world, 'Con plazo');
        $late = expirySupplier($world, 'Plazo pasado');
        app(TenantManager::class)->runAs($world['tenant'], function () use ($withWindow, $late) {
            ExpiryThreshold::create(['supplier_id' => $withWindow->id, 'return_days' => 15]);
            ExpiryThreshold::create(['supplier_id' => $late->id, 'return_days' => 40]);
        });
        expiryProduct($world, 'Sin ventas A', [['VENCIDO', -1, 3], ['DEVOLVER', 30, 5, $withWindow], ['TARDE', 30, 5, $late], ['EMPUJAR', 90, 5], ['VERDE-LENTO', 300, 5]]);
        $selling = expiryProduct($world, 'Vende mucho', [['ROJO-OK', 20, 2], ['AMARILLO-OK', 100, 2], ['VERDE', 300, 2]]);
        soldUnits($world, $selling, 900);

        $actions = pageRows($this->actingAs($world['admin'])->get(route('batches.expiring')))->map(fn (array $row) => $row['action']);

        expect($actions['VENCIDO']['type'])->toBe('withdraw')
            ->and($actions['VERDE-LENTO']['type'])->toBe('watch_pace')
            ->and($actions['DEVOLVER'])->toBe(['type' => 'return', 'deadline' => '2026-12-26'])
            ->and($actions['TARDE'])->toBe(['type' => 'return_late', 'deadline' => '2026-12-01'])
            ->and($actions['EMPUJAR']['type'])->toBe('push_sales')
            ->and($actions['ROJO-OK']['type'])->toBe('sell_first')
            ->and($actions['AMARILLO-OK']['type'])->toBe('watch')
            ->and($actions['VERDE']['type'])->toBe('none');
    });

    it('filters by band, supplier and product or lot, and hides other branches from a restricted user', function () {
        $world = expiryWorld('Filtros');
        $supplier = expirySupplier($world, 'Distribuidora');
        $otherBranch = app(TenantManager::class)->runAs($world['tenant'], fn () => Branch::factory()->create());
        expiryProduct($world, 'Amoxicilina', [['AMX', 10, 2, $supplier]]);
        expiryProduct($world, 'Ibuprofeno', [['IBU', 200, 2]]);
        expiryProduct($world, 'Otra sede', [['OTRA', 10, 2]], ['branch_id' => $otherBranch->id]);
        $manager = app(TenantManager::class)->runAs($world['tenant'], function () use ($world) {
            $user = User::factory()->create(['role' => 'encargado', 'branch_id' => $world['branch']->id, 'status' => true]);
            $user->assignRole(DefaultRoleProvisioner::ENCARGADO);

            return $user;
        });
        $lots = fn (User $user, array $query) => pageRows($this->actingAs($user)->get(route('batches.expiring', $query)))->keys()->sort()->values()->all();

        expect($lots($world['admin'], ['band' => 'red']))->toBe(['AMX', 'OTRA'])
            ->and($lots($world['admin'], ['supplier' => $supplier->id]))->toBe(['AMX'])
            ->and($lots($world['admin'], ['search' => 'ibupro']))->toBe(['IBU'])
            ->and($lots($world['admin'], ['search' => 'OTR']))->toBe(['OTRA'])
            ->and($lots($manager, []))->toBe(['AMX', 'IBU']);

        $this->actingAs($world['admin'])->get(route('batches.expiring', ['band' => 'morado']))->assertSessionHasErrors('band');
    });

    it('exports a CSV that neutralizes spreadsheet formulas', function () {
        $world = expiryWorld('CSV');
        expiryProduct($world, '=HYPERLINK("x")', [['L1', 10, 2]]);

        $csv = $this->actingAs($world['admin'])->get(route('batches.expiring.export'))->assertOk()->streamedContent();

        expect($csv)->toContain('Producto;Lote;Proveedor')
            ->toContain("'=HYPERLINK")
            ->toContain('L1;');
    });

    it('lists what to withdraw and label for the shelf review, without green lots', function () {
        $world = expiryWorld('Estantería');
        expiryProduct($world, 'Producto', [['VENC', -1, 1], ['ROJO', 10, 1], ['AMAR', 90, 1], ['VERDE', 300, 1]]);

        $this->actingAs($world['admin'])->get(route('batches.expiring.shelf'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('batches/shelf-list')
                ->where('groups.0.band', 'expired')->where('groups.0.rows.0.batch_number', 'VENC')
                ->where('groups.1.rows.0.batch_number', 'ROJO')
                ->where('groups.2.rows.0.batch_number', 'AMAR')
                ->has('groups', 3));
    });

    it('lets a seller with lot viewing see the page and keeps out a role without it', function () {
        $world = expiryWorld('Roles');
        [$seller, $cashier] = app(TenantManager::class)->runAs($world['tenant'], function () use ($world) {
            $seller = User::factory()->create(['role' => 'vendedor', 'branch_id' => $world['branch']->id, 'status' => true]);
            $seller->assignRole(DefaultRoleProvisioner::VENDEDOR);
            $role = \App\Models\Role::findOrCreate('Cajero', 'web');
            $role->syncPermissions(['pos.access', 'sales.create', 'products.view', 'payment_methods.view', 'clients.view']);
            $cashier = User::factory()->create(['role' => 'vendedor', 'branch_id' => $world['branch']->id, 'status' => true]);
            $cashier->assignRole($role);

            return [$seller, $cashier];
        });

        $this->actingAs($seller)->get(route('batches.expiring'))->assertOk();
        $this->actingAs($cashier)->get(route('batches.expiring'))->assertForbidden();
    });
});

describe('the traffic light elsewhere', function () {
    it('gives the catalog and the POS the first-expiring lot, the next lot sold and the expired units', function () {
        $world = expiryWorld('Insignias');
        expiryProduct($world, 'Amoxicilina', [['VENCIDO', -3, 4], ['ROJO', 30, 6], ['VERDE', 300, 10]], ['unassigned' => 2]);

        $this->actingAs($world['admin'])->getJson(route('api.products.search', ['q' => 'Amoxi']))
            ->assertJsonPath('0.expiry.band', 'expired')
            ->assertJsonPath('0.expiry.days', -3)
            ->assertJsonPath('0.expiry.next_batch', 'ROJO')
            ->assertJsonPath('0.expiry.next_band', 'red')
            ->assertJsonPath('0.expiry.expired_units', 4)
            ->assertJsonPath('0.expiry.sellable_stock', 18);

        $this->actingAs($world['admin'])->get(route('products.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('products.data.0.expiry.band', 'expired'));
    });

    it('filters the catalog by the band of the first-expiring lot', function () {
        $world = expiryWorld('Filtro Catálogo');
        expiryProduct($world, 'Rojo', [['R', 10, 1], ['G', 300, 1]]);
        expiryProduct($world, 'Verde', [['G2', 300, 1]]);
        app(TenantManager::class)->runAs($world['tenant'], fn () => Product::factory()->create(['name' => 'Sin lotes', 'branch_id' => $world['branch']->id, 'category_id' => $world['category']->id]));

        $names = fn (string $band) => collect($this->actingAs($world['admin'])->get(route('products.index', ['expiry' => $band]))->viewData('page')['props']['products']['data'])->pluck('name')->all();

        expect($names('red'))->toBe(['Rojo'])->and($names('green'))->toBe(['Verde'])->and($names('expired'))->toBe([]);
    });

    it('colours the product lots and adds the dashboard card with the next return deadline', function () {
        $world = expiryWorld('Tablero');
        $supplier = expirySupplier($world, 'Biofarma');
        app(TenantManager::class)->runAs($world['tenant'], fn () => ExpiryThreshold::create(['supplier_id' => $supplier->id, 'return_days' => 10]));
        $product = expiryProduct($world, 'Insulina', [['IG1', 30, 4, $supplier], ['IG0', -1, 1]]);

        $this->actingAs($world['admin'])->get(route('products.show', $product))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('lots.items.0.band', 'expired')->where('lots.items.1.band', 'red'));
        $this->actingAs($world['admin'])->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('expiry.summary.red.lots', 1)
                ->where('expiry.summary.expired.lots', 1)
                ->where('expiry.next_return.batch_number', 'IG1')
                ->where('expiry.next_return.return_deadline', '2026-12-31'));
    });
});

describe('blocking expired lots', function () {
    it('refuses to sell expired units and takes only good lots', function () {
        $world = expiryWorld('Bloqueo');
        $product = expiryProduct($world, 'Amoxicilina', [['VENCIDO', -3, 4], ['BUENO', 30, 6]], ['unassigned' => 2]);

        expirySell($world, $product, 9)->assertSessionHasErrors();
        expect(lotsOfProduct($product))->toBe(['VENCIDO' => 4, 'BUENO' => 6])
            ->and(Product::allTenants()->find($product->id)->stock)->toBe(12);

        expirySell($world, $product, 8)->assertSessionHasNoErrors();
        expect(lotsOfProduct($product))->toBe(['VENCIDO' => 4, 'BUENO' => 0])
            ->and(Product::allTenants()->find($product->id)->stock)->toBe(4);
    });

    it('still lets a write-off or manual out take the expired units', function () {
        $world = expiryWorld('Baja Vencidos');
        $product = expiryProduct($world, 'Amoxicilina', [['VENCIDO', -3, 4], ['BUENO', 30, 6]]);

        $this->actingAs($world['admin'])->post(route('stock-movements.store'), [
            'product_id' => $product->id, 'type' => 'write_off', 'quantity' => 4, 'movement_date' => now()->format('Y-m-d H:i'),
        ])->assertSessionHasNoErrors();

        expect(lotsOfProduct($product))->toBe(['VENCIDO' => 0, 'BUENO' => 6]);
    });

    it('blocks credits too, through the same sale intent', function () {
        $world = expiryWorld('Crédito');
        $product = expiryProduct($world, 'Amoxicilina', [['VENCIDO', -3, 4], ['BUENO', 30, 1]]);

        expect(fn () => app(TenantManager::class)->runAs($world['tenant'], fn () => DB::transaction(function () use ($world, $product) {
            $locked = Product::query()->lockForUpdate()->findOrFail($product->id);
            $previous = $locked->stock;
            $locked->update(['stock' => $previous - 3]);
            app(\App\Services\StockMovementService::class)->record(
                product: $locked, type: 'out', quantity: 3, previousStock: $previous, newStock: $previous - 3,
                branchId: $world['branch']->id, userId: $world['admin']->id, batch: \App\Services\Batches\BatchIntent::sale(),
            );
        })))->toThrow(\RuntimeException::class, 'solo hay 1 sin vencer');

        expect(lotsOfProduct($product))->toBe(['VENCIDO' => 4, 'BUENO' => 1]);
    });

    it('lets expired lots sell while the block is off', function () {
        $world = expiryWorld('Sin Bloqueo', ['batches' => true, 'batches.fefo' => true, 'batches.expiry_alerts' => true]);
        $product = expiryProduct($world, 'Amoxicilina', [['VENCIDO', -3, 4], ['BUENO', 30, 6]]);

        expirySell($world, $product, 5)->assertSessionHasNoErrors();

        expect(lotsOfProduct($product))->toBe(['VENCIDO' => 0, 'BUENO' => 5]);
    });
});

describe('review follow-ups', function () {
    it('refuses a credit before creating it when only expired units are left', function () {
        $world = expiryWorld('Crédito Previo');
        $product = expiryProduct($world, 'Amoxicilina', [['VENCIDO', -3, 4], ['BUENO', 30, 1]]);
        $create = fn (string $type) => app(TenantManager::class)->runAs($world['tenant'], fn () => app(\App\Services\Credit\CreditService::class)->create(
            ['type' => $type, 'client_id' => $world['client']->id, 'branch_id' => $world['branch']->id],
            [['product_id' => $product->id, 'quantity' => 3, 'unit_price' => 2000, 'subtotal' => 6000]],
            $world['admin'],
        ));

        expect(fn () => $create(\App\Models\CreditSale::TYPE_LAYAWAY))->toThrow(\RuntimeException::class, 'sin contar unidades vencidas');
        expect(\App\Models\CreditSale::allTenants()->count())->toBe(0)
            ->and(Product::allTenants()->find($product->id)->reserved_stock)->toBe(0);
    });

    it('checks a credit per product, not per line', function () {
        $world = expiryWorld('Crédito Líneas');
        $product = expiryProduct($world, 'Amoxicilina', [['VENCIDO', -3, 6], ['BUENO', 30, 4]]);

        expect(fn () => app(TenantManager::class)->runAs($world['tenant'], fn () => app(\App\Services\Credit\CreditService::class)->create(
            ['type' => \App\Models\CreditSale::TYPE_LAYAWAY, 'client_id' => $world['client']->id, 'branch_id' => $world['branch']->id],
            [
                ['product_id' => $product->id, 'quantity' => 3, 'unit_price' => 2000, 'subtotal' => 6000],
                ['product_id' => $product->id, 'quantity' => 3, 'unit_price' => 2000, 'subtotal' => 6000],
            ],
            $world['admin'],
        )))->toThrow(\RuntimeException::class, 'Disponible: 4');
    });

    it('counts sellable units after reconciling lots that drifted while the module was off', function () {
        $world = expiryWorld('Desfase');
        $product = expiryProduct($world, 'Amoxicilina', [['VENCIDO', -3, 8], ['BUENO', 30, 2]]);
        Product::allTenants()->whereKey($product->id)->update(['stock' => 5]);

        $this->actingAs($world['admin'])->getJson(route('api.products.search', ['q' => 'Amoxi']))
            ->assertJsonPath('0.expiry.expired_units', 3)
            ->assertJsonPath('0.expiry.sellable_stock', 2);
        expirySell($world, $product, 2)->assertSessionHasNoErrors();
        expect(lotsOfProduct($product))->toBe(['VENCIDO' => 3, 'BUENO' => 0]);
    });

    it('still caps the POS with only the block on, without showing the traffic light', function () {
        $world = expiryWorld('Solo Bloqueo', ['batches' => true, 'batches.block_expired' => true]);
        expiryProduct($world, 'Amoxicilina', [['VENCIDO', -3, 8], ['BUENO', 30, 2]]);

        $this->actingAs($world['admin'])->getJson(route('api.products.search', ['q' => 'Amoxi']))
            ->assertJsonPath('0.expiry.band', 'none')
            ->assertJsonPath('0.expiry.next_batch', null)
            ->assertJsonPath('0.expiry.sellable_stock', 2);
        $this->actingAs($world['admin'])->get(route('batches.expiring'))->assertNotFound();
    });

    it('does not let expired leftovers take sales away from later lots, nor filters change the estimate', function () {
        $world = expiryWorld('Ritmo Real');
        $supplier = expirySupplier($world, 'Solo B');
        $product = expiryProduct($world, 'Producto', [['A', 10, 100], ['B', 30, 10, $supplier]]);
        soldUnits($world, $product, 90);

        $all = pageRows($this->actingAs($world['admin'])->get(route('batches.expiring')));
        $filtered = pageRows($this->actingAs($world['admin'])->get(route('batches.expiring', ['supplier' => $supplier->id])));

        // 1 a day: A sells 10 of 100 before it expires; B gets the other 20 days and sells all 10.
        expect($all['A']['unsold'])->toBe(90)
            ->and($all['B']['unsold'])->toBe(0)
            ->and($filtered['B']['unsold'])->toBe(0);
    });

    it('counts undated lots in the total', function () {
        $world = expiryWorld('Sin Fecha');
        expiryProduct($world, 'Producto', [['SIN', null, 3], ['CON', 10, 3]]);

        $props = $this->actingAs($world['admin'])->get(route('batches.expiring'))->viewData('page')['props'];

        expect($props['summary']['total'])->toBe(2)->and($props['rows'])->toHaveCount(2);
    });

    it('lets a supplier rule set yellow alone, inheriting red', function () {
        $world = expiryWorld('Solo Amarillo');
        $supplier = expirySupplier($world, 'Proveedor');
        $owner = User::create(['name' => 'Owner', 'email' => 'owner-expiry4@platform.test', 'password' => bcrypt('x'), 'role' => User::ROLE_SUPER_ADMIN, 'status' => true, 'email_verified_at' => now()]);

        $this->actingAs($owner)->put("/admin/tenants/{$world['tenant']->id}/expiry-thresholds/suppliers/{$supplier->id}", ['red_days' => null, 'yellow_days' => 180, 'return_days' => null])
            ->assertSessionHasNoErrors();

        expect(app(TenantManager::class)->runAs($world['tenant'], fn () => app(ExpiryTrafficLight::class)->thresholdsFor($supplier->id)))
            ->toBe(['red' => 60, 'yellow' => 180, 'return_days' => null]);
    });

    it('clears a stale dashboard card when the option goes off while it is open', function () {
        $world = expiryWorld('Tablero Abierto', ['batches' => true]);
        $version = app(\App\Http\Middleware\HandleInertiaRequests::class)->version(request());

        $this->actingAs($world['admin'])
            ->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) $version, 'X-Inertia-Partial-Component' => 'dashboard', 'X-Inertia-Partial-Data' => 'metrics,expiry'])
            ->get(route('dashboard'))
            ->assertJsonPath('props.expiry', null);
    });
});

describe('super admin thresholds', function () {
    it('saves the business and supplier rules from the panel and shows them there', function () {
        $world = expiryWorld('Panel');
        $supplier = expirySupplier($world, 'Biofarma');
        $owner = User::create(['name' => 'Owner', 'email' => 'owner-expiry@platform.test', 'password' => bcrypt('x'), 'role' => User::ROLE_SUPER_ADMIN, 'status' => true, 'email_verified_at' => now()]);

        $this->actingAs($owner)->put("/admin/tenants/{$world['tenant']->id}/expiry-thresholds", ['red_days' => 90, 'yellow_days' => 180])->assertSessionHasNoErrors();
        $this->actingAs($owner)->put("/admin/tenants/{$world['tenant']->id}/expiry-thresholds/suppliers/{$supplier->id}", ['red_days' => null, 'yellow_days' => null, 'return_days' => 20])->assertSessionHasNoErrors();

        $this->actingAs($owner)->get("/admin/tenants/{$world['tenant']->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('expiryThresholds.business', ['red_days' => 90, 'yellow_days' => 180])
                ->where('expiryThresholds.suppliers.0.rule', ['red_days' => null, 'yellow_days' => null, 'return_days' => 20]));

        $this->actingAs($owner)->delete("/admin/tenants/{$world['tenant']->id}/expiry-thresholds/suppliers/{$supplier->id}")->assertSessionHasNoErrors();
        expect(ExpiryThreshold::allTenants()->whereNotNull('supplier_id')->count())->toBe(0);
    });

    it('rejects invalid rules, another tenant supplier and anyone but the super admin', function () {
        $world = expiryWorld('Validación');
        $other = expiryWorld('Ajeno');
        $foreign = expirySupplier($other, 'Del vecino');
        $owner = User::create(['name' => 'Owner', 'email' => 'owner-expiry2@platform.test', 'password' => bcrypt('x'), 'role' => User::ROLE_SUPER_ADMIN, 'status' => true, 'email_verified_at' => now()]);
        $url = "/admin/tenants/{$world['tenant']->id}/expiry-thresholds";

        $this->actingAs($owner)->put($url, ['red_days' => 90, 'yellow_days' => 30])->assertSessionHasErrors(['yellow_days' => 'El amarillo debe durar al menos tanto como el rojo.']);
        $this->actingAs($owner)->put($url, ['red_days' => 60, 'yellow_days' => 120, 'return_days' => 10])->assertSessionHasErrors('return_days');
        $this->actingAs($owner)->put($url, ['red_days' => 0, 'yellow_days' => 120])->assertSessionHasErrors('red_days');
        $this->actingAs($owner)->put("{$url}/suppliers/{$foreign->id}", ['return_days' => 5])->assertNotFound();
        $this->actingAs($world['admin'])->put($url, ['red_days' => 90, 'yellow_days' => 180])->assertForbidden();

        expect(ExpiryThreshold::allTenants()->count())->toBe(0);
    });

    it('only shows the threshold card for a tenant with the module on', function () {
        $without = expiryWorld('Sin Lotes Panel', []);
        $owner = User::create(['name' => 'Owner', 'email' => 'owner-expiry3@platform.test', 'password' => bcrypt('x'), 'role' => User::ROLE_SUPER_ADMIN, 'status' => true, 'email_verified_at' => now()]);

        $this->actingAs($owner)->get("/admin/tenants/{$without['tenant']->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('expiryThresholds'));
    });
});

describe('two tenants and switching off', function () {
    it('keeps lots and rules of one tenant out of another', function () {
        $first = expiryWorld('Droguería A');
        $second = expiryWorld('Droguería B');
        expiryProduct($first, 'Amoxicilina A', [['A1', 10, 2]]);
        app(TenantManager::class)->runAs($first['tenant'], fn () => ExpiryThreshold::create(['supplier_id' => null, 'red_days' => 5, 'yellow_days' => 6]));
        expiryProduct($second, 'Amoxicilina B', [['B1', 10, 2]]);

        $props = $this->actingAs($second['admin'])->get(route('batches.expiring'))->viewData('page')['props'];

        expect(collect($props['rows'])->pluck('batch_number')->all())->toBe(['B1'])
            ->and($props['rows'][0]['band'])->toBe('red')
            ->and($props['thresholds'])->toBe(['red' => 60, 'yellow' => 120, 'return_days' => null]);
    });

    it('keeps lots and rules when the traffic light goes off, and shows them again once on', function () {
        $world = expiryWorld('Pausa');
        expiryProduct($world, 'Amoxicilina', [['L1', 10, 2]]);
        app(TenantManager::class)->runAs($world['tenant'], fn () => ExpiryThreshold::create(['supplier_id' => null, 'red_days' => 5, 'yellow_days' => 20]));

        $world['tenant']->forceFill(['features' => ['batches' => true]])->save();
        $this->actingAs($world['admin'])->get(route('batches.expiring'))->assertNotFound();

        $world['tenant']->forceFill(['features' => ALL_EXPIRY])->save();
        expect(pageRows($this->actingAs($world['admin'])->get(route('batches.expiring')))['L1']['band'])->toBe('yellow')
            ->and(ExpiryThreshold::allTenants()->count())->toBe(1);
    });

    it('lets any kind of business use the traffic light', function () {
        $hardware = expiryWorld('Ferretería El Tornillo');
        expiryProduct($hardware, 'Pintura', [['P1', 30, 4]]);

        expect(pageRows($this->actingAs($hardware['admin'])->get(route('batches.expiring')))['P1']['band'])->toBe('red');
    });
});
