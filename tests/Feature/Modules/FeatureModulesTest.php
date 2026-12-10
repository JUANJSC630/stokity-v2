<?php

use App\Enums\FeatureModule;
use App\Enums\FeatureProfile;
use App\Models\BusinessSetting;
use App\Models\Tenant;
use App\Models\TenantFeatureChange;
use App\Models\User;
use App\Tenancy\TenantManager;
use App\Tenancy\TenantProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;

/**
 * M0 of PLAN-MODULOS-DROGUERIA: the optional module catalog
 * (App\Enums\FeatureModule). Off by default for every tenant, switched only
 * by the super admin, and invisible to tenants that never turned one on.
 */
uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    config(['feature_modules.released' => ['batches', 'cold_chain']]);
});

afterEach(fn () => app(TenantManager::class)->forget());

function featureSuperAdmin(): User
{
    return User::create([
        'name' => 'Owner',
        'email' => 'owner-features@platform.test',
        'password' => Hash::make('password123'),
        'role' => User::ROLE_SUPER_ADMIN,
        'status' => true,
        'email_verified_at' => now(),
    ]);
}

function featureTenant(string $name): Tenant
{
    return app(TenantProvisioner::class)->create([
        'business_name' => $name,
        'admin_name' => "{$name} Admin",
        'admin_email' => str($name)->slug().'@features.test',
        'admin_password' => 'password123',
    ]);
}

function featureTenantAdmin(Tenant $tenant): User
{
    return User::allTenants()->where('tenant_id', $tenant->id)->where('role', 'administrador')->firstOrFail();
}

function allCatalogKeys(): array
{
    $keys = [];
    foreach (FeatureModule::cases() as $module) {
        $keys[] = $module->value;
        foreach (array_keys($module->options()) as $option) {
            $keys[] = "{$module->value}.{$option}";
        }
    }

    return $keys;
}

describe('defaults', function () {
    it('keeps every catalog module and option off for existing and new tenants', function () {
        config(['feature_modules.released' => array_column(FeatureModule::cases(), 'value')]);

        $existing = Tenant::create(['name' => 'Antiguo', 'slug' => 'antiguo', 'status' => 'active']);
        $provisioned = featureTenant('Nuevo');

        foreach ([$existing, $provisioned] as $tenant) {
            expect($tenant->fresh()->features)->toBeNull();

            foreach (allCatalogKeys() as $key) {
                expect($tenant->fresh()->hasFeature($key))->toBeFalse();
                app(TenantManager::class)->runAs($tenant->fresh(), fn () => expect(BusinessSetting::moduleEnabled($key))->toBeFalse());
            }
        }
    });

    it('keeps the legacy modules failing open', function () {
        $tenant = featureTenant('Legado');

        app(TenantManager::class)->runAs($tenant, function () {
            expect(BusinessSetting::moduleEnabled('credits'))->toBeTrue();
            expect(BusinessSetting::moduleEnabled('not_a_real_module'))->toBeTrue();
        });
    });

    it('treats a stored but unreleased module as off', function () {
        $tenant = featureTenant('Sin lanzar');
        $tenant->forceFill(['features' => ['drug_info' => true]])->save();

        expect($tenant->fresh()->hasFeature('drug_info'))->toBeFalse();
    });

    it('does not show the catalog in the panel while no module is released', function () {
        config(['feature_modules.released' => []]);
        $tenant = featureTenant('Vacío');

        $this->actingAs(featureSuperAdmin())->get("/admin/tenants/{$tenant->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('featureModules', [])
                ->where('featureProfiles', []));
    });
});

describe('switching', function () {
    it('lets the super admin switch a module on and logs it', function () {
        $tenant = featureTenant('Droguería Sol');
        $owner = featureSuperAdmin();

        $this->actingAs($owner)->from("/admin/tenants/{$tenant->id}")
            ->put("/admin/tenants/{$tenant->id}/features", ['key' => 'batches', 'enabled' => true])
            ->assertRedirect("/admin/tenants/{$tenant->id}")
            ->assertSessionHas('success');

        expect($tenant->fresh()->hasFeature('batches'))->toBeTrue();
        expect(TenantFeatureChange::where('tenant_id', $tenant->id)->sole())
            ->feature->toBe('batches')
            ->enabled->toBeTrue()
            ->super_admin_id->toBe($owner->id)
            ->profile->toBeNull();
    });

    it('does not log a switch that changes nothing', function () {
        $tenant = featureTenant('Repetido');
        $owner = featureSuperAdmin();

        $this->actingAs($owner)->put("/admin/tenants/{$tenant->id}/features", ['key' => 'batches', 'enabled' => false]);

        expect(TenantFeatureChange::count())->toBe(0);
    });

    it('rejects unknown, unreleased and malformed keys', function (array $payload) {
        $tenant = featureTenant('Inválido');

        $this->actingAs(featureSuperAdmin())
            ->put("/admin/tenants/{$tenant->id}/features", $payload)
            ->assertSessionHasErrors();

        expect($tenant->fresh()->features)->toBeNull();
    })->with([
        'unknown module' => [['key' => 'nope', 'enabled' => true]],
        'unreleased module' => [['key' => 'drug_info', 'enabled' => true]],
        'unknown option' => [['key' => 'batches.nope', 'enabled' => true]],
        'legacy module' => [['key' => 'credits', 'enabled' => false]],
        'missing enabled' => [['key' => 'batches']],
        'non-boolean enabled' => [['key' => 'batches', 'enabled' => 'quizás']],
    ]);

    it('refuses an option while its module is off', function () {
        $tenant = featureTenant('Opción');

        $this->actingAs(featureSuperAdmin())
            ->put("/admin/tenants/{$tenant->id}/features", ['key' => 'batches.fefo', 'enabled' => true])
            ->assertSessionHasErrors(['key' => 'Primero activa el módulo para poder activar esta opción.']);
    });

    it('keeps the options when a module goes off and restores them when it comes back', function () {
        $tenant = featureTenant('Ida y vuelta');
        $owner = featureSuperAdmin();
        $put = fn (string $key, bool $enabled) => $this->actingAs($owner)->put("/admin/tenants/{$tenant->id}/features", ['key' => $key, 'enabled' => $enabled]);

        $put('batches', true);
        $put('batches.fefo', true);
        expect($tenant->fresh()->enabledFeatures())->toBe(['batches', 'batches.fefo']);

        $put('batches', false);
        expect($tenant->fresh()->hasFeature('batches.fefo'))->toBeFalse();
        expect($tenant->fresh()->features['batches.fefo'])->toBeTrue();

        $put('batches', true);
        expect($tenant->fresh()->enabledFeatures())->toBe(['batches', 'batches.fefo']);
    });

    it('lets any business enable any module — there is no business type', function () {
        $hardware = featureTenant('Ferretería El Tornillo');

        $this->actingAs(featureSuperAdmin())
            ->put("/admin/tenants/{$hardware->id}/features", ['key' => 'cold_chain', 'enabled' => true])
            ->assertSessionHasNoErrors();

        expect($hardware->fresh()->hasFeature('cold_chain'))->toBeTrue();
    });
});

describe('permissions', function () {
    it('rejects the tenant admin and guests', function () {
        $tenant = featureTenant('Propio');

        $this->actingAs(featureTenantAdmin($tenant))
            ->put("/admin/tenants/{$tenant->id}/features", ['key' => 'batches', 'enabled' => true])
            ->assertForbidden();
        $this->actingAs(featureTenantAdmin($tenant))
            ->post("/admin/tenants/{$tenant->id}/features/profile", ['profile' => 'drogueria'])
            ->assertForbidden();

        auth()->logout();
        $this->put("/admin/tenants/{$tenant->id}/features", ['key' => 'batches', 'enabled' => true])
            ->assertRedirect(route('login'));

        expect($tenant->fresh()->features)->toBeNull();
    });

    it('leaves the tenant modules screen exactly as before', function () {
        $tenant = featureTenant('Pantalla');
        $tenant->forceFill(['features' => ['batches' => true]])->save();

        $this->actingAs(featureTenantAdmin($tenant))->get(route('settings.modules'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('moduleConfig', [
                'credits' => true, 'suppliers' => true, 'finances' => true, 'wholesale' => true,
            ]));

        $this->actingAs(featureTenantAdmin($tenant))
            ->post(route('settings.modules.update'), ['modules' => ['batches' => false, 'credits' => true]]);

        expect($tenant->fresh()->hasFeature('batches'))->toBeTrue();
    });
});

describe('profiles', function () {
    it('only switches on, logging each key with the profile', function () {
        $tenant = featureTenant('Perfil');
        $tenant->forceFill(['features' => ['cold_chain' => true]])->save();

        $this->actingAs(featureSuperAdmin())
            ->post("/admin/tenants/{$tenant->id}/features/profile", ['profile' => 'drogueria'])
            ->assertSessionHas('success');

        $tenant->refresh();
        expect($tenant->hasFeature('cold_chain'))->toBeTrue();
        expect($tenant->enabledFeatures())->toEqualCanonicalizing([...FeatureProfile::Drogueria->releasedKeys(), 'cold_chain']);
        expect(TenantFeatureChange::where('profile', 'drogueria')->pluck('feature')->all())
            ->toEqualCanonicalizing(FeatureProfile::Drogueria->releasedKeys());
    });

    it('skips unreleased modules and reports when nothing is available', function () {
        config(['feature_modules.released' => ['cold_chain']]);
        $tenant = featureTenant('Nada');

        $this->actingAs(featureSuperAdmin())
            ->post("/admin/tenants/{$tenant->id}/features/profile", ['profile' => 'drogueria'])
            ->assertSessionHas('error');

        expect($tenant->fresh()->features)->toBeNull();
    });

    it('rejects an unknown profile', function () {
        $tenant = featureTenant('Desconocido');

        $this->actingAs(featureSuperAdmin())
            ->post("/admin/tenants/{$tenant->id}/features/profile", ['profile' => 'panaderia'])
            ->assertSessionHasErrors('profile');
    });
});

describe('tenant isolation', function () {
    it('shares the features prop only with the tenant that has one on', function () {
        $withModule = featureTenant('Con módulo');
        $without = featureTenant('Sin módulo');
        $withModule->forceFill(['features' => ['batches' => true, 'batches.fefo' => true]])->save();

        $this->actingAs(featureTenantAdmin($withModule))->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('features', ['batches', 'batches.fefo']));
    });

    // Separate test: Inertia keeps shared props across requests made inside
    // one test, so the "missing" assertion needs a fresh application.
    it('leaves the props of a tenant without modules untouched while another has one on', function () {
        $withModule = featureTenant('Con módulo');
        $without = featureTenant('Sin módulo');
        $withModule->forceFill(['features' => ['batches' => true]])->save();

        $this->actingAs(featureTenantAdmin($without))->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('features'));

        app(TenantManager::class)->runAs($without->fresh(), fn () => expect(BusinessSetting::moduleEnabled('batches'))->toBeFalse());
    });

    it('never serializes the switches, even when a tenant rides along in a payload', function () {
        $tenant = featureTenant('Serializado');
        $tenant->forceFill(['features' => ['batches' => true]])->save();
        $admin = featureTenantAdmin($tenant);

        expect($tenant->fresh()->toArray())->not->toHaveKey('features');
        expect($admin->load('tenant')->toArray()['tenant'])->not->toHaveKey('features');
    });

    it('cannot be mass-assigned through the tenant edit form', function () {
        $tenant = featureTenant('Asignación');

        $this->actingAs(featureSuperAdmin())->put("/admin/tenants/{$tenant->id}", [
            'name' => 'Asignación', 'slug' => $tenant->slug, 'features' => ['batches' => true],
        ]);

        expect($tenant->fresh()->features)->toBeNull();
    });

    it('gates a module:<catalog key> route per tenant with a 404', function () {
        Route::middleware(['web', 'auth', 'module:batches'])->get('/_feature-probe', fn () => 'ok');

        $withModule = featureTenant('Ruta A');
        $without = featureTenant('Ruta B');
        $withModule->forceFill(['features' => ['batches' => true]])->save();

        $this->actingAs(featureTenantAdmin($withModule))->get('/_feature-probe')->assertOk();
        $this->actingAs(featureTenantAdmin($without))->get('/_feature-probe')->assertNotFound();
    });

    it('reads the features without extra queries on the tenants table', function () {
        $tenant = featureTenant('Consultas');
        $admin = featureTenantAdmin($tenant);

        $tenantQueries = function () use ($admin): int {
            $count = 0;
            DB::listen(function ($query) use (&$count) {
                if (str_contains($query->sql, 'from `tenants`') || str_contains($query->sql, 'from "tenants"')) {
                    $count++;
                }
            });
            $this->actingAs($admin)->get(route('dashboard'))->assertOk();

            return $count;
        };

        $baseline = $tenantQueries();
        $tenant->forceFill(['features' => ['batches' => true]])->save();
        expect($tenantQueries())->toBe($baseline);
    });
});

describe('admin panel', function () {
    it('lists released modules with their stored state and recent changes', function () {
        $tenant = featureTenant('Panel');
        $owner = featureSuperAdmin();
        $this->actingAs($owner)->put("/admin/tenants/{$tenant->id}/features", ['key' => 'batches', 'enabled' => true]);
        $this->actingAs($owner)->put("/admin/tenants/{$tenant->id}/features", ['key' => 'batches.fefo', 'enabled' => true]);
        $this->actingAs($owner)->put("/admin/tenants/{$tenant->id}/features", ['key' => 'batches', 'enabled' => false]);

        $this->actingAs($owner)->get("/admin/tenants/{$tenant->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('featureModules', 2)
                ->where('featureModules.0.key', 'batches')
                ->where('featureModules.0.enabled', false)
                ->where('featureModules.0.options.1.key', 'batches.fefo')
                ->where('featureModules.0.options.1.enabled', true)
                ->where('featureModules.1.key', 'cold_chain')
                ->where('featureProfiles.0.key', 'drogueria')
                ->has('featureChanges', 3)
                ->where('featureChanges.0.feature', 'batches')
                ->where('featureChanges.0.enabled', false)
                ->where('featureChanges.0.super_admin', 'Owner'));
    });
});
