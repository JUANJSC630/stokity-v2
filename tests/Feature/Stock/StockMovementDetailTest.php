<?php

use App\Authorization\DefaultRoleProvisioner;
use App\Models\BatchMovement;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantManager;
use Database\Seeders\PermissionSeeder;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;

function movementTestUser(Tenant $tenant, Branch $branch, string $role, ?array $permissions = null): User
{
    return app(TenantManager::class)->runAs($tenant, function () use ($branch, $role, $permissions) {
        $user = User::factory()->create(['role' => $role === DefaultRoleProvisioner::ADMINISTRADOR ? 'administrador' : 'encargado', 'branch_id' => $branch->id, 'status' => true]);
        $user->assignRole($permissions === null
            ? $role
            : Role::create(['name' => 'Personalizado '.uniqid(), 'guard_name' => 'web'])->syncPermissions($permissions));

        return $user;
    });
}

function inMovementTenant(callable $callback): mixed
{
    return app(TenantManager::class)->runAs(test()->tenant, $callback);
}

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->tenant = Tenant::create(['name' => 'Acme', 'slug' => 'acme', 'status' => 'active']);
    app(DefaultRoleProvisioner::class)->seedFor($this->tenant);

    $this->branch = inMovementTenant(fn () => Branch::factory()->create(['name' => 'Centro']));
    $this->product = inMovementTenant(fn () => Product::factory()->create(['branch_id' => $this->branch->id, 'name' => 'Collar Luna', 'code' => 'COL-001']));
    $this->admin = movementTestUser($this->tenant, $this->branch, DefaultRoleProvisioner::ADMINISTRADOR);
    $this->movement = inMovementTenant(fn () => StockMovement::factory()->create([
        'product_id' => $this->product->id,
        'branch_id' => $this->branch->id,
        'user_id' => $this->admin->id,
        'type' => 'ingreso',
        'quantity' => 12,
        'previous_stock' => 3,
        'new_stock' => 15,
        'unit_cost' => 8000,
        'reference' => 'Factura #001',
        'notes' => "Llegó el pedido\ncompleto",
        'movement_date' => '2026-12-24 15:30:00',
    ]));
});

afterEach(fn () => app(TenantManager::class)->forget());

it('shows everything recorded about the movement', function () {
    $supplier = inMovementTenant(fn () => Supplier::factory()->create(['branch_id' => $this->branch->id, 'name' => 'Joyas SAS']));
    $this->movement->forceFill(['supplier_id' => $supplier->id])->save();

    $this->actingAs($this->admin)
        ->get(route('stock-movements.show', $this->movement))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('stock-movements/show')
            ->where('movement.id', $this->movement->id)
            ->where('movement.type', 'ingreso')
            ->where('movement.quantity', 12)
            ->where('movement.previous_stock', 3)
            ->where('movement.new_stock', 15)
            ->where('movement.reference', 'Factura #001')
            ->where('movement.notes', "Llegó el pedido\ncompleto")
            ->where('movement.product.name', 'Collar Luna')
            ->where('movement.product.code', 'COL-001')
            ->where('movement.user.id', $this->admin->id)
            ->where('movement.branch.name', 'Centro')
            ->where('movement.supplier.name', 'Joyas SAS')
            ->where('movement.lots', [])
            ->missing('movement.tenant_id')
            ->missing('movement.user.email')
            ->missing('movement.product.purchase_price'));
});

it('lists the lots the movement touched', function () {
    $batch = inMovementTenant(fn () => ProductBatch::factory()->create(['product_id' => $this->product->id, 'batch_number' => 'L01AB', 'expires_at' => '2027-03-31']));
    inMovementTenant(fn () => BatchMovement::create([
        'product_batch_id' => $batch->id,
        'product_id' => $this->product->id,
        'stock_movement_id' => $this->movement->id,
        'user_id' => $this->admin->id,
        'type' => BatchMovement::TYPE_RECEIPT,
        'quantity' => 12,
    ]));
    inMovementTenant(fn () => BatchMovement::create([
        'product_batch_id' => $batch->id,
        'product_id' => $this->product->id,
        'type' => BatchMovement::TYPE_RECEIPT,
        'quantity' => 99,
    ]));

    $this->actingAs($this->admin)
        ->get(route('stock-movements.show', $this->movement))
        ->assertInertia(fn (Assert $page) => $page
            ->has('movement.lots', 1)
            ->where('movement.lots.0.batch_number', 'L01AB')
            ->where('movement.lots.0.expires_at', '2027-03-31')
            ->where('movement.lots.0.quantity', 12));
});

it('still opens when the product, the user or the supplier were deleted', function () {
    $supplier = inMovementTenant(fn () => Supplier::factory()->create(['branch_id' => $this->branch->id, 'name' => 'Cerrada SAS']));
    $this->movement->forceFill(['supplier_id' => $supplier->id])->save();
    $author = $this->admin;
    $viewer = movementTestUser($this->tenant, $this->branch, DefaultRoleProvisioner::ADMINISTRADOR);

    inMovementTenant(function () use ($supplier, $author) {
        $this->product->delete();
        $supplier->delete();
        $author->delete();
    });

    $this->actingAs($viewer)
        ->get(route('stock-movements.show', $this->movement))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('movement.product.name', 'Collar Luna')
            ->where('movement.product.deleted_at', fn ($value) => $value !== null)
            ->where('movement.supplier.name', 'Cerrada SAS')
            ->where('movement.user.id', $author->id));
});

it('answers without per-lot or per-relation queries', function () {
    $batch = inMovementTenant(fn () => ProductBatch::factory()->create(['product_id' => $this->product->id]));
    inMovementTenant(fn () => collect(range(1, 6))->each(fn () => BatchMovement::create([
        'product_batch_id' => $batch->id,
        'product_id' => $this->product->id,
        'stock_movement_id' => $this->movement->id,
        'type' => BatchMovement::TYPE_RECEIPT,
        'quantity' => 1,
    ])));

    DB::enableQueryLog();
    $this->actingAs($this->admin)->get(route('stock-movements.show', $this->movement))->assertOk();
    $lotQueries = collect(DB::getQueryLog())->filter(fn ($entry) => str_contains($entry['query'], 'product_batches') || str_contains($entry['query'], 'batch_movements'));

    expect($lotQueries)->toHaveCount(2);
});

it('is not served to someone without stock_movements.view', function () {
    $nobody = movementTestUser($this->tenant, $this->branch, 'custom', ['dashboard.view']);

    $this->actingAs($nobody)->get(route('stock-movements.show', $this->movement))->assertForbidden();
});

it('is not served to a guest', function () {
    $this->get(route('stock-movements.show', $this->movement))->assertRedirect(route('login'));
});

describe('branch scope', function () {
    it('opens the movements of the own branch for a user tied to one branch', function () {
        $manager = movementTestUser($this->tenant, $this->branch, DefaultRoleProvisioner::ENCARGADO);

        $this->actingAs($manager)->get(route('stock-movements.show', $this->movement))->assertOk();
    });

    it('refuses, in Spanish, a movement of another branch to a user tied to one branch', function () {
        $other = inMovementTenant(fn () => Branch::factory()->create());
        $foreignMovement = inMovementTenant(fn () => StockMovement::factory()->create([
            'product_id' => $this->product->id, 'branch_id' => $other->id, 'user_id' => $this->admin->id,
        ]));
        $manager = movementTestUser($this->tenant, $this->branch, DefaultRoleProvisioner::ENCARGADO);

        $this->actingAs($manager)
            ->get(route('stock-movements.show', $foreignMovement))
            ->assertForbidden()
            ->assertSee('No tienes acceso a este movimiento.');
    });

    it('lets an administrator open the movements of any branch', function () {
        $other = inMovementTenant(fn () => Branch::factory()->create());
        $foreignMovement = inMovementTenant(fn () => StockMovement::factory()->create([
            'product_id' => $this->product->id, 'branch_id' => $other->id, 'user_id' => $this->admin->id,
        ]));

        $this->actingAs($this->admin)->get(route('stock-movements.show', $foreignMovement))->assertOk();
    });
});

it('does not open a movement of another business', function () {
    $other = Tenant::create(['name' => 'Otro', 'slug' => 'otro', 'status' => 'active']);
    $foreign = app(TenantManager::class)->runAs($other, function () {
        $branch = Branch::factory()->create();

        return StockMovement::factory()->create([
            'product_id' => Product::factory()->create(['branch_id' => $branch->id])->id,
            'branch_id' => $branch->id,
            'user_id' => User::factory()->create(['branch_id' => $branch->id])->id,
        ]);
    });

    $this->actingAs($this->admin)->get(route('stock-movements.show', $foreign->id))->assertNotFound();
});

it('does not open a movement that does not exist', function () {
    $this->actingAs($this->admin)->get(route('stock-movements.show', 999999))->assertNotFound();
});
