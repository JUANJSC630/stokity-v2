<?php

use App\Models\Branch;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductDrugInfo;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantManager;
use App\Tenancy\TenantProvisioner;
use Database\Seeders\PermissionSeeder;

/*
 * The medicine sheet of a product, opened from the POS (optional "drug_info" module): a JSON read for whoever may use
 * the POS, in the branches the person can see, and only while the module is on.
 */
beforeEach(fn () => $this->seed(PermissionSeeder::class));

afterEach(fn () => app(TenantManager::class)->forget());

/**
 * @return array{tenant: Tenant, admin: User, branch: Branch, other_branch: Branch, category: Category}
 */
function sheetWorld(string $name, bool $enabled = true): array
{
    $tenant = app(TenantProvisioner::class)->create(['business_name' => $name, 'admin_name' => "{$name} Admin", 'admin_email' => str($name)->slug().'@sheet.test', 'admin_password' => 'password123']);

    if ($enabled) {
        $tenant->forceFill(['features' => ['drug_info' => true]])->save();
    }

    $admin = User::allTenants()->where('tenant_id', $tenant->id)->where('role', 'administrador')->firstOrFail();

    return [
        'tenant' => $tenant->fresh(), 'admin' => $admin,
        'branch' => Branch::allTenants()->findOrFail($admin->branch_id),
        'other_branch' => app(TenantManager::class)->runAs($tenant, fn () => Branch::factory()->create()),
        'category' => app(TenantManager::class)->runAs($tenant, fn () => Category::factory()->create()),
    ];
}

/** @param  array<string, string|null>  $info */
function sheetProduct(array $world, string $name, ?array $info, array $attributes = []): Product
{
    return app(TenantManager::class)->runAs($world['tenant'], function () use ($world, $name, $info, $attributes) {
        $product = Product::factory()->create(['name' => $name, 'branch_id' => $world['branch']->id, 'category_id' => $world['category']->id, 'status' => true, 'stock' => 10, 'sale_price' => 2500, ...$attributes]);

        if ($info !== null) {
            ProductDrugInfo::factory()->create(['product_id' => $product->id, ...$info]);
        }

        return $product;
    });
}

function sheetUser(array $world, array $permissions, ?int $branchId = null): User
{
    return app(TenantManager::class)->runAs($world['tenant'], function () use ($world, $permissions, $branchId) {
        $user = User::factory()->create(['role' => 'vendedor', 'status' => true, 'branch_id' => $branchId ?? $world['branch']->id]);
        $role = Role::findOrCreate('Custom '.uniqid(), 'web');
        $role->forceFill(['data_scope' => 'branch', 'is_system' => false])->save();
        $user->assignRole($role->syncPermissions($permissions));

        return $user;
    });
}

const FULL_SHEET = ['active_ingredients' => 'Ibuprofeno', 'concentration' => '400 mg', 'dosage_form' => 'Tableta', 'laboratory' => 'Pfizer', 'sanitary_registration' => '2020M-0014586-R1'];

describe('what the sheet carries', function () {
    it('sends the five fields of the medicine and the name of the product', function () {
        $world = sheetWorld('Droguería Ficha');
        $product = sheetProduct($world, 'Advil 400', FULL_SHEET);

        $this->actingAs($world['admin'])->getJson(route('pos.drug-sheet', $product))->assertOk()
            ->assertExactJson([
                'product' => ['id' => $product->id, 'name' => 'Advil 400', 'code' => $product->code],
                'sheet' => FULL_SHEET,
                'same_ingredient' => [],
            ]);
    });

    it('sends null for what was never filled in', function () {
        $world = sheetWorld('Droguería Parcial');
        $product = sheetProduct($world, 'Advil 400', ['active_ingredients' => 'Ibuprofeno', 'concentration' => null, 'dosage_form' => null, 'laboratory' => null, 'sanitary_registration' => null]);

        $this->actingAs($world['admin'])->getJson(route('pos.drug-sheet', $product))->assertOk()
            ->assertJsonPath('sheet', ['active_ingredients' => 'Ibuprofeno', 'concentration' => null, 'dosage_form' => null, 'laboratory' => null, 'sanitary_registration' => null]);
    });

    it('lists the active products that share an ingredient, never the product itself nor an inactive one', function () {
        $world = sheetWorld('Droguería Genéricos');
        $product = sheetProduct($world, 'Advil 400', FULL_SHEET);
        $generic = sheetProduct($world, 'Ibuprofeno MK 400', [...FULL_SHEET, 'laboratory' => 'MK'], ['sale_price' => 900]);
        sheetProduct($world, 'Ibuprofeno viejo', FULL_SHEET, ['status' => false]);
        sheetProduct($world, 'Acetaminofén 500', [...FULL_SHEET, 'active_ingredients' => 'Acetaminofén']);

        $this->actingAs($world['admin'])->getJson(route('pos.drug-sheet', $product))->assertOk()
            ->assertJsonCount(1, 'same_ingredient')
            ->assertJsonPath('same_ingredient.0', ['id' => $generic->id, 'name' => 'Ibuprofeno MK 400', 'code' => $generic->code, 'sale_price' => 900, 'active_ingredients' => 'Ibuprofeno', 'concentration' => '400 mg']);
    });

    it('leaves out, for someone limited to a branch, the generics of another branch', function () {
        $world = sheetWorld('Droguería Sucursales');
        $product = sheetProduct($world, 'Advil 400', FULL_SHEET);
        sheetProduct($world, 'Ibuprofeno otra sede', FULL_SHEET, ['branch_id' => $world['other_branch']->id]);
        $seller = sheetUser($world, ['pos.access', 'sales.create']);

        $this->actingAs($seller)->getJson(route('pos.drug-sheet', $product))->assertOk()->assertJsonCount(0, 'same_ingredient');
        $this->actingAs($world['admin'])->getJson(route('pos.drug-sheet', $product))->assertOk()->assertJsonCount(1, 'same_ingredient');
    });

    it('runs the same few queries however many generics there are', function () {
        $world = sheetWorld('Droguería Consultas');
        $product = sheetProduct($world, 'Advil 400', FULL_SHEET);
        foreach (range(1, 6) as $number) {
            sheetProduct($world, "Ibuprofeno {$number}", FULL_SHEET);
        }
        $this->actingAs($world['admin']);
        $count = 0;
        DB::listen(function () use (&$count) {
            $count++;
        });

        $this->getJson(route('pos.drug-sheet', $product))->assertOk()->assertJsonCount(6, 'same_ingredient');

        expect($count)->toBeLessThanOrEqual(14);
    });
});

describe('who can open it', function () {
    it('lets the default sellers and managers, who work at the POS, open it', function (string $role) {
        $world = sheetWorld("Droguería {$role}");
        $product = sheetProduct($world, 'Advil 400', FULL_SHEET);
        $user = app(TenantManager::class)->runAs($world['tenant'], fn () => User::factory()->create(['role' => $role, 'branch_id' => $world['branch']->id, 'status' => true]));

        $this->actingAs($user)->getJson(route('pos.drug-sheet', $product))->assertOk();
    })->with(['encargado', 'vendedor']);

    it('refuses someone without access to the POS', function () {
        $world = sheetWorld('Droguería Sin POS');
        $product = sheetProduct($world, 'Advil 400', FULL_SHEET);
        $viewer = sheetUser($world, ['products.view']);

        $this->actingAs($viewer)->getJson(route('pos.drug-sheet', $product))->assertForbidden();
    });

    it('refuses a product of another branch to someone limited to theirs', function () {
        $world = sheetWorld('Droguería Otra Sede');
        $product = sheetProduct($world, 'Advil 400', FULL_SHEET, ['branch_id' => $world['other_branch']->id]);
        $seller = sheetUser($world, ['pos.access', 'sales.create']);

        $this->actingAs($seller)->getJson(route('pos.drug-sheet', $product))->assertNotFound();
        $this->actingAs($world['admin'])->getJson(route('pos.drug-sheet', $product))->assertOk();
    });

    it('opens exactly what the POS search lists: same rule for a product of another branch and an inactive one', function () {
        $world = sheetWorld('Droguería Misma Regla');
        $own = sheetProduct($world, 'Ibuprofeno propio', FULL_SHEET);
        $other = sheetProduct($world, 'Ibuprofeno otra sede', FULL_SHEET, ['branch_id' => $world['other_branch']->id]);
        $inactive = sheetProduct($world, 'Ibuprofeno inactivo', FULL_SHEET, ['status' => false]);
        $seller = sheetUser($world, ['pos.access', 'sales.create']);

        foreach ([$seller, $world['admin']] as $user) {
            $listed = collect($this->actingAs($user)->getJson(route('api.products.search', ['q' => 'Ibuprofeno']))->assertOk()->json())->pluck('id');
            foreach ([$own, $other, $inactive] as $product) {
                $status = $this->actingAs($user)->getJson(route('pos.drug-sheet', $product))->getStatusCode();
                expect($status === 200)->toBe($listed->contains($product->id), "{$product->name} for user {$user->id}");
            }
        }

        $this->actingAs($seller)->getJson(route('pos.drug-sheet', $other))->assertNotFound();
        $this->actingAs($world['admin'])->getJson(route('pos.drug-sheet', $other))->assertOk();
        $this->actingAs($world['admin'])->getJson(route('pos.drug-sheet', $inactive))->assertNotFound();
    });

    it('sends a visitor to the login', function () {
        $world = sheetWorld('Droguería Visita');
        $product = sheetProduct($world, 'Advil 400', FULL_SHEET);

        $this->getJson(route('pos.drug-sheet', $product))->assertUnauthorized();
    });

    it('does not open a product of another business', function () {
        $mine = sheetWorld('Droguería Mía');
        $theirs = sheetWorld('Droguería Ajena');
        $foreign = sheetProduct($theirs, 'Advil ajeno', FULL_SHEET);

        $this->actingAs($mine['admin'])->getJson(route('pos.drug-sheet', $foreign))->assertNotFound();
    });
});

describe('when there is nothing to show', function () {
    it('answers not found for a product without a sheet, with a message', function () {
        $world = sheetWorld('Droguería Sin Datos');
        $product = sheetProduct($world, 'Crema dental', null);

        $this->actingAs($world['admin'])->getJson(route('pos.drug-sheet', $product))->assertNotFound()
            ->assertJsonPath('message', 'Este producto no tiene ficha del medicamento.');
    });

    it('answers not found while the module is off, even if the data is still there', function () {
        $world = sheetWorld('Droguería Apagada', enabled: false);
        $product = sheetProduct($world, 'Advil 400', FULL_SHEET);

        $this->actingAs($world['admin'])->getJson(route('pos.drug-sheet', $product))->assertNotFound();
    });

    it('answers not found for a product that was deleted', function () {
        $world = sheetWorld('Droguería Borrado');
        $product = sheetProduct($world, 'Advil 400', FULL_SHEET);
        app(TenantManager::class)->runAs($world['tenant'], fn () => $product->delete());

        $this->actingAs($world['admin'])->getJson(route('pos.drug-sheet', $product))->assertNotFound();
    });
});
