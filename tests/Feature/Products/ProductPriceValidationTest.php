<?php

use App\Http\Requests\ProductRequest;
use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\Category;
use App\Models\Client;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Supplier;
use App\Support\PriceLimit;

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

describe('products already saved with a price of 0', function () {
    beforeEach(function () {
        $this->product->forceFill(['sale_price' => 0])->save();
    });

    it('can be renamed while the price stays at 0', function () {
        $this->actingAs($this->admin)->put(route('products.update', $this->product), priceUpdatePayload(['name' => 'Renombrado', 'sale_price' => 0]))
            ->assertSessionHasNoErrors();

        expect($this->product->fresh()->name)->toBe('Renombrado');
    });

    it('can be given a real price', function () {
        $this->actingAs($this->admin)->put(route('products.update', $this->product), priceUpdatePayload(['sale_price' => 900]))
            ->assertSessionHasNoErrors();

        expect((float) $this->product->fresh()->sale_price)->toBe(900.0);
    });

    it('still rejects an empty price', function () {
        $this->actingAs($this->admin)->put(route('products.update', $this->product), priceUpdatePayload(['sale_price' => '']))
            ->assertSessionHasErrors('sale_price');
    });

    it('does not let a priced product be zeroed', function () {
        $this->product->forceFill(['sale_price' => 500])->save();

        $this->actingAs($this->admin)->put(route('products.update', $this->product), priceUpdatePayload(['sale_price' => 0]))
            ->assertSessionHasErrors('sale_price');
    });
});

describe('zero price follows what is actually saved as type and variable price', function () {
    beforeEach(function () {
        $this->service = Product::factory()->create([
            'branch_id' => $this->branch->id, 'category_id' => $this->category->id, 'type' => 'servicio',
            'variable_price' => true, 'sale_price' => 30000, 'purchase_price' => 0, 'stock' => 0, 'tax' => 0, 'status' => true,
        ]);
    });

    it('rejects 0 when a variable service is switched to a product in the same request', function () {
        $this->actingAs($this->admin)->put(route('products.update', $this->service), priceUpdatePayload([
            'name' => $this->service->name, 'code' => $this->service->code, 'type' => 'producto', 'variable_price' => true, 'sale_price' => 0,
        ]))->assertSessionHasErrors('sale_price');
    });

    it('rejects 0 when a variable service stops being variable in the same request', function () {
        $this->actingAs($this->admin)->put(route('products.update', $this->service), priceUpdatePayload([
            'name' => $this->service->name, 'code' => $this->service->code, 'type' => 'servicio', 'variable_price' => false, 'sale_price' => 0,
        ]))->assertSessionHasErrors('sale_price');
    });

    it('rejects 0 on a product flagged as variable price, because only services can be', function () {
        $this->actingAs($this->admin)->post(route('products.store'), priceCreatePayload(['type' => 'producto', 'variable_price' => true, 'sale_price' => 0]))
            ->assertSessionHasErrors('sale_price');
    });

    it('keeps accepting 0 when the request leaves type and variable price out of a saved variable service', function () {
        $this->actingAs($this->admin)->put(route('products.update', $this->service), priceUpdatePayload([
            'name' => $this->service->name, 'code' => $this->service->code, 'sale_price' => 0,
        ]))->assertSessionHasNoErrors();
    });
});

describe('how the edited product is resolved', function () {
    function saleRulesFor(mixed $routeProduct, array $input): array
    {
        $request = ProductRequest::create('/products/x', 'PUT', $input);
        $request->setUserResolver(fn () => test()->admin);
        $request->setRouteResolver(fn () => new class($routeProduct)
        {
            public function __construct(private mixed $product) {}

            public function parameter(string $name, mixed $default = null): mixed
            {
                return $this->product;
            }
        });

        return $request->rules()['sale_price'];
    }

    beforeEach(function () {
        $this->product->forceFill(['sale_price' => 0])->save();
    });

    it('keeps the legacy zero exception when the route gives a bound model', function () {
        expect(saleRulesFor($this->product, ['sale_price' => 0]))->toContain('min:0');
    });

    it('keeps the legacy zero exception when the route gives a raw id', function () {
        expect(saleRulesFor($this->product->id, ['sale_price' => 0]))->toContain('min:0');
    });

    it('requires a price when the id points to nothing', function () {
        expect(saleRulesFor(999999, ['sale_price' => 0]))->toContain('gt:0');
    });

    it('does not let a variable service saved at 0 become a fixed-price one at 0', function () {
        $service = Product::factory()->create([
            'branch_id' => $this->branch->id, 'category_id' => $this->category->id, 'type' => 'servicio',
            'variable_price' => true, 'sale_price' => 0, 'purchase_price' => 0, 'stock' => 0, 'tax' => 0, 'status' => true,
        ]);

        $this->actingAs($this->admin)->put(route('products.update', $service), priceUpdatePayload([
            'name' => $service->name, 'code' => $service->code, 'type' => 'servicio', 'variable_price' => false, 'sale_price' => 0,
        ]))->assertSessionHasErrors('sale_price');

        $this->actingAs($this->admin)->put(route('products.update', $service), priceUpdatePayload([
            'name' => $service->name, 'code' => $service->code, 'type' => 'producto', 'variable_price' => false, 'sale_price' => 0,
        ]))->assertSessionHasErrors('sale_price');
    });
});

describe('negative prices', function () {
    it('rejects a negative sale price with a Spanish message and never saves it as positive', function () {
        $this->actingAs($this->admin)->put(route('products.update', $this->product), priceUpdatePayload(['sale_price' => -5]))
            ->assertSessionHasErrors(['sale_price' => 'El precio de venta debe ser mayor que 0.']);

        expect((float) $this->product->fresh()->sale_price)->toBe(54000.0);
    });

    it('rejects a negative purchase price with a Spanish message', function () {
        $this->actingAs($this->admin)->put(route('products.update', $this->product), priceUpdatePayload(['purchase_price' => -5]))
            ->assertSessionHasErrors(['purchase_price' => 'El precio de compra no puede ser negativo.']);

        expect((float) $this->product->fresh()->purchase_price)->toBe(1000.0);
    });

    it('answers 422 in Spanish to a JSON request with a negative price', function () {
        $this->actingAs($this->admin)->putJson(route('products.update', $this->product), priceUpdatePayload(['sale_price' => -5, 'purchase_price' => -1]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['sale_price', 'purchase_price'])
            ->assertJsonPath('errors.purchase_price.0', 'El precio de compra no puede ser negativo.');
    });

    it('rejects a negative base price on a variable-price service', function () {
        $this->actingAs($this->admin)->post(route('products.store'), priceCreatePayload(['type' => 'servicio', 'variable_price' => true, 'sale_price' => -5]))
            ->assertSessionHasErrors(['sale_price' => 'El precio de venta no puede ser negativo.']);
    });
});

describe('price limit helper', function () {
    it('builds the rule and the Spanish message from one constant', function () {
        expect(PriceLimit::rule())->toBe('max:99999999.99')
            ->and(PriceLimit::message('El precio'))->toBe('El precio no puede superar $99.999.999,99.')
            ->and(PriceLimit::display())->toBe('$99.999.999,99');
    });
});

describe('sales near the limit', function () {
    function posPayload(Product $product, int $quantity, float $price): array
    {
        return [
            'branch_id' => $product->branch_id, 'client_id' => Client::factory()->create()->id, 'net' => 0, 'total' => 0,
            'amount_paid' => 0, 'change_amount' => 0, 'seller_id' => test()->admin->id, 'date' => now()->format('Y-m-d\TH:i'),
            'payment_method' => 'cash', 'status' => 'completed', 'discount_type' => 'none', 'discount_value' => 0,
            'products' => [['id' => $product->id, 'quantity' => $quantity, 'price' => $price, 'subtotal' => 0]],
        ];
    }

    beforeEach(function () {
        PaymentMethod::factory()->create(['code' => 'cash', 'name' => 'Efectivo', 'is_active' => true]);
        $this->product->forceFill(['sale_price' => 90_000_000, 'stock' => 100])->save();
    });

    it('rejects a quantity whose total does not fit the sales total column', function () {
        $this->actingAs($this->admin)->post(route('sales.store'), posPayload($this->product, 2, 90_000_000))
            ->assertSessionHasErrors(['products' => 'El total de la venta no puede superar $99.999.999,99. Divide la venta en dos.']);

        expect(Sale::count())->toBe(0);
    });

    it('rejects a unit price above the limit with a Spanish message', function () {
        $this->actingAs($this->admin)->post(route('sales.store'), posPayload($this->product, 1, 5_200_054_000))
            ->assertSessionHasErrors(['products.0.price' => 'El precio no puede superar $99.999.999,99.']);
    });

    it('does not reject a sale that fits', function () {
        $this->actingAs($this->admin)->post(route('sales.store'), [...posPayload($this->product, 1, 90_000_000), 'amount_paid' => 90_000_000])
            ->assertSessionHasNoErrors();

        expect(Sale::count())->toBe(1);
    });
});

describe('other writers of decimal(10,2) prices', function () {
    it('rejects a stock movement unit cost above the column limit', function () {
        $this->actingAs($this->admin)->post(route('stock-movements.store'), [
            'product_id' => $this->product->id, 'type' => 'ingreso', 'quantity' => 1, 'unit_cost' => 5_200_054_000,
        ])->assertSessionHasErrors(['unit_cost' => 'El costo unitario no puede superar $99.999.999,99.']);
    });
});

describe('prices beyond decimal(10,2)', function () {
    it('rejects a sale price above the column limit with a readable message', function () {
        $this->actingAs($this->admin)->put(route('products.update', $this->product), priceUpdatePayload(['sale_price' => 5_200_054_000]))
            ->assertSessionHasErrors(['sale_price' => 'El precio de venta no puede superar $99.999.999,99.']);
    });

    it('rejects a purchase price above the column limit', function () {
        $this->actingAs($this->admin)->put(route('products.update', $this->product), priceUpdatePayload(['purchase_price' => 5_200_054_000]))
            ->assertSessionHasErrors(['purchase_price' => 'El precio de compra no puede superar $99.999.999,99.']);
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
