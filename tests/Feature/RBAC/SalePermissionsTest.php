<?php

use App\Authorization\DefaultRoleProvisioner;
use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\Client;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantManager;
use Database\Seeders\PermissionSeeder;
use Spatie\Permission\Models\Role;

/**
 * The POS, the sales and the quotes used to answer any signed-in user of the branch, whatever their role allowed:
 * these permissions only hid menu items.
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
    $this->product = Product::factory()->create([
        'branch_id' => $this->branch->id, 'sale_price' => 1000, 'stock' => 20, 'tax' => 0,
        'status' => true, 'type' => 'producto', 'variable_price' => false,
    ]);
});

afterEach(fn () => app(TenantManager::class)->forget());

/** A user holding a default role, or a custom role with exactly the given permissions. */
function salePermissionsUser(string|array $role): User
{
    $user = User::factory()->create(['role' => 'vendedor', 'branch_id' => test()->branch->id, 'status' => true]);

    if (is_array($role)) {
        $custom = Role::findOrCreate('Custom '.uniqid(), 'web');
        $custom->forceFill(['data_scope' => 'branch', 'is_system' => false])->save();
        $role = $custom->syncPermissions($role);
    }

    return $user->assignRole($role);
}

function salePermissionsPayload(array $overrides = []): array
{
    return [
        'source' => 'pos', 'branch_id' => test()->branch->id, 'client_id' => test()->client->id,
        'net' => 1000, 'total' => 1000, 'amount_paid' => 1000, 'change_amount' => 0,
        'payment_method' => 'cash', 'status' => 'completed', 'discount_type' => 'none', 'discount_value' => 0,
        'products' => [['id' => test()->product->id, 'quantity' => 1, 'price' => 1000, 'subtotal' => 1000]],
        ...$overrides,
    ];
}

/** @param  array<string, mixed>  $overrides */
function saleOf(User $user, array $overrides = []): Sale
{
    test()->actingAs($user)->post(route('sales.store'), salePermissionsPayload($overrides))->assertSessionHasNoErrors();

    return Sale::latest('id')->firstOrFail();
}

it('opens each page only with its permission', function (string $url, string $permission) {
    $url = str_replace('{sale}', (string) saleOf(salePermissionsUser(DefaultRoleProvisioner::VENDEDOR))->id, $url);

    $this->actingAs(salePermissionsUser(['clients.view']))->get($url)->assertForbidden();
    $this->actingAs(salePermissionsUser([$permission]))->get($url)->assertOk();
    foreach ([DefaultRoleProvisioner::VENDEDOR, DefaultRoleProvisioner::ENCARGADO, DefaultRoleProvisioner::ADMINISTRADOR] as $role) {
        $this->actingAs(salePermissionsUser($role))->get($url)->assertOk();
    }
})->with([
    'the POS' => ['/pos', 'pos.access'],
    'the list' => ['/sales', 'sales.view'],
    'a sale' => ['/sales/{sale}', 'sales.view'],
    'the form' => ['/sales/create', 'sales.create'],
    'the quotes' => ['/sales/pending', 'sales.manage_pending'],
]);

it('does not sell without sales.create', function () {
    $this->actingAs(salePermissionsUser(['pos.access', 'sales.view']))
        ->post(route('sales.store'), salePermissionsPayload())->assertForbidden();

    expect(Sale::count())->toBe(0)->and($this->product->fresh()->stock)->toBe(20);
});

it('returns whoever sells without seeing the sales to the form', function () {
    $this->actingAs(salePermissionsUser(['sales.create']))
        ->post(route('sales.store'), salePermissionsPayload(['source' => null]))->assertRedirect(route('sales.create'));

    expect(Sale::count())->toBe(1);
});

it('does not touch a quote without sales.manage_pending', function () {
    $seller = salePermissionsUser(DefaultRoleProvisioner::VENDEDOR);
    $quote = saleOf($seller, ['status' => 'pending', 'payment_method' => '', 'amount_paid' => 0]);
    $this->actingAs(salePermissionsUser(['pos.access', 'sales.create', 'sales.view']));

    $this->post(route('sales.complete', $quote), salePermissionsPayload())->assertForbidden();
    $this->patch(route('sales.pending.update', $quote), salePermissionsPayload())->assertForbidden();
    $this->delete(route('sales.pending.destroy', $quote))->assertForbidden();

    expect($quote->fresh()->status)->toBe('pending')->and($this->product->fresh()->stock)->toBe(20);
});

it('does not refund without sales.refund, nor the sale of another seller without sales.refund_any', function (array $permissions, bool $allowed) {
    $sale = saleOf(salePermissionsUser(DefaultRoleProvisioner::VENDEDOR));

    $response = $this->actingAs(salePermissionsUser($permissions))->post(route('sales.returns.store', $sale), [
        'products' => [['product_id' => $this->product->id, 'quantity' => 1]], 'reason' => 'Dañado',
    ]);

    $allowed ? $response->assertSessionHasNoErrors() : $response->assertForbidden();
    expect(SaleReturn::count())->toBe($allowed ? 1 : 0)->and($this->product->fresh()->stock)->toBe($allowed ? 20 : 19);
})->with([
    'without it' => [['sales.view'], false],
    'with it but without refund_any (sale of another seller)' => [['sales.view', 'sales.refund'], false],
    'with it and refund_any' => [['sales.view', 'sales.refund', 'sales.refund_any'], true],
]);

describe('quotes of others', function () {
    it('are deleted by whoever holds the permission', function (string|array $role, bool $allowed) {
        $quote = saleOf(salePermissionsUser(DefaultRoleProvisioner::VENDEDOR), ['status' => 'pending', 'payment_method' => '', 'amount_paid' => 0]);
        $this->actingAs(salePermissionsUser($role));

        $this->getJson(route('sales.pending'))->assertJsonFragment(['is_own' => false, 'can_delete' => $allowed]);
        $response = $this->delete(route('sales.pending.destroy', $quote));

        $allowed ? $response->assertRedirect() : $response->assertForbidden();
        expect(Sale::whereKey($quote->id)->exists())->toBe(! $allowed);
    })->with([
        'Administrador' => [DefaultRoleProvisioner::ADMINISTRADOR, true],
        'Encargado' => [DefaultRoleProvisioner::ENCARGADO, true],
        'Vendedor' => [DefaultRoleProvisioner::VENDEDOR, false],
        'custom role with it' => [['sales.manage_pending', 'sales.delete_quotes'], true],
        'custom role that deletes sales' => [['sales.manage_pending', 'sales.delete'], true],
        'custom role without it' => [['sales.manage_pending'], false],
    ]);

    it('reach existing businesses without touching what they changed in their roles', function () {
        $role = fn (string $name) => Role::where('name', $name)->firstOrFail();
        $role('Encargado')->revokePermissionTo(['sales.delete_quotes', 'expenses.view']);
        $role('Administrador')->revokePermissionTo('sales.delete_quotes');
        $migration = require database_path('migrations/2026_12_25_140000_grant_delete_quotes_permission_to_default_roles.php');

        $migration->up();
        $migration->up();

        expect($role('Administrador')->hasPermissionTo('sales.delete_quotes'))->toBeTrue()
            ->and($role('Encargado')->hasPermissionTo('sales.delete_quotes'))->toBeTrue()
            ->and($role('Encargado')->hasPermissionTo('expenses.view'))->toBeFalse()
            ->and($role('Vendedor')->hasPermissionTo('sales.delete_quotes'))->toBeFalse();
    });
});
