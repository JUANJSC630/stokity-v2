<?php

use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\CashSession;
use App\Models\Category;
use App\Models\Client;
use App\Models\EinvoicingAccount;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleReturnProduct;
use App\Services\Einvoicing\BillPayloadBuilder;

beforeEach(function () {
    $this->branch = Branch::factory()->create();
    $this->admin = adminUser($this->branch);
    $this->client = Client::factory()->create();
    BusinessSetting::factory()->create(['require_cash_session' => false]);
    PaymentMethod::factory()->create(['code' => 'cash', 'name' => 'Efectivo', 'is_active' => true]);
});

function taxedProduct(int $price, int $tax): Product
{
    return Product::factory()->create([
        'branch_id' => test()->branch->id, 'category_id' => Category::factory()->create()->id,
        'sale_price' => $price, 'purchase_price' => 1, 'stock' => 100, 'tax' => $tax, 'status' => true, 'type' => 'producto',
    ]);
}

/** @param  list<array{0: Product, 1: int}>  $items */
function discountedSale(array $items, string $type, float $value, float $paid = 99_000_000): Sale
{
    test()->actingAs(test()->admin)->post(route('sales.store'), [
        'branch_id' => test()->branch->id, 'client_id' => test()->client->id,
        'net' => 0, 'total' => 0, 'amount_paid' => $paid, 'change_amount' => 0,
        'seller_id' => test()->admin->id, 'date' => now()->format('Y-m-d\TH:i'),
        'payment_method' => 'cash', 'status' => 'completed', 'discount_type' => $type, 'discount_value' => $value,
        'products' => array_map(fn (array $item) => [
            'id' => $item[0]->id, 'quantity' => $item[1], 'price' => (float) $item[0]->sale_price, 'subtotal' => 0,
        ], $items),
    ])->assertSessionHasNoErrors();

    return Sale::latest('id')->firstOrFail();
}

function money(Sale $sale): array
{
    return [(float) $sale->net, (float) $sale->discount_amount, (float) $sale->tax, (float) $sale->total];
}

describe('a discount on the whole sale', function () {
    it('lowers the IVA and leaves the total in whole pesos', function () {
        // 6.500 + 19 % = 7.735; 10 % off is 6.961,50, charged as 6.962: 5.850,42 plus its IVA, 1.111,58.
        expect(money(discountedSale([[taxedProduct(6500, 19), 1]], 'percentage', 10)))->toBe([6500.0, 649.58, 1111.58, 6962.0]);
    });

    it('always adds up: net − discount + IVA = total', function (array $lines, string $type, float $value) {
        $sale = discountedSale(array_map(fn (array $line) => [taxedProduct($line[0], $line[1]), $line[2]], $lines), $type, $value);
        [$net, $discount, $tax, $total] = money($sale);

        expect(round($net - $discount + $tax, 2))->toBe($total)
            ->and(fmod($total, 1.0))->toBe(0.0)
            ->and($discount)->toBeGreaterThanOrEqual(0.0)
            ->and($tax)->toBeGreaterThanOrEqual(0.0);
    })->with([
        'mixed IVA' => [[[2000, 19, 3], [540, 0, 2], [1333, 5, 7]], 'percentage', 7.5],
        'fixed' => [[[2000, 19, 1], [540, 0, 2]], 'fixed', 500],
        'fixed down to one peso' => [[[2000, 19, 1]], 'fixed', 2379],
        'almost all of it' => [[[2000, 19, 1]], 'percentage', 99.9],
        'less than a peso' => [[[1550, 19, 1]], 'fixed', 0.2],
        'the largest a sale can be' => [[[9000000, 19, 5], [9000000, 0, 4]], 'percentage', 99],
    ]);

    it('says the same IVA and total as its electronic invoice', function () {
        $sale = discountedSale([[taxedProduct(2000, 19), 3], [taxedProduct(540, 0), 2], [taxedProduct(1333, 5), 7]], 'percentage', 7.5);

        ['payload' => $payload, 'total' => $total] = app(BillPayloadBuilder::class)->build($sale, EinvoicingAccount::factory()->make(), 1, 'REF');

        $discountInInvoice = array_sum(array_map(fn (array $item) => (float) ($item['discount_amount'] ?? 0), $payload['items']));
        expect((float) $total)->toBe((float) $sale->total)
            // The cents the invoice declares as cash rounding are in the discount of the sale.
            ->and(round($discountInInvoice - (float) $payload['cash_rounding_amount'], 2))->toBe((float) $sale->discount_amount);
    });

    it('does not change what a sale without discount costs, cents included', function () {
        expect(money(discountedSale([[taxedProduct(1550, 19), 1]], 'none', 0)))->toBe([1550.0, 0.0, 294.5, 1844.5]);
    });

    it('works the same when a quote is edited and charged', function () {
        $product = taxedProduct(6500, 19);
        $quote = Sale::factory()->create(['branch_id' => $this->branch->id, 'client_id' => $this->client->id, 'seller_id' => $this->admin->id, 'status' => 'pending']);
        $body = [
            'net' => 0, 'total' => 0, 'amount_paid' => 6962, 'change_amount' => 0, 'payment_method' => 'cash', 'discount_type' => 'percentage', 'discount_value' => 10,
            'products' => [['id' => $product->id, 'quantity' => 1, 'price' => 6500, 'subtotal' => 0]],
        ];

        $this->actingAs($this->admin)->patch(route('sales.pending.update', $quote), $body)->assertSessionHasNoErrors();
        expect(money($quote->fresh()))->toBe([6500.0, 649.58, 1111.58, 6962.0]);

        $this->actingAs($this->admin)->post(route('sales.complete', $quote), $body)->assertSessionHasNoErrors();
        expect(money($quote->fresh()))->toBe([6500.0, 649.58, 1111.58, 6962.0]);
    });

    it('closes the drawer without a difference nobody can count', function () {
        $drawer = CashSession::factory()->create(['branch_id' => $this->branch->id, 'opened_by_user_id' => $this->admin->id, 'status' => 'open', 'opening_amount' => 50000]);
        discountedSale([[taxedProduct(6500, 19), 1]], 'percentage', 10, 10000);

        $this->actingAs($this->admin)->post(route('cash-sessions.close', $drawer), ['closing_amount_declared' => 56962])->assertSessionHasNoErrors();

        expect((float) $drawer->fresh()->discrepancy)->toBe(0.0);
    });
});

describe('returning items', function () {
    function bringBack(Sale $sale, Product $product, int $quantity): SaleReturnProduct
    {
        test()->actingAs(test()->admin)->post(route('sales.returns.store', $sale), [
            'products' => [['product_id' => $product->id, 'quantity' => $quantity]],
        ])->assertRedirect();

        return SaleReturnProduct::latest('id')->firstOrFail();
    }

    it('stores as effective price what the customer gets back for each unit', function () {
        $taxed = taxedProduct(2000, 19);
        $sale = discountedSale([[$taxed, 2], [taxedProduct(540, 0), 1]], 'percentage', 10);

        $line = bringBack($sale, $taxed, 2);

        expect((float) $line->refund_amount)->toBeGreaterThan(4000.0)
            ->and((float) $line->effective_price * 2)->toEqualWithDelta((float) $line->refund_amount, 0.01);
    });

    it('gives back the same after the IVA of the product changes', function () {
        $taxed = taxedProduct(2000, 19);
        $sale = discountedSale([[$taxed, 1], [taxedProduct(3000, 0), 1]], 'none', 0);
        $taxed->update(['tax' => 0]);

        expect((float) bringBack($sale, $taxed, 1)->refund_amount)->toBe(2380.0);
    });
});
