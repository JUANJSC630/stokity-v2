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
use App\Services\ReportExportService;
use App\Services\ReportQueryService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-24 15:00:00'));
    Cache::flush();

    BusinessSetting::factory()->create(['require_cash_session' => false]);
    PaymentMethod::factory()->create(['code' => 'cash', 'name' => 'Efectivo', 'is_active' => true]);
    $this->branch = Branch::factory()->create(['status' => true]);
    $this->admin = adminUser($this->branch);
    $this->client = Client::factory()->create();
    $this->product = Product::factory()->create([
        'branch_id' => $this->branch->id, 'category_id' => Category::factory()->create()->id,
        'sale_price' => 10000, 'purchase_price' => 50, 'stock' => 100, 'tax' => 0, 'status' => true, 'type' => 'producto',
    ]);
    $this->query = ['date_from' => '2026-12-24', 'date_to' => '2026-12-24'];
});

afterEach(function () {
    Carbon::setTestNow();
});

function consistencySale(float $total, array $attributes = []): Sale
{
    $sale = Sale::factory()->create([
        'branch_id' => test()->branch->id, 'seller_id' => test()->admin->id, 'client_id' => test()->client->id,
        'status' => 'completed', 'payment_method' => 'cash', 'net' => $total, 'tax' => 0, 'total' => $total,
        'amount_paid' => $total, 'change_amount' => 0, 'date' => now(), ...$attributes,
    ]);
    SaleProduct::factory()->create(['sale_id' => $sale->id, 'product_id' => test()->product->id, 'quantity' => 1, 'price' => $total, 'subtotal' => $total]);

    return $sale;
}

describe('report figures agree with each other', function () {
    it('counts the same sales on screen and in the csv summary when a credit sale is in the day', function () {
        consistencySale(10000);
        $credit = CreditSale::create([
            'branch_id' => $this->branch->id, 'client_id' => $this->client->id, 'seller_id' => $this->admin->id,
            'code' => 'CR-1', 'type' => 'due_date', 'total_amount' => 30000, 'balance' => 30000,
        ]);
        consistencySale(30000, ['credit_sale_id' => $credit->id]);
        CreditPayment::create([
            'credit_sale_id' => $credit->id, 'amount' => 4000, 'payment_method' => 'cash',
            'registered_by' => $this->admin->id, 'payment_date' => now(),
        ]);

        $screen = $this->actingAs($this->admin)->get(route('reports.index', $this->query))->assertOk()
            ->viewData('page')['props']['dashboardData']['sales_summary']['current'];
        $csv = $this->actingAs($this->admin)->get(route('reports.export.excel', $this->query))->assertOk()->streamedContent();

        preg_match('/"Ventas completadas";(\d+);"Monto total";([\d.]+)/', $csv, $m);

        expect([$screen['total_sales'], (float) $screen['total_amount']])
            ->toBe([(int) ($m[1] ?? -1), (float) ($m[2] ?? -1)]);
    });

    it('lets Reports income minus returns equal Finanzas net revenue when a sale was returned in full', function () {
        $sale = consistencySale(10000);
        consistencySale(5000);

        $this->actingAs($this->admin)->post(route('sales.returns.store', $sale), [
            'products' => [['product_id' => $this->product->id, 'quantity' => 1]], 'reason' => 'Defectuoso',
        ])->assertSessionHasNoErrors();
        Cache::flush();

        $dash = $this->actingAs($this->admin)->get(route('reports.index', $this->query))->assertOk()
            ->viewData('page')['props']['dashboardData'];
        $finances = $this->actingAs($this->admin)->get(route('finances.summary', ['period' => 'custom', 'date_from' => '2026-12-24', 'date_to' => '2026-12-24']))
            ->assertOk()->original->getData()['page']['props'];

        $reportsNet = (float) $dash['sales_summary']['current']['total_amount'] - (float) $dash['returns_summary']->total_amount;

        expect($reportsNet)->toBe((float) $finances['netRevenue']);
    });

    it('shows the same figures in the PDF summary as on the screen', function () {
        consistencySale(10000);
        $credit = CreditSale::create([
            'branch_id' => $this->branch->id, 'client_id' => $this->client->id, 'seller_id' => $this->admin->id,
            'code' => 'CR-1', 'type' => 'due_date', 'total_amount' => 30000, 'balance' => 30000,
        ]);
        consistencySale(30000, ['credit_sale_id' => $credit->id]);
        CreditPayment::create([
            'credit_sale_id' => $credit->id, 'amount' => 4000, 'payment_method' => 'cash',
            'registered_by' => $this->admin->id, 'payment_date' => now(),
        ]);
        $this->actingAs($this->admin);

        $request = Request::create('/', 'GET', $this->query);
        $queries = app(ReportQueryService::class);
        $totals = $queries->summaryTotals($queries->getFilters($request));

        expect($totals['total_sales'])->toBe(1)
            ->and($totals['total_amount'])->toBe(14000.0)
            ->and($totals['credit_payments'])->toBe(4000.0);

        $html = app(ReportExportService::class)->generatePdfHtml($queries->getFilters($request), collect(), $totals, collect(), collect(), collect(), collect(), collect());
        expect($html)->toContain('14.000,00')->and($html)->toContain('Abonos de crédito incluidos');
    });

    it('keeps a sale returned in full as income of its day and takes the refund off separately', function () {
        $sale = consistencySale(10000);

        $this->actingAs($this->admin)->post(route('sales.returns.store', $sale), [
            'products' => [['product_id' => $this->product->id, 'quantity' => 1]], 'reason' => 'Defectuoso',
        ])->assertSessionHasNoErrors();

        $dash = $this->actingAs($this->admin)->get(route('reports.index', $this->query))->assertOk()
            ->viewData('page')['props']['dashboardData'];

        expect((float) $dash['sales_summary']['current']['total_amount'])->toBe(10000.0)
            ->and((float) $dash['returns_summary']->total_amount)->toBe(10000.0);
    });
});

describe('sections of the screen add up to the headline', function () {
    it('counts a sale returned in full in every section', function () {
        $returned = consistencySale(10000);
        consistencySale(5000);

        $this->actingAs($this->admin)->post(route('sales.returns.store', $returned), [
            'products' => [['product_id' => $this->product->id, 'quantity' => 1]], 'reason' => 'Defectuoso',
        ])->assertSessionHasNoErrors();

        $dash = $this->actingAs($this->admin)->get(route('reports.index', $this->query))->assertOk()
            ->viewData('page')['props']['dashboardData'];
        $headline = (float) $dash['sales_summary']['current']['total_amount'];

        $period = app(ReportQueryService::class)->getSalesByPeriod(
            app(ReportQueryService::class)->getFilters(Request::create('/', 'GET', $this->query)),
        );

        expect($headline)->toBe(15000.0)
            ->and((float) collect($dash['sales_by_branch'])->sum('total_amount'))->toBe($headline)
            ->and((float) collect($dash['sales_by_seller'])->sum('total_amount'))->toBe($headline)
            ->and((float) collect($dash['payment_methods'])->sum('total_amount'))->toBe($headline)
            ->and((float) collect($dash['top_products'])->sum('total_amount'))->toBe($headline)
            ->and((float) $period->sum('completed.total_amount'))->toBe($headline)
            ->and((int) $period->sum('completed.total_sales'))->toBe(2);
    });

    it('lets the rows of the exported table plus the abonos explain the headline', function () {
        consistencySale(10000);
        $credit = CreditSale::create([
            'branch_id' => $this->branch->id, 'client_id' => $this->client->id, 'seller_id' => $this->admin->id,
            'code' => 'CR-1', 'type' => 'due_date', 'total_amount' => 30000, 'balance' => 30000,
        ]);
        consistencySale(30000, ['credit_sale_id' => $credit->id]);
        CreditPayment::create([
            'credit_sale_id' => $credit->id, 'amount' => 4000, 'payment_method' => 'cash',
            'registered_by' => $this->admin->id, 'payment_date' => now(),
        ]);

        $csv = $this->actingAs($this->admin)->get(route('reports.export.excel', $this->query))->assertOk()->streamedContent();
        preg_match('/"Ventas completadas";(\d+);"Monto total";([\d.]+)/', $csv, $head);
        $rows = collect(explode("\n", $csv))->first(fn ($line) => str_starts_with($line, '2026-12-24;'));
        $cells = str_getcsv($rows, ';');

        expect((int) $head[1])->toBe((int) $cells[1])
            ->and((float) $cells[2] + 4000.0)->toBe((float) $head[2])
            ->and($csv)->toContain('"Igual al monto total";14000');
    });
});

describe('inverted date range', function () {
    it('rejects an inverted range in Reports with a message', function () {
        $this->actingAs($this->admin)
            ->from(route('reports.index'))
            ->get(route('reports.index', ['date_from' => '2026-12-27', 'date_to' => '2026-12-20']))
            ->assertRedirect(route('reports.index'))
            ->assertSessionHasErrors('date_to');
    });

    it('rejects an inverted range in Finanzas with a message', function () {
        $this->actingAs($this->admin)
            ->from(route('finances.summary'))
            ->get(route('finances.summary', ['period' => 'custom', 'date_from' => '2026-12-27', 'date_to' => '2026-12-20']))
            ->assertRedirect(route('finances.summary'))
            ->assertSessionHasErrors('date_to');
    });

    it('rejects a date that is not a date instead of failing with a server error', function () {
        $this->actingAs($this->admin)->from(route('finances.summary'))
            ->get(route('finances.summary', ['period' => 'custom', 'date_from' => 'no-es-fecha']))
            ->assertRedirect(route('finances.summary'))
            ->assertSessionHasErrors('date_from');
    });

    it('accepts a range with only one end', function () {
        $this->actingAs($this->admin)->get(route('reports.index', ['date_to' => '2026-12-24']))->assertOk();
        $this->actingAs($this->admin)->get(route('reports.index', ['date_from' => '2026-12-01']))->assertOk();
    });

    it('accepts a range of a single day', function () {
        $this->actingAs($this->admin)->get(route('reports.index', ['date_from' => '2026-12-24', 'date_to' => '2026-12-24']))->assertOk();
    });
});
