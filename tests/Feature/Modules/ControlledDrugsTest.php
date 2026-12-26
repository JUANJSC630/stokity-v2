<?php

use App\Authorization\DefaultRoleProvisioner;
use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\Category;
use App\Models\Client;
use App\Models\Product;
use App\Models\ProductControl;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantManager;
use App\Tenancy\TenantProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

/**
 * M4 of PLAN-MODULOS-DROGUERIA (reduced scope): the optional
 * "controlled_drugs" module only marks products that need a prescription or
 * are controlled, and warns about them. What a controlled product asks for to
 * be sold is in ControlledDispensingTest. With the module off nothing changes: no field, no prop, no query, nothing saved.
 */
beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->mock(\App\Services\BlobStorageService::class, function ($mock) {
        $mock->shouldReceive('upload')->andReturn('https://fake.vercel.app/test.webp');
        $mock->shouldReceive('delete')->andReturn(true);
    });
});

afterEach(fn () => app(TenantManager::class)->forget());

/**
 * @return array{tenant: Tenant, admin: User, branch: Branch, category: Category}
 */
function controlWorld(string $name, bool $enabled = true): array
{
    $tenant = app(TenantProvisioner::class)->create([
        'business_name' => $name,
        'admin_name' => "{$name} Admin",
        'admin_email' => str($name)->slug().'@control.test',
        'admin_password' => 'password123',
    ]);

    if ($enabled) {
        $tenant->forceFill(['features' => ['controlled_drugs' => true]])->save();
    }

    $admin = User::allTenants()->where('tenant_id', $tenant->id)->where('role', 'administrador')->firstOrFail();
    $category = app(TenantManager::class)->runAs($tenant, fn () => Category::factory()->create());

    return ['tenant' => $tenant->fresh(), 'admin' => $admin, 'branch' => Branch::allTenants()->findOrFail($admin->branch_id), 'category' => $category];
}

function controlPayload(array $world, array $overrides = []): array
{
    return array_merge([
        'name' => 'Clonazepam 2 mg',
        'code' => 'CLZ2',
        'purchase_price' => 800,
        'sale_price' => 1500,
        'tax' => 0,
        'stock' => 30,
        'min_stock' => 5,
        'category_id' => $world['category']->id,
        'branch_id' => $world['branch']->id,
    ], $overrides);
}

function controlProduct(array $world, string $name, ?array $flags = null): Product
{
    return app(TenantManager::class)->runAs($world['tenant'], function () use ($world, $name, $flags) {
        $product = Product::factory()->create([
            'name' => $name,
            'branch_id' => $world['branch']->id,
            'category_id' => $world['category']->id,
            'status' => true,
            'stock' => 10,
        ]);

        if ($flags !== null) {
            ProductControl::factory()->create(['product_id' => $product->id, ...$flags]);
        }

        return $product;
    });
}

function controlQueries(callable $request): int
{
    $count = 0;
    DB::listen(function ($query) use (&$count) {
        if (str_contains($query->sql, 'product_controls')) {
            $count++;
        }
    });
    $request();

    return $count;
}

describe('module off', function () {
    it('ignores the flags when creating and updating', function () {
        $world = controlWorld('Apagado', enabled: false);

        $this->actingAs($world['admin'])->post(route('products.store'), controlPayload($world, ['requires_prescription' => true, 'is_controlled' => true]))
            ->assertRedirect(route('products.index'));
        $product = Product::allTenants()->where('code', 'CLZ2')->sole();
        $this->actingAs($world['admin'])->put(route('products.update', $product), controlPayload($world, ['is_controlled' => true]))
            ->assertSessionHasNoErrors();

        expect(ProductControl::allTenants()->count())->toBe(0);
    });

    it('adds no prop, filter or query to the catalog, the product screens and the POS search', function () {
        $world = controlWorld('Sin Control', enabled: false);
        $product = controlProduct($world, 'Clonazepam 2 mg', ['requires_prescription' => true, 'is_controlled' => true]);

        $queries = controlQueries(function () use ($world, $product) {
            $this->actingAs($world['admin'])->get(route('products.index', ['control' => 'controlled']))
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->has('products.data', 1)
                    ->missing('products.data.0.control')
                    ->missing('filters.control'));
            $this->actingAs($world['admin'])->get(route('products.show', $product))
                ->assertInertia(fn (AssertableInertia $page) => $page->missing('product.control'));
            $this->actingAs($world['admin'])->get(route('products.edit', $product))
                ->assertInertia(fn (AssertableInertia $page) => $page->missing('product.control'));
            $this->actingAs($world['admin'])->getJson(route('api.products.search', ['q' => 'Clona']))
                ->assertJsonCount(1)->assertJsonMissingPath('0.control');
        });

        expect($queries)->toBe(0);
    });
});

describe('module on', function () {
    it('marks a new product, each flag on its own', function (array $flags) {
        $world = controlWorld('Droguería Marcas');

        $this->actingAs($world['admin'])->post(route('products.store'), controlPayload($world, $flags))
            ->assertRedirect(route('products.index'));

        expect(ProductControl::allTenants()->sole())
            ->tenant_id->toBe($world['tenant']->id)
            ->requires_prescription->toBe($flags['requires_prescription'])
            ->is_controlled->toBe($flags['is_controlled']);
    })->with([
        'prescription only' => [['requires_prescription' => true, 'is_controlled' => false]],
        'controlled only' => [['requires_prescription' => false, 'is_controlled' => true]],
        'both' => [['requires_prescription' => true, 'is_controlled' => true]],
    ]);

    it('accepts the "1"/"0" values a multipart form sends', function () {
        $world = controlWorld('Droguería Formulario');

        $this->actingAs($world['admin'])->post(route('products.store'), controlPayload($world, ['requires_prescription' => '1', 'is_controlled' => '0']));

        expect(ProductControl::allTenants()->sole()->requires_prescription)->toBeTrue();
    });

    it('creates no row while both flags are off', function () {
        $world = controlWorld('Droguería Libre');

        $this->actingAs($world['admin'])->post(route('products.store'), controlPayload($world, ['requires_prescription' => false, 'is_controlled' => false]));

        expect(Product::allTenants()->count())->toBe(1)
            ->and(ProductControl::allTenants()->count())->toBe(0);
    });

    it('updates a flag, keeps the unsent one and removes the row once both are off', function () {
        $world = controlWorld('Droguería Cambios');
        $product = controlProduct($world, 'Clonazepam 2 mg', ['requires_prescription' => true, 'is_controlled' => false]);

        $this->actingAs($world['admin'])->put(route('products.update', $product), controlPayload($world, ['is_controlled' => true]));
        expect(ProductControl::allTenants()->sole())
            ->requires_prescription->toBeTrue()
            ->is_controlled->toBeTrue();

        $this->actingAs($world['admin'])->put(route('products.update', $product), controlPayload($world, ['requires_prescription' => false, 'is_controlled' => false]));
        expect(ProductControl::allTenants()->count())->toBe(0);
    });

    it('rejects values that are not yes/no', function () {
        $world = controlWorld('Droguería Inválida');

        $this->actingAs($world['admin'])->post(route('products.store'), controlPayload($world, ['is_controlled' => 'quizás']))
            ->assertSessionHasErrors('is_controlled');

        expect(Product::allTenants()->count())->toBe(0);
    });

    it('sends the flags to the catalog, the product screens and the POS search', function () {
        $world = controlWorld('Droguería Avisos');
        $product = controlProduct($world, 'Clonazepam 2 mg', ['requires_prescription' => true, 'is_controlled' => true]);
        controlProduct($world, 'Crema dental', null);

        $this->actingAs($world['admin'])->getJson(route('api.products.search', ['q' => 'Clona']))
            ->assertJsonPath('0.control.requires_prescription', true)
            ->assertJsonPath('0.control.is_controlled', true);
        $this->actingAs($world['admin'])->getJson(route('api.products.search', ['q' => 'Crema']))
            ->assertJsonPath('0.control', null);
        $this->actingAs($world['admin'])->get(route('products.show', $product))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('product.control.is_controlled', true));
        $this->actingAs($world['admin'])->get(route('products.edit', $product))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('product.control.requires_prescription', true));
    });

    it('filters the catalog by flag and ignores unknown filter values', function () {
        $world = controlWorld('Droguería Filtros');
        controlProduct($world, 'Amoxicilina', ['requires_prescription' => true, 'is_controlled' => false]);
        controlProduct($world, 'Clonazepam', ['requires_prescription' => true, 'is_controlled' => true]);
        controlProduct($world, 'Crema dental', null);

        $names = fn (string $filter) => collect($this->actingAs($world['admin'])->get(route('products.index', ['control' => $filter]))
            ->viewData('page')['props']['products']['data'])->pluck('name')->sort()->values()->all();

        expect($names('prescription'))->toBe(['Amoxicilina', 'Clonazepam'])
            ->and($names('controlled'))->toBe(['Clonazepam'])
            ->and($names('cualquier-cosa'))->toBe(['Amoxicilina', 'Clonazepam', 'Crema dental']);
    });

    it('never blocks the sale of a product that only needs a prescription', function () {
        $world = controlWorld('Droguería Venta');
        $product = controlProduct($world, 'Clonazepam 2 mg', ['requires_prescription' => true, 'is_controlled' => false]);
        $client = app(TenantManager::class)->runAs($world['tenant'], function () {
            BusinessSetting::getSettings()->update(['require_cash_session' => false]);

            return Client::query()->firstOrFail();
        });
        $product->update(['sale_price' => 1500, 'tax' => 0]);

        $this->actingAs($world['admin'])->post(route('sales.store'), [
            'branch_id' => $world['branch']->id,
            'client_id' => $client->id,
            'seller_id' => $world['admin']->id,
            'net' => 1500,
            'total' => 1500,
            'amount_paid' => 2000,
            'change_amount' => 500,
            'payment_method' => 'cash',
            'date' => now()->format('Y-m-d H:i'),
            'status' => 'completed',
            'discount_type' => 'none',
            'discount_value' => 0,
            'notes' => null,
            'products' => [['id' => $product->id, 'quantity' => 1, 'price' => 1500, 'subtotal' => 1500]],
        ])->assertSessionHasNoErrors();

        expect($product->fresh()->stock)->toBe(9);
    });

    it('lets any kind of business use it', function () {
        $hardware = controlWorld('Ferretería El Tornillo');

        $this->actingAs($hardware['admin'])->post(route('products.store'), controlPayload($hardware, ['name' => 'Ácido muriático', 'is_controlled' => true]));

        expect(ProductControl::allTenants()->sole()->is_controlled)->toBeTrue();
    });

    it('does not let a seller change the flags', function () {
        $world = controlWorld('Droguería Vendedor');
        $product = controlProduct($world, 'Clonazepam 2 mg', ['requires_prescription' => true, 'is_controlled' => true]);
        $seller = app(TenantManager::class)->runAs($world['tenant'], function () use ($world) {
            $user = User::factory()->create(['role' => 'vendedor', 'branch_id' => $world['branch']->id, 'status' => true]);
            $user->assignRole(DefaultRoleProvisioner::VENDEDOR);

            return $user;
        });

        $this->actingAs($seller)->put(route('products.update', $product), controlPayload($world, ['requires_prescription' => false, 'is_controlled' => false]));

        expect(ProductControl::allTenants()->sole())
            ->requires_prescription->toBeTrue()
            ->is_controlled->toBeTrue();
    });

    it('keeps the flags out of the public storefront API', function () {
        $world = makeStoreWorld('lu-control');
        $world['tenant']->forceFill(['features' => ['controlled_drugs' => true]])->save();
        app(TenantManager::class)->runAs($world['tenant'], fn () => ProductControl::factory()->controlled()->create(['product_id' => $world['visibleProduct']->id]));

        $this->withToken($world['plainKey'])->getJson('/api/v1/store/products')
            ->assertOk()
            ->assertDontSee('requires_prescription')
            ->assertDontSee('is_controlled');
    });
});

describe('two tenants', function () {
    it('never mixes one tenant flags into another', function () {
        $first = controlWorld('Droguería A');
        $second = controlWorld('Droguería B');
        controlProduct($first, 'Clonazepam A', ['requires_prescription' => true, 'is_controlled' => true]);
        controlProduct($second, 'Clonazepam B', null);

        $this->actingAs($second['admin'])->get(route('products.index', ['control' => 'controlled']))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('products.data', 0));
    });

    it('leaves a tenant without the module untouched while another uses it', function () {
        $with = controlWorld('Con Control');
        $without = controlWorld('Sin Módulo', enabled: false);
        controlProduct($with, 'Clonazepam A', ['requires_prescription' => true, 'is_controlled' => true]);
        $plain = controlProduct($without, 'Clonazepam B', null);

        $this->actingAs($without['admin'])->get(route('products.show', $plain))
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('product.control'));
    });
});

describe('switching off after use', function () {
    it('keeps the flags while off and shows them again once back on', function () {
        $world = controlWorld('Droguería Pausa');
        $product = controlProduct($world, 'Clonazepam 2 mg', ['requires_prescription' => true, 'is_controlled' => true]);

        $world['tenant']->forceFill(['features' => ['controlled_drugs' => false]])->save();
        $this->actingAs($world['admin'])->put(route('products.update', $product), controlPayload($world, ['requires_prescription' => false, 'is_controlled' => false]))
            ->assertSessionHasNoErrors();
        expect(ProductControl::allTenants()->sole()->is_controlled)->toBeTrue();

        $world['tenant']->forceFill(['features' => ['controlled_drugs' => true]])->save();
        $this->actingAs($world['admin'])->getJson(route('api.products.search', ['q' => 'Clona']))
            ->assertJsonPath('0.control.is_controlled', true);
    });
});
