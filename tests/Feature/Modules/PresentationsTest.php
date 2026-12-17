<?php

use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductPresentation;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantManager;
use App\Tenancy\TenantProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

/**
 * M3 of PLAN-MODULOS-DROGUERIA: the optional "presentations" module (boxes
 * and blisters converted to units when receiving goods and in the POS).
 * Stock, prices and sales stay in units; with the module off nothing changes.
 */
beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->mock(\App\Services\BlobStorageService::class, function ($mock) {
        $mock->shouldReceive('upload')->andReturn('https://fake.vercel.app/test.webp');
        $mock->shouldReceive('delete')->andReturn(true);
        $mock->shouldReceive('scheduleDelete')->andReturn(null);
    });
});

afterEach(fn () => app(TenantManager::class)->forget());

/**
 * @return array{tenant: Tenant, admin: User, branch: Branch, category: Category}
 */
function boxWorld(string $name, array $features = ['presentations' => true]): array
{
    $tenant = app(TenantProvisioner::class)->create([
        'business_name' => $name,
        'admin_name' => "{$name} Admin",
        'admin_email' => str($name)->slug().'@box.test',
        'admin_password' => 'password123',
    ]);
    $tenant->forceFill(['features' => $features ?: null])->save();

    $admin = User::allTenants()->where('tenant_id', $tenant->id)->where('role', 'administrador')->firstOrFail();
    $category = app(TenantManager::class)->runAs($tenant, fn () => Category::factory()->create());

    return ['tenant' => $tenant->fresh(), 'admin' => $admin, 'branch' => Branch::allTenants()->findOrFail($admin->branch_id), 'category' => $category];
}

function boxPayload(array $world, array $overrides = []): array
{
    return array_merge([
        'name' => 'Acetaminofén 500',
        'code' => 'ACE500',
        'purchase_price' => 800,
        'sale_price' => 1500,
        'tax' => 0,
        'stock' => 0,
        'min_stock' => 5,
        'category_id' => $world['category']->id,
        'branch_id' => $world['branch']->id,
    ], $overrides);
}

function boxProduct(array $world, array $presentations = [['name' => 'Caja x30', 'units' => 30, 'barcode' => '7700000000300']], array $attributes = []): Product
{
    return app(TenantManager::class)->runAs($world['tenant'], function () use ($world, $presentations, $attributes) {
        $product = Product::factory()->create(array_merge([
            'name' => 'Acetaminofén 500',
            'code' => 'ACE-'.fake()->unique()->numerify('#####'),
            'branch_id' => $world['branch']->id,
            'category_id' => $world['category']->id,
            'stock' => 0,
            'status' => true,
            'type' => 'producto',
        ], $attributes));

        foreach ($presentations as $order => $presentation) {
            $product->presentations()->create($presentation + ['sort_order' => $order]);
        }

        return $product;
    });
}

/** @return list<array{name: string, units: int, barcode: string|null}> */
function boxesOf(Product $product): array
{
    return ProductPresentation::allTenants()->where('product_id', $product->id)->orderBy('sort_order')->get(['name', 'units', 'barcode'])->toArray();
}

function boxQueries(callable $request): int
{
    $count = 0;
    DB::listen(function (\Illuminate\Database\Events\QueryExecuted $query) use (&$count): void {
        if (str_contains($query->sql, 'product_presentations')) {
            $count++;
        }
    });
    $request();

    return $count;
}

function receiveBoxes(array $world, Product $product, array $fields): \Illuminate\Testing\TestResponse
{
    return test()->actingAs($world['admin'])->post(route('stock-movements.store'), array_merge([
        'product_id' => $product->id,
        'type' => 'ingreso',
        'movement_date' => now()->format('Y-m-d H:i'),
    ], $fields));
}

function boxSuperAdmin(): User
{
    return User::create(['name' => 'Owner', 'email' => 'owner-boxes@platform.test', 'password' => bcrypt('x'), 'role' => User::ROLE_SUPER_ADMIN, 'status' => true, 'email_verified_at' => now()]);
}

describe('module off', function () {
    it('ignores presentation fields, sends no props and runs no presentation query', function () {
        $world = boxWorld('Sin Cajas', features: []);
        $product = boxProduct($world, []);

        $queries = boxQueries(function () use ($world, $product) {
            test()->actingAs($world['admin'])->post(route('products.store'), boxPayload($world, [
                'code' => 'NEW1', 'sync_presentations' => true, 'presentations' => [['name' => 'Caja x10', 'units' => 10]],
            ]))->assertSessionHasNoErrors();
            test()->actingAs($world['admin'])->get(route('products.create'))->assertInertia(fn (AssertableInertia $page) => $page->missing('unitPriceRounding'));
            test()->actingAs($world['admin'])->get(route('products.edit', $product))->assertInertia(fn (AssertableInertia $page) => $page->missing('unitPriceRounding')->missing('product.presentations'));
            test()->actingAs($world['admin'])->get(route('products.show', $product))->assertInertia(fn (AssertableInertia $page) => $page->missing('product.presentations'));
            test()->actingAs($world['admin'])->getJson(route('api.products.search', ['q' => 'Acet']))
                ->assertJsonMissingPath('0.presentations')->assertJsonMissingPath('0.scanned_presentation');
            receiveBoxes($world, $product, ['quantity' => 3, 'presentation_id' => 1, 'unit_cost' => 45000])->assertSessionHasNoErrors();
        });

        expect($queries)->toBe(0)
            ->and(ProductPresentation::allTenants()->count())->toBe(0)
            ->and($product->fresh()->stock)->toBe(3)
            ->and((float) StockMovement::allTenants()->latest('id')->value('unit_cost'))->toBe(45000.0);
    });
});

describe('product presentations', function () {
    it('creates the presentations of a new product in the given order', function () {
        $world = boxWorld('Crear Cajas');

        $this->actingAs($world['admin'])->post(route('products.store'), boxPayload($world, [
            'sync_presentations' => true,
            'presentations' => [['name' => ' Caja x30 ', 'units' => 30, 'barcode' => '7701'], ['name' => 'Blíster x10', 'units' => 10, 'barcode' => '']],
        ]))->assertSessionHasNoErrors();

        $product = Product::allTenants()->where('code', 'ACE500')->firstOrFail();
        expect(boxesOf($product))->toBe([
            ['name' => 'Caja x30', 'units' => 30, 'barcode' => '7701'],
            ['name' => 'Blíster x10', 'units' => 10, 'barcode' => null],
        ]);
    });

    it('updates, adds and removes presentations, leaving other products alone', function () {
        $world = boxWorld('Editar Cajas');
        $product = boxProduct($world, [['name' => 'Caja x30', 'units' => 30, 'barcode' => 'A1'], ['name' => 'Blíster x10', 'units' => 10, 'barcode' => null]]);
        $other = boxProduct($world, [['name' => 'Caja x20', 'units' => 20, 'barcode' => 'B1']]);
        $keep = ProductPresentation::allTenants()->where('product_id', $product->id)->where('units', 30)->firstOrFail();

        $this->actingAs($world['admin'])->put(route('products.update', $product), boxPayload($world, [
            'code' => $product->code,
            'sync_presentations' => true,
            'presentations' => [['id' => $keep->id, 'name' => 'Caja x30 (nueva)', 'units' => 30, 'barcode' => 'A1'], ['name' => 'Caja x100', 'units' => 100]],
        ]))->assertSessionHasNoErrors();

        expect(boxesOf($product))->toBe([
            ['name' => 'Caja x30 (nueva)', 'units' => 30, 'barcode' => 'A1'],
            ['name' => 'Caja x100', 'units' => 100, 'barcode' => null],
        ])
            ->and(ProductPresentation::allTenants()->whereKey($keep->id)->exists())->toBeTrue()
            ->and(boxesOf($other))->toBe([['name' => 'Caja x20', 'units' => 20, 'barcode' => 'B1']]);
    });

    it('removes every presentation when the form sends an empty list', function () {
        $world = boxWorld('Vaciar Cajas');
        $product = boxProduct($world);

        $this->actingAs($world['admin'])->put(route('products.update', $product), boxPayload($world, ['code' => $product->code, 'sync_presentations' => true]))
            ->assertSessionHasNoErrors();

        expect(boxesOf($product))->toBe([]);
    });

    it('keeps the presentations when a request does not touch them', function () {
        $world = boxWorld('Sin Tocar');
        $product = boxProduct($world);

        $this->actingAs($world['admin'])->put(route('products.update', $product), boxPayload($world, ['code' => $product->code]))->assertSessionHasNoErrors();

        expect(boxesOf($product))->toHaveCount(1);
    });

    it('rejects a presentation id of another product', function () {
        $world = boxWorld('Id Ajeno');
        $product = boxProduct($world, []);
        $other = boxProduct($world);
        $foreign = ProductPresentation::allTenants()->where('product_id', $other->id)->firstOrFail();

        $this->actingAs($world['admin'])->put(route('products.update', $product), boxPayload($world, [
            'code' => $product->code, 'sync_presentations' => true, 'presentations' => [['id' => $foreign->id, 'name' => 'Robada', 'units' => 5]],
        ]))->assertSessionHasErrors('presentations.0.id');

        expect(boxesOf($other))->toBe([['name' => 'Caja x30', 'units' => 30, 'barcode' => '7700000000300']]);
    });

    it('keeps barcodes unique against product codes and other presentations', function (array $presentations, string $code, string $field) {
        $world = boxWorld('Códigos '.$field.count($presentations));
        boxProduct($world, [['name' => 'Caja x30', 'units' => 30, 'barcode' => 'TAKEN']], ['code' => 'OTHERCODE']);

        $this->actingAs($world['admin'])->post(route('products.store'), boxPayload($world, [
            'code' => $code, 'sync_presentations' => true, 'presentations' => $presentations,
        ]))->assertSessionHasErrors($field);
    })->with([
        'another product presentation' => [[['name' => 'Caja', 'units' => 10, 'barcode' => 'TAKEN']], 'NEW', 'presentations.0.barcode'],
        'another product code' => [[['name' => 'Caja', 'units' => 10, 'barcode' => 'OTHERCODE']], 'NEW', 'presentations.0.barcode'],
        'its own product code' => [[['name' => 'Caja', 'units' => 10, 'barcode' => 'SAME']], 'SAME', 'presentations.0.barcode'],
        'twice in the request' => [[['name' => 'A', 'units' => 10, 'barcode' => 'DUP'], ['name' => 'B', 'units' => 20, 'barcode' => 'DUP']], 'NEW', 'presentations.0.barcode'],
        'a product code equal to a box barcode' => [[], 'TAKEN', 'code'],
        'fewer than 2 units' => [[['name' => 'Suelta', 'units' => 1]], 'NEW', 'presentations.0.units'],
        'no name' => [[['name' => '', 'units' => 10]], 'NEW', 'presentations.0.name'],
        'more than 10' => [array_map(fn ($i) => ['name' => "C{$i}", 'units' => 10 + $i], range(1, 11)), 'NEW', 'presentations'],
    ]);

    it('lets a product keep its own barcodes when saved again', function () {
        $world = boxWorld('Mismo Código');
        $product = boxProduct($world);
        $box = ProductPresentation::allTenants()->where('product_id', $product->id)->firstOrFail();

        $this->actingAs($world['admin'])->put(route('products.update', $product), boxPayload($world, [
            'code' => $product->code, 'sync_presentations' => true, 'presentations' => [['id' => $box->id, 'name' => 'Caja x30', 'units' => 30, 'barcode' => '7700000000300']],
        ]))->assertSessionHasNoErrors();
    });

    it('does not give presentations to a service', function () {
        $world = boxWorld('Servicio');

        $this->actingAs($world['admin'])->post(route('products.store'), boxPayload($world, [
            'type' => 'servicio', 'code' => 'SRV1', 'min_stock' => null, 'stock' => null,
            'sync_presentations' => true, 'presentations' => [['name' => 'Caja x10', 'units' => 10]],
        ]))->assertSessionHasNoErrors();

        expect(ProductPresentation::allTenants()->count())->toBe(0);
    });

    it('shows the presentations on the product and in the edit form with the rounding', function () {
        $world = boxWorld('Ver Cajas');
        $product = boxProduct($world);

        $this->actingAs($world['admin'])->get(route('products.show', $product))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('product.presentations.0.units', 30));
        $this->actingAs($world['admin'])->get(route('products.edit', $product))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('product.presentations.0.name', 'Caja x30')->where('unitPriceRounding', null));
    });
});

describe('receiving in presentations', function () {
    it('converts boxes to units and the box cost to a unit cost', function () {
        $world = boxWorld('Recibir Cajas');
        $product = boxProduct($world);
        $box = ProductPresentation::allTenants()->where('product_id', $product->id)->firstOrFail();

        receiveBoxes($world, $product, ['quantity' => 3, 'presentation_id' => $box->id, 'unit_cost' => 50000, 'notes' => 'Factura 12'])->assertSessionHasNoErrors();

        $movement = StockMovement::allTenants()->latest('id')->firstOrFail();
        expect($product->fresh()->stock)->toBe(90)
            ->and([$movement->quantity, (float) $movement->unit_cost, $movement->notes])->toBe([90, 1666.67, '3 × Caja x30. Factura 12'])
            ->and((float) $product->fresh()->purchase_price)->toBe(1666.67);
    });

    it('puts the converted units into the lot with the batches module', function () {
        $world = boxWorld('Cajas Con Lote', ['presentations' => true, 'batches' => true]);
        $product = boxProduct($world);
        $box = ProductPresentation::allTenants()->where('product_id', $product->id)->firstOrFail();

        receiveBoxes($world, $product, ['quantity' => 2, 'presentation_id' => $box->id, 'batch_number' => 'L1', 'expires_at' => now()->addYear()->toDateString()])
            ->assertSessionHasNoErrors();

        expect(ProductBatch::allTenants()->where('product_id', $product->id)->value('quantity_remaining'))->toBe(60)
            ->and(StockMovement::allTenants()->latest('id')->value('notes'))->toBe('2 × Caja x30');
    });

    it('rejects a presentation of another product and changes nothing', function () {
        $world = boxWorld('Caja Ajena');
        $product = boxProduct($world, []);
        $other = boxProduct($world);
        $box = ProductPresentation::allTenants()->where('product_id', $other->id)->firstOrFail();

        receiveBoxes($world, $product, ['quantity' => 3, 'presentation_id' => $box->id])->assertSessionHasErrors('presentation_id');

        expect($product->fresh()->stock)->toBe(0);
    });

    it('only converts incoming goods', function () {
        $world = boxWorld('Solo Ingreso');
        $product = boxProduct($world, attributes: ['stock' => 100]);
        $box = ProductPresentation::allTenants()->where('product_id', $product->id)->firstOrFail();

        $this->actingAs($world['admin'])->post(route('stock-movements.store'), [
            'product_id' => $product->id, 'type' => 'out', 'quantity' => 2, 'presentation_id' => $box->id, 'movement_date' => now()->format('Y-m-d H:i'),
        ])->assertSessionHasNoErrors();

        expect($product->fresh()->stock)->toBe(98);
    });
});

describe('POS search', function () {
    it('finds the product by a box barcode first and says how many units to add', function () {
        $world = boxWorld('Escanear');
        boxProduct($world, [], ['name' => 'Aaa primero', 'code' => '7700000000300X']);
        $product = boxProduct($world);

        $this->actingAs($world['admin'])->getJson(route('api.products.search', ['q' => '7700000000300']))
            ->assertOk()
            ->assertJsonPath('0.id', $product->id)
            ->assertJsonPath('0.scanned_presentation.units', 30)
            ->assertJsonPath('0.presentations.0.name', 'Caja x30');
    });

    it('lists the presentations without a scanned box on a name search', function () {
        $world = boxWorld('Buscar Nombre');
        boxProduct($world);

        $this->actingAs($world['admin'])->getJson(route('api.products.search', ['q' => 'Acet']))
            ->assertJsonPath('0.presentations.0.units', 30)
            ->assertJsonPath('0.scanned_presentation', null);
    });
});

describe('unit price rounding', function () {
    it('is set by the super admin only, to one of the allowed values', function () {
        $world = boxWorld('Redondeo');
        $owner = boxSuperAdmin();
        $url = "/admin/tenants/{$world['tenant']->id}/unit-price-rounding";

        $this->actingAs($world['admin'])->put($url, ['rounding' => 50])->assertForbidden();
        $this->actingAs($owner)->put($url, ['rounding' => 30])->assertSessionHasErrors('rounding');
        $this->actingAs($owner)->put($url, ['rounding' => 50])->assertSessionHasNoErrors();

        $this->actingAs($world['admin'])->get(route('products.create'))->assertInertia(fn (AssertableInertia $page) => $page->where('unitPriceRounding', 50));
        $this->actingAs($owner)->get("/admin/tenants/{$world['tenant']->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('unitPriceRounding.value', 50));

        $this->actingAs($owner)->put($url, ['rounding' => null])->assertSessionHasNoErrors();
        expect(app(TenantManager::class)->runAs($world['tenant'], fn () => BusinessSetting::getSettings()->unit_price_rounding))->toBeNull();
    });

    it('cannot be changed from the business settings form', function () {
        $world = boxWorld('Ajustes');

        $this->actingAs($world['admin'])->post(route('settings.business.update'), ['name' => 'Ajustes', 'unit_price_rounding' => 100]);

        expect(app(TenantManager::class)->runAs($world['tenant'], fn () => BusinessSetting::getSettings()->unit_price_rounding))->toBeNull();
    });

    it('is not shown in the admin panel without the module', function () {
        $world = boxWorld('Admin Sin Cajas', features: []);

        $this->actingAs(boxSuperAdmin())->get("/admin/tenants/{$world['tenant']->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('unitPriceRounding'));
    });
});

describe('switching off after use', function () {
    it('keeps the presentations while off and shows them again when back on', function () {
        $world = boxWorld('Pausa Cajas');
        $product = boxProduct($world);

        $world['tenant']->forceFill(['features' => null])->save();
        $this->actingAs($world['admin'])->put(route('products.update', $product), boxPayload($world, ['code' => $product->code, 'sync_presentations' => true]))
            ->assertSessionHasNoErrors();
        expect(boxesOf($product))->toHaveCount(1);

        $world['tenant']->forceFill(['features' => ['presentations' => true]])->save();
        $this->actingAs($world['admin'])->get(route('products.show', $product))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('product.presentations', 1));
    });
});

describe('two tenants', function () {
    it('allows the same barcode in two businesses and keeps their presentations apart', function () {
        $first = boxWorld('Cajas Uno');
        $second = boxWorld('Cajas Dos');
        $firstProduct = boxProduct($first);
        $secondProduct = boxProduct($second);
        $secondBox = ProductPresentation::allTenants()->where('product_id', $secondProduct->id)->firstOrFail();

        receiveBoxes($first, $firstProduct, ['quantity' => 1, 'presentation_id' => $secondBox->id])->assertSessionHasErrors('presentation_id');
        $this->actingAs($first['admin'])->put(route('products.update', $firstProduct), boxPayload($first, [
            'code' => $firstProduct->code, 'sync_presentations' => true, 'presentations' => [['id' => $secondBox->id, 'name' => 'X', 'units' => 5]],
        ]))->assertSessionHasErrors('presentations.0.id');
        $this->actingAs($first['admin'])->getJson(route('api.products.search', ['q' => '7700000000300']))
            ->assertJsonCount(1)->assertJsonPath('0.id', $firstProduct->id);

        expect(boxesOf($secondProduct))->toBe([['name' => 'Caja x30', 'units' => 30, 'barcode' => '7700000000300']])
            ->and($secondProduct->fresh()->stock)->toBe(0);
    });
});
