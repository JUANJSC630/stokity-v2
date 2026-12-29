<?php

use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\Category;
use App\Models\Client;
use App\Models\CreditPayment;
use App\Models\CreditSale;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleProduct;
use App\Models\SaleReturn;
use App\Models\SaleReturnProduct;
use App\Services\ReportExportService;
use App\Services\ReportQueryService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * One day of a drugstore with its expected figures worked out by hand: sales in
 * every method, change, abonos, returns in cash and by card, and a sale that was
 * returned in full. Cash balance, exports and comparisons must agree with it.
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-24 15:00:00'));
    Cache::flush();

    BusinessSetting::factory()->create();
    foreach (['cash' => 'Efectivo', 'debit_card' => 'Tarjeta débito', 'nequi' => 'Nequi'] as $code => $name) {
        PaymentMethod::factory()->create(['code' => $code, 'name' => $name]);
    }

    $this->branch = Branch::factory()->create(['status' => true]);
    $this->admin = adminUser($this->branch);
    $this->client = Client::factory()->create();
    $this->product = Product::factory()->create([
        'branch_id' => $this->branch->id,
        'category_id' => Category::factory()->create()->id,
        'stock' => 100,
    ]);
});

afterEach(function () {
    Carbon::setTestNow();
});

function figuresSale(float $total, string $method = 'cash', array $attributes = []): Sale
{
    $sale = Sale::factory()->create([
        'branch_id' => test()->branch->id,
        'seller_id' => test()->admin->id,
        'client_id' => test()->client->id,
        'status' => 'completed',
        'payment_method' => $method,
        'net' => $total,
        'tax' => 0,
        'total' => $total,
        'amount_paid' => $total,
        'change_amount' => 0,
        'date' => now(),
        ...$attributes,
    ]);
    SaleProduct::factory()->create([
        'sale_id' => $sale->id, 'product_id' => test()->product->id, 'quantity' => 10, 'price' => $total / 10, 'subtotal' => $total,
    ]);

    return $sale;
}

function figuresReturn(Sale $sale, float $refund): void
{
    $return = SaleReturn::create(['sale_id' => $sale->id, 'user_id' => test()->admin->id, 'reason' => 'Defectuoso']);
    SaleReturnProduct::create([
        'sale_return_id' => $return->id, 'product_id' => test()->product->id, 'quantity' => 1,
        'effective_price' => $refund, 'refund_amount' => $refund,
    ]);
}

function figuresAbono(float $amount, string $method): void
{
    $credit = CreditSale::create([
        'branch_id' => test()->branch->id, 'client_id' => test()->client->id, 'seller_id' => test()->admin->id,
        'code' => 'CR-'.$method, 'type' => 'due_date', 'total_amount' => 50000, 'balance' => 50000,
    ]);
    CreditPayment::create([
        'credit_sale_id' => $credit->id, 'amount' => $amount, 'payment_method' => $method,
        'registered_by' => test()->admin->id, 'payment_date' => now(),
    ]);
}

function figuresDay(): void
{
    $withChange = figuresSale(10000, 'cash', ['amount_paid' => 20000, 'change_amount' => 10000]);
    figuresSale(7500);
    $card = figuresSale(5000, 'debit_card');
    figuresSale(3000, 'nequi');
    $returnedInFull = figuresSale(2000, 'cash', ['status' => 'cancelled']);
    figuresSale(9999, 'cash', ['status' => 'cancelled']);
    $yesterday = figuresSale(800, 'cash', ['date' => now()->subDay()]);

    figuresAbono(4000, 'cash');
    figuresAbono(1000, 'nequi');

    figuresReturn($withChange, 1500);
    figuresReturn($card, 1000);
    figuresReturn($returnedInFull, 2000);
    figuresReturn($yesterday, 500);
}

function figuresBalance(): array
{
    return test()->actingAs(test()->admin)
        ->get(route('reports.cash-balance', ['date' => '2026-12-24']))
        ->assertOk()
        ->viewData('page')['props']['data'][0];
}

describe('daily cash balance', function () {
    it('takes the change off once and the cash given back on returns', function () {
        figuresDay();

        expect(figuresBalance())
            // 20.000 + 7.500 + 2.000 + 4.000 of an abono
            ->cash_received->toEqual(33500)
            ->cash_change->toEqual(10000)
            // 1.500 + 2.000 of a sale returned in full + 500 of yesterday's sale; the card refund is not cash
            ->cash_refunds->toEqual(4000)
            ->net_cash->toEqual(19500);
    });

    it('takes every refund of the day off the income, as Finanzas does', function () {
        figuresDay();

        expect(figuresBalance())
            ->total_revenue->toEqual(32500)
            ->total_refunds->toEqual(5000)
            ->net_revenue->toEqual(27500)
            ->return_count->toBe(4);

        $finance = $this->actingAs($this->admin)
            ->get(route('finances.summary', ['period' => 'custom', 'date_from' => '2026-12-24', 'date_to' => '2026-12-24']))
            ->viewData('page')['props'];
        expect((float) $finance['netRevenue'])->toBe(27500.0);
    });

    it('gives the figures of the audited day: 392.115,50 less 7.922 returned', function () {
        figuresReturn(figuresSale(392115.5, 'cash', ['amount_paid' => 464804, 'change_amount' => 72688.5]), 7922);

        expect(figuresBalance())->net_cash->toEqual(384193.5);
    });

    it('counts what an old sale without a received amount was worth', function () {
        figuresSale(6000, 'cash', ['amount_paid' => 0]);

        expect(figuresBalance())->cash_received->toEqual(6000)->net_cash->toEqual(6000);
    });

    it('lists a branch whose only movement of the day is a refund', function () {
        figuresReturn(figuresSale(800, 'cash', ['date' => now()->subDay()]), 500);

        expect(figuresBalance())->total_revenue->toEqual(0)->net_cash->toEqual(-500)->return_count->toBe(1);
    });
});

describe('sales totals', function () {
    it('adds up the sold amount in the header of the detail export, a sale returned in full included', function () {
        figuresDay();

        $csv = $this->actingAs($this->admin)
            ->get(route('reports.sales-detail.export.excel', ['date_from' => '2026-12-24', 'date_to' => '2026-12-24']))
            ->streamedContent();

        expect($csv)->toContain('"Ventas completadas";5;"Monto total";27500;Promedio;5500');
    });

    it('gives the general export the figures of the screen: returned sales kept, abonos added', function () {
        figuresDay();
        $query = ['date_from' => '2026-12-24', 'date_to' => '2026-12-24'];

        $screen = $this->actingAs($this->admin)->get(route('reports.index', $query))->assertOk()
            ->viewData('page')['props']['dashboardData']['sales_summary']['current'];
        $csv = $this->actingAs($this->admin)->get(route('reports.export.excel', $query))->streamedContent();

        expect($screen['total_sales'])->toBe(5)
            ->and($screen['total_amount'])->toEqual(32500.0)
            ->and($csv)->toContain('"Ventas completadas";5;"Monto total";32500;Promedio;5500')
            ->and($csv)->toContain('"Abonos de crédito incluidos en el monto total";5000');
    });

    it('adds up the completed sales in the summary of the detail', function () {
        figuresDay();

        $this->actingAs($this->admin)
            ->get(route('reports.sales-detail', ['date_from' => '2026-12-24', 'date_to' => '2026-12-24']))
            ->assertInertia(fn ($page) => $page
                ->where('salesSummary.total_sales', 5)
                ->where('salesSummary.total_amount', 27500)
                ->where('salesSummary.average_sale', 5500));
    });

    it('puts the totals in the PDF summary', function () {
        figuresDay();
        $this->actingAs($this->admin);
        $filters = ['date_from' => '2026-12-24', 'date_to' => '2026-12-24', 'branch_id' => null, 'seller_id' => null, 'category_id' => null, 'status' => 'completed'];
        $rows = app(ReportQueryService::class)->getSalesByPeriod($filters);

        $totals = app(ReportQueryService::class)->completedTotals($rows);
        $html = app(ReportExportService::class)->generatePdfHtml($filters, $rows, $totals, [], [], [], [], []);

        expect($html)->toContain('<strong>5</strong>')->toContain('<strong>$ 27.500,00</strong>');
    });
});

describe('previous period', function () {
    it('is the stretch right before the chosen one', function (string $from, string $to, string $previousFrom, string $previousTo) {
        $previous = app(ReportQueryService::class)->getPreviousPeriod([
            'date_from' => $from, 'date_to' => $to, 'branch_id' => null, 'seller_id' => null, 'category_id' => null, 'status' => 'completed',
        ]);

        expect([$previous['date_from'], $previous['date_to']])->toBe([$previousFrom, $previousTo]);
    })->with([
        'today → yesterday' => ['2026-12-24', '2026-12-24', '2026-12-23', '2026-12-23'],
        'december → november' => ['2026-12-01', '2026-12-31', '2026-11-01', '2026-11-30'],
        'march → february' => ['2026-03-01', '2026-03-31', '2026-02-01', '2026-02-28'],
        'a quarter → the one before' => ['2026-10-01', '2026-12-31', '2026-07-01', '2026-09-30'],
        'a week → the week before' => ['2026-12-14', '2026-12-20', '2026-12-07', '2026-12-13'],
        'across a month' => ['2026-12-28', '2027-01-03', '2026-12-21', '2026-12-27'],
    ]);

    it('compares a day with the day before and says which one it was', function () {
        figuresSale(1000);
        figuresSale(1000);
        figuresSale(1000);
        figuresSale(1000, 'cash', ['date' => now()->subDay()]);
        figuresSale(1000, 'cash', ['date' => now()->subDay()]);

        $this->actingAs($this->admin)
            ->get(route('reports.index', ['date_from' => '2026-12-24', 'date_to' => '2026-12-24']))
            ->assertInertia(fn ($page) => $page
                ->where('dashboardData.sales_summary.previous.total_sales', 2)
                ->where('dashboardData.sales_summary.previous.date_from', '2026-12-23')
                ->where('dashboardData.sales_summary.previous.date_to', '2026-12-23')
                ->where('dashboardData.sales_summary.growth.sales_count', 50));

        $this->actingAs($this->admin)
            ->get(route('reports.sellers', ['date_from' => '2026-12-24', 'date_to' => '2026-12-24']))
            ->assertInertia(fn ($page) => $page
                ->where('sellersData.previous_period.date_from', '2026-12-23')
                ->where('sellersData.sellers_comparison.0.previous_period_sales', 2)
                ->where('sellersData.sellers_comparison.0.growth_percentage', 50));
    });
});

it('says which period each CSV covers', function (string $route) {
    figuresDay();

    $csv = $this->actingAs($this->admin)
        ->get(route($route, ['date_from' => '2026-12-01', 'date_to' => '2026-12-24']))
        ->streamedContent();

    expect($csv)->toContain('"Fecha desde";2026-12-01')->toContain('"Fecha hasta";2026-12-24');
})->with([
    'reports.export.excel', 'reports.sales-detail.export.excel', 'reports.products.export.excel',
    'reports.sellers.export.excel', 'reports.branches.export.excel', 'reports.returns.export.excel',
]);

it('says which period each PDF covers', function (string $report, array $rows) {
    $this->actingAs($this->admin);
    $filters = ['date_from' => '2026-12-01', 'date_to' => '2026-12-24', 'branch_id' => null, 'category_id' => null];

    $html = app(ReportExportService::class)->{"generate{$report}PdfHtml"}($filters, ...$rows);

    expect($html)->toContain('2026-12-01')->toContain('2026-12-24');
})->with([
    'products' => ['Products', [[], [], [], []]],
    'sellers' => ['Sellers', [[], [], []]],
    'branches' => ['Branches', [[], [], []]],
    'returns' => ['Returns', [(object) ['total_returns' => 0, 'unique_sales_returned' => 0, 'total_amount' => 0, 'average_return' => 0], [], [], []]],
]);
