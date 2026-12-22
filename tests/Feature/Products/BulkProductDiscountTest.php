<?php

use App\Authorization\DefaultRoleProvisioner;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantManager;
use Database\Seeders\PermissionSeeder;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->tenant = Tenant::create(['name' => 'Acme', 'slug' => 'acme', 'status' => 'active']);
    app(DefaultRoleProvisioner::class)->seedFor($this->tenant);

    app(TenantManager::class)->runAs($this->tenant, function () {
        $this->branch = Branch::factory()->create();
        $this->otherBranch = Branch::factory()->create();
        $this->meds = Category::factory()->create(['name' => 'Medicamentos']);
        $this->care = Category::factory()->create(['name' => 'Cuidado personal']);

        $make = fn (array $attrs) => Product::factory()->create([
            'branch_id' => $this->branch->id, 'category_id' => $this->meds->id, 'sale_price' => 10000, 'stock' => 5,
            'tax' => 0, 'status' => true, 'type' => 'producto', 'variable_price' => false, ...$attrs,
        ]);

        $this->aspirin = $make(['name' => 'Aspirina 100 mg', 'code' => 'ASP']);
        $this->ibuprofen = $make(['name' => 'Ibuprofeno 400 mg', 'code' => 'IBU']);
        $this->shampoo = $make(['name' => 'Champú', 'code' => 'CHA', 'category_id' => $this->care->id]);
        $this->inactive = $make(['name' => 'Producto inactivo', 'code' => 'INA', 'status' => false]);
        $this->remote = $make(['name' => 'Producto de otra sede', 'code' => 'REM', 'branch_id' => $this->otherBranch->id]);
        $this->quoted = $make(['name' => 'Trabajo a cotizar', 'code' => 'SRV', 'type' => 'servicio', 'variable_price' => true, 'stock' => 0]);
    });

    $this->admin = bulkUser($this->tenant, $this->branch, DefaultRoleProvisioner::ADMINISTRADOR);
    $this->manager = bulkUser($this->tenant, $this->branch, DefaultRoleProvisioner::ENCARGADO);
    $this->seller = bulkUser($this->tenant, $this->branch, DefaultRoleProvisioner::VENDEDOR);
});

afterEach(fn () => app(TenantManager::class)->forget());

function bulkUser(Tenant $tenant, Branch $branch, string $roleName): User
{
    return app(TenantManager::class)->runAs($tenant, function () use ($branch, $roleName) {
        $user = User::create([
            'name' => 'U', 'email' => uniqid().'@acme.test', 'password' => bcrypt('x'),
            'role' => 'vendedor', 'branch_id' => $branch->id, 'status' => true, 'email_verified_at' => now(),
        ]);
        $user->assignRole(Role::where('name', $roleName)->firstOrFail());

        return $user;
    });
}

function promoOf(Product $product): array
{
    $fresh = Product::withoutGlobalScopes()->findOrFail($product->id);

    return [$fresh->discount_percent === null ? null : (float) $fresh->discount_percent, $fresh->discount_ends_on?->toDateString()];
}

function bulkDiscount(array $payload, ?User $as = null)
{
    return test()->actingAs($as ?? test()->admin)->post(route('products.bulk-discount'), $payload);
}

describe('promotion on the products ticked', function () {
    it('applies the percentage and the last day to those products only', function () {
        bulkDiscount(['scope' => 'selected', 'product_ids' => [$this->aspirin->id, $this->shampoo->id], 'discount_percent' => 10, 'discount_ends_on' => '2027-01-31'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Descuento de 10 % aplicado a 2 productos');

        expect(promoOf($this->aspirin))->toBe([10.0, '2027-01-31'])
            ->and(promoOf($this->shampoo))->toBe([10.0, '2027-01-31'])
            ->and(promoOf($this->ibuprofen))->toBe([null, null]);
    });

    it('takes the promotion off when the percentage is empty or zero, with its date', function (mixed $percent) {
        Product::withoutGlobalScopes()->whereKey($this->aspirin->id)->update(['discount_percent' => 15, 'discount_ends_on' => '2027-03-01']);

        bulkDiscount(['scope' => 'selected', 'product_ids' => [$this->aspirin->id], 'discount_percent' => $percent, 'discount_ends_on' => '2027-03-01'])
            ->assertSessionHas('success', 'Descuento quitado de 1 producto');

        expect(promoOf($this->aspirin))->toBe([null, null]);
    })->with([null, 0, '0']);

    it('keeps decimals in the percentage', function () {
        bulkDiscount(['scope' => 'selected', 'product_ids' => [$this->aspirin->id], 'discount_percent' => 12.5])
            ->assertSessionHas('success', 'Descuento de 12,5 % aplicado a 1 producto');

        expect(promoOf($this->aspirin))->toBe([12.5, null]);
    });

    it('rejects an empty selection', function () {
        bulkDiscount(['scope' => 'selected', 'product_ids' => [], 'discount_percent' => 10])->assertSessionHasErrors('product_ids');
    });

    it('rejects a percentage that is not valid and changes nothing', function (mixed $percent) {
        bulkDiscount(['scope' => 'selected', 'product_ids' => [$this->aspirin->id], 'discount_percent' => $percent])->assertSessionHasErrors('discount_percent');

        expect(promoOf($this->aspirin))->toBe([null, null]);
    })->with([100, 150, -1, 'abc']);

    it('rejects ids that do not exist in this business', function () {
        $foreign = app(TenantManager::class)->runAs(
            Tenant::create(['name' => 'Otro', 'slug' => 'otro', 'status' => 'active']),
            function () {
                $branch = Branch::factory()->create();

                return Product::factory()->create(['branch_id' => $branch->id, 'category_id' => Category::factory()->create()->id, 'code' => 'AJENO']);
            },
        );

        bulkDiscount(['scope' => 'selected', 'product_ids' => [$foreign->id], 'discount_percent' => 10])->assertSessionHasErrors('product_ids.0');

        expect(promoOf($foreign))->toBe([null, null]);
    });

    it('leaves services priced at each sale out and says so', function () {
        bulkDiscount(['scope' => 'selected', 'product_ids' => [$this->aspirin->id, $this->quoted->id], 'discount_percent' => 10])
            ->assertSessionHas('success', 'Descuento de 10 % aplicado a 1 producto. 1 servicio de precio variable no se tocó');

        expect(promoOf($this->quoted))->toBe([null, null]);
    });

    it('says there is nothing to do when only such services were chosen', function () {
        bulkDiscount(['scope' => 'selected', 'product_ids' => [$this->quoted->id], 'discount_percent' => 10])->assertSessionHasErrors('scope');
    });
});

describe('promotion on every product of the filter', function () {
    it('takes every product of a category', function () {
        bulkDiscount(['scope' => 'filtered', 'filters' => ['category' => $this->meds->id], 'discount_percent' => 10])->assertSessionHasNoErrors();

        expect(promoOf($this->aspirin)[0])->toBe(10.0)
            ->and(promoOf($this->ibuprofen)[0])->toBe(10.0)
            ->and(promoOf($this->inactive)[0])->toBe(10.0)
            ->and(promoOf($this->shampoo)[0])->toBeNull();
    });

    it('follows the search the list is showing', function () {
        bulkDiscount(['scope' => 'filtered', 'filters' => ['search' => 'ibupro'], 'discount_percent' => 20])->assertSessionHas('success', 'Descuento de 20 % aplicado a 1 producto');

        expect(promoOf($this->ibuprofen)[0])->toBe(20.0)->and(promoOf($this->aspirin)[0])->toBeNull();
    });

    it('follows the status filter', function () {
        bulkDiscount(['scope' => 'filtered', 'filters' => ['status' => '0'], 'discount_percent' => 10]);

        expect(promoOf($this->inactive)[0])->toBe(10.0)->and(promoOf($this->aspirin)[0])->toBeNull();
    });

    it('treats empty filters, and "all" for the status, as no filter at all', function () {
        bulkDiscount(['scope' => 'filtered', 'filters' => ['search' => '', 'category' => '', 'status' => 'all', 'type' => ''], 'discount_percent' => 5])
            ->assertSessionHasNoErrors();

        expect(promoOf($this->aspirin)[0])->toBe(5.0)
            ->and(promoOf($this->shampoo)[0])->toBe(5.0)
            ->and(promoOf($this->inactive)[0])->toBe(5.0)
            ->and(promoOf($this->remote)[0])->toBe(5.0)
            ->and(promoOf($this->quoted)[0])->toBeNull();
    });

    it('can take the promotion off a whole category', function () {
        Product::withoutGlobalScopes()->whereIn('id', [$this->aspirin->id, $this->ibuprofen->id])->update(['discount_percent' => 10]);

        bulkDiscount(['scope' => 'filtered', 'filters' => ['category' => $this->meds->id], 'discount_percent' => null]);

        expect(promoOf($this->aspirin)[0])->toBeNull()->and(promoOf($this->ibuprofen)[0])->toBeNull();
    });

    it('says there is nothing to do when the filter matches nothing', function () {
        bulkDiscount(['scope' => 'filtered', 'filters' => ['search' => 'zzzz'], 'discount_percent' => 10])->assertSessionHasErrors('scope');
    });

    it('does not let a filter reach into another business', function () {
        Tenant::create(['name' => 'Otro', 'slug' => 'otro', 'status' => 'active']);

        bulkDiscount(['scope' => 'filtered', 'filters' => [], 'discount_percent' => 10]);

        expect(app(TenantManager::class)->runAs($this->tenant, fn () => Product::count()))->toBe(6);
    });
});

describe('who may do it and where', function () {
    it('is not for a seller', function () {
        bulkDiscount(['scope' => 'selected', 'product_ids' => [$this->aspirin->id], 'discount_percent' => 10], $this->seller)->assertForbidden();

        expect(promoOf($this->aspirin))->toBe([null, null]);
    });

    it('is not for a guest', function () {
        $this->post(route('products.bulk-discount'), ['scope' => 'selected', 'product_ids' => [$this->aspirin->id], 'discount_percent' => 10])->assertRedirect(route('login'));
    });

    it('keeps a branch manager to the products of their own branch when ticking', function () {
        bulkDiscount(['scope' => 'selected', 'product_ids' => [$this->aspirin->id, $this->remote->id], 'discount_percent' => 10], $this->manager)->assertForbidden();

        expect(promoOf($this->aspirin))->toBe([null, null])->and(promoOf($this->remote))->toBe([null, null]);
    });

    it('keeps a branch manager to their own branch when using a filter, whatever branch is asked for', function () {
        bulkDiscount(['scope' => 'filtered', 'filters' => ['branch' => $this->otherBranch->id], 'discount_percent' => 10], $this->manager);

        expect(promoOf($this->remote)[0])->toBeNull()->and(promoOf($this->aspirin)[0])->toBe(10.0);
    });

    it('lets an administrator pick the branch with the filter', function () {
        bulkDiscount(['scope' => 'filtered', 'filters' => ['branch' => $this->otherBranch->id], 'discount_percent' => 10]);

        expect(promoOf($this->remote)[0])->toBe(10.0)->and(promoOf($this->aspirin)[0])->toBeNull();
    });
});

describe('the list to pick products from', function () {
    function pickerList(array $query = [], ?User $as = null)
    {
        return test()->actingAs($as ?? test()->admin)->getJson(route('products.picker', $query));
    }

    it('lists the products by name, with what each one has now', function () {
        Product::withoutGlobalScopes()->whereKey($this->aspirin->id)->update(['discount_percent' => 10, 'discount_ends_on' => '2027-02-01', 'commission_percent' => 5]);

        $response = pickerList()->assertOk();

        expect($response->json('truncated'))->toBeFalse()
            ->and(collect($response->json('products'))->pluck('name')->all())->toBe(['Aspirina 100 mg', 'Champú', 'Ibuprofeno 400 mg', 'Producto de otra sede', 'Producto inactivo', 'Trabajo a cotizar']);
        $aspirin = collect($response->json('products'))->firstWhere('id', $this->aspirin->id);
        expect($aspirin)->toMatchArray(['code' => 'ASP', 'type' => 'producto', 'variable_price' => false, 'status' => true, 'discount_ends_on' => '2027-02-01'])
            ->and((float) $aspirin['discount_percent'])->toBe(10.0)
            ->and((float) $aspirin['commission_percent'])->toBe(5.0)
            ->and($aspirin['category']['name'])->toBe($this->meds->name);
    });

    it('includes the inactive products and the services priced at each sale, marked as such', function () {
        $products = collect(pickerList()->json('products'));

        expect($products->firstWhere('id', $this->inactive->id)['status'])->toBeFalse()
            ->and($products->firstWhere('id', $this->quoted->id))->toMatchArray(['type' => 'servicio', 'variable_price' => true]);
    });

    it('searches by name or by code', function (string $search, string $expected) {
        expect(collect(pickerList(['search' => $search])->json('products'))->pluck('name')->all())->toContain($expected);
    })->with([['ibupro', 'Ibuprofeno 400 mg'], ['ASP', 'Aspirina 100 mg'], ['champ', 'Champú']]);

    it('narrows to a category', function () {
        $names = collect(pickerList(['category' => $this->care->id])->json('products'))->pluck('name')->all();

        expect($names)->toBe(['Champú']);
    });

    it('returns nothing, not an error, when nothing matches', function () {
        pickerList(['search' => 'zzzz'])->assertOk()->assertJson(['products' => [], 'truncated' => false]);
    });

    it('ignores empty filters like the catalog does', function () {
        expect(pickerList(['search' => '', 'category' => ''])->json('products'))->toHaveCount(6);
    });

    it('rejects a search that is not valid', function () {
        pickerList(['search' => str_repeat('a', 101)])->assertUnprocessable();
        pickerList(['category' => 'abc'])->assertUnprocessable();
    });

    it('shows a branch manager only the products of their own branch', function () {
        $names = collect(pickerList([], $this->manager)->json('products'))->pluck('name');

        expect($names)->toContain('Aspirina 100 mg')->not->toContain('Producto de otra sede');
    });

    it('is not for a seller, nor for a guest', function () {
        pickerList([], $this->seller)->assertForbidden();
        test()->getJson(route('products.picker'))->assertForbidden();
    });

    it('never lists the products of another business', function () {
        $foreign = app(TenantManager::class)->runAs(
            Tenant::create(['name' => 'Otro', 'slug' => 'otro', 'status' => 'active']),
            function () {
                $branch = Branch::factory()->create();

                return Product::factory()->create(['branch_id' => $branch->id, 'category_id' => Category::factory()->create()->id, 'name' => 'Producto ajeno', 'code' => 'AJENO']);
            },
        );

        expect(collect(pickerList()->json('products'))->pluck('id'))->not->toContain($foreign->id);
        expect(collect(pickerList(['search' => 'ajeno'])->json('products')))->toBeEmpty();
    });

    it('says when there are more products than it shows, and lets many be chosen at once', function () {
        app(TenantManager::class)->runAs($this->tenant, fn () => Product::factory()->count(1000)->create([
            'branch_id' => $this->branch->id, 'category_id' => $this->meds->id, 'type' => 'producto', 'variable_price' => false, 'tax' => 0, 'status' => true,
        ]));

        $response = pickerList()->assertOk();
        expect($response->json('products'))->toHaveCount(1000)->and($response->json('truncated'))->toBeTrue();

        $ids = Product::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->where('id', '!=', $this->quoted->id)->limit(600)->pluck('id')->all();
        bulkDiscount(['scope' => 'selected', 'product_ids' => $ids, 'discount_percent' => 10])->assertSessionHasNoErrors();

        expect(Product::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->whereNotNull('discount_percent')->count())->toBe(600);
    });

    it('still refuses a selection of more than 2000 products', function () {
        bulkDiscount(['scope' => 'selected', 'product_ids' => range(1, 2001), 'discount_percent' => 10])->assertSessionHasErrors('product_ids');
    });
});
