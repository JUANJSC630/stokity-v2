<?php

use App\Models\BatchMovement;
use App\Models\BusinessSetting;
use App\Models\Category;
use App\Models\Client;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductControl;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Batches\BatchIntent;
use App\Services\Batches\LotIntake;
use App\Services\StockMovementService;
use App\Tenancy\TenantManager;
use App\Tenancy\TenantProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;

/**
 * Entering a lot (optional "batches" module): what must be confirmed before it
 * goes in, the lot of a new product's opening stock, and the units of a lot
 * that left without a sale.
 */
beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->travelTo('2026-12-24 10:00:00');
});

afterEach(fn () => app(TenantManager::class)->forget());

const INTAKE_FEATURES = ['batches' => true, 'batches.fefo' => true, 'batches.traceability' => true, 'batches.write_off' => true];

/**
 * @param  array<string, bool>  $features
 * @return array{tenant: Tenant, admin: User, product: Product, category: Category, client: Client, supplier: Supplier}
 */
function intakeWorld(string $name, array $features = INTAKE_FEATURES): array
{
    $tenant = app(TenantProvisioner::class)->create([
        'business_name' => $name,
        'admin_name' => "{$name} Admin",
        'admin_email' => str($name)->slug().'@intake.test',
        'admin_password' => 'password123',
    ]);
    $tenant->forceFill(['features' => $features ?: null])->save();
    $admin = User::allTenants()->where('tenant_id', $tenant->id)->where('role', 'administrador')->firstOrFail();

    return app(TenantManager::class)->runAs($tenant->fresh(), function () use ($tenant, $admin) {
        BusinessSetting::getSettings()->update(['require_cash_session' => false]);
        $category = Category::factory()->create();

        return [
            'tenant' => $tenant->fresh(),
            'admin' => $admin,
            'category' => $category,
            'client' => Client::query()->firstOrFail(),
            'supplier' => Supplier::factory()->create(['branch_id' => $admin->branch_id]),
            'product' => Product::factory()->create([
                'branch_id' => $admin->branch_id, 'category_id' => $category->id, 'stock' => 0, 'sale_price' => 1000, 'tax' => 0,
            ]),
        ];
    });
}

function intakeMove(array $world, array $payload): TestResponse
{
    return test()->actingAs($world['admin'])->post(route('stock-movements.store'), $payload + [
        'product_id' => $world['product']->id,
        'type' => 'ingreso',
        'quantity' => 10,
        'movement_date' => now()->format('Y-m-d H:i'),
    ]);
}

function intakeCreateProduct(array $world, array $payload = []): TestResponse
{
    return test()->actingAs($world['admin'])->post(route('products.store'), $payload + [
        'name' => 'Amoxicilina 500',
        'code' => 'AMX-500',
        'type' => 'producto',
        'purchase_price' => 700,
        'sale_price' => 1000,
        'tax' => 0,
        'stock' => 20,
        'min_stock' => 2,
        'category_id' => $world['category']->id,
        'branch_id' => $world['admin']->branch_id,
        'status' => true,
    ]);
}

const PHARMACY_FEATURES = INTAKE_FEATURES + ['drug_info' => true, 'controlled_drugs' => true];

describe('the expiry date of a lot in a business that manages medicines', function () {
    it('is required when the goods come in under a lot number', function (string $kind, array $features) {
        $world = intakeWorld('SinFecha', $features);
        $response = $kind === 'movement'
            ? intakeMove($world, ['batch_number' => 'A1'])
            : intakeCreateProduct($world, ['batch_number' => 'A1']);

        $response->assertSessionHasErrors(['expires_at' => 'El campo fecha de vencimiento es obligatorio.']);
        expect(ProductBatch::allTenants()->count())->toBe(0)
            ->and(StockMovement::allTenants()->count())->toBe(0);
    })->with([
        'movement, drug sheet and control' => ['movement', PHARMACY_FEATURES],
        'new product, drug sheet and control' => ['product', PHARMACY_FEATURES],
        'movement, drug sheet only' => ['movement', INTAKE_FEATURES + ['drug_info' => true]],
        'movement, special control only' => ['movement', INTAKE_FEATURES + ['controlled_drugs' => true]],
    ]);

    it('is refused for a controlled product too, and nothing is saved', function () {
        $world = intakeWorld('Controlado', PHARMACY_FEATURES);
        app(TenantManager::class)->runAs($world['tenant'], fn () => ProductControl::factory()->create([
            'product_id' => $world['product']->id, 'is_controlled' => true, 'requires_prescription' => true,
        ]));

        intakeMove($world, ['batch_number' => 'A4B-L001', 'quantity' => 30])->assertSessionHasErrors('expires_at');

        expect(ProductBatch::allTenants()->count())->toBe(0);
    });

    it('is not asked for when the goods come in without a lot number', function (?string $lot) {
        $world = intakeWorld('SinLote', PHARMACY_FEATURES);

        intakeMove($world, ['batch_number' => $lot])->assertSessionHasNoErrors();
        intakeCreateProduct($world, ['batch_number' => $lot])->assertSessionHasNoErrors();

        expect(Product::allTenants()->where('code', 'AMX-500')->exists())->toBeTrue()
            ->and(ProductBatch::allTenants()->count())->toBe(0);
    })->with(['empty' => '', 'missing' => null]);

    it('is not asked for when no lot will be recorded: no opening stock, or a service', function (array $payload) {
        $world = intakeWorld('NoSeRegistra', PHARMACY_FEATURES);

        intakeCreateProduct($world, $payload + ['batch_number' => 'A1'])->assertSessionHasNoErrors();

        expect(Product::allTenants()->where('code', 'AMX-500')->exists())->toBeTrue()
            ->and(ProductBatch::allTenants()->count())->toBe(0);
    })->with([
        'no stock' => [['stock' => 0]],
        'service' => [['type' => 'servicio', 'stock' => 8]],
    ]);

    it('decides one way whether the opening stock is a lot', function (mixed $type, mixed $stock, bool $expected) {
        expect(app(LotIntake::class)->recordsOpeningLot($type, $stock))->toBe($expected);
    })->with([
        'a product with units' => ['producto', 5, true],
        'units as text' => ['producto', '5', true],
        'no type means a product' => [null, '3', true],
        'zero' => ['producto', '0', false],
        'half a unit' => ['producto', '0.5', false],
        'empty' => ['producto', '', false],
        'missing' => ['producto', null, false],
        'a service' => ['servicio', 5, false],
        'a service in capitals' => ['SERVICIO', 5, false],
    ]);

    it('fails on the stock or the type, not on a spurious date, when the product data is off', function (array $payload, string $field) {
        $world = intakeWorld('Raros', PHARMACY_FEATURES);

        intakeCreateProduct($world, $payload + ['batch_number' => 'A1'])->assertSessionHasErrors($field)->assertSessionDoesntHaveErrors('expires_at');
        expect(ProductBatch::allTenants()->count())->toBe(0);
    })->with([
        'half a unit' => [['stock' => '0.5'], 'stock'],
        'type in capitals' => [['type' => 'SERVICIO'], 'type'],
    ]);

    it('puts the opening stock of a product with presentations under its lot', function () {
        $world = intakeWorld('Presentaciones', PHARMACY_FEATURES + ['presentations' => true]);

        intakeCreateProduct($world, ['batch_number' => 'P1', 'expires_at' => '2027-06-30'])->assertSessionHasNoErrors();

        expect(ProductBatch::allTenants()->sole()->quantity_remaining)->toBe(20);
        intakeCreateProduct($world, ['code' => 'AMX-501', 'batch_number' => 'P2'])->assertSessionHasErrors('expires_at');
    });

    it('adds units to a lot made before the date was mandatory, without inventing a date, but refuses a new lot without one', function () {
        $world = intakeWorld('Legado', PHARMACY_FEATURES);
        app(TenantManager::class)->runAs($world['tenant'], fn () => ProductBatch::factory()->create([
            'product_id' => $world['product']->id, 'batch_number' => 'A1', 'expires_at' => null, 'quantity_received' => 5, 'quantity_remaining' => 5,
        ]));

        intakeMove($world, ['batch_number' => 'A1'])->assertSessionHasNoErrors();
        $lot = ProductBatch::allTenants()->sole();
        expect($lot->quantity_received)->toBe(15)->and($lot->expires_at)->toBeNull();

        intakeMove($world, ['batch_number' => 'B2'])->assertSessionHasErrors('expires_at');
        expect(ProductBatch::allTenants()->count())->toBe(1);
    });

    it('does not ask for the date when no lot will be recorded in a stock movement', function () {
        $world = intakeWorld('MovSinLote', PHARMACY_FEATURES);
        $service = app(TenantManager::class)->runAs($world['tenant'], fn () => Product::factory()->create([
            'type' => 'servicio', 'branch_id' => $world['admin']->branch_id, 'category_id' => $world['category']->id, 'stock' => 0,
        ]));

        intakeMove($world, ['product_id' => $service->id, 'batch_number' => 'A1'])->assertSessionDoesntHaveErrors('expires_at');
        intakeMove($world, ['quantity' => 0, 'batch_number' => 'A1'])->assertSessionHasErrors('quantity')->assertSessionDoesntHaveErrors('expires_at');
        expect(ProductBatch::allTenants()->count())->toBe(0);
    });

    it('takes the lot number the way the form shows it: trimmed, and spaces alone are no lot', function () {
        $world = intakeWorld('Recorte', PHARMACY_FEATURES);

        intakeMove($world, ['batch_number' => '   '])->assertSessionHasNoErrors();
        expect(ProductBatch::allTenants()->count())->toBe(0);

        intakeMove($world, ['batch_number' => '  A1  ', 'expires_at' => '2027-06-30'])->assertSessionHasNoErrors();
        expect(ProductBatch::allTenants()->sole()->batch_number)->toBe('A1');
    });

    it('only complains about the lot number when it is too long, not also about the date', function () {
        $world = intakeWorld('LoteLargo', PHARMACY_FEATURES);

        intakeMove($world, ['batch_number' => str_repeat('A', 65)])->assertSessionHasErrors('batch_number')->assertSessionDoesntHaveErrors('expires_at');
    });

    it('is also enforced by the ledger for any caller that receives a lot with no date', function (array $features, bool $refused) {
        $world = intakeWorld('Libro', $features);
        $record = fn () => app(TenantManager::class)->runAs($world['tenant'], fn () => DB::transaction(
            fn () => app(StockMovementService::class)->record(
                product: $world['product'], type: 'ingreso', quantity: 5, previousStock: 0, newStock: 5,
                branchId: $world['admin']->branch_id, userId: $world['admin']->id, batch: BatchIntent::receipt('Z9', null),
            ),
        ));

        if ($refused) {
            expect($record)->toThrow(ValidationException::class);
            expect(ProductBatch::allTenants()->count())->toBe(0);
        } else {
            $record();
            expect(ProductBatch::allTenants()->sole()->expires_at)->toBeNull();
        }
    })->with([
        'pharmacy' => [PHARMACY_FEATURES, true],
        'hardware' => [INTAKE_FEATURES, false],
    ]);

    it('tells the forms whether the date is required', function (array $features, bool $required) {
        $world = intakeWorld('Prop', $features);

        $this->actingAs($world['admin'])->get(route('products.create'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('lotExpiryRequired', $required));
        $this->actingAs($world['admin'])->get(route('stock-movements.create'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('lotExpiryRequired', $required));
    })->with([
        'pharmacy' => [PHARMACY_FEATURES, true],
        'hardware' => [INTAKE_FEATURES, false],
    ]);

    it('takes a lot that comes with its date', function () {
        intakeMove(intakeWorld('ConFecha', PHARMACY_FEATURES), ['batch_number' => 'A1', 'expires_at' => '2027-06-30'])->assertSessionHasNoErrors();
    });

    it('rejects a date that is not a date', function () {
        intakeMove(intakeWorld('Mala', PHARMACY_FEATURES), ['batch_number' => 'A1', 'expires_at' => 'pronto'])->assertSessionHasErrors('expires_at');
    });

    it('is not asked for in a business that does not manage medicines, nor while the module is off', function (array $features) {
        intakeMove(intakeWorld('Ferreteria', $features), ['batch_number' => 'A1'])->assertSessionHasNoErrors();
    })->with(['batches only' => [INTAKE_FEATURES], 'module off' => [[]]]);
});

describe('confirming a lot before it goes in', function () {
    it('asks to confirm an expired lot and records nothing until then', function () {
        $world = intakeWorld('Vencido');
        $lot = ['batch_number' => 'V1', 'expires_at' => '2026-12-01'];

        intakeMove($world, $lot)->assertSessionHasErrors(['lot_warning' => 'El lote V1 ya venció el 01/12/2026.']);
        expect(StockMovement::allTenants()->count())->toBe(0)
            ->and(ProductBatch::allTenants()->count())->toBe(0);

        intakeMove($world, $lot + ['confirm_lot' => true])->assertSessionHasNoErrors();
        expect(ProductBatch::allTenants()->sole()->quantity_remaining)->toBe(10);
    });

    it('takes a lot that expires today or later without asking', function (string $date) {
        intakeMove(intakeWorld('Vigente'), ['batch_number' => 'A1', 'expires_at' => $date])->assertSessionHasNoErrors();
    })->with(['2026-12-24', '2027-06-30']);

    it('asks to confirm a known lot number that comes with another expiry date', function (?string $date, string $warning) {
        $world = intakeWorld('Repetido');
        intakeMove($world, ['batch_number' => 'A1', 'expires_at' => '2027-03-31'])->assertSessionHasNoErrors();

        intakeMove($world, ['batch_number' => 'A1', 'expires_at' => $date])->assertSessionHasErrors(['lot_warning' => $warning]);
        expect(ProductBatch::allTenants()->count())->toBe(1);

        intakeMove($world, ['batch_number' => 'A1', 'expires_at' => $date, 'confirm_lot' => true])->assertSessionHasNoErrors();
        expect(ProductBatch::allTenants()->count())->toBe(2);
    })->with([
        'another date' => ['2027-09-30', 'Este producto ya tiene el lote A1 con otro vencimiento: 31/03/2027.'],
        'no date' => [null, 'Este producto ya tiene el lote A1 con otro vencimiento: 31/03/2027.'],
    ]);

    it('says both things at once when the lot is expired and known with another date', function () {
        $world = intakeWorld('Ambos');
        intakeMove($world, ['batch_number' => 'A1'])->assertSessionHasNoErrors();

        intakeMove($world, ['batch_number' => 'A1', 'expires_at' => '2026-12-01'])->assertSessionHasErrors([
            'lot_warning' => 'El lote A1 ya venció el 01/12/2026. Este producto ya tiene el lote A1 con otro vencimiento: sin fecha.',
        ]);
    });

    it('adds to the same lot without asking when number and date match', function () {
        $world = intakeWorld('Mismo');
        intakeMove($world, ['batch_number' => 'A1', 'expires_at' => '2027-03-31']);
        intakeMove($world, ['batch_number' => 'A1', 'expires_at' => '2027-03-31'])->assertSessionHasNoErrors();

        expect(ProductBatch::allTenants()->sole()->quantity_remaining)->toBe(20);
    });

    it('does not mind the same number on another product or another business', function () {
        $world = intakeWorld('Uno');
        $other = intakeWorld('Dos');
        intakeMove($world, ['batch_number' => 'A1', 'expires_at' => '2027-03-31']);

        intakeMove($other, ['batch_number' => 'A1', 'expires_at' => '2027-09-30'])->assertSessionHasNoErrors();
    });

    it('ignores the lot altogether while the module is off', function () {
        intakeMove(intakeWorld('Apagado', []), ['batch_number' => 'V1', 'expires_at' => '2026-12-01'])->assertSessionHasNoErrors();

        expect(ProductBatch::allTenants()->count())->toBe(0);
    });
});

describe('the lot of a new product', function () {
    it('puts the opening stock under the lot, with its supplier and cost', function () {
        $world = intakeWorld('Alta');

        intakeCreateProduct($world, [
            'batch_number' => 'N1',
            'expires_at' => '2027-06-30',
            'suppliers' => [['supplier_id' => $world['supplier']->id, 'purchase_price' => 700, 'supplier_code' => null, 'is_default' => true]],
        ])->assertSessionHasNoErrors();

        $product = Product::allTenants()->where('code', 'AMX-500')->sole();
        $lot = ProductBatch::allTenants()->sole();
        $movement = StockMovement::allTenants()->sole();
        expect($product->stock)->toBe(20)
            ->and($lot->product_id)->toBe($product->id)
            ->and($lot->batch_number)->toBe('N1')
            ->and($lot->expires_at->toDateString())->toBe('2027-06-30')
            ->and($lot->quantity_remaining)->toBe(20)
            ->and($lot->supplier_id)->toBe($world['supplier']->id)
            ->and((float) $lot->unit_cost)->toBe(700.0)
            ->and([$movement->type, $movement->quantity, $movement->previous_stock, $movement->new_stock])->toBe(['ingreso', 20, 0, 20])
            ->and(app(TenantManager::class)->runAs($world['tenant'], fn () => $product->suppliers()->count()))->toBe(1);
    });

    it('asks to confirm an expired lot without creating the product', function () {
        $world = intakeWorld('Alta Vencida');
        $lot = ['batch_number' => 'V1', 'expires_at' => '2026-12-01'];

        intakeCreateProduct($world, $lot)->assertSessionHasErrors('lot_warning');
        expect(Product::allTenants()->where('code', 'AMX-500')->exists())->toBeFalse();

        intakeCreateProduct($world, $lot + ['confirm_lot' => true])->assertSessionHasNoErrors();
        expect(ProductBatch::allTenants()->sole()->batch_number)->toBe('V1');
    });

    it('creates no lot without stock, without a number, or with the module off', function (array $features, array $payload) {
        intakeCreateProduct(intakeWorld('Sin Lote', $features), $payload)->assertSessionHasNoErrors();

        expect(Product::allTenants()->where('code', 'AMX-500')->exists())->toBeTrue()
            ->and(ProductBatch::allTenants()->count())->toBe(0)
            ->and(StockMovement::allTenants()->count())->toBe(0);
    })->with([
        'no stock' => [INTAKE_FEATURES, ['stock' => 0, 'batch_number' => 'N1']],
        'no number' => [INTAKE_FEATURES, ['expires_at' => '2027-06-30']],
        'module off' => [[], ['batch_number' => 'N1', 'expires_at' => '2026-12-01']],
    ]);
});

describe('tracing a lot', function () {
    it('accounts for every unit that left the lot, sold or not', function () {
        $world = intakeWorld('Cuentas');
        intakeMove($world, ['quantity' => 60, 'batch_number' => 'CLZ-1', 'expires_at' => '2027-06-30']);
        intakeMove($world, ['type' => 'adjustment', 'quantity' => 59]);
        intakeMove($world, ['type' => 'out', 'quantity' => 2, 'notes' => 'Muestra']);
        intakeMove($world, ['type' => 'write_off', 'quantity' => 3]);
        intakeMove($world, ['type' => 'supplier_return', 'quantity' => 4]);
        $this->actingAs($world['admin'])->post(route('batches.write-off', ProductBatch::allTenants()->sole()->id), [
            'quantity' => 5, 'reason' => 'damaged', 'destination' => 'write_off',
        ])->assertSessionHasNoErrors();
        $this->actingAs($world['admin'])->post(route('sales.store'), [
            'branch_id' => $world['admin']->branch_id, 'client_id' => $world['client']->id, 'seller_id' => $world['admin']->id,
            'net' => 1000, 'total' => 1000, 'amount_paid' => 1000, 'change_amount' => 0, 'payment_method' => 'cash',
            'date' => now()->format('Y-m-d H:i'), 'status' => 'completed', 'discount_type' => 'none', 'discount_value' => 0,
            'products' => [['id' => $world['product']->id, 'quantity' => 1, 'price' => 1000, 'subtotal' => 1000]],
        ])->assertSessionHasNoErrors();

        $this->actingAs($world['admin'])->get('/batches/trace?search=CLZ-1')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('lots.0.received', 60)
            ->where('lots.0.remaining', 44)
            ->where('lots.0.sales.0.sold', 1)
            ->has('lots.0.other_exits', 5)
            ->where('lots.0.other_exits', fn ($exits) => $exits->sum('quantity') === 15
                && $exits->pluck('label')->all() === ['Baja', 'Devolución a proveedor', 'Baja', 'Salida', 'Ajuste'])
            ->where('lots.0.other_exits.0.detail', 'Dañado · Desecho')
            ->where('lots.0.other_exits.3.detail', 'Muestra'));
    });

    it('names the units taken to bring the lots back in line with the stock', function () {
        $world = intakeWorld('Conciliado');
        intakeMove($world, ['batch_number' => 'A1', 'expires_at' => '2027-06-30']);
        Product::allTenants()->whereKey($world['product']->id)->update(['stock' => 7]);
        intakeMove($world, ['type' => 'out', 'quantity' => 1]);

        $this->actingAs($world['admin'])->get('/batches/trace?search=A1')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('lots.0.remaining', 6)
            ->where('lots.0.other_exits', fn ($exits) => $exits->pluck('quantity', 'label')->all() === ['Salida' => 1, 'Conciliación con el stock' => 3]));

        expect(BatchMovement::allTenants()->where('type', 'reconciliation')->count())->toBe(1);
    });
});
