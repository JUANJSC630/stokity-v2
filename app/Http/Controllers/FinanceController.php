<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\CreditPayment;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\ExpenseTemplate;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Services\Credit\CreditPaymentIncome;
use App\Services\SaleRefunds;
use App\Tenancy\TenantManager;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class FinanceController extends Controller
{
    private const INCOME_ENTRIES_LIMIT = 100;

    public function summary(Request $request): Response
    {
        $user = Auth::user();
        // Scopes raw DB::table() queries below, which bypass the BelongsToTenant scope.
        $tenantId = app(TenantManager::class)->id();

        [$dateFrom, $dateTo, $label] = $this->resolvePeriod($request);

        // Default to the user's own branch; ?branch=0 means "all branches" and ?branch=N filters by N,
        // both only for whoever is not restricted to their own
        $branchId = match (true) {
            $user->isRestrictedToOwnBranch() => $user->branch_id,
            (int) $request->input('branch', -1) === 0 => null,       // explicit "all"
            $request->filled('branch') => (int) $request->branch, // specific branch
            default => $user->branch_id,       // default: own branch
        };

        // ── Revenue: ventas del período + abonos de crédito − devoluciones ──
        // A sale counts on its date even if it was later returned in full (it shows as «cancelled»); its
        // refunds come off on the date of each return, with the money actually given back
        // (SaleRefunds), so a sale returned in full adds up to zero instead of being taken off twice.
        // max(0,...) prevents negative netRevenue, but the individual line items may not visually balance.
        // A credit sale brings no revenue by itself: its money arrives through its abonos, counted on the
        // day each one is registered (CreditPaymentIncome), so sales linked to a credit are left out here.
        $from = $dateFrom->startOfDay()->toDateTimeString();
        $to = $dateTo->copy()->endOfDay()->toDateTimeString();
        $creditIncome = app(CreditPaymentIncome::class);

        $refunds = app(SaleRefunds::class);
        $salesQuery = DB::table('sales')
            ->tap(fn ($q) => SaleRefunds::onlyCountedSales($q))
            ->whereNull('credit_sale_id')
            ->whereNull('deleted_at')
            ->whereBetween('date', [$from, $to])
            ->when($tenantId, fn ($q, $tid) => $q->where('sales.tenant_id', $tid))
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId));

        $revenue = (float) $salesQuery->sum('total') + $creditIncome->total($from, $to, $branchId);

        // Devoluciones del período: el dinero devuelto, con impuestos y descuento (SaleRefunds)
        $returnsTotal = $refunds->refundedBetween($from, $to, $branchId, $tenantId);

        $netRevenue = max(0, $revenue - $returnsTotal);

        // ── COGS: costo de lo vendido ────────────────────────────────────────
        // COALESCE: usa snapshot si existe, sino precio de costo actual del producto.
        // El costo de las ventas a crédito entra por la parte que cada abono paga (CreditPaymentIncome::cost).
        // The units returned in the period went back to stock: their cost is no longer a cost of sales.
        $cogs = (float) DB::table('sale_products as sp')
            ->join('sales as s', 'sp.sale_id', '=', 's.id')
            ->join('products as p', 'sp.product_id', '=', 'p.id')
            ->tap(fn ($q) => SaleRefunds::onlyCountedSales($q, 's'))
            ->whereNull('s.credit_sale_id')
            ->whereNull('s.deleted_at')
            ->whereBetween('s.date', [$dateFrom->startOfDay()->toDateTimeString(), $dateTo->copy()->endOfDay()->toDateTimeString()])
            ->when($tenantId, fn ($q, $tid) => $q->where('s.tenant_id', $tid))
            ->when($branchId, fn ($q) => $q->where('s.branch_id', $branchId))
            ->sum(DB::raw('sp.quantity * COALESCE(sp.purchase_price_snapshot, p.purchase_price)'))
            + $creditIncome->cost($from, $to, $branchId)
            - $refunds->returnedCostBetween($from, $to, $branchId, $tenantId);

        $grossProfit = $netRevenue - $cogs;
        $grossMarginPct = $netRevenue > 0 ? round($grossProfit / $netRevenue * 100, 1) : 0;

        // Detectar ventas sin snapshot (datos históricos pre-migración)
        $hasCOGSWarning = DB::table('sale_products as sp')
            ->join('sales as s', 'sp.sale_id', '=', 's.id')
            ->tap(fn ($q) => SaleRefunds::onlyCountedSales($q, 's'))
            ->whereNull('s.credit_sale_id')
            ->whereNull('s.deleted_at')
            ->whereBetween('s.date', [$from, $to])
            ->when($tenantId, fn ($q, $tid) => $q->where('s.tenant_id', $tid))
            ->when($branchId, fn ($q) => $q->where('s.branch_id', $branchId))
            ->whereNull('sp.purchase_price_snapshot')
            ->exists();

        // ── Gastos del período ───────────────────────────────────────────────
        $expensesQuery = Expense::with('category')
            ->whereDate('expense_date', '>=', $dateFrom)
            ->whereDate('expense_date', '<=', $dateTo)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId));

        $totalExpenses = (float) $expensesQuery->clone()->sum('amount');

        $expensesByCategory = $expensesQuery->clone()
            ->select('expense_category_id', DB::raw('SUM(amount) as total'))
            ->groupBy('expense_category_id')
            ->with('category')
            ->get()
            ->map(function ($row) use ($totalExpenses) {
                /** @var Expense&object{total: numeric-string} $row */
                $cat = $row->category;

                return [
                    'category' => $cat?->name ?? 'Sin categoría',
                    'icon' => $cat?->icon,
                    'color' => $cat?->color,
                    'amount' => (float) $row->total,
                    'pct' => $totalExpenses > 0 ? round((float) $row->total / $totalExpenses * 100, 1) : 0,
                ];
            })
            ->sortByDesc(fn ($item) => $item['amount'])
            ->values();

        $netProfit = $grossProfit - $totalExpenses;

        $branches = ! $user->isRestrictedToOwnBranch() ? Branch::where('status', true)->get(['id', 'name']) : collect();

        // ── Gastos del período (lista inline) ────────────────────────────────
        $expensesList = $expensesQuery->clone()
            ->with(['category', 'template'])
            ->orderByDesc('expense_date')
            ->orderByDesc('id')
            ->get();

        // ── Plantillas pendientes del mes actual ─────────────────────────────
        $now = Carbon::now('America/Bogota');
        $pendingTemplates = ExpenseTemplate::with('category')
            ->where('is_active', true)
            ->when($user->isRestrictedToOwnBranch(), fn ($q) => $q->where('branch_id', $user->branch_id))
            ->get()
            ->filter(fn ($t) => ! $t->isRegisteredForMonth($now->year, $now->month))
            ->values();

        $categories = ExpenseCategory::orderBy('name')->get(['id', 'name', 'icon', 'color']);

        // Cartera por cobrar — saldos pendientes de créditos installments/due_date activos
        $receivables = (float) \App\Models\CreditSale::whereIn('type', ['installments', 'due_date'])
            ->whereIn('status', ['active', 'overdue'])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->sum('balance');

        $activeCreditsCount = \App\Models\CreditSale::whereIn('status', ['active', 'overdue'])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->count();

        $incomeEntries = $this->incomeEntries($from, $to, $branchId);

        // The income is always there, so either of the two figures gives the other one away.
        $seesProfit = $user->can('finances.view_cogs') && $user->can('finances.view_profit');

        return Inertia::render('finances/index', [
            'period' => $request->input('period', 'this_month'),
            'dateFrom' => $dateFrom->toDateString(),
            'dateTo' => $dateTo->toDateString(),
            'periodLabel' => $label,
            'selectedBranch' => $branchId,
            'branches' => $branches,

            // P&L
            'revenue' => $revenue,
            'returnsTotal' => $returnsTotal,
            'netRevenue' => $netRevenue,
            'cogs' => $seesProfit ? $cogs : null,
            'grossProfit' => $seesProfit ? $grossProfit : null,
            'grossMarginPct' => $seesProfit ? $grossMarginPct : null,
            'totalExpenses' => $totalExpenses,
            'netProfit' => $seesProfit ? $netProfit : null,
            'hasCOGSWarning' => $seesProfit && $hasCOGSWarning,

            'expensesByCategory' => $expensesByCategory,

            // Inline expense management
            'expenses' => $expensesList,
            'pendingTemplates' => $pendingTemplates,
            'categories' => $categories,
            'currentMonth' => $now->translatedFormat('F Y'),
            'userBranchId' => $user->branch_id,

            // Where the revenue came from: sales not on credit and abonos, newest first
            'incomeEntries' => $incomeEntries['entries'],
            'incomeEntriesCount' => $incomeEntries['count'],
            'paymentMethodNames' => \App\Models\PaymentMethod::query()->pluck('name', 'code'),

            // Cartera por cobrar
            'receivables' => $receivables,
            'activeCreditsCount' => $activeCreditsCount,
        ]);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /**
     * The movements that make up the period's revenue: completed sales that are not on credit and the
     * credit abonos, newest first. Only the latest ones are returned; `count` is how many there are.
     *
     * @return array{entries: list<array<string, mixed>>, count: int}
     */
    private function incomeEntries(string $from, string $to, ?int $branchId): array
    {
        $sales = Sale::query()
            ->tap(fn ($q) => SaleRefunds::onlyCountedSales($q))
            ->whereNull('credit_sale_id')
            ->whereBetween('date', [$from, $to])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId));

        $returns = SaleReturn::query()
            ->whereBetween('created_at', [$from, $to])
            ->whereHas('sale', fn ($q) => $q->whereNull('credit_sale_id')->when($branchId, fn ($q) => $q->where('branch_id', $branchId)));

        $abonos = CreditPayment::query()
            ->whereBetween('payment_date', [$from, $to])
            ->when($branchId, fn ($q) => $q->whereHas('creditSale', fn ($credit) => $credit->where('branch_id', $branchId)));

        $count = $sales->clone()->count() + $abonos->clone()->count() + $returns->clone()->count();

        $entries = $sales->with(['client:id,name', 'seller:id,name'])->latest('date')->limit(self::INCOME_ENTRIES_LIMIT)->get()
            ->map(fn (Sale $sale) => [
                'key' => 'sale-'.$sale->id,
                'kind' => 'sale',
                'date' => $sale->date->toIso8601String(),
                'title' => 'Venta #'.$sale->code,
                'detail' => data_get($sale, 'client.name'),
                'payment_method' => $sale->payment_method,
                'user' => data_get($sale, 'seller.name'),
                'amount' => (float) $sale->total,
                'href' => route('sales.show', $sale->id),
            ])
            ->concat(
                $abonos->with(['creditSale:id,code,client_id', 'creditSale.client:id,name', 'registeredBy:id,name'])->latest('payment_date')->limit(self::INCOME_ENTRIES_LIMIT)->get()
                    ->map(fn (CreditPayment $payment) => [
                        'key' => 'abono-'.$payment->id,
                        'kind' => 'credit_payment',
                        'date' => $payment->payment_date->toIso8601String(),
                        'title' => 'Abono '.data_get($payment, 'creditSale.code'),
                        'detail' => data_get($payment, 'creditSale.client.name'),
                        'payment_method' => $payment->payment_method,
                        'user' => data_get($payment, 'registeredBy.name'),
                        'amount' => (float) $payment->amount,
                        'href' => $payment->creditSale ? route('credits.show', $payment->creditSale->id) : null,
                    ])
            )
            ->concat(
                $returns->with(['sale:id,code,client_id,payment_method', 'sale.client:id,name', 'user:id,name'])
                    ->withSum('lines as refunded', 'refund_amount')
                    ->latest('created_at')->limit(self::INCOME_ENTRIES_LIMIT)->get()
                    ->map(fn (SaleReturn $return) => [
                        'key' => 'return-'.$return->id,
                        'kind' => 'refund',
                        'date' => $return->created_at->toIso8601String(),
                        'title' => 'Devolución de la venta #'.data_get($return, 'sale.code'),
                        'detail' => data_get($return, 'sale.client.name'),
                        'payment_method' => (string) data_get($return, 'sale.payment_method'),
                        'user' => data_get($return, 'user.name'),
                        'amount' => -1 * (float) $return->refunded,
                        'href' => $return->sale ? route('sales.show', $return->sale_id) : null,
                    ])
            )
            ->sortByDesc('date')
            ->take(self::INCOME_ENTRIES_LIMIT)
            ->values()
            ->all();

        return ['entries' => $entries, 'count' => $count];
    }

    /**
     * @return array{0: Carbon, 1: Carbon, 2: string}
     */
    private function resolvePeriod(Request $request): array
    {
        $tz = 'America/Bogota';

        return match ($request->input('period', 'this_month')) {
            'this_week' => [
                Carbon::now($tz)->startOfWeek(),
                Carbon::now($tz)->endOfWeek(),
                'Esta semana',
            ],
            'last_month' => [
                Carbon::now($tz)->subMonthNoOverflow()->startOfMonth(),
                Carbon::now($tz)->subMonthNoOverflow()->endOfMonth(),
                'Mes anterior',
            ],
            'this_year' => [
                Carbon::now($tz)->startOfYear(),
                Carbon::now($tz)->endOfYear(),
                'Este año',
            ],
            'custom' => $this->customRange($request, $tz),
            default => [ // this_month
                Carbon::now($tz)->startOfMonth(),
                Carbon::now($tz)->endOfMonth(),
                'Este mes',
            ],
        };
    }

    /**
     * @return array{0: Carbon, 1: Carbon, 2: string}
     */
    private function customRange(Request $request, string $tz): array
    {
        $from = Carbon::parse($request->input('date_from', now($tz)->startOfMonth()), $tz);
        $to = Carbon::parse($request->input('date_to', now($tz)->endOfMonth()), $tz);

        if ($from->gt($to)) {
            throw ValidationException::withMessages([
                'date_to' => 'La fecha final no puede ser anterior a la fecha inicial.',
            ]);
        }

        return [$from, $to, 'Período personalizado'];
    }
}
