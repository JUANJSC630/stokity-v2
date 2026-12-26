<?php

namespace App\Http\Controllers;

use App\Models\BusinessSetting;
use App\Models\CashSession;
use App\Models\Client;
use App\Models\CreditSale;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Services\Credit\CreditPaymentIncome;
use App\Services\SaleRefunds;
use App\Support\PaymentMethodGroup;
use App\Tenancy\TenantManager;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class DashboardController extends Controller
{
    /**
     * Where to send someone whose role cannot see the dashboard (every login lands on it), in order of preference.
     *
     * @var array<string, string>
     */
    private const HOME_WITHOUT_DASHBOARD = [
        'pos.access' => 'pos.index',
        'sales.view' => 'sales.index',
        'products.view' => 'products.index',
        'clients.view' => 'clients.index',
        'stock_movements.view' => 'stock-movements.index',
        'cash_sessions.view' => 'cash-sessions.index',
        'reports.view' => 'reports.index',
    ];

    /**
     * Current tenant id, used to scope raw DB::table() queries that bypass the
     * BelongsToTenant global scope. Null when no tenant is in context (no-op).
     */
    private function currentTenantId(): ?int
    {
        return app(TenantManager::class)->id();
    }

    /**
     * Display the dashboard with key metrics and statistics. Each block travels only to those whose role may see it:
     * a missing prop is a missing permission, not an empty business.
     */
    public function index(Request $request)
    {
        /** @var User $user */
        $user = $request->user();

        if (! $user->isSuperAdmin() && ! $user->can('dashboard.view')) {
            $request->session()->reflash();

            return redirect()->route($this->homeWithoutDashboard($user));
        }

        $seesRevenue = $user->can('dashboard.revenue.view');
        $seesLowStock = $user->can('dashboard.low_stock.view');
        $currentDate = Carbon::now();
        $startOfMonth = $currentDate->copy()->startOfMonth();
        $endOfMonth = $currentDate->copy()->endOfMonth();

        // Filtros por sucursal si el usuario no es administrador
        $branchFilter = null;
        if ($user->isRestrictedToOwnBranch()) {
            $branchFilter = $user->branch_id;
        }

        // Métricas principales
        $startOfDay = $currentDate->copy()->startOfDay();
        $endOfDay = $currentDate->copy()->endOfDay();

        // Consolidated aggregates: 1 query per period instead of 3
        $todayAgg = $this->getSalesAggregates($startOfDay, $endOfDay, $branchFilter);
        $monthAgg = $this->getSalesAggregates($startOfMonth, $endOfMonth, $branchFilter);

        $metrics = [
            'total_sales_today' => $todayAgg->count,
            'total_sales_month' => $monthAgg->count,
            'total_products' => $this->getTotalProducts($branchFilter),
            ...($seesLowStock ? ['low_stock_products' => $this->getLowStockProducts($branchFilter)] : []),
            'total_clients' => $this->getTotalClients($branchFilter),
            'total_users' => $this->getTotalUsers($branchFilter),
        ];

        return Inertia::render('dashboard', [
            'metrics' => $metrics,
            ...($seesRevenue ? $this->revenueProps($currentDate, $todayAgg, $monthAgg, $metrics, $branchFilter) : []),
            ...($user->can('dashboard.top_products.view')
                ? ['topProducts' => $this->getTopProducts($startOfMonth, $endOfMonth, $branchFilter, 5, $seesRevenue)]
                : []),
            ...($user->can('dashboard.branch_sales.view')
                ? ['salesByBranch' => $user->isRestrictedToOwnBranch() ? [] : $this->getSalesByBranch($startOfMonth, $endOfMonth)]
                : []),
            ...($user->can('sales.view') ? ['recentSales' => $this->getRecentSales($branchFilter, 5)] : []),
            // Productos con bajo stock (sin límite — se muestran todos)
            ...($seesLowStock ? ['lowStockProducts' => $this->getLowStockProductsList($branchFilter)] : []),
            // Ventas pendientes (stock aún no descontado)
            ...($user->can('dashboard.pending_sales.view') ? ['pendingSales' => $this->getPendingSalesList($branchFilter)] : []),
            'userName' => $user->name,
            'cashSession' => $this->getCashSessionState($user),
            'overdueCredits' => $this->getOverdueCredits($user, $branchFilter),
            ...$this->expiryCard($user),
        ]);
    }

    private function homeWithoutDashboard(User $user): string
    {
        foreach (self::HOME_WITHOUT_DASHBOARD as $permission => $route) {
            if ($user->can($permission)) {
                return $route;
            }
        }

        return 'profile.edit';
    }

    /**
     * Everything that tells how much money the business makes: only for "dashboard.revenue.view".
     *
     * @param  array<string, int>  $metrics
     * @return array<string, mixed>
     */
    private function revenueProps(Carbon $currentDate, object $todayAgg, object $monthAgg, array $metrics, ?int $branchFilter): array
    {
        $startOfDay = $currentDate->copy()->startOfDay();
        $endOfDay = $currentDate->copy()->endOfDay();
        $startOfPreviousMonth = $currentDate->copy()->subMonthNoOverflow()->startOfMonth();
        $endOfPreviousMonth = $currentDate->copy()->subMonthNoOverflow()->endOfMonth();

        $prevMonthAgg = $this->getSalesAggregates($startOfPreviousMonth, $endOfPreviousMonth, $branchFilter);

        // The previous month up to the same day of the month, so a month in progress is compared fairly.
        $samePeriodEnd = $startOfPreviousMonth->copy()->addDays($currentDate->day - 1)->endOfDay();
        $prevSamePeriodAgg = $this->getSalesAggregates($startOfPreviousMonth, $samePeriodEnd->min($endOfPreviousMonth), $branchFilter);

        $previousDay = $currentDate->copy()->subDay();
        $prevDayAgg = $this->getSalesAggregates($previousDay->copy()->startOfDay(), $previousDay->copy()->endOfDay(), $branchFilter);

        return [
            'metrics' => [
                ...$metrics,
                'total_revenue_today' => $todayAgg->revenue,
                'total_revenue_month' => $monthAgg->revenue,
                'credit_payments_today' => $todayAgg->credit_payments,
                'credit_payments_month' => $monthAgg->credit_payments,
                'average_sale_today' => $todayAgg->average,
                'average_sale_month' => $monthAgg->average,
            ],
            'growth' => [
                'sales_growth' => $this->calculateGrowth($todayAgg->count, $prevDayAgg->count),
                'revenue_growth' => $this->calculateGrowth($todayAgg->revenue, $prevDayAgg->revenue),
            ],
            // Ventas por día (últimos 7 días)
            'dailySales' => $this->getDailySales(7, $branchFilter),
            'paymentBreakdown' => $this->getPaymentBreakdown($startOfDay, $endOfDay, $branchFilter),
            'previousMonth' => [
                'revenue' => $prevMonthAgg->revenue,
                'revenue_same_period' => $prevSamePeriodAgg->revenue,
            ],
        ];
    }

    /**
     * Today's income split by payment method, with the family each belongs to: completed sales that
     * are not credit sales plus the credit abonos. Uses the same filters as getSalesAggregates(), so
     * the parts always add up to the day's revenue.
     *
     * @return list<array{method: string, group: string, count: int, total: float}>
     */
    private function getPaymentBreakdown($startDate, $endDate, $branchId = null): array
    {
        $refunds = $this->refunds()->refundsBetween($startDate, $endDate, $branchId, $this->currentTenantId())
            ->selectRaw("COALESCE(s.payment_method, '') as payment_method, SUM(srp.refund_amount) as total")
            ->groupBy('s.payment_method')
            ->pluck('total', 'payment_method');

        $rows = DB::table('sales')
            ->whereBetween('date', [$startDate, $endDate])
            ->tap(fn ($q) => SaleRefunds::onlyCountedSales($q))
            ->whereNull('credit_sale_id')
            ->whereNull('deleted_at')
            ->when($this->currentTenantId(), fn ($q, $tid) => $q->where('sales.tenant_id', $tid))
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->selectRaw("COALESCE(payment_method, '') as payment_method, COUNT(CASE WHEN status = 'completed' THEN 1 END) as count, COALESCE(SUM(total), 0) as total")
            ->groupBy('payment_method')
            ->get()
            ->keyBy(fn ($row) => (string) $row->payment_method)
            ->map(fn ($row) => [
                'method' => (string) $row->payment_method,
                'count' => (int) $row->count,
                'total' => (float) $row->total,
            ]);

        // Money given back on returns leaves through the method the sale was paid with.
        foreach ($refunds as $method => $refunded) {
            $sales = $rows->get((string) $method);
            $rows->put((string) $method, [
                'method' => (string) $method,
                'count' => (int) ($sales['count'] ?? 0),
                'total' => (float) ($sales['total'] ?? 0.0) - (float) $refunded,
            ]);
        }

        foreach ($this->creditIncome()->byMethod($startDate, $endDate, $branchId) as $abonos) {
            $method = (string) $abonos->payment_method;
            $sales = $rows->get($method);
            $rows->put($method, [
                'method' => $method,
                'count' => (int) ($sales['count'] ?? 0) + (int) $abonos->count,
                'total' => (float) ($sales['total'] ?? 0.0) + (float) $abonos->total,
            ]);
        }

        return $rows
            ->sortByDesc('total')
            ->map(fn (array $row) => [
                'method' => $row['method'],
                'group' => PaymentMethodGroup::of($row['method']),
                'count' => $row['count'],
                'total' => $row['total'],
            ])
            ->values()
            ->all();
    }

    private function creditIncome(): CreditPaymentIncome
    {
        return app(CreditPaymentIncome::class);
    }

    private function refunds(): SaleRefunds
    {
        return app(SaleRefunds::class);
    }

    /**
     * The user's own open cash session, for those who can sell or look at cash sessions (null for everyone else).
     *
     * @return array{required: bool, open: array{id: int, opened_at: string}|null}|null
     */
    private function getCashSessionState(User $user): ?array
    {
        if (! ($user->can('pos.access') || $user->can('cash_sessions.view'))) {
            return null;
        }

        $session = $user->branch_id ? CashSession::getOpenForUser($user->id, (int) $user->branch_id) : null;

        return [
            'required' => (bool) BusinessSetting::getSettings()->require_cash_session,
            'open' => $session ? ['id' => $session->id, 'opened_at' => $session->opened_at->toIso8601String()] : null,
        ];
    }

    /**
     * Credits that are overdue, counting also the active ones already past their due date (the same rule as the
     * sidebar badge), or null when the credits module is off or the user cannot see credits.
     *
     * @return array{count: int, balance: float}|null
     */
    private function getOverdueCredits(User $user, $branchId = null): ?array
    {
        if (! BusinessSetting::moduleEnabled('credits') || ! $user->can('credits.view')) {
            return null;
        }

        $row = CreditSale::query()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->where(fn ($q) => $q
                ->where('status', CreditSale::STATUS_OVERDUE)
                ->orWhere(fn ($active) => $active
                    ->where('status', CreditSale::STATUS_ACTIVE)
                    ->whereNotNull('due_date')
                    ->where('due_date', '<', now())
                    ->where('balance', '>', 0)))
            ->selectRaw('COUNT(*) as count, COALESCE(SUM(balance), 0) as balance')
            ->first();

        return ['count' => (int) ($row->count ?? 0), 'balance' => (float) ($row->balance ?? 0)];
    }

    /**
     * The "Vencimientos" card (optional "batches" module, option
     * "expiry_alerts"): the prop is only sent when the module is on and the
     * user may see lots, so every other dashboard stays exactly the same.
     *
     * @return array{expiry?: array<string, mixed>}
     */
    private function expiryCard(User $user): array
    {
        if (! app(\App\Services\Batches\ExpiryTrafficLight::class)->enabled() || ! $user->can('batches.view')) {
            // A dashboard left open polls `expiry` by name: answer null so the
            // card disappears, but never add the key to a normal visit.
            return in_array('expiry', explode(',', (string) request()->header('X-Inertia-Partial-Data')), true) ? ['expiry' => null] : [];
        }

        $report = app(\App\Services\Batches\ExpiryReport::class);
        $rows = $report->rows($user);
        $nextReturn = $rows->filter(fn (array $row) => $row['action']['type'] === 'return')->sortBy('return_deadline')->first();

        return ['expiry' => [
            'summary' => $report->summary($rows),
            'next_return' => $nextReturn ? collect($nextReturn)->only(['product', 'batch_number', 'return_deadline'])->all() : null,
        ]];
    }

    /**
     * Get the income of a period: completed sales that are not credit sales (their count and average
     * ticket) plus the credit abonos registered in it, which are income on the day they are paid.
     *
     * @return object{count: int, revenue: float, average: float, credit_payments: float}
     */
    private function getSalesAggregates($startDate, $endDate, $branchId = null): object
    {
        $result = DB::table('sales')
            ->whereBetween('date', [$startDate, $endDate])
            ->tap(fn ($q) => SaleRefunds::onlyCountedSales($q))
            ->whereNull('credit_sale_id')
            ->whereNull('deleted_at')
            ->when($this->currentTenantId(), fn ($q, $tid) => $q->where('sales.tenant_id', $tid))
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->selectRaw("COUNT(CASE WHEN status = 'completed' THEN 1 END) as count, COALESCE(SUM(total), 0) as revenue")
            ->first();

        $count = (int) ($result->count ?? 0);
        // Returns take their money off on the day they happen.
        $salesRevenue = (float) ($result->revenue ?? 0) - $this->refunds()->refundedBetween($startDate, $endDate, $branchId, $this->currentTenantId());
        $creditPayments = $this->creditIncome()->total($startDate, $endDate, $branchId);

        return (object) [
            'count' => $count,
            'revenue' => $salesRevenue + $creditPayments,
            'average' => $count > 0 ? round($salesRevenue / $count, 2) : 0,
            'credit_payments' => $creditPayments,
        ];
    }

    /**
     * Get total products count
     */
    private function getTotalProducts($branchId = null)
    {
        $query = Product::where('status', true);

        if ($branchId) {
            $query->where('branch_id', $branchId);
        }

        return $query->count();
    }

    /**
     * Get low stock products count
     */
    private function getLowStockProducts($branchId = null)
    {
        $query = Product::where('status', true)
            ->where('type', '!=', 'servicio')
            ->whereRaw('stock <= min_stock');

        if ($branchId) {
            $query->where('branch_id', $branchId);
        }

        return $query->count();
    }

    /**
     * Get total clients count
     */
    private function getTotalClients($branchId = null)
    {
        $query = Client::query();

        // Los clientes no están asociados a sucursales específicas
        // y no tienen campo status, así que contamos todos

        return $query->count();
    }

    /**
     * Get total users count
     */
    private function getTotalUsers($branchId = null)
    {
        $query = User::where('status', true);

        if ($branchId) {
            $query->where('branch_id', $branchId);
        }

        return $query->count();
    }

    /**
     * Calculate growth percentage
     */
    private function calculateGrowth($current, $previous)
    {
        if ($previous == 0) {
            return $current > 0 ? 100 : 0;
        }

        return round((($current - $previous) / $previous) * 100, 2);
    }

    /**
     * Get top selling products
     */
    private function getTopProducts($startDate, $endDate, $branchId = null, $limit = 5, bool $withAmounts = true)
    {
        $query = DB::table('sale_products')
            ->join('sales', 'sale_products.sale_id', '=', 'sales.id')
            ->join('products', 'sale_products.product_id', '=', 'products.id')
            ->whereBetween('sales.date', [$startDate, $endDate])
            ->where('sales.status', 'completed')
            ->when($this->currentTenantId(), fn ($q, $tid) => $q
                ->where('sales.tenant_id', $tid)
                ->where('sale_products.tenant_id', $tid)
                ->where('products.tenant_id', $tid))
            ->select(
                'products.id',
                'products.name',
                'products.code',
                'products.image',
                DB::raw('SUM(sale_products.quantity) as total_quantity'),
                DB::raw('SUM(sale_products.subtotal) as total_amount'),
                DB::raw('COUNT(DISTINCT sales.id) as sales_count')
            )
            ->groupBy('products.id', 'products.name', 'products.code', 'products.image')
            ->orderBy('total_quantity', 'desc')
            ->limit($limit);

        if ($branchId) {
            $query->where('sales.branch_id', $branchId);
        }

        return $query->get()->when(! $withAmounts, fn ($rows) => $rows->each(function (object $row): void {
            unset($row->total_amount);
        }));
    }

    /**
     * Get sales by branch
     */
    private function getSalesByBranch($startDate, $endDate)
    {
        $branches = DB::table('sales')
            ->join('branches', 'sales.branch_id', '=', 'branches.id')
            ->whereBetween('sales.date', [$startDate, $endDate])
            ->tap(fn ($q) => SaleRefunds::onlyCountedSales($q))
            ->whereNull('sales.credit_sale_id')
            ->whereNull('sales.deleted_at')
            ->when($this->currentTenantId(), fn ($q, $tid) => $q
                ->where('sales.tenant_id', $tid)
                ->where('branches.tenant_id', $tid))
            ->select(
                'branches.id',
                'branches.name',
                'branches.business_name',
                DB::raw("COUNT(CASE WHEN sales.status = 'completed' THEN 1 END) as total_sales"),
                DB::raw('SUM(sales.total) as total_amount'),
                DB::raw('AVG(sales.total) as average_sale')
            )
            ->groupBy('branches.id', 'branches.name', 'branches.business_name')
            ->get()
            ->keyBy('id');

        // Abonos are income of the branch that granted the credit, even when it sold nothing else.
        foreach ($this->creditIncome()->byBranch($startDate, $endDate) as $branchId => $abonos) {
            $row = $branches->get($branchId) ?? $this->emptyBranchRow($branchId);

            if ($row) {
                $row->total_amount = (float) $row->total_amount + $abonos;
                $branches->put($branchId, $row);
            }
        }

        $refundsByBranch = $this->refunds()->refundsBetween($startDate, $endDate, null, $this->currentTenantId())
            ->selectRaw('s.branch_id, SUM(srp.refund_amount) as total')
            ->groupBy('s.branch_id')
            ->pluck('total', 'branch_id');
        foreach ($refundsByBranch as $branchId => $refunded) {
            if ($row = $branches->get($branchId)) {
                $row->total_amount = (float) $row->total_amount - (float) $refunded;
            }
        }

        return $branches->sortByDesc('total_amount')->values();
    }

    private function emptyBranchRow(int $branchId): ?object
    {
        $branch = DB::table('branches')
            ->where('id', $branchId)
            ->when($this->currentTenantId(), fn ($q, $tid) => $q->where('tenant_id', $tid))
            ->first(['id', 'name', 'business_name']);

        return $branch ? (object) [
            'id' => $branch->id,
            'name' => $branch->name,
            'business_name' => $branch->business_name,
            'total_sales' => 0,
            'total_amount' => 0.0,
            'average_sale' => null,
        ] : null;
    }

    /**
     * Get recent sales
     */
    private function getRecentSales($branchId = null, $limit = 5)
    {
        $query = Sale::with(['branch', 'client', 'seller'])
            ->addSelect(['returned_total' => SaleRefunds::returnedTotalSubquery()])
            ->whereIn('status', ['completed', 'credit_pending'])
            ->whereNull('wholesale_sale_id')
            ->orderBy('date', 'desc')
            ->orderBy('id', 'desc')
            ->limit($limit);

        if ($branchId) {
            $query->where('branch_id', $branchId);
        }

        return $query->get();
    }

    /**
     * Get low stock products list
     */
    private function getLowStockProductsList($branchId = null)
    {
        $query = Product::with(['category', 'branch'])
            ->where('status', true)
            ->where('type', '!=', 'servicio')
            ->whereRaw('stock <= min_stock')
            ->orderByRaw('stock = 0 DESC')   // sin stock primero
            ->orderBy('stock', 'asc');

        if ($branchId) {
            $query->where('branch_id', $branchId);
        }

        return $query->get();
    }

    /**
     * Get pending sales list with their products (capped at 20, with total count).
     * Ordered DESC to match the POS pending-sales panel ordering.
     *
     * @return array{total: int, items: array<mixed>}
     */
    private function getPendingSalesList($branchId = null): array
    {
        $base = Sale::where('status', 'pending')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId));

        $total = $base->count();

        $items = $base->clone()
            ->with(['seller:id,name', 'branch:id,name', 'saleProducts.product:id,name'])
            ->orderBy('created_at', 'desc')
            ->limit(20)
            ->get()
            ->map(fn ($sale) => [
                'id' => $sale->id,
                'code' => $sale->code,
                'total' => $sale->total,
                'seller' => $sale->seller ? ['name' => $sale->seller->name] : null,
                'branch' => $sale->branch ? ['name' => $sale->branch->name] : null,
                'products' => $sale->saleProducts->map(fn ($sp) => [
                    'product_id' => $sp->product_id,
                    'name' => $sp->product->name ?? 'Producto eliminado',
                    'quantity' => $sp->quantity,
                ]),
            ]);

        return ['total' => $total, 'items' => $items->all()];
    }

    /**
     * Get daily sales for chart
     */
    private function getDailySales($days, $branchId = null)
    {
        $startDate = Carbon::now()->subDays($days - 1)->startOfDay();
        $endDate = Carbon::now()->endOfDay();

        // Obtener las ventas por día
        $salesQuery = DB::table('sales')
            ->whereBetween('date', [$startDate, $endDate])
            ->tap(fn ($q) => SaleRefunds::onlyCountedSales($q))
            ->whereNull('credit_sale_id')
            ->whereNull('deleted_at')
            ->when($this->currentTenantId(), fn ($q, $tid) => $q->where('sales.tenant_id', $tid))
            ->select(
                DB::raw('DATE(date) as date'),
                DB::raw("COUNT(CASE WHEN status = 'completed' THEN 1 END) as total_sales"),
                DB::raw('SUM(total) as total_amount')
            )
            ->groupBy(DB::raw('DATE(date)'))
            ->orderBy('date', 'asc');

        if ($branchId) {
            $salesQuery->where('branch_id', $branchId);
        }

        $salesData = $salesQuery->get()->keyBy('date');
        $abonosByDay = $this->creditIncome()->byDay($startDate, $endDate, $branchId);
        $refundsByDay = $this->refunds()->refundsBetween($startDate, $endDate, $branchId, $this->currentTenantId())
            ->selectRaw('DATE(sr.created_at) as day, SUM(srp.refund_amount) as total')
            ->groupBy(DB::raw('DATE(sr.created_at)'))
            ->pluck('total', 'day');

        // Generar todos los días del período
        $allDays = collect();
        $currentDate = $startDate->copy();

        while ($currentDate <= $endDate) {
            $dateKey = $currentDate->format('Y-m-d');
            $dayData = $salesData->get($dateKey);

            $allDays->push([
                'date' => $dateKey,
                'total_sales' => $dayData ? (int) $dayData->total_sales : 0,
                'total_amount' => ($dayData ? (float) $dayData->total_amount : 0) + $abonosByDay->get($dateKey, 0.0) - (float) $refundsByDay->get($dateKey, 0.0),
            ]);

            $currentDate->addDay();
        }

        return $allDays;
    }
}
