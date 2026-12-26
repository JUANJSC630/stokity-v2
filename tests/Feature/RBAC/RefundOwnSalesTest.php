<?php

use App\Authorization\DefaultRoleProvisioner;
use App\Authorization\PermissionCatalog;
use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\Client;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleProduct;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantManager;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * A seller returns only their own sales; "sales.refund_any" lets Encargado, Administrador and managing custom roles
 * return the sales of others.
 */
beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->tenant = Tenant::create(['name' => 'Acme', 'slug' => 'acme', 'status' => 'active']);
    app(DefaultRoleProvisioner::class)->seedFor($this->tenant);
    app(TenantManager::class)->set($this->tenant);

    $this->branch = Branch::factory()->create();
    BusinessSetting::factory()->create(['require_cash_session' => false]);
    PaymentMethod::factory()->create(['code' => 'cash', 'name' => 'Efectivo', 'is_active' => true]);
    $this->product = Product::factory()->create([
        'branch_id' => $this->branch->id, 'sale_price' => 10000, 'stock' => 10, 'tax' => 0,
        'status' => true, 'type' => 'producto', 'variable_price' => false,
    ]);
    $this->owner = refundUser(DefaultRoleProvisioner::VENDEDOR);
    $this->sale = Sale::factory()->create([
        'branch_id' => $this->branch->id, 'client_id' => Client::factory()->create()->id, 'seller_id' => $this->owner->id,
        'status' => 'completed', 'payment_method' => 'cash', 'net' => 10000, 'total' => 10000, 'amount_paid' => 10000, 'change_amount' => 0, 'date' => now(),
    ]);
    SaleProduct::create(['sale_id' => $this->sale->id, 'product_id' => $this->product->id, 'quantity' => 1, 'price' => 10000, 'subtotal' => 10000]);
    $this->payload = ['products' => [['product_id' => $this->product->id, 'quantity' => 1]], 'reason' => 'x'];
});

afterEach(fn () => app(TenantManager::class)->forget());

/** @param  string|list<string>  $role */
function refundUser(string|array $role, ?string $name = null): User
{
    $user = User::factory()->create(['role' => 'vendedor', 'branch_id' => test()->branch->id, 'status' => true]);

    if (is_array($role)) {
        $custom = Role::findOrCreate($name ?? 'Custom '.uniqid(), 'web');
        $custom->forceFill(['data_scope' => 'branch', 'is_system' => false])->save();
        $role = $custom->syncPermissions($role);
    }

    return $user->assignRole($role);
}

describe('returning a sale', function () {
    it('refuses a seller returning a sale of another seller', function () {
        $other = refundUser(DefaultRoleProvisioner::VENDEDOR);

        $this->actingAs($other)->post(route('sales.returns.store', $this->sale), $this->payload)->assertForbidden();

        expect($this->sale->saleReturns()->count())->toBe(0)->and($this->product->fresh()->stock)->toBe(10);
    });

    it('lets a seller return their own sale', function () {
        $this->actingAs($this->owner)->post(route('sales.returns.store', $this->sale), $this->payload)->assertSessionHasNoErrors();

        expect($this->sale->saleReturns()->count())->toBe(1);
    });

    it('answers every role cleanly, never with a 500', function (string|array $role, bool $ownSale, bool $allowed) {
        $user = refundUser($role);
        $sale = $ownSale ? tap($this->sale)->update(['seller_id' => $user->id]) : $this->sale;

        $response = $this->actingAs($user)->post(route('sales.returns.store', $sale), $this->payload);

        $allowed ? $response->assertSessionHasNoErrors() : $response->assertForbidden();
        expect($sale->saleReturns()->count())->toBe($allowed ? 1 : 0);
    })->with([
        'Vendedor on a sale of another' => [DefaultRoleProvisioner::VENDEDOR, false, false],
        'Vendedor on their own sale' => [DefaultRoleProvisioner::VENDEDOR, true, true],
        'Encargado on a sale of another' => [DefaultRoleProvisioner::ENCARGADO, false, true],
        'Administrador on a sale of another' => [DefaultRoleProvisioner::ADMINISTRADOR, false, true],
        'custom role with refund only, sale of another' => [['sales.view', 'sales.refund'], false, false],
        'custom role with refund only, own sale' => [['sales.view', 'sales.refund'], true, true],
        'custom role with refund and refund_any' => [['sales.view', 'sales.refund', 'sales.refund_any'], false, true],
        'custom role with refund_any but no refund' => [['sales.view', 'sales.refund_any'], false, false],
        'custom role without either' => [['sales.view'], true, false],
    ]);

    it('answers by who sold the sale, never by who wrote its quote', function (string $case, bool $allowed) {
        $user = refundUser(DefaultRoleProvisioner::VENDEDOR);
        $another = refundUser(DefaultRoleProvisioner::VENDEDOR);
        $this->sale->forceFill(match ($case) {
            'quote written by the user, charged by another seller' => ['seller_id' => $another->id, 'quoted_by_user_id' => $user->id],
            'quote written by another seller, charged by the user' => ['seller_id' => $user->id, 'quoted_by_user_id' => $another->id],
            'assigned to another seller' => ['seller_id' => $another->id, 'quoted_by_user_id' => null],
            'own sale' => ['seller_id' => $user->id, 'quoted_by_user_id' => null],
        })->save();

        $response = $this->actingAs($user)->post(route('sales.returns.store', $this->sale), $this->payload);

        $allowed ? $response->assertSessionHasNoErrors() : $response->assertForbidden();
        expect($this->sale->saleReturns()->count())->toBe($allowed ? 1 : 0);
    })->with([
        ['quote written by the user, charged by another seller', false],
        ['quote written by another seller, charged by the user', true],
        ['assigned to another seller', false],
        ['own sale', true],
    ]);

    it('refuses a manager of another branch, with a clean 403', function () {
        $otherBranch = Branch::factory()->create();
        $manager = refundUser(DefaultRoleProvisioner::ENCARGADO);
        $manager->forceFill(['branch_id' => $otherBranch->id])->save();

        $this->actingAs($manager)->post(route('sales.returns.store', $this->sale), $this->payload)->assertForbidden();
        $this->actingAs($manager)->get(route('sales.show', $this->sale))->assertForbidden();
    });

    it('keeps the sale view open to every seller of the branch', function () {
        $this->actingAs(refundUser(DefaultRoleProvisioner::VENDEDOR))->get(route('sales.show', $this->sale))->assertOk();
    });
});

describe('the Devolución button', function () {
    it('is offered only when the user may return that sale', function (string $role, bool $ownSale, bool $canRefund) {
        $user = refundUser($role);
        $sale = $ownSale ? tap($this->sale)->update(['seller_id' => $user->id]) : $this->sale;

        $this->actingAs($user)->get(route('sales.show', $sale))
            ->assertInertia(fn (Assert $page) => $page->where('canRefund', $canRefund));
    })->with([
        'Vendedor, sale of another' => [DefaultRoleProvisioner::VENDEDOR, false, false],
        'Vendedor, own sale' => [DefaultRoleProvisioner::VENDEDOR, true, true],
        'Encargado, sale of another' => [DefaultRoleProvisioner::ENCARGADO, false, true],
        'Administrador, sale of another' => [DefaultRoleProvisioner::ADMINISTRADOR, false, true],
    ]);
});

describe('what the Encargado reviews (C-09)', function () {
    it('sees a closed session of another user and the controlled register, but not the deleted sales', function () {
        $this->tenant->forceFill(['features' => ['controlled_drugs' => true]])->save();
        app(TenantManager::class)->set($this->tenant->fresh());
        $closed = \App\Models\CashSession::create([
            'branch_id' => $this->branch->id, 'opened_by_user_id' => $this->owner->id, 'user_id' => $this->owner->id,
            'status' => 'closed', 'opening_amount' => 0, 'opened_at' => now(), 'closed_at' => now(), 'closed_by_user_id' => $this->owner->id,
        ]);
        $manager = refundUser(DefaultRoleProvisioner::ENCARGADO);

        $this->actingAs($manager)->get(route('cash-sessions.show', $closed))->assertOk();
        $this->actingAs($manager)->get(route('controlled-drugs.register'))->assertOk();
        $this->actingAs($manager)->get(route('sales.deleted.index'))->assertForbidden();
    });

    it('keeps the seller out of the deleted sales', function () {
        $seller = refundUser(DefaultRoleProvisioner::VENDEDOR);

        $this->actingAs($seller)->get(route('sales.deleted.index'))->assertForbidden();
    });

    it('lets the administrator see the deleted sales', function () {
        $this->actingAs(refundUser(DefaultRoleProvisioner::ADMINISTRADOR))->get(route('sales.deleted.index'))->assertOk();
    });
});

describe('the permission', function () {
    it('is in the catalog, in Encargado and Administrador and not in Vendedor', function () {
        expect(PermissionCatalog::names())->toContain('sales.refund_any')
            ->and(DefaultRoleProvisioner::encargadoPermissions())->toContain('sales.refund_any')
            ->and(DefaultRoleProvisioner::vendedorPermissions())->not->toContain('sales.refund_any')
            ->and(PermissionCatalog::all()['sales.refund_any']['label'])->toBe('Devolver ventas de otros vendedores');
    });

    it('reaches existing businesses without touching what they changed in their roles', function () {
        $role = fn (string $name) => Role::where('name', $name)->firstOrFail();
        $cashier = Role::findOrCreate('Cajero', 'web');
        $cashier->forceFill(['is_default' => false])->save();
        $cashier->syncPermissions(['sales.view', 'sales.refund']);
        $supervisor = Role::findOrCreate('Supervisor', 'web');
        $supervisor->forceFill(['is_default' => false])->save();
        $supervisor->syncPermissions(['sales.view', 'sales.refund', 'sales.delete']);

        $role('Encargado')->revokePermissionTo(['sales.refund_any', 'expenses.view', 'cash_sessions.view_all', 'controlled_drugs.view_register']);
        $role('Administrador')->revokePermissionTo('sales.refund_any');
        $role('Vendedor')->givePermissionTo('products.view');
        $migration = require database_path('migrations/2026_12_26_120000_grant_refund_any_permission_to_default_roles.php');
        $cashReview = require database_path('migrations/2026_12_26_120100_grant_encargado_cash_review_and_controlled_register.php');

        $migration->up();
        $migration->up();
        $cashReview->up();
        $cashReview->up();
        $cashReview->down();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        expect($role('Administrador')->hasPermissionTo('sales.refund_any'))->toBeTrue()
            ->and($role('Encargado')->hasPermissionTo('sales.refund_any'))->toBeTrue()
            ->and($role('Encargado')->hasPermissionTo('expenses.view'))->toBeFalse()
            ->and($role('Vendedor')->hasPermissionTo('sales.refund_any'))->toBeFalse()
            ->and($role('Encargado')->hasPermissionTo('cash_sessions.view_all'))->toBeTrue()
            ->and($role('Encargado')->hasPermissionTo('controlled_drugs.view_register'))->toBeTrue()
            ->and($role('Encargado')->hasPermissionTo('sales.view_deleted'))->toBeFalse()
            ->and($role('Vendedor')->hasPermissionTo('cash_sessions.view_all'))->toBeFalse()
            ->and($cashier->fresh()->hasPermissionTo('sales.refund_any'))->toBeFalse()
            ->and($supervisor->fresh()->hasPermissionTo('sales.refund_any'))->toBeTrue()
            ->and(DB::table('permissions')->where('name', 'sales.refund_any')->count())->toBe(1);
    });
});
