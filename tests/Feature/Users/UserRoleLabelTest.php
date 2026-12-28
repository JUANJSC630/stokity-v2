<?php

use App\Authorization\DefaultRoleProvisioner;
use App\Models\Branch;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantManager;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->tenant = Tenant::create(['name' => 'Acme', 'slug' => 'acme', 'status' => 'active']);
    app(DefaultRoleProvisioner::class)->seedFor($this->tenant);

    [$this->admin, $this->branch] = app(TenantManager::class)->runAs($this->tenant, function () {
        $branch = Branch::create(['name' => 'Principal', 'business_name' => 'Acme', 'address' => 'x', 'phone' => 'x', 'status' => true]);
        $admin = User::create([
            'name' => 'Admin', 'email' => 'admin@acme.test', 'password' => bcrypt('x'),
            'role' => 'administrador', 'branch_id' => $branch->id, 'status' => true, 'email_verified_at' => now(),
        ]);
        $admin->assignRole(DefaultRoleProvisioner::ADMINISTRADOR);

        return [$admin, $branch];
    });

    $customRoleId = app(TenantManager::class)->runAs($this->tenant, fn () => Role::create([
        'name' => 'Auditor de ventas', 'tenant_id' => $this->tenant->id, 'guard_name' => 'web',
        'data_scope' => 'branch', 'is_default' => false, 'is_system' => false,
    ])->id);

    $this->actingAs($this->admin)->post(route('users.store'), [
        'name' => 'Persona Auditora', 'email' => 'auditor@acme.test', 'role_id' => $customRoleId,
        'branch_id' => $this->branch->id, 'password' => 'password123', 'password_confirmation' => 'password123',
    ])->assertRedirect(route('users.index'));
});

function usersListed(?string $search = null): array
{
    $query = $search === null ? [] : ['search' => $search];

    return test()->actingAs(test()->admin)->get(route('users.index', $query))->viewData('page')['props']['users']['data'];
}

it('lists the name of the custom role instead of the legacy column', function () {
    $auditor = collect(usersListed())->firstWhere('email', 'auditor@acme.test');

    expect($auditor['role_names'])->toBe(['Auditor de ventas'])
        ->and($auditor['role'])->toBe('encargado');
});

it('lists the system role names as the business sees them', function () {
    $admin = collect(usersListed())->firstWhere('email', 'admin@acme.test');

    expect($admin['role_names'])->toBe(['Administrador']);
});

it('finds a user searching by the name of its custom role', function () {
    expect(collect(usersListed('Auditor de ventas'))->pluck('email')->all())->toBe(['auditor@acme.test']);
});

it('does not match a custom role user through the legacy column', function () {
    expect(collect(usersListed('encargado'))->pluck('email')->all())->not->toContain('auditor@acme.test');
});

it('still finds a user that has no role row through the legacy column', function () {
    app(TenantManager::class)->runAs($this->tenant, function () {
        $legacy = User::create([
            'name' => 'Antiguo', 'email' => 'antiguo@acme.test', 'password' => bcrypt('x'),
            'role' => 'vendedor', 'branch_id' => $this->branch->id, 'status' => true, 'email_verified_at' => now(),
        ]);
        DB::table('model_has_roles')->where('model_id', $legacy->id)->delete();
    });

    $found = collect(usersListed('vendedor'));

    expect($found->pluck('email')->all())->toBe(['antiguo@acme.test'])
        ->and($found->first()['role_names'])->toBe([]);
});

it('finds users by name and email as before', function () {
    expect(collect(usersListed('Persona'))->pluck('email')->all())->toBe(['auditor@acme.test'])
        ->and(collect(usersListed('admin@acme'))->pluck('email')->all())->toBe(['admin@acme.test']);
});

it('shows the custom role name on the user card', function () {
    $auditor = app(TenantManager::class)->runAs($this->tenant, fn () => User::where('email', 'auditor@acme.test')->first());

    $props = $this->actingAs($this->admin)->get(route('users.show', $auditor))->viewData('page')['props'];

    expect($props['user']['role_names'])->toBe(['Auditor de ventas']);
});

it('loads the roles of the listed users without one query per user', function () {
    app(TenantManager::class)->runAs($this->tenant, function () {
        foreach (range(1, 6) as $n) {
            $user = User::create([
                'name' => "Extra {$n}", 'email' => "extra{$n}@acme.test", 'password' => bcrypt('x'),
                'role' => 'vendedor', 'branch_id' => $this->branch->id, 'status' => true, 'email_verified_at' => now(),
            ]);
            $user->assignRole(DefaultRoleProvisioner::VENDEDOR);
        }
    });

    DB::enableQueryLog();
    usersListed();
    $roleQueries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'model_has_roles'))->count();

    expect($roleQueries)->toBeLessThanOrEqual(2);
});

it('lists every role of a user with two roles, and finds it by any of them', function () {
    app(TenantManager::class)->runAs($this->tenant, function () {
        User::where('email', 'auditor@acme.test')->first()->assignRole(DefaultRoleProvisioner::VENDEDOR);
    });

    $byCustom = collect(usersListed('Auditor de ventas'))->firstWhere('email', 'auditor@acme.test');
    $byVendedor = collect(usersListed('Vendedor'))->firstWhere('email', 'auditor@acme.test');

    expect($byCustom['role_names'])->toBe([DefaultRoleProvisioner::VENDEDOR, 'Auditor de ventas'])
        ->and($byVendedor['role_names'])->toBe($byCustom['role_names']);
});

it('sends no roles for a platform super-admin', function () {
    $super = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN, 'tenant_id' => null, 'branch_id' => null, 'status' => true]);

    expect($super->append('role_names')->role_names)->toBe([]);
});
