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

describe('every section of the general report against the headline with credit, abonos and a sale returned in full', function () {
    it('reconciles by seller, branch, payment method and period; top products say they count what was sold', function () {
        $returned = consistencySale(10000);
        consistencySale(5000);
        $creditSeller = vendedorUser($this->branch);
        $credit = CreditSale::create([
            'branch_id' => $this->branch->id, 'client_id' => $this->client->id, 'seller_id' => $creditSeller->id,
            'code' => 'CR-1', 'type' => 'due_date', 'total_amount' => 30000, 'balance' => 30000,
        ]);
        consistencySale(30000, ['credit_sale_id' => $credit->id, 'seller_id' => $creditSeller->id]);
        CreditPayment::create([
            'credit_sale_id' => $credit->id, 'amount' => 4000, 'payment_method' => 'cash',
            'registered_by' => $this->admin->id, 'payment_date' => now(),
        ]);
        $this->actingAs($this->admin)->post(route('sales.returns.store', $returned), [
            'products' => [['product_id' => $this->product->id, 'quantity' => 1]], 'reason' => 'Defectuoso',
        ])->assertSessionHasNoErrors();

        $dash = $this->actingAs($this->admin)->get(route('reports.index', $this->query))->assertOk()
            ->viewData('page')['props']['dashboardData'];
        $headline = (float) $dash['sales_summary']['current']['total_amount'];
        $queries = app(ReportQueryService::class);
        $period = $queries->getSalesByPeriod($queries->getFilters(Request::create('/', 'GET', $this->query)), 'day', true);
        $bySeller = collect($dash['sales_by_seller'])->keyBy('id');

        expect($headline)->toBe(19000.0)
            ->and((int) $dash['sales_summary']['current']['total_sales'])->toBe(2)
            ->and((float) collect($dash['sales_by_branch'])->sum('total_amount'))->toBe($headline)
            ->and((float) collect($dash['sales_by_seller'])->sum('total_amount'))->toBe($headline)
            ->and((float) $bySeller[$creditSeller->id]->total_amount)->toBe(4000.0)
            ->and((int) $bySeller[$creditSeller->id]->total_sales)->toBe(0)
            ->and((float) $bySeller[$this->admin->id]->total_amount)->toBe(15000.0)
            ->and((float) collect($dash['payment_methods'])->sum('total_amount'))->toBe($headline)
            ->and((float) $period->sum('completed.total_amount') + 4000.0)->toBe($headline)
            ->and((float) collect($dash['top_products'])->sum('total_amount'))->toBe(45000.0);
    });

    it('lets the branches and sellers reports add up to the same headline', function () {
        $returned = consistencySale(10000);
        consistencySale(5000);
        $creditSeller = vendedorUser($this->branch);
        $credit = CreditSale::create([
            'branch_id' => $this->branch->id, 'client_id' => $this->client->id, 'seller_id' => $creditSeller->id,
            'code' => 'CR-1', 'type' => 'due_date', 'total_amount' => 30000, 'balance' => 30000,
        ]);
        consistencySale(30000, ['credit_sale_id' => $credit->id, 'seller_id' => $creditSeller->id]);
        CreditPayment::create([
            'credit_sale_id' => $credit->id, 'amount' => 4000, 'payment_method' => 'cash',
            'registered_by' => $this->admin->id, 'payment_date' => now(),
        ]);
        $this->actingAs($this->admin)->post(route('sales.returns.store', $returned), [
            'products' => [['product_id' => $this->product->id, 'quantity' => 1]], 'reason' => 'Defectuoso',
        ])->assertSessionHasNoErrors();

        $headline = (float) $this->actingAs($this->admin)->get(route('reports.index', $this->query))->assertOk()
            ->viewData('page')['props']['dashboardData']['sales_summary']['current']['total_amount'];
        $branches = $this->actingAs($this->admin)->get(route('reports.branches', $this->query))->assertOk()->viewData('page')['props']['branchesData'];
        $sellers = $this->actingAs($this->admin)->get(route('reports.sellers', $this->query))->assertOk()->viewData('page')['props']['sellersData'];

        expect($headline)->toBe(19000.0)
            ->and((float) collect($branches['branches_performance'])->sum('total_amount'))->toBe($headline)
            ->and((float) collect($branches['branches_comparison'])->sum('total_amount'))->toBe($headline)
            ->and((float) collect($sellers['sellers_performance'])->sum('total_amount'))->toBe($headline)
            ->and((float) collect($sellers['sellers_by_branch'])->sum('total_amount'))->toBe($headline)
            ->and(collect($sellers['sellers_performance'])->firstWhere('id', $creditSeller->id)['total_amount'])->toBe(4000.0)
            ->and((int) collect($branches['branches_performance'])->sum('total_sales'))->toBe(2);
    });

    it('says in the PDF and CSV that the top products count what was sold, credit sales included', function () {
        consistencySale(10000);
        $this->actingAs($this->admin);
        $csv = $this->get(route('reports.export.excel', $this->query))->assertOk()->streamedContent();

        expect($csv)->toContain('PRODUCTOS MÁS VENDIDOS (lo vendido, incluye ventas a crédito)');
    });
});

describe('status filter in the period table and the headline', function () {
    function returnedAndPlainSales(): void
    {
        $returned = consistencySale(10000);
        consistencySale(5000);

        test()->actingAs(test()->admin)->post(route('sales.returns.store', $returned), [
            'products' => [['product_id' => test()->product->id, 'quantity' => 1]], 'reason' => 'Defectuoso',
        ])->assertSessionHasNoErrors();
    }

    it('folds a sale returned in full into the completed column only for completed and all', function (string $status, int $completed, int $cancelled) {
        returnedAndPlainSales();

        $filters = app(ReportQueryService::class)->getFilters(Request::create('/', 'GET', [...$this->query, 'status' => $status]));
        $rows = app(ReportQueryService::class)->getSalesByPeriod($filters);

        $screen = $this->actingAs($this->admin)->get(route('reports.sales-detail', [...$this->query, 'status' => $status]))->assertOk()
            ->viewData('page')['props']['salesData'];

        expect((int) $rows->sum('completed.total_sales'))->toBe($completed)
            ->and((int) $rows->sum('cancelled.total_sales'))->toBe($cancelled)
            ->and((int) collect($screen)->sum('completed.total_sales'))->toBe($completed)
            ->and((int) collect($screen)->sum('cancelled.total_sales'))->toBe($cancelled);
    })->with([
        'completed' => ['completed', 2, 0],
        'cancelled' => ['cancelled', 1, 1],
        'all' => ['all', 2, 0],
    ]);

    it('labels the headline of the CSV and the PDF with the status it follows and explains the missing conciliation', function (string $status, string $label, bool $reconciles) {
        returnedAndPlainSales();
        $this->actingAs($this->admin);
        $queries = app(ReportQueryService::class);
        $filters = $queries->getFilters(Request::create('/', 'GET', [...$this->query, 'status' => $status]));

        $csv = $this->get(route('reports.export.excel', [...$this->query, 'status' => $status]))->assertOk()->streamedContent();
        $html = app(ReportExportService::class)->generatePdfHtml(
            $filters, $queries->getSalesByPeriod($filters, 'day', true), $queries->summaryTotals($filters), collect(), collect(), collect(), collect(), collect(),
        );

        if ($reconciles) {
            expect($csv)->toContain('"Ventas completadas"')->toContain('Conciliación')->and($html)->toContain('Ventas Completadas');
        } else {
            expect($csv)->toContain("\"Ventas (estado: {$label})\"")->not->toContain('Ventas completadas')->toContain('no hay conciliación')
                ->and($html)->toContain("Ventas (estado: {$label})")->toContain('no hay conciliación');
        }
    })->with([
        'completed' => ['completed', '', true],
        'cancelled' => ['cancelled', 'Canceladas', false],
        'pending' => ['pending', 'Pendientes', false],
        'credit_pending' => ['credit_pending', 'Crédito pendiente', false],
        'all' => ['all', 'Todas', false],
    ]);
});

describe('conciliation line of the general export', function () {
    function conciliationSetup(): CreditSale
    {
        consistencySale(10000);
        $credit = CreditSale::create([
            'branch_id' => test()->branch->id, 'client_id' => test()->client->id, 'seller_id' => test()->admin->id,
            'code' => 'CR-1', 'type' => 'due_date', 'total_amount' => 30000, 'balance' => 30000,
        ]);
        consistencySale(30000, ['credit_sale_id' => $credit->id]);

        return $credit;
    }

    it('adds up at the edges of the day: an abono at 23:59:59 counts, one at 00:00:00 of the next day does not', function () {
        $credit = conciliationSetup();
        foreach (['2026-12-24 23:59:59' => 4000, '2026-12-25 00:00:00' => 900, '2026-12-23 23:59:59' => 700] as $at => $amount) {
            CreditPayment::create([
                'credit_sale_id' => $credit->id, 'amount' => $amount, 'payment_method' => 'cash',
                'registered_by' => $this->admin->id, 'payment_date' => $at,
            ]);
        }

        $csv = $this->actingAs($this->admin)->get(route('reports.export.excel', $this->query))->assertOk()->streamedContent();

        expect($csv)->toContain('"Monto Completadas de la tabla (ventas a crédito aparte)";10000')
            ->and($csv)->toContain('"Más abonos de crédito";4000')
            ->and($csv)->toContain('"Igual al monto total";14000');
    });

    it('does not print the line when the credit sales are in the rows and there are no abonos to add', function (string $filter) {
        conciliationSetup();
        $extra = $filter === 'status' ? ['status' => 'cancelled'] : ['seller_id' => $this->admin->id];

        $csv = $this->actingAs($this->admin)->get(route('reports.export.excel', [...$this->query, ...$extra]))->assertOk()->streamedContent();

        expect($csv)->not->toContain('Conciliación')->and($csv)->not->toContain('Más abonos de crédito');
    })->with(['status', 'seller']);

    it('does not print it in the PDF either when a seller filter is applied', function () {
        conciliationSetup();
        $this->actingAs($this->admin);
        $filters = app(ReportQueryService::class)->getFilters(Request::create('/', 'GET', [...$this->query, 'seller_id' => $this->admin->id]));
        $queries = app(ReportQueryService::class);
        $rows = $queries->getSalesByPeriod($filters, 'day', true);

        $html = app(ReportExportService::class)->generatePdfHtml($filters, $rows, $queries->summaryTotals($filters), collect(), collect(), collect(), collect(), collect());

        expect($html)->not->toContain('Conciliación');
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

    it('treats an empty status like the default one, in the headline and in the rows', function () {
        conciliationSetup();
        CreditPayment::create([
            'credit_sale_id' => CreditSale::firstOrFail()->id, 'amount' => 4000, 'payment_method' => 'cash',
            'registered_by' => $this->admin->id, 'payment_date' => now(),
        ]);

        $screen = $this->actingAs($this->admin)->get(route('reports.index', [...$this->query, 'status' => '']))->assertOk()
            ->viewData('page')['props']['dashboardData']['sales_summary']['current'];
        $csv = $this->actingAs($this->admin)->get(route('reports.export.excel', [...$this->query, 'status' => '']))->streamedContent();

        expect($screen['total_amount'])->toEqual(14000.0)
            ->and($csv)->toContain('"Igual al monto total";14000');
    });

    it('only takes Y-m-d dates', function (string $value) {
        $this->actingAs($this->admin)->from(route('reports.index'))
            ->get(route('reports.index', ['date_from' => $value]))
            ->assertSessionHasErrors('date_from');
    })->with(['next monday', '2026-12-01 15:00', '24/12/2026']);

    it('brings the user back to the report, not to the home page, when there is no referer', function () {
        $this->actingAs($this->admin)
            ->get(route('reports.export.excel', ['date_from' => '2026-12-27', 'date_to' => '2026-12-20']))
            ->assertRedirect(route('reports.index'))
            ->assertSessionHasErrors('date_to');
    });

    it('never trusts the Referer: an arbitrary one still lands on the report', function () {
        $this->actingAs($this->admin)->from('https://evil.example/phish')
            ->get(route('reports.export.excel', ['date_from' => '2026-12-27', 'date_to' => '2026-12-20']))
            ->assertRedirect(route('reports.index'));

        $this->actingAs($this->admin)->from('https://evil.example/phish')
            ->get(route('reports.index', ['date_from' => '2026-12-27', 'date_to' => '2026-12-20']))
            ->assertRedirect(route('reports.index'));
    });

    it('answers a download made with fetch with a 422 and its message instead of a redirect', function () {
        $this->actingAs($this->admin)
            ->get(route('reports.export.excel', ['date_from' => '2026-12-27', 'date_to' => '2026-12-20']), ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => '*/*'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.date_to.0', 'La fecha final no puede ser anterior a la fecha inicial.');
    });

    it('does not validate the dates Finanzas does not use outside the custom period', function () {
        $this->actingAs($this->admin)->get(route('finances.summary', ['period' => 'this_month', 'date_from' => 'bad']))->assertOk();
        $this->actingAs($this->admin)->get(route('finances.summary', ['period' => 'custom', 'date_from' => 'bad']))->assertSessionHasErrors('date_from');
    });

    it('never sends the user back to a download', function () {
        $this->actingAs($this->admin)->from(route('reports.export.excel'))
            ->get(route('reports.index', ['date_from' => '2026-12-27', 'date_to' => '2026-12-20']))
            ->assertRedirect(route('reports.index'));
    });

    it('brings the user back to Finanzas when there is no referer', function () {
        $this->actingAs($this->admin)
            ->get(route('finances.summary', ['period' => 'custom', 'date_from' => '2026-12-27', 'date_to' => '2026-12-20']))
            ->assertRedirect(route('finances.summary'));
    });

    it('accepts a range with only one end', function () {
        $this->actingAs($this->admin)->get(route('reports.index', ['date_to' => '2026-12-24']))->assertOk();
        $this->actingAs($this->admin)->get(route('reports.index', ['date_from' => '2026-12-01']))->assertOk();
    });

    it('accepts a range of a single day', function () {
        $this->actingAs($this->admin)->get(route('reports.index', ['date_from' => '2026-12-24', 'date_to' => '2026-12-24']))->assertOk();
    });
});
