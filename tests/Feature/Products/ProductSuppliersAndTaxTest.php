<?php

use App\Models\Branch;
use App\Models\Category;
use App\Models\Product;
use App\Models\Supplier;

beforeEach(function () {
    $this->branch = Branch::factory()->create();
    $this->admin = adminUser($this->branch);
    $this->category = Category::factory()->create();
    $this->supplier = Supplier::factory()->create(['branch_id' => $this->branch->id]);
});

function productFormPayload(array $overrides = []): array
{
    return $overrides + [
        'name' => 'Acetaminofén 500',
        'code' => 'ACE-500',
        'type' => 'producto',
        'sale_price' => 300,
        'tax' => 0,
        'stock' => 0,
        'min_stock' => 1,
        'category_id' => test()->category->id,
        'branch_id' => test()->branch->id,
        'status' => true,
    ];
}

function supplierRow(Supplier $supplier, array $overrides = []): array
{
    return $overrides + ['supplier_id' => $supplier->id, 'purchase_price' => 200, 'supplier_code' => 'P-1', 'is_default' => true];
}

it('links the suppliers chosen while creating the product', function () {
    $this->actingAs($this->admin)->post(route('products.store'), productFormPayload(['suppliers' => [supplierRow($this->supplier)]]))
        ->assertSessionHasNoErrors();

    $link = Product::where('code', 'ACE-500')->sole()->suppliers()->sole();
    expect($link->id)->toBe($this->supplier->id)
        ->and((float) $link->pivot->purchase_price)->toBe(200.0)
        ->and($link->pivot->supplier_code)->toBe('P-1')
        ->and((bool) $link->pivot->is_default)->toBeTrue();
});

it('rejects a supplier of another branch and creates nothing', function () {
    $foreign = Supplier::factory()->create(['branch_id' => Branch::factory()->create()->id]);

    $this->actingAs($this->admin)->post(route('products.store'), productFormPayload(['suppliers' => [supplierRow($foreign)]]))
        ->assertSessionHasErrors('suppliers.0.supplier_id');

    expect(Product::where('code', 'ACE-500')->exists())->toBeFalse();
});

it('offers the suppliers when creating a product', function () {
    $this->actingAs($this->admin)->get(route('products.create'))->assertInertia(fn ($page) => $page
        ->where('suppliers.0.id', $this->supplier->id)
        ->where('suppliers.0.branch_id', $this->branch->id));
});

it('saves the suppliers together with the product being edited', function () {
    $product = Product::factory()->create(['branch_id' => $this->branch->id, 'category_id' => $this->category->id, 'type' => 'producto']);

    $this->actingAs($this->admin)->put(route('products.update', $product), productFormPayload([
        'name' => 'Nombre nuevo', 'sync_suppliers' => true, 'suppliers' => [supplierRow($this->supplier)],
    ]))->assertSessionHasNoErrors();
    expect($product->fresh()->name)->toBe('Nombre nuevo')->and($product->suppliers()->count())->toBe(1);

    $this->actingAs($this->admin)->put(route('products.update', $product), productFormPayload())->assertSessionHasNoErrors();
    expect($product->suppliers()->count())->toBe(1);

    $this->actingAs($this->admin)->put(route('products.update', $product), productFormPayload(['sync_suppliers' => true]))->assertSessionHasNoErrors();
    expect($product->suppliers()->count())->toBe(0);
});

it('does not let an old link to another branch block saving the rest of the product', function () {
    $foreign = Supplier::factory()->create(['branch_id' => Branch::factory()->create()->id]);
    $product = Product::factory()->create(['branch_id' => $this->branch->id, 'category_id' => $this->category->id, 'type' => 'producto']);
    $product->suppliers()->attach($foreign->id);

    $this->actingAs($this->admin)->put(route('products.update', $product), productFormPayload([
        'name' => 'Nombre nuevo', 'sync_suppliers' => false, 'suppliers' => [supplierRow($foreign)],
    ]))->assertSessionHasNoErrors();

    expect($product->fresh()->name)->toBe('Nombre nuevo')->and($product->suppliers()->count())->toBe(1);
});

it('never links suppliers to a service', function () {
    $this->actingAs($this->admin)->post(route('products.store'), productFormPayload(['type' => 'servicio', 'suppliers' => [supplierRow($this->supplier)]]))
        ->assertSessionHasNoErrors();

    expect(Product::where('code', 'ACE-500')->sole()->suppliers()->count())->toBe(0);
});

it('requires the tax: nobody pays 19 % because a field was left alone', function () {
    $payload = productFormPayload();
    unset($payload['tax']);

    $this->actingAs($this->admin)->post(route('products.store'), $payload)->assertSessionHasErrors('tax');
    $this->actingAs($this->admin)->post(route('products.store'), productFormPayload(['tax' => '']))->assertSessionHasErrors('tax');
});

it('treats the purchase price the same when creating and when editing: optional', function () {
    $this->actingAs($this->admin)->post(route('products.store'), productFormPayload())->assertSessionHasNoErrors();
    $product = Product::where('code', 'ACE-500')->sole();

    $this->actingAs($this->admin)->put(route('products.update', $product), productFormPayload(['purchase_price' => '']))->assertSessionHasNoErrors();
    expect((float) $product->fresh()->purchase_price)->toBe(0.0);
});
