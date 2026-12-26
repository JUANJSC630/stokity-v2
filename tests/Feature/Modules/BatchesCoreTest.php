<?php

use App\Authorization\DefaultRoleProvisioner;
use App\Authorization\PermissionCatalog;
use App\Models\BatchMovement;
use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\Category;
use App\Models\Client;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantManager;
use App\Tenancy\TenantProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

/**
 * M1a of PLAN-MODULOS-DROGUERIA: the core of the optional "batches" module.
 * products.stock stays the single source of truth; lots only say how much of
 * it is under each lot number. With the module off nothing changes.
 */
beforeEach(fn () => $this->seed(PermissionSeeder::class));

afterEach(fn () => app(TenantManager::class)->forget());

/**
 * @param  array<string, bool>  $features
 * @return array{tenant: Tenant, admin: User, branch: Branch, product: Product, client: Client}
 */
function lotWorld(string $name, array $features = ['batches' => true]): array
{
    $tenant = app(TenantProvisioner::class)->create([
        'business_name' => $name,
        'admin_name' => "{$name} Admin",
        'admin_email' => str($name)->slug().'@lots.test',
        'admin_password' => 'password123',
    ]);
    $tenant->forceFill(['features' => $features ?: null])->save();
    $tenant = $tenant->fresh();

    $admin = User::allTenants()->where('tenant_id', $tenant->id)->where('role', 'administrador')->firstOrFail();

    [$product, $client] = app(TenantManager::class)->runAs($tenant, function () use ($admin) {
        BusinessSetting::getSettings()->update(['require_cash_session' => false]);

        return [
            Product::factory()->create([
                'name' => 'Amoxicilina 500',
                'branch_id' => $admin->branch_id,
                'category_id' => Category::factory()->create()->id,
                'stock' => 0,
                'sale_price' => 1000,
                'tax' => 0,
                'status' => true,
            ]),
            Client::query()->firstOrFail(),
        ];
    });

    return ['tenant' => $tenant, 'admin' => $admin, 'branch' => Branch::allTenants()->findOrFail($admin->branch_id), 'product' => $product, 'client' => $client];
}

function lotFeatures(array $world, array $features): void
{
    $world['tenant']->forceFill(['features' => $features ?: null])->save();
}

function receive(array $world, int $quantity, ?string $lot = null, ?string $expires = null, array $extra = []): \Illuminate\Testing\TestResponse
{
    return test()->actingAs($world['admin'])->post(route('stock-movements.store'), array_merge([
        'product_id' => $world['product']->id,
        'type' => 'ingreso',
        'quantity' => $quantity,
        'movement_date' => now()->format('Y-m-d H:i'),
        'batch_number' => $lot,
        'expires_at' => $expires,
    ], $extra));
}

function moveStock(array $world, string $type, int $quantity): \Illuminate\Testing\TestResponse
{
    return test()->actingAs($world['admin'])->post(route('stock-movements.store'), [
        'product_id' => $world['product']->id,
        'type' => $type,
        'quantity' => $quantity,
        'movement_date' => now()->format('Y-m-d H:i'),
    ]);
}

function sell(array $world, int $quantity): \Illuminate\Testing\TestResponse
{
    $total = $quantity * 1000;

    return test()->actingAs($world['admin'])->post(route('sales.store'), [
        'branch_id' => $world['branch']->id,
        'client_id' => $world['client']->id,
        'seller_id' => $world['admin']->id,
        'net' => $total,
        'total' => $total,
        'amount_paid' => $total,
        'change_amount' => 0,
        'payment_method' => 'cash',
        'date' => now()->format('Y-m-d H:i'),
        'status' => 'completed',
        'discount_type' => 'none',
        'discount_value' => 0,
        'notes' => null,
        'products' => [['id' => $world['product']->id, 'quantity' => $quantity, 'price' => 1000, 'subtotal' => $total]],
    ]);
}

/** @return array<string, int> lot number => remaining */
function lotsLeft(array $world): array
{
    return ProductBatch::allTenants()->where('product_id', $world['product']->id)->orderBy('id')->pluck('quantity_remaining', 'batch_number')->all();
}

function stockOf(array $world): int
{
    return Product::allTenants()->findOrFail($world['product']->id)->stock;
}

function lotTableQueries(callable $request): int
{
    $count = 0;
    DB::listen(function (\Illuminate\Database\Events\QueryExecuted $query) use (&$count): void {
        if (str_contains($query->sql, 'product_batches') || str_contains($query->sql, 'batch_movements')) {
            $count++;
        }
    });
    $request();

    return $count;
}

describe('module off', function () {
    it('ignores lot fields and touches no lot table on receipts, sales, returns and the product screen', function () {
        $world = lotWorld('Sin Lotes', features: []);

        $queries = lotTableQueries(function () use ($world) {
            receive($world, 10, 'A1', now()->addYear()->toDateString())->assertSessionHasNoErrors();
            sell($world, 3)->assertSessionHasNoErrors();
            moveStock($world, 'write_off', 1)->assertSessionHasNoErrors();
            $this->actingAs($world['admin'])->get(route('products.show', $world['product']))
                ->assertInertia(fn (AssertableInertia $page) => $page->missing('lots'));
        });

        expect($queries)->toBe(0)
            ->and(stockOf($world))->toBe(6)
            ->and(ProductBatch::allTenants()->count())->toBe(0);
    });

    it('denies and hides the batch permissions, even for the administrator', function () {
        $world = lotWorld('Permisos Ocultos', features: []);

        expect(app(TenantManager::class)->runAs($world['tenant'], fn () => $world['admin']->can('batches.view')))->toBeFalse();

        $this->actingAs($world['admin'])->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('auth.permissions', fn ($names) => ! collect($names)->contains('batches.view')));
    });

    it('denies a hidden permission asked for by its numeric id too', function () {
        $world = lotWorld('Por ID', features: []);
        $id = \Spatie\Permission\Models\Permission::where('name', 'batches.view')->value('id');

        expect(app(TenantManager::class)->runAs($world['tenant'], fn () => $world['admin']->hasPermissionTo($id)))->toBeFalse();
    });

    it('drops a kept hidden permission once the editor removes what it requires', function () {
        $world = lotWorld('Requisitos', features: []);

        $saved = PermissionCatalog::forRole(['products.view'], ['products.view', 'stock_movements.create', 'stock_movements.view', 'batches.view', 'batches.manage'], $world['tenant']);

        expect($saved)->toContain('batches.view')
            ->not->toContain('batches.manage')
            ->not->toContain('stock_movements.create');
    });

    it('keeps batch permissions out of the role editor and never strips them from a role', function () {
        $world = lotWorld('Editor de Roles', features: []);
        $role = app(TenantManager::class)->runAs($world['tenant'], fn () => Role::where('tenant_id', $world['tenant']->id)->where('name', DefaultRoleProvisioner::VENDEDOR)->firstOrFail());

        $this->actingAs($world['admin'])->get(route('settings.roles.create'))
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('permissionsByModule.batches'));

        $kept = app(TenantManager::class)->runAs($world['tenant'], fn () => $role->permissions->pluck('name')->reject(fn ($n) => str_starts_with($n, 'batches.'))->values()->all());
        $this->actingAs($world['admin'])->put(route('settings.roles.update', $role), [
            'name' => $role->name,
            'description' => $role->description,
            'data_scope' => $role->data_scope,
            'permissions' => $kept,
        ])->assertSessionHasNoErrors();

        $after = app(TenantManager::class)->runAs($world['tenant'], fn () => $role->fresh()->permissions->pluck('name'));
        expect($after)->toContain('batches.view');
    });
});

describe('receiving', function () {
    it('opens a lot per number and expiry date, and adds to an existing one', function () {
        $world = lotWorld('Recepción');
        $date = now()->addMonths(8)->toDateString();

        receive($world, 10, 'A1', $date)->assertSessionHasNoErrors();
        receive($world, 5, 'A1', $date)->assertSessionHasNoErrors();
        receive($world, 4, 'A1', now()->addMonths(9)->toDateString(), ['confirm_lot' => true])->assertSessionHasNoErrors();
        receive($world, 3, 'B7')->assertSessionHasNoErrors();
        receive($world, 2)->assertSessionHasNoErrors();

        $lots = ProductBatch::allTenants()->where('product_id', $world['product']->id)->orderBy('id')->get();
        expect($lots)->toHaveCount(3)
            ->and($lots[0]->only(['batch_number', 'quantity_received', 'quantity_remaining']))->toBe(['batch_number' => 'A1', 'quantity_received' => 15, 'quantity_remaining' => 15])
            ->and($lots[1]->quantity_remaining)->toBe(4)
            ->and($lots[2]->expires_at)->toBeNull()
            ->and($lots[0]->tenant_id)->toBe($world['tenant']->id)
            ->and(stockOf($world))->toBe(24);

        $this->actingAs($world['admin'])->get(route('products.show', $world['product']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('lots.items', 3)
                ->where('lots.unassigned', 2));
    });

    it('treats the same expiry date written differently as the same lot', function () {
        $world = lotWorld('Formato de Fecha');

        receive($world, 4, 'A1', '2027-01-01')->assertSessionHasNoErrors();
        receive($world, 3, 'A1', 'January 1 2027')->assertSessionHasNoErrors();

        expect(lotsLeft($world))->toBe(['A1' => 7]);
    });

    it('rejects invalid lot data and saves nothing', function (array $fields, string $error) {
        $world = lotWorld('Datos Inválidos');

        receive($world, 5, extra: $fields)->assertSessionHasErrors($error);

        expect(stockOf($world))->toBe(0)->and(ProductBatch::allTenants()->count())->toBe(0);
    })->with([
        'lot too long' => [['batch_number' => str_repeat('X', 65)], 'batch_number'],
        'not a date' => [['batch_number' => 'A1', 'expires_at' => 'mañana'], 'expires_at'],
    ]);

    it('ignores lot fields on anything but an incoming movement', function () {
        $world = lotWorld('Solo Ingresos');
        receive($world, 10, 'A1', now()->addYear()->toDateString());

        test()->actingAs($world['admin'])->post(route('stock-movements.store'), [
            'product_id' => $world['product']->id, 'type' => 'adjustment', 'quantity' => 15,
            'movement_date' => now()->format('Y-m-d H:i'), 'batch_number' => 'Z9', 'expires_at' => 'no-es-fecha',
        ])->assertSessionHasNoErrors();

        expect(lotsLeft($world))->toBe(['A1' => 10])->and(stockOf($world))->toBe(15);
    });
});

describe('selling and taking stock out', function () {
    it('takes from the oldest lot first while FEFO is off', function () {
        $world = lotWorld('FIFO');
        receive($world, 5, 'VIEJO', now()->addYear()->toDateString());
        receive($world, 5, 'NUEVO', now()->addMonth()->toDateString());

        sell($world, 7)->assertSessionHasNoErrors();

        expect(lotsLeft($world))->toBe(['VIEJO' => 0, 'NUEVO' => 3]);
        expect((int) BatchMovement::allTenants()->where('type', 'consumption')->sum('quantity'))->toBe(-7);
    });

    it('takes from the lot that expires first with FEFO, dateless lots last', function () {
        $world = lotWorld('FEFO', ['batches' => true, 'batches.fefo' => true]);
        receive($world, 5, 'SIN-FECHA');
        receive($world, 5, 'LEJANO', now()->addYear()->toDateString());
        receive($world, 5, 'CERCANO', now()->addMonth()->toDateString());

        sell($world, 8)->assertSessionHasNoErrors();

        expect(lotsLeft($world))->toBe(['SIN-FECHA' => 5, 'LEJANO' => 2, 'CERCANO' => 0]);
    });

    it('takes from "sin lote" once the lots run out, and never more than the stock', function () {
        $world = lotWorld('Sin Lote');
        receive($world, 3, 'A1', now()->addYear()->toDateString());
        receive($world, 4);

        sell($world, 5)->assertSessionHasNoErrors();
        expect(lotsLeft($world))->toBe(['A1' => 0])->and(stockOf($world))->toBe(2);

        sell($world, 3)->assertSessionHasErrors();
        expect(stockOf($world))->toBe(2);
    });

    it('applies manual outs, write-offs and adjustments to the lots', function () {
        $world = lotWorld('Ajustes');
        receive($world, 10, 'A1', now()->addYear()->toDateString());

        moveStock($world, 'out', 2);
        moveStock($world, 'write_off', 1);
        moveStock($world, 'adjustment', 4);
        expect(lotsLeft($world))->toBe(['A1' => 4]);

        moveStock($world, 'adjustment', 9);
        expect(lotsLeft($world))->toBe(['A1' => 4])->and(stockOf($world))->toBe(9);
    });

    it('sends returned and cancelled units to "sin lote" without touching the lots', function () {
        $world = lotWorld('Devoluciones');
        receive($world, 10, 'A1', now()->addYear()->toDateString());
        sell($world, 4);
        $sale = app(TenantManager::class)->runAs($world['tenant'], fn () => \App\Models\Sale::query()->latest('id')->firstOrFail());

        $this->actingAs($world['admin'])->delete(route('sales.destroy', $sale))->assertRedirect();

        expect(lotsLeft($world))->toBe(['A1' => 6])->and(stockOf($world))->toBe(10);
    });

    it('records every lot change against the stock movement that caused it', function () {
        $world = lotWorld('Libro');
        receive($world, 10, 'A1', now()->addYear()->toDateString());
        sell($world, 2);

        expect(BatchMovement::allTenants()->whereNull('stock_movement_id')->count())->toBe(0)
            ->and(BatchMovement::allTenants()->pluck('type')->all())->toBe(['receipt', 'consumption']);
    });
});

describe('every stock path', function () {
    it('applies the lots for any caller of StockMovementService::record(), like the credit strategies', function () {
        $world = lotWorld('Créditos');
        receive($world, 6, 'A1', now()->addYear()->toDateString());

        app(TenantManager::class)->runAs($world['tenant'], function () use ($world) {
            DB::transaction(function () use ($world) {
                $product = Product::query()->lockForUpdate()->findOrFail($world['product']->id);
                $previous = $product->stock;
                $product->update(['stock' => $previous - 4]);

                app(\App\Services\StockMovementService::class)->record(
                    product: $product, type: 'out', quantity: 4, previousStock: $previous, newStock: $previous - 4,
                    branchId: $world['branch']->id, userId: $world['admin']->id, reference: 'CR-1',
                );
            });
        });

        expect(lotsLeft($world))->toBe(['A1' => 2]);
    });

    it('never touches lots for a service', function () {
        $world = lotWorld('Servicios');
        $service = app(TenantManager::class)->runAs($world['tenant'], fn () => Product::factory()->create([
            'type' => 'servicio', 'branch_id' => $world['branch']->id, 'category_id' => $world['product']->category_id, 'stock' => 0,
        ]));

        $count = app(TenantManager::class)->runAs($world['tenant'], fn () => lotTableQueries(fn () => app(\App\Services\StockMovementService::class)->record(
            product: $service, type: 'out', quantity: 1, previousStock: 1, newStock: 0, branchId: $world['branch']->id, userId: $world['admin']->id,
        )));

        expect($count)->toBe(0);
    });
});

describe('switching off after use', function () {
    it('freezes the lots while off and reconciles what was sold meanwhile, expiring first', function () {
        $world = lotWorld('Pausa', ['batches' => true]);
        receive($world, 5, 'LEJANO', now()->addYear()->toDateString());
        receive($world, 5, 'CERCANO', now()->addMonth()->toDateString());

        lotFeatures($world, ['batches' => false]);
        sell($world, 6)->assertSessionHasNoErrors();
        expect(lotsLeft($world))->toBe(['LEJANO' => 5, 'CERCANO' => 5])->and(stockOf($world))->toBe(4);

        lotFeatures($world, ['batches' => true]);
        receive($world, 1)->assertSessionHasNoErrors();

        expect(lotsLeft($world))->toBe(['LEJANO' => 4, 'CERCANO' => 0])
            ->and((int) BatchMovement::allTenants()->where('type', 'reconciliation')->sum('quantity'))->toBe(-6)
            ->and(stockOf($world))->toBe(5);
    });

    it('reconciles every product at once with the command', function () {
        $world = lotWorld('Comando');
        receive($world, 8, 'A1', now()->addYear()->toDateString());
        lotFeatures($world, []);
        sell($world, 5);
        lotFeatures($world, ['batches' => true]);

        $this->artisan('batches:reconcile', ['--tenant' => $world['tenant']->id])->assertSuccessful();

        expect(lotsLeft($world))->toBe(['A1' => 3]);
    });
});

describe('permissions', function () {
    it('grants the seller lot viewing but not lot registration', function () {
        $world = lotWorld('Vendedor');
        receive($world, 5, 'A1', now()->addYear()->toDateString());
        $seller = app(TenantManager::class)->runAs($world['tenant'], function () use ($world) {
            $user = User::factory()->create(['role' => 'vendedor', 'branch_id' => $world['branch']->id, 'status' => true]);
            $user->assignRole(DefaultRoleProvisioner::VENDEDOR);

            return $user;
        });

        // The product detail itself needs products.create (existing rule), so
        // the seller's lot view comes with M1b's expiry page; here only the grant.
        expect(app(TenantManager::class)->runAs($world['tenant'], fn () => [$seller->can('batches.view'), $seller->can('batches.manage')]))
            ->toBe([true, false]);
    });

    it('only lets the super admin switch the module and only its built options', function () {
        $world = lotWorld('Interruptores', features: []);
        $owner = User::create(['name' => 'Owner', 'email' => 'owner-lots@platform.test', 'password' => bcrypt('x'), 'role' => User::ROLE_SUPER_ADMIN, 'status' => true, 'email_verified_at' => now()]);

        $this->actingAs($world['admin'])->put("/admin/tenants/{$world['tenant']->id}/features", ['key' => 'batches', 'enabled' => true])->assertForbidden();
        $this->actingAs($owner)->put("/admin/tenants/{$world['tenant']->id}/features", ['key' => 'batches', 'enabled' => true])->assertSessionHasNoErrors();
        $this->actingAs($owner)->put("/admin/tenants/{$world['tenant']->id}/features", ['key' => 'batches.fefo', 'enabled' => true])->assertSessionHasNoErrors();
        $this->actingAs($owner)->put("/admin/tenants/{$world['tenant']->id}/features", ['key' => 'cold_chain.temperature_log', 'enabled' => true])->assertSessionHasErrors('key');

        expect($world['tenant']->fresh()->enabledFeatures())->toBe(['batches', 'batches.fefo']);
    });

    it('shows the batch permissions in the role editor once the module is on', function () {
        $world = lotWorld('Editor Encendido');

        $this->actingAs($world['admin'])->get(route('settings.roles.create'))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('permissionsByModule.batches'));
        expect(PermissionCatalog::hiddenFor($world['tenant']))->not->toContain('batches.view');
    });
});

describe('production rollout', function () {
    it('grants the new permissions to default roles additively, keeping every customization', function () {
        $world = lotWorld('Personalizado', features: []);
        $vendedor = app(TenantManager::class)->runAs($world['tenant'], function () use ($world) {
            $role = Role::where('tenant_id', $world['tenant']->id)->where('name', DefaultRoleProvisioner::VENDEDOR)->firstOrFail();
            // A business customized its Vendedor: one extra grant, one removed default.
            $role->syncPermissions([...$role->permissions->pluck('name')->reject(fn ($n) => in_array($n, ['batches.view', 'sales.refund'], true))->all(), 'reports.view']);

            return $role;
        });
        $migration = require database_path('migrations/2026_12_11_001504_grant_batches_permissions_to_default_roles.php');

        $migration->up();
        $migration->up();

        $names = app(TenantManager::class)->runAs($world['tenant'], fn () => $vendedor->fresh()->permissions->pluck('name'));
        expect($names)->toContain('batches.view')
            ->toContain('reports.view')
            ->not->toContain('sales.refund')
            ->not->toContain('batches.manage');

        $migration->down();
        expect(\Spatie\Permission\Models\Permission::where('name', 'batches.view')->exists())->toBeFalse();
    });
});

describe('two tenants', function () {
    it('keeps one tenant lots invisible to another and leaves a tenant without the module untouched', function () {
        $with = lotWorld('Con Lotes');
        $without = lotWorld('Sin Módulo', features: []);
        receive($with, 5, 'A1', now()->addYear()->toDateString());

        receive($without, 5, 'B1', now()->addYear()->toDateString());
        sell($without, 2)->assertSessionHasNoErrors();

        expect(ProductBatch::allTenants()->pluck('tenant_id')->unique()->all())->toBe([$with['tenant']->id])
            ->and(app(TenantManager::class)->runAs($without['tenant'], fn () => ProductBatch::count()))->toBe(0)
            ->and(stockOf($without))->toBe(3);
    });

    it('lets any kind of business use lots', function () {
        $hardware = lotWorld('Ferretería El Tornillo');

        receive($hardware, 20, 'TORN-2026')->assertSessionHasNoErrors();

        expect(lotsLeft($hardware))->toBe(['TORN-2026' => 20]);
    });
});
