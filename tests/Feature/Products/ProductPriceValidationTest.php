<?php

use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\Category;
use App\Models\Product;
use App\Models\Supplier;

beforeEach(function () {
    $this->branch = Branch::factory()->create();
    $this->admin = adminUser($this->branch);
    $this->category = Category::factory()->create();
    BusinessSetting::factory()->create(['require_cash_session' => false]);
    $this->product = Product::factory()->create([
        'branch_id' => $this->branch->id, 'category_id' => $this->category->id,
        'sale_price' => 54000, 'purchase_price' => 1000, 'stock' => 10, 'tax' => 0, 'status' => true, 'type' => 'producto',
    ]);
});

function priceUpdatePayload(array $override = []): array
{
    $product = test()->product;

    return array_merge([
        'name' => $product->name, 'code' => $product->code, 'sale_price' => 54000, 'tax' => 0,
        'category_id' => $product->category_id, 'min_stock' => 0, 'branch_id' => $product->branch_id,
    ], $override);
}

function priceCreatePayload(array $override = []): array
{
    return array_merge([
        'name' => 'Nuevo artículo', 'code' => 'NEW-PRICE-1', 'sale_price' => 5000, 'tax' => 0, 'stock' => 1,
        'category_id' => test()->category->id, 'min_stock' => 0, 'branch_id' => test()->branch->id,
    ], $override);
}

describe('sale price must be greater than 0', function () {
    it('rejects editing a fixed-price product to a price of 0', function () {
        $this->actingAs($this->admin)->put(route('products.update', $this->product), priceUpdatePayload(['sale_price' => 0]))
            ->assertSessionHasErrors(['sale_price' => 'El precio de venta debe ser mayor que 0.']);

        expect((float) $this->product->fresh()->sale_price)->toBe(54000.0);
    });

    it('rejects creating a fixed-price product with a price of 0', function () {
        $this->actingAs($this->admin)->post(route('products.store'), priceCreatePayload(['sale_price' => 0]))
            ->assertSessionHasErrors('sale_price');

        expect(Product::where('code', 'NEW-PRICE-1')->exists())->toBeFalse();
    });

    it('rejects a fixed-price service with a price of 0', function () {
        $this->actingAs($this->admin)->post(route('products.store'), priceCreatePayload([
            'type' => 'servicio', 'variable_price' => false, 'sale_price' => 0,
        ]))->assertSessionHasErrors('sale_price');
    });

    it('rejects an empty, blank or non numeric price', function (mixed $value) {
        $this->actingAs($this->admin)->put(route('products.update', $this->product), priceUpdatePayload(['sale_price' => $value]))
            ->assertSessionHasErrors('sale_price');
    })->with(['empty string' => [''], 'null' => [null], 'spaces' => ['   '], 'text' => ['abc'], 'negative' => [-5]]);

    it('still lets a variable-price service have a base price of 0', function () {
        $service = Product::factory()->create([
            'branch_id' => $this->branch->id, 'category_id' => $this->category->id, 'type' => 'servicio',
            'variable_price' => true, 'sale_price' => 30000, 'purchase_price' => 0, 'stock' => 0, 'tax' => 0, 'status' => true,
        ]);

        $this->actingAs($this->admin)->put(route('products.update', $service), priceUpdatePayload([
            'name' => $service->name, 'code' => $service->code, 'type' => 'servicio', 'variable_price' => true, 'sale_price' => 0,
        ]))->assertSessionHasNoErrors();

        expect((float) $service->fresh()->sale_price)->toBe(0.0);
    });

    it('lets a variable-price service be created with a base price of 0', function () {
        $this->actingAs($this->admin)->post(route('products.store'), priceCreatePayload([
            'type' => 'servicio', 'variable_price' => true, 'sale_price' => 0,
        ]))->assertSessionHasNoErrors();

        expect(Product::where('code', 'NEW-PRICE-1')->exists())->toBeTrue();
    });

    it('accepts a normal positive price', function () {
        $this->actingAs($this->admin)->put(route('products.update', $this->product), priceUpdatePayload(['sale_price' => 12500.5]))
            ->assertSessionHasNoErrors();

        expect((float) $this->product->fresh()->sale_price)->toBe(12500.5);
    });
});

describe('prices beyond decimal(10,2)', function () {
    it('rejects a sale price above the column limit with a readable message', function () {
        $this->actingAs($this->admin)->put(route('products.update', $this->product), priceUpdatePayload(['sale_price' => 5_200_054_000]))
            ->assertSessionHasErrors(['sale_price' => 'El precio de venta no puede superar $99.999.999.']);
    });

    it('rejects a purchase price above the column limit', function () {
        $this->actingAs($this->admin)->put(route('products.update', $this->product), priceUpdatePayload(['purchase_price' => 5_200_054_000]))
            ->assertSessionHasErrors(['purchase_price' => 'El precio de compra no puede superar $99.999.999.']);
    });

    it('accepts the largest price the column can hold', function () {
        $this->actingAs($this->admin)->put(route('products.update', $this->product), priceUpdatePayload([
            'sale_price' => 99999999.99, 'purchase_price' => 99999999.99,
        ]))->assertSessionHasNoErrors();
    });

    it('rejects a supplier price above the column limit', function () {
        $supplier = Supplier::factory()->create(['branch_id' => $this->branch->id]);

        $this->actingAs($this->admin)->put(route('products.update', $this->product), priceUpdatePayload([
            'sync_suppliers' => true,
            'suppliers' => [['supplier_id' => $supplier->id, 'purchase_price' => 5_200_054_000]],
        ]))->assertSessionHasErrors('suppliers.0.purchase_price');
    });
});
