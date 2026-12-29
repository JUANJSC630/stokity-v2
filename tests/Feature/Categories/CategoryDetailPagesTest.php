<?php

use App\Authorization\DefaultRoleProvisioner;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantManager;
use Database\Seeders\PermissionSeeder;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;

function categoryTestUser(Tenant $tenant, Branch $branch, string $role, ?array $permissions = null): User
{
    return app(TenantManager::class)->runAs($tenant, function () use ($branch, $role, $permissions) {
        $user = User::factory()->create(['role' => $role === DefaultRoleProvisioner::ADMINISTRADOR ? 'administrador' : 'encargado', 'branch_id' => $branch->id, 'status' => true]);
        $user->assignRole($permissions === null
            ? $role
            : Role::create(['name' => 'Personalizado '.uniqid(), 'guard_name' => 'web'])->syncPermissions($permissions));

        return $user;
    });
}

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->tenant = Tenant::create(['name' => 'Acme', 'slug' => 'acme', 'status' => 'active']);
    app(DefaultRoleProvisioner::class)->seedFor($this->tenant);

    [$this->branch, $this->category] = app(TenantManager::class)->runAs($this->tenant, fn () => [
        Branch::factory()->create(),
        Category::factory()->create(['name' => 'Bebidas', 'description' => 'Todo lo que se toma']),
    ]);
    $this->admin = categoryTestUser($this->tenant, $this->branch, DefaultRoleProvisioner::ADMINISTRADOR);
});

afterEach(fn () => app(TenantManager::class)->forget());

function inCategoryTenant(callable $callback): mixed
{
    return app(TenantManager::class)->runAs(test()->tenant, $callback);
}

function storedCategory(int $id): Category
{
    return Category::withoutGlobalScopes()->findOrFail($id);
}

describe('detail page', function () {
    it('shows the category with its products, newest names first by name', function () {
        inCategoryTenant(fn () => Product::factory()->create(['category_id' => $this->category->id, 'branch_id' => $this->branch->id, 'name' => 'Zumo']));
        inCategoryTenant(fn () => Product::factory()->create(['category_id' => $this->category->id, 'branch_id' => $this->branch->id, 'name' => 'Agua']));
        inCategoryTenant(fn () => Product::factory()->create(['category_id' => Category::factory()->create()->id, 'branch_id' => $this->branch->id, 'name' => 'Otra cosa']));

        $this->actingAs($this->admin)
            ->get(route('categories.show', $this->category))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('categories/show')
                ->where('category.name', 'Bebidas')
                ->where('category.description', 'Todo lo que se toma')
                ->where('productsCount', 2)
                ->has('products.data', 2)
                ->where('products.data.0.name', 'Agua')
                ->where('products.data.1.name', 'Zumo'));
    });

    it('does not count or list deleted products', function () {
        inCategoryTenant(fn () => Product::factory()->create(['category_id' => $this->category->id, 'branch_id' => $this->branch->id, 'name' => 'Vivo']));
        inCategoryTenant(fn () => Product::factory()->create(['category_id' => $this->category->id, 'branch_id' => $this->branch->id, 'name' => 'Borrado'])->delete());

        $this->actingAs($this->admin)
            ->get(route('categories.show', $this->category))
            ->assertInertia(fn (Assert $page) => $page->where('productsCount', 1)->has('products.data', 1));
    });

    it('answers for an empty category', function () {
        $this->actingAs($this->admin)
            ->get(route('categories.show', $this->category))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('productsCount', 0)->has('products.data', 0));
    });

    it('pages the products 10 at a time without queries per product', function () {
        inCategoryTenant(fn () => Product::factory()->count(12)->create(['category_id' => $this->category->id, 'branch_id' => $this->branch->id]));
        $admin = $this->admin;

        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });

        $this->actingAs($admin)
            ->get(route('categories.show', ['category' => $this->category, 'products_page' => 2]))
            ->assertInertia(fn (Assert $page) => $page->where('products.current_page', 2)->has('products.data', 2)->where('productsCount', 12));

        $withTwo = $queries;
        $queries = 0;
        $this->actingAs($admin)->get(route('categories.show', $this->category));

        expect($queries)->toBeLessThanOrEqual($withTwo + 1);
    });

    it('sends only the fields the page draws', function () {
        inCategoryTenant(fn () => Product::factory()->create(['category_id' => $this->category->id, 'branch_id' => $this->branch->id]));

        $this->actingAs($this->admin)
            ->get(route('categories.show', $this->category))
            ->assertInertia(fn (Assert $page) => $page
                ->missing('category.tenant_id')
                ->missing('category.slug')
                ->missing('products.data.0.purchase_price')
                ->missing('products.data.0.sale_price'));
    });

    it('only lists the products of the branch of a user tied to one branch', function () {
        $other = inCategoryTenant(fn () => Branch::factory()->create());
        inCategoryTenant(fn () => Product::factory()->create(['category_id' => $this->category->id, 'branch_id' => $this->branch->id, 'name' => 'Mia']));
        inCategoryTenant(fn () => Product::factory()->create(['category_id' => $this->category->id, 'branch_id' => $other->id, 'name' => 'Ajena']));

        $this->actingAs(categoryTestUser($this->tenant, $this->branch, DefaultRoleProvisioner::ENCARGADO))
            ->get(route('categories.show', $this->category))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('productsCount', 1)
                ->has('products.data', 1)
                ->where('products.data.0.name', 'Mia'));
    });

    it('is not served for a deleted category', function () {
        $this->category->delete();

        $this->actingAs($this->admin)->get(route('categories.show', $this->category->id))->assertNotFound();
    });

    it('is not served to a guest', function () {
        $this->get(route('categories.show', $this->category))->assertRedirect(route('login'));
    });
});

describe('edit page', function () {
    it('opens with the stored values', function () {
        $this->actingAs($this->admin)
            ->get(route('categories.edit', $this->category))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('categories/edit')
                ->where('category.id', $this->category->id)
                ->where('category.name', 'Bebidas')
                ->where('category.description', 'Todo lo que se toma')
                ->where('category.status', true)
                ->missing('category.tenant_id'));
    });

    it('is not served to a user without categories.update', function () {
        $viewer = categoryTestUser($this->tenant, $this->branch, 'custom', ['categories.view']);

        $this->actingAs($viewer)->get(route('categories.show', $this->category))->assertOk();
        $this->actingAs($viewer)->get(route('categories.edit', $this->category))
            ->assertForbidden()
            ->assertSee('No tienes permisos para editar categorías.');
    });

    it('is not served to a user without categories.view', function () {
        $nobody = categoryTestUser($this->tenant, $this->branch, 'custom', ['dashboard.view']);

        $this->actingAs($nobody)->get(route('categories.show', $this->category))->assertForbidden();
        $this->actingAs($nobody)->get(route('categories.edit', $this->category))->assertForbidden();
    });
});

describe('saving from the edit page', function () {
    it('saves name, description and state', function () {
        $this->actingAs($this->admin)
            ->put(route('categories.update', $this->category), ['name' => 'Gaseosas', 'description' => 'Con gas', 'status' => false])
            ->assertRedirect(route('categories.index'))
            ->assertSessionHas('success');

        expect(storedCategory($this->category->id))
            ->name->toBe('Gaseosas')
            ->description->toBe('Con gas')
            ->status->toBeFalse();
    });

    it('keeps its own name without a uniqueness error', function () {
        $this->actingAs($this->admin)
            ->put(route('categories.update', $this->category), ['name' => 'Bebidas', 'description' => 'Nueva', 'status' => true])
            ->assertSessionHasNoErrors();

        expect(storedCategory($this->category->id)->description)->toBe('Nueva');
    });

    it('rejects the name of another category of the same business', function () {
        inCategoryTenant(fn () => Category::factory()->create(['name' => 'Lácteos']));

        $this->actingAs($this->admin)
            ->from(route('categories.edit', $this->category))
            ->put(route('categories.update', $this->category), ['name' => 'Lácteos', 'status' => true])
            ->assertRedirect(route('categories.edit', $this->category))
            ->assertSessionHasErrors(['name' => 'El nombre de la categoría ya está en uso.']);

        expect(storedCategory($this->category->id)->name)->toBe('Bebidas');
    });

    it('accepts a name another business already uses', function () {
        $other = Tenant::create(['name' => 'Otro', 'slug' => 'otro', 'status' => 'active']);
        app(TenantManager::class)->runAs($other, fn () => Category::factory()->create(['name' => 'Licores']));

        $this->actingAs($this->admin)
            ->put(route('categories.update', $this->category), ['name' => 'Licores', 'status' => true])
            ->assertSessionHasNoErrors();

        expect(storedCategory($this->category->id)->name)->toBe('Licores');
    });

    it('turns an empty description into none', function () {
        $this->actingAs($this->admin)
            ->put(route('categories.update', $this->category), ['name' => 'Bebidas', 'description' => '', 'status' => true]);

        expect(storedCategory($this->category->id)->description)->toBeNull();
    });

    it('rejects an invalid form', function (array $payload, string $field, string $message) {
        $this->actingAs($this->admin)
            ->put(route('categories.update', $this->category), $payload)
            ->assertSessionHasErrors([$field => $message]);

        expect(storedCategory($this->category->id)->name)->toBe('Bebidas');
    })->with([
        'no name' => [['name' => '', 'status' => true], 'name', 'El nombre de la categoría es obligatorio.'],
        'name too long' => [['name' => str_repeat('a', 101), 'status' => true], 'name', 'El nombre de la categoría no puede exceder los 100 caracteres.'],
        'description too long' => [['name' => 'Ok', 'description' => str_repeat('a', 501), 'status' => true], 'description', 'La descripción no puede exceder los 500 caracteres.'],
    ]);
});

describe('permissions on saving', function () {
    it('refuses PUT to a user who can only see categories, and changes nothing', function () {
        $viewer = categoryTestUser($this->tenant, $this->branch, 'custom', ['categories.view']);

        $this->actingAs($viewer)
            ->put(route('categories.update', $this->category), ['name' => 'Renombrada', 'status' => false])
            ->assertForbidden();

        expect(storedCategory($this->category->id))->name->toBe('Bebidas')->status->toBeTrue();
    });

    it('goes back to the detail when saving from the edit page', function () {
        $this->actingAs($this->admin)
            ->put(route('categories.update', ['category' => $this->category, 'return_to' => 'show']), ['name' => 'Gaseosas', 'status' => true])
            ->assertRedirect(route('categories.show', $this->category))
            ->assertSessionHas('success');
    });

    it('ignores an unknown return_to and goes to the list', function () {
        $this->actingAs($this->admin)
            ->put(route('categories.update', ['category' => $this->category, 'return_to' => 'http://evil.test']), ['name' => 'Gaseosas', 'status' => true])
            ->assertRedirect(route('categories.index'));
    });
});

it('lists no products to a user tied to a branch who has none assigned', function () {
    inCategoryTenant(fn () => Product::factory()->create(['category_id' => $this->category->id, 'branch_id' => $this->branch->id]));
    $user = categoryTestUser($this->tenant, $this->branch, DefaultRoleProvisioner::ENCARGADO);
    $user->forceFill(['branch_id' => null])->save();

    $this->actingAs($user)->get(route('categories.show', $this->category))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('productsCount', 0)->has('products.data', 0));
});

describe('another business', function () {
    beforeEach(function () {
        $this->other = Tenant::create(['name' => 'Otro', 'slug' => 'otro', 'status' => 'active']);
        $this->foreign = app(TenantManager::class)->runAs($this->other, fn () => Category::factory()->create(['name' => 'Ajena']));
    });

    it('does not show or open a category of another business', function (string $route) {
        $this->actingAs($this->admin)->get(route($route, $this->foreign->id))->assertNotFound();
    })->with(['categories.show', 'categories.edit']);

    it('does not update a category of another business', function () {
        $this->actingAs($this->admin)
            ->put(route('categories.update', $this->foreign->id), ['name' => 'Hackeada', 'status' => true])
            ->assertNotFound();

        expect(app(TenantManager::class)->runAs($this->other, fn () => Category::find($this->foreign->id)->name))->toBe('Ajena');
    });
});

it('gives the detail to the same default roles that get the list', function (string $role) {
    $user = categoryTestUser($this->tenant, $this->branch, $role);

    $list = $this->actingAs($user)->get(route('categories.index'))->status();
    $detail = $this->actingAs($user)->get(route('categories.show', $this->category))->status();

    expect($detail)->toBe($list);
})->with([DefaultRoleProvisioner::ADMINISTRADOR, DefaultRoleProvisioner::ENCARGADO, DefaultRoleProvisioner::VENDEDOR]);

it('hides the products and their count from someone who cannot see the catalog', function () {
    $viewer = categoryTestUser($this->tenant, $this->branch, 'custom', ['categories.view']);
    inCategoryTenant(fn () => Product::factory()->create(['category_id' => $this->category->id, 'branch_id' => $this->branch->id]));

    $this->actingAs($viewer)->get(route('categories.show', $this->category))
        ->assertInertia(fn (Assert $page) => $page->where('products', null)->where('productsCount', null));
});
