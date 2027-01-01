<?php

use App\Authorization\DefaultRoleProvisioner;
use App\Authorization\PermissionCatalog;
use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantManager;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->tenant = Tenant::create(['name' => 'Acme', 'slug' => 'acme', 'status' => 'active']);
    app(DefaultRoleProvisioner::class)->seedFor($this->tenant);
    app(TenantManager::class)->set($this->tenant);
    $this->branch = Branch::factory()->create();
    BusinessSetting::factory()->create(['require_cash_session' => false]);
});

afterEach(fn () => app(TenantManager::class)->forget());

function quotesScopeFor(User $user): bool
{
    return test()->actingAs($user)->get(route('pos.index'))->viewData('page')['props']['quotesOwnOnlyByDefault'];
}

function quotesScopeUser(string|array $role): User
{
    $user = User::factory()->create(['role' => 'vendedor', 'branch_id' => test()->branch->id, 'status' => true]);

    if (is_array($role)) {
        $custom = Role::findOrCreate('Rol '.uniqid(), 'web');
        $custom->forceFill(['data_scope' => 'branch', 'is_system' => false, 'is_default' => false])->save();
        $role = $custom->syncPermissions(PermissionCatalog::expandWithDependencies($role));
    }

    return $user->assignRole($role);
}

it('starts with the own quotes for whoever cannot manage those of others', function () {
    expect(quotesScopeFor(quotesScopeUser(DefaultRoleProvisioner::VENDEDOR)))->toBeTrue();
});

it('starts with every quote for the roles that can delete the quotes of others', function (string $role) {
    expect(quotesScopeFor(quotesScopeUser($role)))->toBeFalse();
})->with([DefaultRoleProvisioner::ENCARGADO, DefaultRoleProvisioner::ADMINISTRADOR]);

it('does not depend on the name of the role', function () {
    $user = quotesScopeUser(DefaultRoleProvisioner::VENDEDOR);
    DB::table('roles')->where('name', DefaultRoleProvisioner::VENDEDOR)->where('tenant_id', $this->tenant->id)->update(['name' => 'Cajera']);
    app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

    expect(quotesScopeFor($user->fresh()))->toBeTrue();
});

it('follows the permission of a custom role, not its name', function () {
    $seller = quotesScopeUser(['pos.access', 'sales.create', 'sales.manage_pending']);
    $supervisor = quotesScopeUser(['pos.access', 'sales.create', 'sales.manage_pending', 'sales.delete_quotes']);

    expect(quotesScopeFor($seller))->toBeTrue()
        ->and(quotesScopeFor($supervisor))->toBeFalse();
});
