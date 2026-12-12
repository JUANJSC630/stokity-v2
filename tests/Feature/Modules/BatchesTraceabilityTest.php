<?php

use App\Authorization\DefaultRoleProvisioner;
use App\Authorization\PermissionCatalog;
use App\Models\BatchMovement;
use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\Category;
use App\Models\Client;
use App\Models\CreditSale;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Role;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantManager;
use App\Tenancy\TenantProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

/**
 * M1c of PLAN-MODULOS-DROGUERIA: lot traceability ("traceability") and lot
 * write-offs ("write_off") of the optional "batches" module. Every sale
 * records the lots it took while the module is on; the option decides
 * whether that is shown and whether returns go back to their lots.
 */
beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    Carbon::setTestNow('2026-12-11 10:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
    app(TenantManager::class)->forget();
});

const ALL_TRACE = ['batches' => true, 'batches.fefo' => true, 'batches.traceability' => true, 'batches.write_off' => true];

/**
 * @param  array<string, bool>  $features
 * @return array{tenant: Tenant, admin: User, branch: Branch, product: Product, client: Client}
 */
function traceWorld(string $name, array $features = ALL_TRACE): array
{
    $tenant = app(TenantProvisioner::class)->create([
        'business_name' => $name,
        'admin_name' => "{$name} Admin",
        'admin_email' => str($name)->slug().'@trace.test',
        'admin_password' => 'password123',
    ]);
    $tenant->forceFill(['features' => $features ?: null])->save();
    $tenant = $tenant->fresh();

    $admin = User::allTenants()->where('tenant_id', $tenant->id)->where('role', 'administrador')->firstOrFail();

    [$product, $client] = app(TenantManager::class)->runAs($tenant, function () use ($admin) {
        BusinessSetting::getSettings()->update(['require_cash_session' => false]);

        return [
            Product::factory()->create([
                'name' => 'Ibuprofeno 400',
                'branch_id' => $admin->branch_id,
                'category_id' => Category::factory()->create()->id,
                'stock' => 0,
                'sale_price' => 1000,
                'tax' => 0,
                'status' => true,
            ]),
            Client::factory()->create(['name' => 'María Gómez', 'phone' => '3001234567', 'document' => '1020304050']),
        ];
    });

    return ['tenant' => $tenant, 'admin' => $admin, 'branch' => Branch::allTenants()->findOrFail($admin->branch_id), 'product' => $product, 'client' => $client];
}

function traceFeatures(array $world, array $features): void
{
    $world['tenant']->forceFill(['features' => $features ?: null])->save();
}

function traceReceive(array $world, int $quantity, ?string $lot = null, ?string $expires = null, array $extra = []): void
{
    test()->actingAs($world['admin'])->post(route('stock-movements.store'), array_merge([
        'product_id' => $world['product']->id,
        'type' => 'ingreso',
        'quantity' => $quantity,
        'movement_date' => now()->format('Y-m-d H:i'),
        'batch_number' => $lot,
        'expires_at' => $expires,
    ], $extra))->assertSessionHasNoErrors();
}

function traceSell(array $world, int $quantity): Sale
{
    $total = $quantity * 1000;

    test()->actingAs($world['admin'])->post(route('sales.store'), [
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
    ])->assertSessionHasNoErrors();

    return Sale::allTenants()->where('tenant_id', $world['tenant']->id)->latest('id')->firstOrFail();
}

function traceReturn(array $world, Sale $sale, int $quantity): void
{
    test()->actingAs($world['admin'])->post(route('sales.returns.store', $sale->id), [
        'products' => [['product_id' => $world['product']->id, 'quantity' => $quantity]],
        'reason' => 'Cliente devolvió',
    ])->assertSessionHasNoErrors();
}

/** @return array<string, int> lot number => remaining */
function traceLots(array $world): array
{
    return ProductBatch::allTenants()->where('product_id', $world['product']->id)->orderBy('id')->pluck('quantity_remaining', 'batch_number')->all();
}

function traceStock(array $world): int
{
    return Product::allTenants()->findOrFail($world['product']->id)->stock;
}

function traceLot(array $world, string $number): ProductBatch
{
    return ProductBatch::allTenants()->where('product_id', $world['product']->id)->where('batch_number', $number)->firstOrFail();
}

function writeOff(array $world, ProductBatch $lot, array $payload, ?User $as = null): \Illuminate\Testing\TestResponse
{
    return test()->actingAs($as ?? $world['admin'])->post(route('batches.write-off', $lot->id), $payload + [
        'reason' => 'expired',
        'destination' => 'write_off',
    ]);
}

function traceQueries(callable $request): int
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

function traceUser(array $world, string $role, array $permissions = []): User
{
    return app(TenantManager::class)->runAs($world['tenant'], function () use ($world, $role, $permissions) {
        $user = User::factory()->create(['role' => 'vendedor', 'branch_id' => $world['branch']->id, 'status' => true]);

        if ($permissions === []) {
            $user->assignRole($role);
        } else {
            $custom = Role::create(['name' => $role, 'guard_name' => 'web', 'tenant_id' => $world['tenant']->id]);
            $custom->syncPermissions($permissions);
            $user->assignRole($custom);
        }

        return $user;
    });
}

describe('module and options off', function () {
    it('changes nothing for a tenant without the module: no lot queries, no routes, no props', function () {
        $world = traceWorld('Sin Lotes', features: []);
        traceReceive($world, 5);

        $queries = traceQueries(function () use ($world) {
            traceReturn($world, traceSell($world, 3), 1);
            test()->actingAs($world['admin'])->delete(route('sales.destroy', traceSell($world, 1)->id))->assertRedirect();
            test()->actingAs($world['admin'])->get(route('sales.show', traceSell($world, 1)->id))
                ->assertInertia(fn (AssertableInertia $page) => $page->missing('lots'));
        });

        expect($queries)->toBe(0)->and(traceStock($world))->toBe(2);
        $this->actingAs($world['admin'])->get('/batches/trace?search=A')->assertNotFound();
        $this->actingAs($world['admin'])->post('/batches/1/write-off', ['quantity' => 1])->assertNotFound();
    });

    it('keeps the trace page, the write-off and the sale lots closed while their options are off', function () {
        $world = traceWorld('Solo Núcleo', features: ['batches' => true]);
        traceReceive($world, 5, 'A1', '2027-06-01');
        $sale = traceSell($world, 2);

        $this->actingAs($world['admin'])->get('/batches/trace?search=A1')->assertNotFound();
        writeOff($world, traceLot($world, 'A1'), ['quantity' => 1])->assertNotFound();
        $this->actingAs($world['admin'])->get(route('sales.show', $sale->id))->assertInertia(fn (AssertableInertia $page) => $page->missing('lots'));

        expect(PermissionCatalog::hiddenFor($world['tenant']->fresh()))->toContain('batches.write_off')
            ->and(app(TenantManager::class)->runAs($world['tenant'], fn () => $world['admin']->fresh()->can('batches.write_off')))->toBeFalse();
    });

    it('still records which lots a sale took, so turning traceability on later shows past sales', function () {
        $world = traceWorld('Registro', features: ['batches' => true]);
        traceReceive($world, 5, 'A1', '2027-06-01');
        $sale = traceSell($world, 2);

        expect(BatchMovement::allTenants()->where('sale_id', $sale->id)->pluck('quantity')->all())->toBe([-2]);

        traceFeatures($world, ['batches' => true, 'batches.traceability' => true]);
        $this->actingAs($world['admin'])->get(route('sales.show', $sale->id))
            ->assertInertia(fn (AssertableInertia $page) => $page->where("lots.{$world['product']->id}.0.batch_number", 'A1')
                ->where("lots.{$world['product']->id}.0.quantity", 2));
    });

    it('leaves returns without lot when traceability is off', function () {
        $world = traceWorld('Devolución Sin Rastreo', features: ['batches' => true]);
        traceReceive($world, 5, 'A1', '2027-06-01');
        $sale = traceSell($world, 3);
        traceReturn($world, $sale, 2);

        expect(traceLots($world))->toBe(['A1' => 2])->and(traceStock($world))->toBe(4);
    });
});

describe('traceability', function () {
    it('records the lot of each sale line, in FEFO order, and shows it on the sale', function () {
        $world = traceWorld('Rastreo');
        traceReceive($world, 5, 'LEJANO', '2028-01-01');
        traceReceive($world, 3, 'CERCANO', '2027-02-01');

        $sale = traceSell($world, 4);

        expect(traceLots($world))->toBe(['LEJANO' => 4, 'CERCANO' => 0])
            ->and(BatchMovement::allTenants()->where('sale_id', $sale->id)->orderBy('id')->pluck('quantity')->all())->toBe([-3, -1]);

        $this->actingAs($world['admin'])->get(route('sales.show', $sale->id))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has("lots.{$world['product']->id}", 2)
                ->where("lots.{$world['product']->id}.0.batch_number", 'CERCANO')
                ->where("lots.{$world['product']->id}.0.quantity", 3)
                ->where("lots.{$world['product']->id}.1.batch_number", 'LEJANO')
                ->where("lots.{$world['product']->id}.1.quantity", 1));
    });

    it('puts a partial return back into the lots it left from, last lot first', function () {
        $world = traceWorld('Parcial');
        traceReceive($world, 5, 'LEJANO', '2028-01-01');
        traceReceive($world, 3, 'CERCANO', '2027-02-01');
        $sale = traceSell($world, 4);

        traceReturn($world, $sale, 2);

        expect(traceLots($world))->toBe(['LEJANO' => 5, 'CERCANO' => 1])->and(traceStock($world))->toBe(6);
        $this->actingAs($world['admin'])->get(route('sales.show', $sale->id))
            ->assertInertia(fn (AssertableInertia $page) => $page->has("lots.{$world['product']->id}", 1)
                ->where("lots.{$world['product']->id}.0.batch_number", 'CERCANO')
                ->where("lots.{$world['product']->id}.0.quantity", 2));
    });

    it('never returns more to a lot than the sale took from it; the rest stays without lot', function () {
        $world = traceWorld('Sin Lote');
        traceReceive($world, 1);
        traceReceive($world, 2, 'A1', '2027-06-01');
        $sale = traceSell($world, 3);
        expect(traceLots($world))->toBe(['A1' => 0]);

        traceReturn($world, $sale, 3);

        expect(traceLots($world))->toBe(['A1' => 2])
            ->and(traceStock($world))->toBe(3)
            ->and((int) BatchMovement::allTenants()->where('type', 'return')->sum('quantity'))->toBe(2);
    });

    it('returns a cancelled sale to its lots once, even after a partial return', function () {
        $world = traceWorld('Anulada');
        traceReceive($world, 4, 'A1', '2027-06-01');
        $sale = traceSell($world, 3);
        traceReturn($world, $sale, 1);

        $this->actingAs($world['admin'])->delete(route('sales.destroy', $sale->id))->assertRedirect();

        // The cancellation adds the full 3 back to stock (existing behaviour);
        // the lot only gets what the sale still held from it.
        expect(traceLots($world))->toBe(['A1' => 4])->and(traceStock($world))->toBe(5);
    });

    it('records the sale on lots taken by a credit', function () {
        $world = traceWorld('Crédito');
        traceReceive($world, 5, 'A1', '2027-06-01');

        $this->actingAs($world['admin'])->post(route('credits.store'), [
            'type' => 'due_date',
            'client_id' => $world['client']->id,
            'branch_id' => $world['branch']->id,
            'due_date' => now()->addMonth()->toDateString(),
            'items' => [['product_id' => $world['product']->id, 'quantity' => 2, 'unit_price' => 1000, 'subtotal' => 2000]],
        ])->assertSessionHasNoErrors();

        $credit = CreditSale::allTenants()->where('tenant_id', $world['tenant']->id)->firstOrFail();
        expect($credit->sale_id)->not->toBeNull()
            ->and(BatchMovement::allTenants()->where('sale_id', $credit->sale_id)->pluck('quantity')->all())->toBe([-2]);
    });

    it('lists every sale a lot went into, with the client and what came back', function () {
        $world = traceWorld('Retiro');
        traceReceive($world, 10, 'L-2026-07', '2027-06-01');
        traceReceive($world, 10, 'OTRO', '2028-06-01');
        $first = traceSell($world, 3);
        $second = traceSell($world, 2);
        traceReturn($world, $first, 1);

        $this->actingAs($world['admin'])->get('/batches/trace?search=L-2026')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('batches/trace')
                ->has('lots', 1)
                ->where('lots.0.batch_number', 'L-2026-07')
                ->where('lots.0.remaining', 6)
                ->has('lots.0.sales', 2)
                ->where('lots.0.sales', fn ($sales) => collect($sales)->mapWithKeys(fn ($s) => [$s['code'] => [$s['sold'], $s['returned']]])->all() === [
                    $second->code => [2, 0],
                    $first->code => [3, 1],
                ])
                ->where('lots.0.sales.0.client', $world['client']->name));
    });

    it('does not count the generic walk-in client as someone to contact', function () {
        $world = traceWorld('Mostrador');
        traceReceive($world, 3, 'A1', '2027-06-01');
        $walkIn = Client::allTenants()->where('tenant_id', $world['tenant']->id)->where('name', 'Consumidor Final')->firstOrFail();
        traceSell(['client' => $walkIn] + $world, 1);

        $this->actingAs($world['admin'])->get('/batches/trace?search=A1')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('lots.0.sales.0.client', null)->where('lots.0.sales.0.phone', null));
    });

    it('treats the search as text, not a pattern, even with wildcards inside a lot number', function () {
        $world = traceWorld('Comodín');
        traceReceive($world, 2, 'A1', '2027-06-01');
        traceReceive($world, 2, 'B%1', '2027-06-01');
        traceReceive($world, 2, 'B!1', '2027-06-01');
        traceReceive($world, 2, 'B_2', '2027-06-01');
        traceReceive($world, 2, 'BX2', '2027-06-01');

        $found = fn (string $search) => collect($this->actingAs($world['admin'])->get('/batches/trace?search='.rawurlencode($search))
            ->viewData('page')['props']['lots'])->pluck('batch_number')->all();

        expect($found('%'))->toBe([])
            ->and($found('B%'))->toBe(['B%1'])
            ->and($found('B!'))->toBe(['B!1'])
            ->and($found('B_'))->toBe(['B_2']);
    });

    it('still finds the lots of a product deleted after selling out', function () {
        $world = traceWorld('Producto Borrado');
        traceReceive($world, 2, 'A1', '2027-06-01');
        traceSell($world, 2);
        app(TenantManager::class)->runAs($world['tenant'], fn () => Product::findOrFail($world['product']->id)->delete());

        $this->actingAs($world['admin'])->get('/batches/trace?search=A1')
            ->assertInertia(fn (AssertableInertia $page) => $page->has('lots', 1)
                ->where('lots.0.product', 'Ibuprofeno 400')
                ->has('lots.0.sales', 1));
    });

    it('needs sales.view on top of batches.view, and hides phones without clients.view', function () {
        $world = traceWorld('Permisos Rastreo');
        traceReceive($world, 2, 'A1', '2027-06-01');
        traceSell($world, 1);

        $noSales = traceUser($world, 'Bodega', ['products.view', 'batches.view']);
        $this->actingAs($noSales)->get('/batches/trace?search=A1')->assertForbidden();

        $noClients = traceUser($world, 'Ventas', ['products.view', 'batches.view', 'sales.view']);
        $this->actingAs($noClients)->get('/batches/trace?search=A1')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('lots.0.sales.0.client', 'María Gómez')->where('lots.0.sales.0.phone', null));
        $this->actingAs($world['admin'])->get('/batches/trace?search=A1')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('lots.0.sales.0.phone', '3001234567'));
    });
});

describe('write-off', function () {
    it('takes units out of the chosen lot and the stock together, with reason and destination', function () {
        $world = traceWorld('Baja');
        traceReceive($world, 5, 'CERCANO', '2027-02-01');
        traceReceive($world, 5, 'LEJANO', '2028-01-01');

        writeOff($world, traceLot($world, 'LEJANO'), ['quantity' => 2, 'reason' => 'damaged', 'destination' => 'write_off', 'notes' => 'Caja aplastada'])
            ->assertSessionHasNoErrors();

        $movement = StockMovement::allTenants()->latest('id')->firstOrFail();
        $entry = BatchMovement::allTenants()->where('type', 'write_off')->firstOrFail();

        expect(traceLots($world))->toBe(['CERCANO' => 5, 'LEJANO' => 3])
            ->and(traceStock($world))->toBe(8)
            ->and([$movement->type, $movement->quantity, $movement->previous_stock, $movement->new_stock])->toBe(['write_off', 2, 10, 8])
            ->and($movement->notes)->toContain('Dañado')->toContain('Caja aplastada')
            ->and([$entry->quantity, $entry->reason, $entry->destination, $entry->stock_movement_id])->toBe([-2, 'damaged', 'write_off', $movement->id]);
    });

    it('records a return to the supplier as supplier_return, with the lot supplier', function () {
        $world = traceWorld('Devolver Proveedor');
        $supplier = app(TenantManager::class)->runAs($world['tenant'], fn () => Supplier::factory()->create(['branch_id' => $world['branch']->id]));
        traceReceive($world, 4, 'A1', '2027-01-15', ['supplier_id' => $supplier->id]);

        writeOff($world, traceLot($world, 'A1'), ['quantity' => 4, 'destination' => 'supplier_return'])->assertSessionHasNoErrors();

        $movement = StockMovement::allTenants()->latest('id')->firstOrFail();
        expect([$movement->type, $movement->supplier_id])->toBe(['supplier_return', $supplier->id])
            ->and(traceLots($world))->toBe(['A1' => 0])
            ->and(traceStock($world))->toBe(0);
    });

    it('writes off an expired lot even while expired lots cannot be sold', function () {
        $world = traceWorld('Vencido', features: ALL_TRACE + ['batches.block_expired' => true]);
        traceReceive($world, 3, 'VIEJO', '2026-11-01');

        writeOff($world, traceLot($world, 'VIEJO'), ['quantity' => 3])->assertSessionHasNoErrors();

        expect(traceLots($world))->toBe(['VIEJO' => 0])->and(traceStock($world))->toBe(0);
    });

    it('refuses more units than the lot holds and changes nothing', function () {
        $world = traceWorld('Exceso');
        traceReceive($world, 3, 'A1', '2027-06-01');
        traceReceive($world, 5);

        writeOff($world, traceLot($world, 'A1'), ['quantity' => 4])->assertSessionHasErrors('quantity');

        expect(traceLots($world))->toBe(['A1' => 3])
            ->and(traceStock($world))->toBe(8)
            ->and(BatchMovement::allTenants()->where('type', 'write_off')->count())->toBe(0);
    });

    it('checks the lot after reconciling it with stock sold while the module was off', function () {
        $world = traceWorld('Reconciliar');
        traceReceive($world, 5, 'A1', '2027-06-01');
        traceFeatures($world, []);
        traceSell($world, 4);
        traceFeatures($world, ALL_TRACE);

        writeOff($world, traceLot($world, 'A1'), ['quantity' => 2])->assertSessionHasErrors('quantity');
        writeOff($world, traceLot($world, 'A1'), ['quantity' => 1])->assertSessionHasNoErrors();

        expect(traceLots($world))->toBe(['A1' => 0])->and(traceStock($world))->toBe(0);
    });

    it('validates the reason, the destination and the quantity', function (array $payload, string $field) {
        $world = traceWorld('Validación '.$field);
        traceReceive($world, 3, 'A1', '2027-06-01');

        writeOff($world, traceLot($world, 'A1'), $payload)->assertSessionHasErrors($field);
        expect(traceLots($world))->toBe(['A1' => 3]);
    })->with([
        'no quantity' => [[], 'quantity'],
        'zero' => [['quantity' => 0], 'quantity'],
        'bad reason' => [['quantity' => 1, 'reason' => 'robo'], 'reason'],
        'bad destination' => [['quantity' => 1, 'destination' => 'regalo'], 'destination'],
    ]);

    it('lets the Encargado write off but not the Vendedor', function () {
        $world = traceWorld('Roles Baja');
        traceReceive($world, 4, 'A1', '2027-06-01');

        writeOff($world, traceLot($world, 'A1'), ['quantity' => 1], traceUser($world, DefaultRoleProvisioner::VENDEDOR))->assertForbidden();
        writeOff($world, traceLot($world, 'A1'), ['quantity' => 1], traceUser($world, DefaultRoleProvisioner::ENCARGADO))->assertSessionHasNoErrors();

        expect(traceLots($world))->toBe(['A1' => 3]);
    });
});

describe('switching off after use', function () {
    it('hides the lots of a sale while traceability is off and shows them again, without losing data', function () {
        $world = traceWorld('Pausa Rastreo');
        traceReceive($world, 5, 'A1', '2027-06-01');
        $sale = traceSell($world, 2);

        traceFeatures($world, ['batches' => true]);
        $this->actingAs($world['admin'])->get(route('sales.show', $sale->id))->assertInertia(fn (AssertableInertia $page) => $page->missing('lots'));

        traceFeatures($world, ALL_TRACE);
        $this->actingAs($world['admin'])->get(route('sales.show', $sale->id))
            ->assertInertia(fn (AssertableInertia $page) => $page->where("lots.{$world['product']->id}.0.quantity", 2));
    });
});

describe('production rollout', function () {
    it('grants batches.write_off to Administrador and Encargado additively, never to Vendedor', function () {
        $world = traceWorld('Despliegue', features: []);
        $roles = fn () => app(TenantManager::class)->runAs($world['tenant'], fn () => Role::where('tenant_id', $world['tenant']->id)
            ->with('permissions')->get()->mapWithKeys(fn (Role $role) => [$role->name => $role->permissions->contains('name', 'batches.write_off')])->all());
        app(TenantManager::class)->runAs($world['tenant'], function () use ($world) {
            $role = Role::where('tenant_id', $world['tenant']->id)->where('name', DefaultRoleProvisioner::ENCARGADO)->firstOrFail();
            $role->syncPermissions([...$role->permissions->pluck('name')->reject(fn ($n) => $n === 'batches.write_off')->all(), 'reports.view']);
        });
        $migration = require database_path('migrations/2026_12_11_181024_grant_batches_write_off_permission_to_default_roles.php');

        $migration->up();
        $migration->up();

        expect($roles())->toMatchArray([
            DefaultRoleProvisioner::ADMINISTRADOR => true,
            DefaultRoleProvisioner::ENCARGADO => true,
            DefaultRoleProvisioner::VENDEDOR => false,
        ]);

        $migration->down();
        expect(\Spatie\Permission\Models\Permission::where('name', 'batches.write_off')->exists())->toBeFalse();
    });
});

describe('two tenants', function () {
    it('keeps each tenant lots, sales and write-offs to itself', function () {
        $first = traceWorld('Droguería Uno');
        $second = traceWorld('Droguería Dos');
        traceReceive($first, 5, 'MISMO', '2027-06-01');
        traceReceive($second, 5, 'MISMO', '2027-06-01');
        traceSell($first, 1);
        $secondSale = traceSell($second, 2);

        $this->actingAs($first['admin'])->get('/batches/trace?search=MISMO')
            ->assertInertia(fn (AssertableInertia $page) => $page->has('lots', 1)
                ->where('lots.0.product_id', $first['product']->id)
                ->has('lots.0.sales', 1));
        writeOff($first, traceLot($second, 'MISMO'), ['quantity' => 1])->assertNotFound();
        $this->actingAs($first['admin'])->get(route('sales.show', $secondSale->id))->assertNotFound();

        expect(traceLots($second))->toBe(['MISMO' => 3]);
    });
});
