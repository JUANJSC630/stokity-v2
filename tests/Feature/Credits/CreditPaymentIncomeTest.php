<?php

use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\CashMovement;
use App\Models\CashSession;
use App\Models\Category;
use App\Models\Client;
use App\Models\CreditPayment;
use App\Models\CreditSale;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleProduct;
use App\Models\User;
use Carbon\Carbon;

/**
 * An abono is income on the day it is registered. The credit sale that it pays
 * brings none by itself, so every revenue figure counts abonos and leaves the
 * sale linked to a credit out, never both.
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00'));

    $this->branch = Branch::factory()->create(['status' => true]);
    $this->client = Client::factory()->create();
    $this->seller = vendedorUser($this->branch);
    $this->admin = adminUser($this->branch);

    BusinessSetting::factory()->create(['require_cash_session' => false]);
    PaymentMethod::factory()->create(['code' => 'cash', 'name' => 'Efectivo', 'is_active' => true]);
    PaymentMethod::factory()->create(['code' => 'nequi', 'name' => 'Nequi', 'is_active' => true]);

    $this->product = Product::factory()->create([
        'branch_id' => $this->branch->id,
        'category_id' => Category::factory()->create()->id,
        'sale_price' => 50000,
        'purchase_price' => 30000,
        'stock' => 20,
        'reserved_stock' => 0,
        'tax' => 0,
        'status' => true,
        'type' => 'producto',
    ]);
});

afterEach(function () {
    Carbon::setTestNow();
});

/** A 100.000 credit (2 × 50.000, cost 2 × 30.000) that already has its sale. */
function incomeCredit(string $type = 'due_date'): CreditSale
{
    test()->actingAs(test()->seller)->post(route('credits.store'), [
        'type' => $type,
        'client_id' => test()->client->id,
        'branch_id' => test()->branch->id,
        'due_date' => $type === 'due_date' ? now()->addMonth()->toDateString() : null,
        'items' => [['product_id' => test()->product->id, 'quantity' => 2, 'unit_price' => 50000, 'subtotal' => 100000]],
    ])->assertSessionHasNoErrors();

    return CreditSale::latest('id')->firstOrFail();
}

function incomeAbono(CreditSale $credit, float $amount, string $method = 'cash'): void
{
    test()->actingAs(test()->seller)
        ->post(route('credits.payments.store', $credit), ['amount' => $amount, 'payment_method' => $method])
        ->assertSessionHasNoErrors();
}

function incomeSale(float $total, string $method = 'cash', ?float $cost = null): Sale
{
    $sale = Sale::factory()->create([
        'branch_id' => test()->branch->id,
        'seller_id' => test()->seller->id,
        'status' => 'completed',
        'payment_method' => $method,
        'total' => $total,
        'date' => now(),
    ]);

    SaleProduct::factory()->create([
        'sale_id' => $sale->id,
        'product_id' => test()->product->id,
        'quantity' => 1,
        'price' => $total,
        'purchase_price_snapshot' => $cost ?? 0,
        'subtotal' => $total,
    ]);

    return $sale;
}

function incomeDashboard(): array
{
    return test()->actingAs(test()->admin)->get(route('dashboard'))->viewData('page')['props'];
}

function incomeFinance(): array
{
    return test()->actingAs(test()->admin)->get(route('finances.summary', ['period' => 'this_month']))->viewData('page')['props'];
}

describe('dashboard', function () {
    it('counts an abono as income today and the credit sale as none', function () {
        $credit = incomeCredit();
        incomeSale(20000);

        $props = incomeDashboard();
        expect((float) $props['metrics']['total_revenue_today'])->toBe(20000.0)
            ->and((float) $props['metrics']['credit_payments_today'])->toBe(0.0);

        incomeAbono($credit, 40000);
        incomeAbono($credit, 10000, 'nequi');

        $props = incomeDashboard();
        expect((float) $props['metrics']['total_revenue_today'])->toBe(70000.0)
            ->and((float) $props['metrics']['credit_payments_today'])->toBe(50000.0)
            ->and((float) $props['metrics']['total_revenue_month'])->toBe(70000.0)
            ->and((float) $props['metrics']['credit_payments_month'])->toBe(50000.0);
    });

    it('keeps the sales count and the average ticket to real sales', function () {
        $credit = incomeCredit();
        incomeSale(20000);
        incomeAbono($credit, 50000);

        $metrics = incomeDashboard()['metrics'];

        expect($metrics['total_sales_today'])->toBe(1)
            ->and((float) $metrics['average_sale_today'])->toBe(20000.0);
    });

    it('does not count the credit again when it is completed', function () {
        $credit = incomeCredit();
        incomeAbono($credit, 40000);
        incomeAbono($credit, 60000);

        expect($credit->fresh()->status)->toBe('completed')
            ->and(Sale::where('credit_sale_id', $credit->id)->value('status'))->toBe('completed');

        $props = incomeDashboard();
        expect((float) $props['metrics']['total_revenue_today'])->toBe(100000.0)
            ->and($props['metrics']['total_sales_today'])->toBe(0);
    });

    it('counts a deferred credit only through its abonos too', function () {
        $credit = incomeCredit('layaway');
        incomeAbono($credit, 30000);
        incomeAbono($credit, 70000);

        expect(Sale::where('credit_sale_id', $credit->id)->value('status'))->toBe('completed');
        expect((float) incomeDashboard()['metrics']['total_revenue_today'])->toBe(100000.0);
    });

    it('splits the payment breakdown with abonos and still adds up to the revenue', function () {
        $credit = incomeCredit();
        incomeSale(20000);
        incomeAbono($credit, 40000);
        incomeAbono($credit, 10000, 'nequi');

        $props = incomeDashboard();
        $rows = collect($props['paymentBreakdown']);

        expect($rows->firstWhere('method', 'cash'))->toMatchArray(['group' => 'cash', 'total' => 60000.0])
            ->and($rows->firstWhere('method', 'nequi'))->toMatchArray(['group' => 'transfer', 'total' => 10000.0])
            ->and($rows->sum('total'))->toBe((float) $props['metrics']['total_revenue_today']);
    });

    it('puts abonos on the day they were paid in the chart and out of other days', function () {
        $credit = incomeCredit();
        CreditPayment::create([
            'credit_sale_id' => $credit->id,
            'amount' => 25000,
            'payment_method' => 'cash',
            'registered_by' => $this->seller->id,
            'payment_date' => now()->subDay(),
        ]);
        incomeAbono($credit, 10000);

        $props = incomeDashboard();
        $days = collect($props['dailySales'])->keyBy('date');

        expect($days['2026-10-14']['total_amount'])->toBe(25000.0)
            ->and($days['2026-10-15']['total_amount'])->toBe(10000.0)
            ->and((float) $props['metrics']['total_revenue_today'])->toBe(10000.0)
            ->and((float) $props['metrics']['total_revenue_month'])->toBe(35000.0);
    });

    it('credits the abonos to the branch that granted the credit', function () {
        $credit = incomeCredit();
        incomeSale(20000);
        incomeAbono($credit, 40000);

        $branches = collect(incomeDashboard()['salesByBranch'])->keyBy('id');

        expect((float) $branches[$this->branch->id]->total_amount ?? $branches[$this->branch->id]['total_amount'])->toBe(60000.0);
    });
});

describe('finances', function () {
    it('takes revenue from sales that are not credits plus the abonos of the period', function () {
        $credit = incomeCredit();
        incomeSale(20000, 'cash', 8000);
        incomeAbono($credit, 50000);

        $props = incomeFinance();

        expect((float) $props['revenue'])->toBe(70000.0)
            // 8.000 of the sale + the half of the credit's 60.000 cost that 50.000 of 100.000 pays for
            ->and((float) $props['cogs'])->toBe(38000.0);
    });

    it('recognizes the whole cost once the credit is paid, and revenue only once', function () {
        $credit = incomeCredit();
        incomeAbono($credit, 40000);
        incomeAbono($credit, 60000);

        $props = incomeFinance();

        expect((float) $props['revenue'])->toBe(100000.0)
            ->and((float) $props['cogs'])->toBe(60000.0)
            ->and((float) $props['grossProfit'])->toBe(40000.0);
    });

    it('moves nothing when a credit has no abonos yet', function () {
        incomeCredit();

        $props = incomeFinance();

        expect((float) $props['revenue'])->toBe(0.0)->and((float) $props['cogs'])->toBe(0.0);
    });
});

describe('cash sessions', function () {
    beforeEach(function () {
        $this->session = CashSession::factory()->create([
            'branch_id' => $this->branch->id,
            'opened_by_user_id' => $this->seller->id,
            'status' => 'open',
            'opening_amount' => 100000,
            'opened_at' => now()->subHour(),
        ]);
    });

    it('only moves the drawer for cash abonos', function () {
        $credit = incomeCredit();
        incomeAbono($credit, 40000);
        incomeAbono($credit, 10000, 'nequi');

        expect(CashMovement::where('session_id', $this->session->id)->where('reference_type', 'credit_payment')->pluck('amount')->map(fn ($a) => (float) $a)->all())
            ->toBe([40000.0])
            ->and(CreditPayment::whereNull('cash_movement_id')->pluck('payment_method')->all())->toBe(['nequi']);
    });

    it('expects only the cash of the abonos and still reports every abono of the shift', function () {
        $credit = incomeCredit();
        incomeAbono($credit, 40000);
        incomeAbono($credit, 10000, 'nequi');

        $this->actingAs($this->admin)
            ->get(route('cash-sessions.close.form', $this->session))
            ->assertInertia(fn ($page) => $page
                ->where('expectedCash', 140000) // 100.000 opening + 40.000 cash abono
                ->where('creditPaymentsTotal', 50000)
                ->where('creditPaymentsCount', 2)
                ->where('totalSales', 0)
            );
    });

    it('leaves out the cash-in that older non-cash abonos left in the session', function () {
        $credit = incomeCredit();
        $movement = CashMovement::factory()->create([
            'session_id' => $this->session->id, 'user_id' => $this->seller->id, 'type' => 'cash_in',
            'amount' => 30000, 'concept' => 'Abono crédito', 'reference_type' => 'credit_payment',
        ]);
        $abono = CreditPayment::create([
            'credit_sale_id' => $credit->id, 'amount' => 30000, 'payment_method' => 'nequi',
            'registered_by' => $this->seller->id, 'cash_movement_id' => $movement->id, 'payment_date' => now(),
        ]);
        $movement->update(['reference_id' => $abono->id]);

        $this->actingAs($this->admin)
            ->get(route('cash-sessions.close.form', $this->session))
            ->assertInertia(fn ($page) => $page->where('expectedCash', 100000)->has('movements', 0));

        $this->actingAs($this->seller)
            ->post(route('cash-sessions.close', $this->session), ['closing_amount_declared' => 100000]);

        expect($this->session->fresh())
            ->expected_cash->toEqual(100000)
            ->total_cash_in->toEqual(0)
            ->discrepancy->toEqual(0);
    });

    it('does not put the sale of a credit in the sales of the shift', function () {
        $credit = incomeCredit();
        incomeAbono($credit, 100000);

        expect(Sale::where('credit_sale_id', $credit->id)->value('session_id'))->toBe($this->session->id);

        $this->actingAs($this->admin)
            ->get(route('cash-sessions.close.form', $this->session))
            ->assertInertia(fn ($page) => $page->where('totalSales', 0)->where('salesSummary', []));

        $this->actingAs($this->seller)
            ->post(route('cash-sessions.close', $this->session), ['closing_amount_declared' => 200000]);

        expect($this->session->fresh())
            ->total_sales_other->toEqual(0)
            ->expected_cash->toEqual(200000)
            ->discrepancy->toEqual(0);
    });
});

describe('daily cash balance report', function () {
    it('adds the abonos of the day by payment method and drops the credit sale', function () {
        $credit = incomeCredit();
        incomeSale(20000, 'cash');
        incomeAbono($credit, 40000);
        incomeAbono($credit, 10000, 'nequi');

        $this->actingAs($this->admin)
            ->get(route('reports.cash-balance', ['date' => '2026-10-15']))
            ->assertInertia(function ($page) {
                $page->where('data.0.total_revenue', 70000)
                    ->where('data.0.net_cash', 60000);
            });
    });
});

describe('tenancy', function () {
    it('never counts the abonos of another business', function () {
        $acme = \App\Models\Tenant::create(['name' => 'Acme', 'slug' => 'acme', 'status' => 'active']);
        $other = \App\Models\Tenant::create(['name' => 'Otra', 'slug' => 'otra', 'status' => 'active']);
        $manager = app(\App\Tenancy\TenantManager::class);

        foreach ([[$acme, 30000], [$other, 99000]] as [$tenant, $amount]) {
            $manager->runAs($tenant, function () use ($amount) {
                $branch = Branch::factory()->create();
                $credit = CreditSale::create([
                    'client_id' => Client::factory()->create()->id, 'branch_id' => $branch->id,
                    'seller_id' => adminUser($branch)->id, 'code' => 'CR-'.uniqid(), 'type' => 'due_date',
                    'total_amount' => 200000, 'amount_paid' => $amount, 'balance' => 200000 - $amount, 'status' => 'active',
                ]);
                CreditPayment::create([
                    'credit_sale_id' => $credit->id, 'amount' => $amount, 'payment_method' => 'cash',
                    'registered_by' => $credit->seller_id, 'payment_date' => now(),
                ]);
            });
        }

        $income = app(\App\Services\Credit\CreditPaymentIncome::class);

        expect($manager->runAs($acme, fn () => $income->total(now()->startOfDay(), now()->endOfDay())))->toBe(30000.0)
            ->and($manager->runAs($other, fn () => $income->total(now()->startOfDay(), now()->endOfDay())))->toBe(99000.0);
    });
});

describe('reports', function () {
    function incomeReports(array $query = []): array
    {
        return test()->actingAs(test()->admin)
            ->get(route('reports.index', array_merge(['date_from' => '2026-10-01', 'date_to' => '2026-10-31'], $query)))
            ->viewData('page')['props']['dashboardData'];
    }

    it('adds the abonos to the total income, the branches and the payment methods', function () {
        $credit = incomeCredit();
        incomeSale(20000, 'cash');
        incomeAbono($credit, 40000);
        incomeAbono($credit, 10000, 'nequi');

        $data = incomeReports();
        $methods = collect($data['payment_methods'])->keyBy('payment_method');

        expect($data['sales_summary']['current']['total_amount'])->toBe(70000.0)
            ->and($data['sales_summary']['current']['credit_payments'])->toBe(50000.0)
            ->and($data['sales_summary']['current']['total_sales'])->toBe(1)
            ->and($data['sales_summary']['current']['average_sale'])->toBe(20000.0)
            ->and((float) $methods['cash']->total_amount)->toBe(60000.0)
            ->and((float) $methods['nequi']->total_amount)->toBe(10000.0)
            ->and((float) collect($data['sales_by_branch'])->firstWhere('id', $this->branch->id)->total_amount)->toBe(70000.0)
            ->and($methods->sum('total_amount'))->toBe($data['sales_summary']['current']['total_amount']);
    });

    it('counts a completed credit once', function () {
        $credit = incomeCredit();
        incomeAbono($credit, 100000);

        expect(incomeReports()['sales_summary']['current']['total_amount'])->toBe(100000.0);
    });

    it('compares against the abonos of the previous period', function () {
        $credit = incomeCredit();
        CreditPayment::create([
            'credit_sale_id' => $credit->id, 'amount' => 50000, 'payment_method' => 'cash',
            'registered_by' => $this->seller->id, 'payment_date' => Carbon::parse('2026-09-01 10:00:00'), // the day ReportQueryService::getPreviousPeriod() compares against
        ]);
        incomeAbono($credit, 100000 - 50000);

        $summary = incomeReports(['date_from' => '2026-10-01', 'date_to' => '2026-10-31'])['sales_summary'];

        expect($summary['current']['total_amount'])->toBe(50000.0)
            ->and($summary['previous']['total_amount'])->toBe(50000.0);
    });

    it('stays a view of sales when filtered by status', function () {
        $credit = incomeCredit();
        incomeAbono($credit, 40000);

        $summary = incomeReports(['status' => 'credit_pending'])['sales_summary']['current'];

        expect($summary['credit_payments'])->toBe(0.0)
            ->and($summary['total_amount'])->toBe(100000.0);
    });
});

describe('abonos listing', function () {
    it('lists the abonos of today with the credit, the client, the method and who took them', function () {
        $credit = incomeCredit();
        incomeAbono($credit, 40000);
        incomeAbono($credit, 10000, 'nequi');
        CreditPayment::create([
            'credit_sale_id' => $credit->id, 'amount' => 5000, 'payment_method' => 'cash',
            'registered_by' => $this->seller->id, 'payment_date' => now()->subDay(),
        ]);

        $this->actingAs($this->admin)
            ->get(route('credits.payments.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('credits/payments')
                ->where('summary.total', 50000)
                ->where('summary.count', 2)
                ->has('payments.data', 2)
                ->where('payments.data.0.credit.code', $credit->code)
                ->where('payments.data.0.credit.client', $this->client->name)
                ->where('payments.data.0.registered_by', $this->seller->name)
            );
    });

    it('filters by date range and by payment method', function () {
        $credit = incomeCredit();
        incomeAbono($credit, 40000);
        incomeAbono($credit, 10000, 'nequi');

        $this->actingAs($this->admin)
            ->get(route('credits.payments.index', ['payment_method' => 'nequi']))
            ->assertInertia(fn ($page) => $page->where('summary.total', 10000)->has('payments.data', 1));

        $this->actingAs($this->admin)
            ->get(route('credits.payments.index', ['date_from' => '2026-10-01', 'date_to' => '2026-10-14']))
            ->assertInertia(fn ($page) => $page->where('summary.total', 0)->has('payments.data', 0));
    });

    it('keeps a branch-restricted user to the abonos of their branch', function () {
        $credit = incomeCredit();
        incomeAbono($credit, 40000);

        $elsewhere = vendedorUser(Branch::factory()->create());

        $this->actingAs($elsewhere)
            ->get(route('credits.payments.index'))
            ->assertInertia(fn ($page) => $page->where('summary.count', 0));
    });

    it('is closed to a user without permission to see credits', function () {
        $this->actingAs(User::factory()->create(['role' => 'sin-rol', 'branch_id' => $this->branch->id, 'status' => true]))
            ->get(route('credits.payments.index'))
            ->assertForbidden();
    });
});
