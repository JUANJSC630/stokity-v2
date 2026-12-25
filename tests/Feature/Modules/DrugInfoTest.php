<?php

use App\Authorization\DefaultRoleProvisioner;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductDrugInfo;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantManager;
use App\Tenancy\TenantProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

/**
 * M2 of PLAN-MODULOS-DROGUERIA: the optional "drug_info" module (medicine
 * data on a product and search by active ingredient). With the module off
 * nothing changes: no field, no prop, no query, nothing saved.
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
function drugWorld(string $name, bool $enabled = true): array
{
    $tenant = app(TenantProvisioner::class)->create([
        'business_name' => $name,
        'admin_name' => "{$name} Admin",
        'admin_email' => str($name)->slug().'@drug.test',
        'admin_password' => 'password123',
    ]);

    if ($enabled) {
        $tenant->forceFill(['features' => ['drug_info' => true]])->save();
    }

    $admin = User::allTenants()->where('tenant_id', $tenant->id)->where('role', 'administrador')->firstOrFail();
    $category = app(TenantManager::class)->runAs($tenant, fn () => Category::factory()->create());

    return ['tenant' => $tenant->fresh(), 'admin' => $admin, 'branch' => Branch::allTenants()->findOrFail($admin->branch_id), 'category' => $category];
}

function drugPayload(array $world, array $overrides = []): array
{
    return array_merge([
        'name' => 'Advil 400',
        'code' => 'ADV400',
        'purchase_price' => 800,
        'sale_price' => 1500,
        'tax' => 0,
        'stock' => 30,
        'min_stock' => 5,
        'category_id' => $world['category']->id,
        'branch_id' => $world['branch']->id,
    ], $overrides);
}

function drugFields(array $overrides = []): array
{
    return array_merge([
        'active_ingredients' => 'Ibuprofeno',
        'concentration' => '400 mg',
        'dosage_form' => 'Tableta',
        'laboratory' => 'Pfizer',
        'sanitary_registration' => '2020M-0014586-R1',
    ], $overrides);
}

function drugProduct(array $world, string $name, ?string $ingredients, array $attributes = []): Product
{
    return app(TenantManager::class)->runAs($world['tenant'], function () use ($world, $name, $ingredients, $attributes) {
        $product = Product::factory()->create([
            'name' => $name,
            'branch_id' => $attributes['branch_id'] ?? $world['branch']->id,
            'category_id' => $world['category']->id,
            'status' => $attributes['status'] ?? true,
            'stock' => 10,
        ]);

        if ($ingredients !== null) {
            ProductDrugInfo::factory()->create(['product_id' => $product->id, 'active_ingredients' => $ingredients, 'concentration' => '400 mg']);
        }

        return $product;
    });
}

function drugQueries(callable $request): int
{
    $count = 0;
    DB::listen(function ($query) use (&$count) {
        if (str_contains($query->sql, 'product_drug_infos')) {
            $count++;
        }
    });
    $request();

    return $count;
}

describe('module off', function () {
    it('ignores the medicine fields when creating and updating', function () {
        $world = drugWorld('Tienda Apagada', enabled: false);

        $this->actingAs($world['admin'])->post(route('products.store'), drugPayload($world, drugFields()))
            ->assertRedirect(route('products.index'));
        $product = Product::allTenants()->where('code', 'ADV400')->sole();

        $this->actingAs($world['admin'])->put(route('products.update', $product), drugPayload($world, drugFields(['laboratory' => 'Otro'])))
            ->assertSessionHasNoErrors();

        expect(ProductDrugInfo::allTenants()->count())->toBe(0);
    });

    it('adds no prop, no field and no query to the product screens and the POS search', function () {
        $world = drugWorld('Sin Ficha', enabled: false);
        $product = drugProduct($world, 'Advil 400', 'Ibuprofeno');

        $queries = drugQueries(function () use ($world, $product) {
            $this->actingAs($world['admin'])->get(route('products.show', $product))
                ->assertInertia(fn (AssertableInertia $page) => $page->missing('sameIngredientProducts')->missing('product.drug_info'));
            $this->actingAs($world['admin'])->get(route('products.edit', $product))
                ->assertInertia(fn (AssertableInertia $page) => $page->missing('product.drug_info'));
            $this->actingAs($world['admin'])->getJson(route('api.products.search', ['q' => 'Advil']))
                ->assertOk()->assertJsonCount(1)->assertJsonMissingPath('0.drug_info');
            $this->actingAs($world['admin'])->get(route('products.index', ['search' => 'Advil']))->assertOk();
        });

        expect($queries)->toBe(0);
    });

    it('does not match a product by its active ingredient', function () {
        $world = drugWorld('Búsqueda Apagada', enabled: false);
        drugProduct($world, 'Advil 400', 'Ibuprofeno');

        $this->actingAs($world['admin'])->getJson(route('api.products.search', ['q' => 'Ibuprofeno']))->assertJsonCount(0);
    });
});

describe('module on', function () {
    it('saves the medicine data with a new product, trimmed', function () {
        $world = drugWorld('Droguería Uno');

        $this->actingAs($world['admin'])
            ->post(route('products.store'), drugPayload($world, drugFields(['active_ingredients' => '  Ibuprofeno, Cafeína '])))
            ->assertRedirect(route('products.index'));

        $info = ProductDrugInfo::allTenants()->sole();
        expect($info->tenant_id)->toBe($world['tenant']->id)
            ->and($info->active_ingredients)->toBe('Ibuprofeno, Cafeína')
            ->and($info->sanitary_registration)->toBe('2020M-0014586-R1');
    });

    it('creates no row when every medicine field is empty', function () {
        $world = drugWorld('Droguería Vacía');

        $this->actingAs($world['admin'])->post(route('products.store'), drugPayload($world, drugFields(array_fill_keys(array_keys(drugFields()), ''))));

        expect(Product::allTenants()->count())->toBe(1)
            ->and(ProductDrugInfo::allTenants()->count())->toBe(0);
    });

    it('updates the data and removes the row once every field is cleared', function () {
        $world = drugWorld('Droguería Dos');
        $product = drugProduct($world, 'Advil 400', 'Ibuprofeno');

        $this->actingAs($world['admin'])->put(route('products.update', $product), drugPayload($world, drugFields(['laboratory' => 'Genfar'])))
            ->assertSessionHasNoErrors();
        expect(ProductDrugInfo::allTenants()->sole()->laboratory)->toBe('Genfar');

        $this->actingAs($world['admin'])->put(route('products.update', $product), drugPayload($world, array_fill_keys(array_keys(drugFields()), '')));
        expect(ProductDrugInfo::allTenants()->count())->toBe(0);
    });

    it('keeps the stored fields a request does not send', function () {
        $world = drugWorld('Droguería Parcial');
        $product = drugProduct($world, 'Advil 400', 'Ibuprofeno');

        $this->actingAs($world['admin'])->put(route('products.update', $product), drugPayload($world, ['laboratory' => 'MK']));

        expect(ProductDrugInfo::allTenants()->sole())
            ->active_ingredients->toBe('Ibuprofeno')
            ->laboratory->toBe('MK');
    });

    it('rejects fields that are too long', function (string $field, int $max) {
        $world = drugWorld('Droguería Larga');

        $this->actingAs($world['admin'])
            ->post(route('products.store'), drugPayload($world, [$field => str_repeat('a', $max + 1)]))
            ->assertSessionHasErrors($field);

        expect(Product::allTenants()->count())->toBe(0);
    })->with([
        ['active_ingredients', 500],
        ['concentration', 100],
        ['dosage_form', 100],
        ['laboratory', 150],
        ['sanitary_registration', 50],
    ]);

    it('shows the data on the edit and detail screens', function () {
        $world = drugWorld('Droguería Ficha');
        $product = drugProduct($world, 'Advil 400', 'Ibuprofeno');

        $this->actingAs($world['admin'])->get(route('products.edit', $product))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('product.drug_info.active_ingredients', 'Ibuprofeno'));
        $this->actingAs($world['admin'])->get(route('products.show', $product))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('product.drug_info.concentration', '400 mg')
                ->has('sameIngredientProducts', 0));
    });

    it('finds products by active ingredient in the POS and the catalog', function () {
        $world = drugWorld('Droguería Búsqueda');
        drugProduct($world, 'Advil 400', 'Ibuprofeno');
        drugProduct($world, 'Dolex', 'Acetaminofén');

        $this->actingAs($world['admin'])->getJson(route('api.products.search', ['q' => 'ibupro']))
            ->assertJsonCount(1)
            ->assertJsonPath('0.name', 'Advil 400')
            ->assertJsonPath('0.drug_info.active_ingredients', 'Ibuprofeno');

        $this->actingAs($world['admin'])->get(route('products.index', ['search' => 'Acetamin']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('products.data', 1)
                ->where('products.data.0.name', 'Dolex'));
    });

    it('suggests active products sharing an ingredient, without itself or inactive ones', function () {
        $world = drugWorld('Droguería Genéricos');
        $advil = drugProduct($world, 'Advil 400', 'Ibuprofeno');
        drugProduct($world, 'Ibuprofeno MK', 'ibuprofeno');
        drugProduct($world, 'Gripa Total', 'Acetaminofén + Cafeína, Ibuprofeno');
        drugProduct($world, 'Dolex', 'Acetaminofén');
        drugProduct($world, 'Ibuprofeno viejo', 'Ibuprofeno', ['status' => false]);
        drugProduct($world, 'Sin ficha', null);

        $this->actingAs($world['admin'])->get(route('products.show', $advil))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('sameIngredientProducts', 2)
                ->where('sameIngredientProducts.0.name', 'Gripa Total')
                ->where('sameIngredientProducts.1.name', 'Ibuprofeno MK'));
    });

    it('matches whole ingredients, ignoring case and accents', function () {
        $world = drugWorld('Droguería Vitaminas');
        $b1 = drugProduct($world, 'Tiamina', 'Vitamina B1');
        drugProduct($world, 'Cianocobalamina', 'Vitamina B12');
        drugProduct($world, 'Complejo B', 'vitamina b1, Vitamina B6');
        $dolex = drugProduct($world, 'Dolex', 'Acetaminofén');
        drugProduct($world, 'Genérico', 'ACETAMINOFEN');

        $this->actingAs($world['admin'])->get(route('products.show', $b1))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('sameIngredientProducts', 1)
                ->where('sameIngredientProducts.0.name', 'Complejo B'));

        $this->actingAs($world['admin'])->get(route('products.show', $dolex))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('sameIngredientProducts', 1)
                ->where('sameIngredientProducts.0.name', 'Genérico'));
    });

    it('only suggests products from the branch a restricted user can see', function () {
        $world = drugWorld('Droguería Sedes');
        $other = app(TenantManager::class)->runAs($world['tenant'], fn () => Branch::factory()->create());
        $advil = drugProduct($world, 'Advil 400', 'Ibuprofeno');
        drugProduct($world, 'Ibuprofeno otra sede', 'Ibuprofeno', ['branch_id' => $other->id]);
        drugProduct($world, 'Ibuprofeno misma sede', 'Ibuprofeno');

        $manager = app(TenantManager::class)->runAs($world['tenant'], function () use ($world) {
            $user = User::factory()->create(['role' => 'encargado', 'branch_id' => $world['branch']->id, 'status' => true]);
            $user->assignRole(DefaultRoleProvisioner::ENCARGADO);

            return $user;
        });

        $this->actingAs($manager)->get(route('products.show', $advil))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('sameIngredientProducts', 1)
                ->where('sameIngredientProducts.0.name', 'Ibuprofeno misma sede'));
    });

    it('lets any kind of business use it', function () {
        $hardware = drugWorld('Ferretería El Tornillo');

        $this->actingAs($hardware['admin'])->post(route('products.store'), drugPayload($hardware, drugFields(['active_ingredients' => 'Silicona'])));

        expect(ProductDrugInfo::allTenants()->sole()->active_ingredients)->toBe('Silicona');
    });

    it('does not let a seller edit the data', function () {
        $world = drugWorld('Droguería Vendedor');
        $product = drugProduct($world, 'Advil 400', 'Ibuprofeno');
        $seller = app(TenantManager::class)->runAs($world['tenant'], function () use ($world) {
            $user = User::factory()->create(['role' => 'vendedor', 'branch_id' => $world['branch']->id, 'status' => true]);
            $user->assignRole(DefaultRoleProvisioner::VENDEDOR);

            return $user;
        });

        $this->actingAs($seller)->put(route('products.update', $product), drugPayload($world, drugFields(['laboratory' => 'Hack'])));

        expect(ProductDrugInfo::allTenants()->sole()->laboratory)->not->toBe('Hack');
    });

    it('keeps the medicine data out of the public storefront API', function () {
        $world = makeStoreWorld('lu-drug');
        $world['tenant']->forceFill(['features' => ['drug_info' => true]])->save();
        app(TenantManager::class)->runAs($world['tenant'], fn () => ProductDrugInfo::factory()->create([
            'product_id' => $world['visibleProduct']->id, 'active_ingredients' => 'Ibuprofeno', 'laboratory' => 'Laboratorio Secreto',
        ]));

        $this->withToken($world['plainKey'])->getJson('/api/v1/store/products')
            ->assertOk()
            ->assertDontSee('Laboratorio Secreto')
            ->assertDontSee('active_ingredients');
    });
});

describe('two tenants', function () {
    it('never shows one tenant medicine data or matches to another', function () {
        $first = drugWorld('Droguería A');
        $second = drugWorld('Droguería B');
        drugProduct($first, 'Advil A', 'Ibuprofeno');
        $own = drugProduct($second, 'Advil B', 'Ibuprofeno');

        $this->actingAs($second['admin'])->getJson(route('api.products.search', ['q' => 'Ibuprofeno']))
            ->assertJsonCount(1)
            ->assertJsonPath('0.name', 'Advil B');

        $this->actingAs($second['admin'])->get(route('products.show', $own))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('sameIngredientProducts', 0));
    });

    it('leaves a tenant without the module untouched while another uses it', function () {
        $with = drugWorld('Con Ficha');
        $without = drugWorld('Sin Módulo', enabled: false);
        drugProduct($with, 'Advil A', 'Ibuprofeno');
        $plain = drugProduct($without, 'Advil B', null);

        $this->actingAs($without['admin'])->get(route('products.show', $plain))
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('sameIngredientProducts'));
    });
});

describe('switching off after use', function () {
    it('keeps the data while off and shows it again once back on', function () {
        $world = drugWorld('Droguería Pausa');
        $product = drugProduct($world, 'Advil 400', 'Ibuprofeno');

        $world['tenant']->forceFill(['features' => ['drug_info' => false]])->save();

        $this->actingAs($world['admin'])->put(route('products.update', $product), drugPayload($world, array_fill_keys(array_keys(drugFields()), '')))
            ->assertSessionHasNoErrors();
        expect(ProductDrugInfo::allTenants()->sole()->active_ingredients)->toBe('Ibuprofeno');

        $this->actingAs($world['admin'])->getJson(route('api.products.search', ['q' => 'Ibuprofeno']))->assertJsonCount(0);

        $world['tenant']->forceFill(['features' => ['drug_info' => true]])->save();

        $this->actingAs($world['admin'])->getJson(route('api.products.search', ['q' => 'Ibuprofeno']))
            ->assertJsonPath('0.drug_info.active_ingredients', 'Ibuprofeno');
    });
});

it('finds acetaminophen by either of its two names, only while the module is on', function (string $query, bool $enabled, int $found) {
    $world = drugWorld('Sinonimos', $enabled);
    app(TenantManager::class)->runAs($world['tenant'], function () use ($world) {
        $byName = Product::factory()->create(['branch_id' => $world['branch']->id, 'category_id' => $world['category']->id, 'name' => 'Acetaminofén 500 mg', 'code' => 'ACE500', 'status' => true]);
        $byIngredient = Product::factory()->create(['branch_id' => $world['branch']->id, 'category_id' => $world['category']->id, 'name' => 'Dolex 500 mg', 'code' => 'DOL500', 'status' => true]);
        ProductDrugInfo::create(['product_id' => $byIngredient->id, 'active_ingredients' => 'Acetaminofén']);
        Product::factory()->create(['branch_id' => $world['branch']->id, 'category_id' => $world['category']->id, 'name' => 'Ibuprofeno 400 mg', 'code' => 'IBU400', 'status' => true]);
    });

    $this->actingAs($world['admin'])->getJson(route('api.products.search', ['q' => $query]))->assertOk()->assertJsonCount($found);
})->with([
    'the other name' => ['paracetamol', true, 2],
    'the start of the other name' => ['parace', true, 2],
    'the other name and the strength' => ['paracetamol 500', true, 2],
    'too short to mean it' => ['para', true, 0],
    'module off' => ['paracetamol', false, 0],
]);
