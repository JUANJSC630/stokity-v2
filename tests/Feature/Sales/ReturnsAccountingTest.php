<?php

use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\CashSession;
use App\Models\Category;
use App\Models\Client;
use App\Models\CreditSale;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleProduct;
use App\Models\SaleReturn;
use App\Models\SaleReturnProduct;
use App\Services\SaleRefunds;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;

/**
 * One value for "how much a return gave back" (SaleRefunds, stored in
 * sale_return_products.refund_amount), used by the sale detail and lists,
 * the cash close, Finanzas, Inicio and the client history, so their
 * numbers always agree: taxes and the sale discount included, a sale
 * returned in full never counted twice, and refunds out of the drawer
 * that was open when they happened.
 */
beforeEach(function () {
    $this->branch = Branch::factory()->create();
    $this->category = Category::factory()->create();
    $this->client = Client::factory()->create(['document' => '1020304050']);
    $this->admin = adminUser($this->branch);

    BusinessSetting::factory()->create(['require_cash_session' => false]);
    foreach (['cash', 'nequi'] as $code) {
        PaymentMethod::factory()->create(['code' => $code, 'is_active' => true]);
    }
});

afterEach(fn () => Carbon::setTestNow());

/**
 * @param  list<array{price: int|float, quantity: int, tax: int|float, cost?: int|float}>  $lines
 * @return array{sale: Sale, products: list<Product>}
 */
function returnsSale(object $test, array $lines, float $total, array $attributes = []): array
{
    $products = [];
    $net = 0;
    $tax = 0;
    foreach ($lines as $index => $line) {
        $products[] = $product = Product::factory()->create([
            'branch_id' => $test->branch->id,
            'category_id' => $test->category->id,
            'code' => 'RET-'.$index.'-'.fake()->unique()->numerify('####'),
            'sale_price' => $line['price'],
            'purchase_price' => $line['cost'] ?? 0,
            'tax' => $line['tax'],
            'stock' => 100,
        ]);
        $net += $line['price'] * $line['quantity'];
        $tax += $line['price'] * $line['quantity'] * $line['tax'] / 100;
    }

    $sale = Sale::factory()->create(array_merge([
        'branch_id' => $test->branch->id,
        'client_id' => $test->client->id,
        'seller_id' => $test->admin->id,
        'status' => 'completed',
        'payment_method' => 'cash',
        'net' => $net,
        'tax' => $tax,
        'discount_amount' => round($net + $tax - $total, 2),
        'total' => $total,
        'amount_paid' => $total,
        'change_amount' => 0,
        'date' => now(),
        'credit_sale_id' => null,
    ], $attributes));

    foreach ($lines as $index => $line) {
        SaleProduct::create([
            'sale_id' => $sale->id,
            'product_id' => $products[$index]->id,
            'quantity' => $line['quantity'],
            'price' => $line['price'],
            'subtotal' => $line['price'] * $line['quantity'],
            'purchase_price_snapshot' => $line['cost'] ?? 0,
        ]);
    }

    return ['sale' => $sale->fresh(), 'products' => $products];
}

function returnUnits(object $test, Sale $sale, array $quantities, $user = null)
{
    // An identical return within 30 seconds is taken as a double click and skipped: move the clock.
    Carbon::setTestNow(now()->addMinute());

    return $test->actingAs($user ?? $test->admin)->post(route('sales.returns.store', $sale), [
        'products' => collect($quantities)->map(fn ($quantity, $productId) => ['product_id' => $productId, 'quantity' => $quantity])->values()->all(),
        'reason' => 'Prueba',
    ]);
}

function refundedOn(Sale $sale): float
{
    return (float) SaleReturnProduct::whereIn('sale_return_id', SaleReturn::where('sale_id', $sale->id)->pluck('id'))->sum('refund_amount');
}

describe('what a return gives back', function () {
    it('includes the tax of the returned items', function () {
        ['sale' => $sale, 'products' => [$diapers]] = returnsSale($this, [['price' => 45000, 'quantity' => 2, 'tax' => 19]], 107100);

        returnUnits($this, $sale, [$diapers->id => 1])->assertRedirect();

        expect(refundedOn($sale))->toBe(53550.0);
    });

    it('takes off the sale discount in proportion, and a full return gives back exactly what was paid', function () {
        // Gross 10.000×1.19 + 3.333,33×3×1.05 + 1.990×2 = 26.379,99; the customer paid 25.000.
        ['sale' => $sale, 'products' => [$a, $b, $c]] = returnsSale($this, [
            ['price' => 10000, 'quantity' => 1, 'tax' => 19],
            ['price' => 3333.33, 'quantity' => 3, 'tax' => 5],
            ['price' => 1990, 'quantity' => 2, 'tax' => 0],
        ], 25000);

        returnUnits($this, $sale, [$b->id => 1])->assertRedirect();
        $first = refundedOn($sale);
        expect($first)->toBeGreaterThan(0)->toBeLessThan(3333.33 * 1.05);

        returnUnits($this, $sale, [$b->id => 1])->assertRedirect();
        returnUnits($this, $sale, [$b->id => 1, $a->id => 1, $c->id => 2])->assertRedirect();

        expect(refundedOn($sale))->toBe(25000.0)
            ->and($sale->fresh()->status)->toBe('cancelled');
    });

    it('never gives back a peso more than the sale over several partial returns', function () {
        ['sale' => $sale, 'products' => [$p]] = returnsSale($this, [['price' => 333.33, 'quantity' => 3, 'tax' => 19]], 1190);

        foreach ([1, 1, 1] as $units) {
            returnUnits($this, $sale, [$p->id => $units])->assertRedirect();
        }

        expect(refundedOn($sale))->toBe(1190.0);
    });

    it('refuses a return on a credit sale, which would leave the debt untouched', function () {
        ['sale' => $sale, 'products' => [$p]] = returnsSale($this, [['price' => 10000, 'quantity' => 2, 'tax' => 0]], 20000, ['status' => 'credit_pending']);
        $credit = CreditSale::create([
            'sale_id' => $sale->id, 'client_id' => $this->client->id, 'branch_id' => $this->branch->id, 'seller_id' => $this->admin->id,
            'code' => 'CR-TEST-1', 'type' => 'due_date', 'total_amount' => 20000, 'amount_paid' => 0, 'balance' => 20000, 'status' => 'active',
        ]);
        $sale->forceFill(['credit_sale_id' => $credit->id])->save();

        returnUnits($this, $sale, [$p->id => 1])->assertSessionHasErrors('sale');

        expect(SaleReturn::where('sale_id', $sale->id)->exists())->toBeFalse()
            ->and($p->fresh()->stock)->toBe(100);
    });
});

describe('cash close', function () {
    beforeEach(function () {
        $this->session = CashSession::factory()->create([
            'branch_id' => $this->branch->id,
            'opened_by_user_id' => $this->admin->id,
            'status' => 'open',
            'opening_amount' => 100000,
        ]);
    });

    function closeDrawer(object $test, CashSession $session, float $declared): CashSession
    {
        $test->actingAs($test->admin)->post(route('cash-sessions.close', $session), ['closing_amount_declared' => $declared])->assertRedirect();

        return $session->fresh();
    }

    it('expects the opening amount after a cash sale returned in full, not that amount minus the sale', function () {
        ['sale' => $sale, 'products' => [$p]] = returnsSale($this, [['price' => 10000, 'quantity' => 1, 'tax' => 0]], 10000, ['session_id' => $this->session->id]);
        returnUnits($this, $sale, [$p->id => 1])->assertRedirect();

        $closed = closeDrawer($this, $this->session, 100000);

        expect((float) $closed->expected_cash)->toBe(100000.0)
            ->and((float) $closed->total_refunds_cash)->toBe(10000.0)
            ->and((float) $closed->discrepancy)->toBe(0.0);
    });

    it('takes off the refund with its tax after a partial cash return', function () {
        ['sale' => $sale, 'products' => [$diapers]] = returnsSale($this, [['price' => 45000, 'quantity' => 2, 'tax' => 19]], 107100, ['session_id' => $this->session->id]);
        returnUnits($this, $sale, [$diapers->id => 1])->assertRedirect();

        $closed = closeDrawer($this, $this->session, 153550);

        expect((float) $closed->expected_cash)->toBe(153550.0)
            ->and((float) $closed->discrepancy)->toBe(0.0);
    });

    it('takes a later return out of the drawer open that day, not out of the one that sold', function () {
        ['sale' => $sale, 'products' => [$p]] = returnsSale($this, [['price' => 20000, 'quantity' => 1, 'tax' => 0]], 20000, ['session_id' => $this->session->id]);
        $first = closeDrawer($this, $this->session, 120000);

        $today = CashSession::factory()->create(['branch_id' => $this->branch->id, 'opened_by_user_id' => $this->admin->id, 'status' => 'open', 'opening_amount' => 50000]);
        returnUnits($this, $sale, [$p->id => 1])->assertRedirect();

        expect((float) $first->expected_cash)->toBe(120000.0)
            ->and(SaleReturn::where('sale_id', $sale->id)->value('cash_session_id'))->toBe($today->id)
            ->and((float) closeDrawer($this, $today, 30000)->expected_cash)->toBe(30000.0);
    });

    it('shows the refund as its own line in the close form', function () {
        ['sale' => $sale, 'products' => [$p]] = returnsSale($this, [['price' => 10000, 'quantity' => 2, 'tax' => 0]], 20000, ['session_id' => $this->session->id]);
        returnUnits($this, $sale, [$p->id => 1])->assertRedirect();

        $this->actingAs($this->admin)->get(route('cash-sessions.close.form', $this->session))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('cashRefunds', fn ($value) => (float) $value === 10000.0)
                ->where('expectedCash', fn ($value) => (float) $value === 110000.0));
    });
});

describe('Finanzas and Inicio', function () {
    it('counts a sale returned in full as zero in Finanzas, not as minus its total', function () {
        ['sale' => $sale, 'products' => [$p]] = returnsSale($this, [['price' => 10000, 'quantity' => 1, 'tax' => 0, 'cost' => 6000]], 10000);
        returnUnits($this, $sale, [$p->id => 1])->assertRedirect();

        $this->actingAs($this->admin)->get(route('finances.summary'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('revenue', fn ($v) => (float) $v === 10000.0)
                ->where('returnsTotal', fn ($v) => (float) $v === 10000.0)
                ->where('netRevenue', fn ($v) => (float) $v === 0.0)
                ->where('cogs', fn ($v) => (float) $v === 0.0));
    });

    it('takes off a partial return with its tax and its cost', function () {
        ['sale' => $sale, 'products' => [$diapers]] = returnsSale($this, [['price' => 45000, 'quantity' => 2, 'tax' => 19, 'cost' => 30000]], 107100);
        returnUnits($this, $sale, [$diapers->id => 1])->assertRedirect();

        $this->actingAs($this->admin)->get(route('finances.summary'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('netRevenue', fn ($v) => (float) $v === 53550.0)
                ->where('cogs', fn ($v) => (float) $v === 30000.0)
                ->where('incomeEntries', fn ($entries) => collect($entries)->contains(fn ($e) => $e['kind'] === 'refund' && (float) $e['amount'] === -53550.0)));
    });

    it('takes refunds off today\'s income on Inicio, by the payment method of the sale', function () {
        ['sale' => $cash, 'products' => [$p]] = returnsSale($this, [['price' => 10000, 'quantity' => 3, 'tax' => 0]], 30000);
        returnsSale($this, [['price' => 5000, 'quantity' => 1, 'tax' => 0]], 5000, ['payment_method' => 'nequi']);
        returnUnits($this, $cash, [$p->id => 1])->assertRedirect();

        $this->actingAs($this->admin)->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('metrics.total_revenue_today', fn ($v) => (float) $v === 25000.0)
                ->where('paymentBreakdown', fn ($rows) => collect($rows)->firstWhere('method', 'cash')['total'] == 20000
                    && collect($rows)->firstWhere('method', 'nequi')['total'] == 5000));
    });
});

describe('what the screens show', function () {
    it('sends the money given back with each sale of the list and each line of the detail', function () {
        ['sale' => $sale, 'products' => [$a, $b]] = returnsSale($this, [['price' => 9800, 'quantity' => 2, 'tax' => 0], ['price' => 9000, 'quantity' => 2, 'tax' => 0]], 37600);
        returnUnits($this, $sale, [$a->id => 1, $b->id => 1])->assertRedirect();

        $this->actingAs($this->admin)->get(route('sales.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('sales.data', fn ($rows) => (float) collect($rows)->firstWhere('id', $sale->id)['returned_total'] === 18800.0));

        $this->actingAs($this->admin)->get(route('sales.show', $sale))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('sale.saleReturns.0.products', fn ($lines) => collect($lines)->sum(fn ($l) => (float) $l['pivot']['refund_amount']) === 18800.0));
    });

    it('counts what the client really spent: no quotes, no sales cancelled by hand, less refunds', function () {
        ['sale' => $sale, 'products' => [$p]] = returnsSale($this, [['price' => 10000, 'quantity' => 2, 'tax' => 0]], 20000);
        returnsSale($this, [['price' => 7000, 'quantity' => 1, 'tax' => 0]], 7000, ['status' => 'pending']);
        returnsSale($this, [['price' => 3000, 'quantity' => 1, 'tax' => 0]], 3000, ['status' => 'cancelled']);
        returnUnits($this, $sale, [$p->id => 1])->assertRedirect();

        $this->actingAs($this->admin)->get(route('clients.show', $this->client))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('stats.total_spent', fn ($v) => (float) $v === 10000.0)
                ->where('stats.total_sales', 1));
    });
});

describe('the backfill of existing returns', function () {
    it('gives old returns the same value a new return would get, in the order they happened', function () {
        ['sale' => $sale, 'products' => [$p]] = returnsSale($this, [['price' => 333.33, 'quantity' => 3, 'tax' => 19]], 1190);
        $refunds = app(SaleRefunds::class);

        $first = $refunds->refundsFor($sale, [$p->id => 2]);
        $second = $refunds->refundsFor($sale, [$p->id => 1], [$p->id => 2]);

        expect((float) $first[$p->id] + (float) $second[$p->id])->toBe(1190.0);
    });
});
