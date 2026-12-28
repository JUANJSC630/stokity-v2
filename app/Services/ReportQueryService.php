<?php

namespace App\Services;

use App\Models\Product;
use App\Models\SaleReturn;
use App\Services\Credit\CreditPaymentIncome;
use App\Tenancy\TenantManager;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ReportQueryService
{
    private const CACHE_TTL = 900; // 15 minutes

    /** @var array<int|string, int> */
    private static array $scheduledBumps = [];

    /** The version read for the tenant of this request, so each cached figure of a page does not ask the cache again. */
    private ?string $versionOfRequest = null;

    private ?string $versionMemoStamp = null;

    private static int $bumps = 0;

    /**
     * Current tenant id, used to scope raw DB::table() queries (which bypass the
     * BelongsToTenant global scope) and to namespace the report caches per tenant.
     */
    private function tenantId(): ?int
    {
        return app(TenantManager::class)->id();
    }

    /**
     * Per-tenant cache key. Always injects the current tenant id so report caches
     * can never be served across tenants, regardless of the filters passed in.
     */
    private function cacheKey(string $name, array $filters): string
    {
        $tenant = $this->tenantId();

        return 'report_'.($tenant ?? 'none').'_v'.$this->versionForThisRequest($tenant)."_{$name}_".md5(serialize($filters));
    }

    /**
     * Read once per request (and per bump), not once per cached figure of the page.
     */
    private function versionForThisRequest(int|string|null $tenant): string
    {
        $stamp = spl_object_id(request()).':'.self::$bumps.':'.($tenant ?? 'none');

        if ($this->versionMemoStamp !== $stamp || $this->versionOfRequest === null) {
            $this->versionOfRequest = self::cacheVersion($tenant);
            $this->versionMemoStamp = $stamp;
        }

        return $this->versionOfRequest;
    }

    /**
     * The version a tenant's report caches were built under. Bumping it (see bumpCacheVersion) leaves every
     * cached figure of that tenant behind at once, so a sale, return or abono shows in the next report.
     */
    public static function cacheVersion(int|string|null $tenantId): string
    {
        return (string) Cache::get(self::versionKey($tenantId), '0');
    }

    public static function bumpCacheVersion(int|string|null $tenantId): void
    {
        Cache::forever(self::versionKey($tenantId), (string) Str::uuid());
        self::$bumps++;
    }

    /**
     * Bumps the version once the running transaction commits, however many models of the tenant were saved in it.
     */
    public static function bumpCacheVersionAfterCommit(int|string|null $tenantId): void
    {
        $key = $tenantId ?? 'none';

        if (isset(self::$scheduledBumps[$key])) {
            return;
        }

        self::$scheduledBumps[$key] = DB::transactionLevel();

        DB::afterCommit(static function () use ($tenantId, $key): void {
            unset(self::$scheduledBumps[$key]);
            self::bumpCacheVersion($tenantId);
        });
    }

    /**
     * A rolled back transaction drops the bumps scheduled at a deeper level than the one left, so those can be
     * scheduled again; the bumps of the transactions still open stay.
     */
    public static function forgetScheduledBumps(int $openLevel = -1): void
    {
        self::$scheduledBumps = array_filter(self::$scheduledBumps, static fn (int $level): bool => $level <= $openLevel);
    }

    private static function versionKey(int|string|null $tenantId): string
    {
        return 'report_version_'.($tenantId ?? 'none');
    }

    /**
     * Build the standard filters array from a request.
     *
     * @return array{date_from: ?string, date_to: ?string, branch_id: mixed, seller_id: mixed, category_id: mixed, status: string, tenant_id: int|null}
     */
    public function getFilters(Request $request): array
    {
        $user = Auth::user();

        $filters = [
            'date_from' => $request->get('date_from'),
            'date_to' => $request->get('date_to'),
            'branch_id' => $request->get('branch_id'),
            'seller_id' => $request->get('seller_id'),
            'category_id' => $request->get('category_id'),
            'status' => $request->get('status', 'completed'),
            // Included so every md5(serialize($filters)) cache key is per-tenant.
            'tenant_id' => $this->tenantId(),
        ];

        // Non-admin users are locked to their own branch
        if ($user->isRestrictedToOwnBranch() && $user->branch_id) {
            $filters['branch_id'] = $user->branch_id;
        }

        // Default to current month when no dates specified (Bogota timezone — matches FinanceController)
        if (! $filters['date_from'] && ! $filters['date_to']) {
            $now = now('America/Bogota');
            $filters['date_from'] = $now->copy()->startOfMonth()->format('Y-m-d');
            $filters['date_to'] = $now->copy()->endOfMonth()->format('Y-m-d');
        }

        return $filters;
    }

    /**
     * Sales summary with current/previous period comparison.
     */
    public function getSalesSummary(array $filters): array
    {
        $cacheKey = $this->cacheKey('sales_summary', $filters);

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($filters) {
            $query = DB::table('sales')->whereNull('sales.deleted_at');
            $this->applyDbFilters($query, $filters);
            $this->leaveCreditSalesOut($query, $filters);

            $summary = $query->select([
                DB::raw('COUNT(*) as total_sales'),
                DB::raw('SUM(total) as total_amount'),
                DB::raw('SUM(net) as net_amount'),
                DB::raw('SUM(tax) as tax_amount'),
                DB::raw('AVG(total) as average_sale'),
                DB::raw('SUM(amount_paid) as total_paid'),
            ])->first();

            $previousPeriod = $this->getPreviousPeriod($filters);
            $previousQuery = DB::table('sales')->whereNull('sales.deleted_at');
            $this->applyDbFilters($previousQuery, $previousPeriod);
            $this->leaveCreditSalesOut($previousQuery, $previousPeriod);

            $previousSummary = $previousQuery->select([
                DB::raw('COUNT(*) as total_sales'),
                DB::raw('SUM(total) as total_amount'),
            ])->first();

            // Abonos are income on the day they are paid; they join the totals, not the sales count or ticket.
            $abonos = $this->creditIncomeTotal($filters);
            $previousAbonos = $this->creditIncomeTotal($previousPeriod);
            $totalAmount = (float) ($summary->total_amount ?? 0) + $abonos;
            $previousAmount = (float) ($previousSummary->total_amount ?? 0) + $previousAbonos;

            return [
                'current' => [
                    'total_sales' => (int) ($summary->total_sales ?? 0),
                    'total_amount' => $totalAmount,
                    'net_amount' => (float) ($summary->net_amount ?? 0) + $abonos,
                    'tax_amount' => (float) ($summary->tax_amount ?? 0),
                    'average_sale' => (float) ($summary->average_sale ?? 0),
                    'total_paid' => (float) ($summary->total_paid ?? 0) + $abonos,
                    'credit_payments' => $abonos,
                ],
                'previous' => [
                    'total_sales' => (int) ($previousSummary->total_sales ?? 0),
                    'total_amount' => $previousAmount,
                    'date_from' => $previousPeriod['date_from'],
                    'date_to' => $previousPeriod['date_to'],
                ],
                'growth' => [
                    'sales_count' => $this->calculateGrowth($summary->total_sales ?? 0, $previousSummary->total_sales ?? 0),
                    'total_amount' => $this->calculateGrowth($totalAmount, $previousAmount),
                ],
            ];
        });
    }

    /**
     * Top-selling products.
     *
     * @return \Illuminate\Support\Collection<int, \stdClass>
     */
    public function getTopProducts(array $filters, int $limit = 10): \Illuminate\Support\Collection
    {
        $cacheKey = $this->cacheKey('top_products', $filters).'_'.$limit;

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($filters, $limit) {
            $results = DB::table('sales')
                ->join('sale_products', 'sales.id', '=', 'sale_products.sale_id')
                ->join('products', 'sale_products.product_id', '=', 'products.id')
                ->tap(fn ($q) => SaleRefunds::onlyCountedSales($q))
                ->whereNull('sales.deleted_at')
                ->when($this->tenantId(), fn ($q, $tid) => $q
                    ->where('sales.tenant_id', $tid)
                    ->where('sale_products.tenant_id', $tid)
                    ->where('products.tenant_id', $tid))
                ->when($filters['date_from'], fn ($q, $d) => $q->whereDate('sales.date', '>=', $d))
                ->when($filters['date_to'], fn ($q, $d) => $q->whereDate('sales.date', '<=', $d))
                ->when($filters['branch_id'], fn ($q, $b) => $q->where('sales.branch_id', $b))
                ->select([
                    'products.id',
                    'products.name',
                    'products.code',
                    DB::raw('SUM(sale_products.quantity) as total_quantity'),
                    DB::raw('COALESCE(SUM(sale_products.subtotal), 0) as total_amount'),
                    DB::raw('COUNT(DISTINCT sales.id) as sales_count'),
                ])
                ->groupBy('products.id', 'products.name', 'products.code')
                ->orderBy('total_quantity', 'desc')
                ->limit($limit)
                ->get();

            return $results->map(function ($item) {
                $item->id = (int) $item->id;
                $item->total_quantity = (int) $item->total_quantity;
                $item->total_amount = (float) $item->total_amount;
                $item->sales_count = (int) $item->sales_count;

                return $item;
            });
        });
    }

    /**
     * Sales grouped by branch.
     */
    public function getSalesByBranch(array $filters): \Illuminate\Support\Collection
    {
        $cacheKey = $this->cacheKey('sales_by_branch', $filters);

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($filters) {
            $query = DB::table('sales')->whereNull('sales.deleted_at');
            $this->applyDbFilters($query, $filters);
            $this->leaveCreditSalesOut($query, $filters);

            $branches = $query->join('branches', 'sales.branch_id', '=', 'branches.id')
                ->when($this->tenantId(), fn ($q, $tid) => $q->where('branches.tenant_id', $tid))
                ->select([
                    'branches.id',
                    'branches.name',
                    'branches.business_name',
                    DB::raw('COUNT(*) as total_sales'),
                    DB::raw('SUM(sales.total) as total_amount'),
                    DB::raw('AVG(sales.total) as average_sale'),
                ])
                ->groupBy('branches.id', 'branches.name', 'branches.business_name')
                ->get()
                ->keyBy('id');

            if ($this->countsCreditIncome($filters)) {
                // Abonos are income of the branch that granted the credit, even when it sold nothing else.
                $abonosByBranch = app(CreditPaymentIncome::class)->byBranch(...$this->creditIncomeRange($filters))
                    ->when($filters['branch_id'] ?? null, fn ($byBranch, $only) => $byBranch->only([(int) $only]));

                foreach ($abonosByBranch as $branchId => $abonos) {
                    $row = $branches->get($branchId) ?? $this->emptyBranchRow($branchId);

                    if ($row) {
                        $row->total_amount = (float) $row->total_amount + $abonos;
                        $branches->put($branchId, $row);
                    }
                }
            }

            return $branches->sortByDesc('total_amount')->values();
        });
    }

    /**
     * Sales grouped by seller.
     */
    public function getSalesBySeller(array $filters): \Illuminate\Support\Collection
    {
        $cacheKey = $this->cacheKey('sales_by_seller', $filters);

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($filters) {
            $query = DB::table('sales')->whereNull('sales.deleted_at');
            $this->applyDbFilters($query, $filters);
            $this->leaveCreditSalesOut($query, $filters);

            $sellers = $query->join('users', 'sales.seller_id', '=', 'users.id')
                ->when($this->tenantId(), fn ($q, $tid) => $q->where('users.tenant_id', $tid))
                ->select([
                    'users.id',
                    'users.name',
                    'users.email',
                    DB::raw('COUNT(*) as total_sales'),
                    DB::raw('SUM(sales.total) as total_amount'),
                    DB::raw('AVG(sales.total) as average_sale'),
                ])
                ->groupBy('users.id', 'users.name', 'users.email')
                ->get()
                ->keyBy('id');

            return $this->withSellerAbonos($sellers, $filters)->take(10)->values();
        });
    }

    /**
     * Returns summary (totals).
     */
    public function getReturnsSummary(array $filters): object
    {
        $cacheKey = $this->cacheKey('returns_summary', $filters);

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($filters) {
            $query = SaleReturn::query()
                ->whereHas('sale', function ($q) use ($filters) {
                    $q->whereNull('deleted_at');
                    if ($filters['branch_id']) {
                        $q->where('branch_id', $filters['branch_id']);
                    }
                });

            if ($filters['date_from']) {
                $query->whereDate('sale_returns.created_at', '>=', $filters['date_from']);
            }
            if ($filters['date_to']) {
                $query->whereDate('sale_returns.created_at', '<=', $filters['date_to']);
            }

            $summary = $query->select([
                DB::raw('COUNT(*) as total_returns'),
                DB::raw('COUNT(DISTINCT sale_id) as unique_sales_returned'),
            ])->first();

            // Amounts query
            $amountsQuery = SaleReturn::query()
                ->whereHas('sale', function ($q) use ($filters) {
                    $q->whereNull('deleted_at');
                    if ($filters['branch_id']) {
                        $q->where('branch_id', $filters['branch_id']);
                    }
                });

            if ($filters['date_from']) {
                $amountsQuery->whereDate('sale_returns.created_at', '>=', $filters['date_from']);
            }
            if ($filters['date_to']) {
                $amountsQuery->whereDate('sale_returns.created_at', '<=', $filters['date_to']);
            }

            $amounts = $amountsQuery
                ->join('sale_return_products', 'sale_returns.id', '=', 'sale_return_products.sale_return_id')
                ->join('sale_products as sp', function ($join) {
                    $join->on('sp.sale_id', '=', 'sale_returns.sale_id')
                        ->on('sp.product_id', '=', 'sale_return_products.product_id');
                })
                ->select([
                    DB::raw('SUM(sale_return_products.refund_amount) as total_amount'),
                    DB::raw('AVG(sale_return_products.refund_amount) as average_return'),
                ])->first();

            return (object) [
                'total_returns' => $summary->total_returns ?? 0,
                'unique_sales_returned' => $summary->unique_sales_returned ?? 0,
                'total_amount' => $amounts->total_amount ?? 0,
                'average_return' => $amounts->average_return ?? 0,
            ];
        });
    }

    /**
     * Sales grouped by time period (day/week/month/year). A sale returned in full counts as completed, as in the
     * summary, unless the status filter asks for another status (cancelled, pending, credit_pending), where it
     * keeps its own; with $leaveCreditSalesOut the sales of a credit are left out too (their abonos are the income),
     * which is how the general report's rows add up to its headline.
     */
    public function getSalesByPeriod(array $filters, string $groupBy = 'day', bool $leaveCreditSalesOut = false): \Illuminate\Support\Collection
    {
        $cacheKey = $this->cacheKey('sales_by_period', $filters).'_'.$groupBy.($leaveCreditSalesOut ? '_nocredit' : '');

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($filters, $groupBy, $leaveCreditSalesOut): \Illuminate\Support\Collection {
            $query = DB::table('sales')
                ->whereNull('sales.deleted_at');

            if ($tid = $this->tenantId()) {
                $query->where('sales.tenant_id', $tid);
            }
            if ($filters['date_from']) {
                $query->whereDate('sales.date', '>=', $filters['date_from']);
            }
            if ($filters['date_to']) {
                $query->whereDate('sales.date', '<=', $filters['date_to']);
            }
            if ($filters['branch_id']) {
                $query->where('sales.branch_id', $filters['branch_id']);
            }
            if ($filters['seller_id']) {
                $query->where('sales.seller_id', $filters['seller_id']);
            }
            if ($filters['category_id']) {
                $query->whereExists(function ($sub) use ($filters) {
                    $sub->select(DB::raw(1))
                        ->from('sale_products')
                        ->join('products', 'sale_products.product_id', '=', 'products.id')
                        ->whereColumn('sale_products.sale_id', 'sales.id')
                        ->where('products.category_id', $filters['category_id']);
                });
            }

            $query->whereIn('sales.status', ['completed', 'cancelled', 'credit_pending']);

            $foldsReturned = in_array($filters['status'] ?: 'completed', ['completed', 'all'], true);
            $bucket = $foldsReturned
                ? "CASE WHEN sales.status = 'cancelled' AND EXISTS (SELECT 1 FROM sale_returns WHERE sale_returns.sale_id = sales.id) THEN 'completed' ELSE sales.status END"
                : 'sales.status';

            if ($leaveCreditSalesOut && $this->countsCreditIncome($filters)) {
                $query->whereRaw("NOT (sales.credit_sale_id IS NOT NULL AND {$bucket} = 'completed')");
            }

            $dateFormat = $this->getDateFormat($groupBy);

            return $query->select([
                DB::raw("DATE_FORMAT(sales.date, '{$dateFormat}') as period"),
                DB::raw("{$bucket} as bucket"),
                DB::raw('COUNT(*) as total_sales'),
                DB::raw('COALESCE(SUM(sales.total), 0) as total_amount'),
                DB::raw('COALESCE(SUM(sales.net), 0) as net_amount'),
                DB::raw('COALESCE(SUM(sales.tax), 0) as tax_amount'),
                DB::raw('COALESCE(AVG(sales.total), 0) as average_sale'),
            ])
                ->groupBy('period', 'bucket')
                ->orderBy('period')
                ->orderBy('bucket')
                ->get()
                ->groupBy('period')
                ->map(function ($periodGroup) {
                    $result = [
                        'period' => $periodGroup->first()->period,
                        'completed' => [
                            'total_sales' => 0, 'total_amount' => 0,
                            'net_amount' => 0, 'tax_amount' => 0, 'average_sale' => 0,
                        ],
                        'cancelled' => [
                            'total_sales' => 0, 'total_amount' => 0,
                            'net_amount' => 0, 'tax_amount' => 0, 'average_sale' => 0,
                        ],
                        'pending' => [
                            'total_sales' => 0, 'total_amount' => 0,
                            'net_amount' => 0, 'tax_amount' => 0, 'average_sale' => 0,
                        ],
                        'credit_pending' => [
                            'total_sales' => 0, 'total_amount' => 0,
                            'net_amount' => 0, 'tax_amount' => 0, 'average_sale' => 0,
                        ],
                    ];

                    foreach ($periodGroup as $item) {
                        $status = $item->bucket;
                        $result[$status] = [
                            'total_sales' => (int) $item->total_sales,
                            'total_amount' => (float) $item->total_amount,
                            'net_amount' => (float) $item->net_amount,
                            'tax_amount' => (float) $item->tax_amount,
                            'average_sale' => (float) $item->average_sale,
                        ];
                    }

                    return $result;
                })
                ->values();
        });
    }

    /**
     * Totals of the completed sales across the periods of getSalesByPeriod(), whose
     * figures are nested by status.
     *
     * @param  \Illuminate\Support\Collection<int, array<string, mixed>>  $salesData
     * @return array{total_sales: int, total_amount: float, average_sale: float}
     */
    public function completedTotals(\Illuminate\Support\Collection $salesData): array
    {
        $totalSales = (int) $salesData->sum('completed.total_sales');
        $totalAmount = (float) $salesData->sum('completed.total_amount');

        return [
            'total_sales' => $totalSales,
            'total_amount' => $totalAmount,
            'average_sale' => $totalSales > 0 ? $totalAmount / $totalSales : 0.0,
        ];
    }

    /**
     * The headline figures of the general report, taken from the very summary the screen shows (credit
     * sales left out, their abonos added as income) so the screen, the CSV and the PDF never disagree.
     *
     * @param  array<string, mixed>  $filters
     * @return array{total_sales: int, total_amount: float, average_sale: float, credit_payments: float}
     */
    public function summaryTotals(array $filters): array
    {
        $current = $this->getSalesSummary($filters)['current'];

        return [
            'total_sales' => $current['total_sales'],
            'total_amount' => $current['total_amount'],
            'average_sale' => $current['average_sale'],
            'credit_payments' => $current['credit_payments'],
        ];
    }

    /**
     * Products grouped by category with sales aggregates.
     */
    public function getProductsByCategory(array $filters): \Illuminate\Support\Collection
    {
        $cacheKey = $this->cacheKey('products_by_category', $filters);

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($filters) {
            $results = DB::table('sales')
                ->join('sale_products', 'sales.id', '=', 'sale_products.sale_id')
                ->join('products', 'sale_products.product_id', '=', 'products.id')
                ->join('categories', 'products.category_id', '=', 'categories.id')
                ->tap(fn ($q) => SaleRefunds::onlyCountedSales($q))
                ->whereNull('sales.deleted_at')
                ->when($this->tenantId(), fn ($q, $tid) => $q
                    ->where('sales.tenant_id', $tid)
                    ->where('sale_products.tenant_id', $tid)
                    ->where('products.tenant_id', $tid)
                    ->where('categories.tenant_id', $tid))
                ->when($filters['date_from'], fn ($q, $d) => $q->whereDate('sales.date', '>=', $d))
                ->when($filters['date_to'], fn ($q, $d) => $q->whereDate('sales.date', '<=', $d))
                ->when($filters['branch_id'], fn ($q, $b) => $q->where('sales.branch_id', $b))
                ->select([
                    'categories.id',
                    'categories.name',
                    DB::raw('SUM(sale_products.quantity) as total_quantity'),
                    DB::raw('SUM(sale_products.subtotal) as total_amount'),
                    DB::raw('COUNT(DISTINCT products.id) as unique_products'),
                ])
                ->groupBy('categories.id', 'categories.name')
                ->orderBy('total_amount', 'desc')
                ->get();

            return $results->map(fn ($item) => [
                'id' => (int) $item->id,
                'name' => $item->name,
                'total_quantity' => (int) $item->total_quantity,
                'total_amount' => (float) $item->total_amount,
                'unique_products' => (int) $item->unique_products,
            ]);
        });
    }

    /**
     * Products with stock at or below min_stock.
     */
    public function getLowStockProducts(array $filters = []): \Illuminate\Support\Collection
    {
        $cacheKey = $this->cacheKey('low_stock_products', $filters);

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($filters) {
            $query = Product::where('stock', '<=', DB::raw('min_stock'))
                ->where('status', true)
                ->where('type', '!=', 'servicio');

            if (! empty($filters['branch_id'])) {
                $query->whereHas('stockMovements', function ($q) use ($filters) {
                    $q->where('branch_id', (int) $filters['branch_id']);
                });
            }

            return $query->select(['id', 'name', 'code', 'stock', 'min_stock'])
                ->orderBy('stock')
                ->limit(20)
                ->get();
        });
    }

    /**
     * Products performance (sales vs stock).
     */
    public function getProductsPerformance(array $filters): \Illuminate\Support\Collection
    {
        $cacheKey = $this->cacheKey('products_performance', $filters);

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($filters) {
            $results = DB::table('products')
                ->leftJoin('sale_products', 'products.id', '=', 'sale_products.product_id')
                ->leftJoin('sales', 'sale_products.sale_id', '=', 'sales.id')
                ->where('products.status', true)
                ->when($this->tenantId(), fn ($q, $tid) => $q->where('products.tenant_id', $tid))
                ->when($filters['date_from'], fn ($q, $d) => $q->whereDate('sales.date', '>=', $d))
                ->when($filters['date_to'], fn ($q, $d) => $q->whereDate('sales.date', '<=', $d))
                ->select([
                    'products.id',
                    'products.name',
                    'products.code',
                    'products.stock',
                    'products.sale_price',
                    DB::raw('COALESCE(SUM(sale_products.quantity), 0) as sold_quantity'),
                    DB::raw('COALESCE(SUM(sale_products.subtotal), 0) as sold_amount'),
                    DB::raw('(products.stock + COALESCE(SUM(sale_products.quantity), 0)) as total_quantity'),
                ])
                ->groupBy('products.id', 'products.name', 'products.code', 'products.stock', 'products.sale_price')
                ->orderBy('sold_amount', 'desc')
                ->limit(50)
                ->get();

            return $results->map(fn ($item) => [
                'id' => (int) $item->id,
                'name' => $item->name,
                'code' => $item->code,
                'stock' => (int) $item->stock,
                'sale_price' => (float) $item->sale_price,
                'sold_quantity' => (int) $item->sold_quantity,
                'sold_amount' => (float) $item->sold_amount,
                'total_quantity' => (int) $item->total_quantity,
            ]);
        });
    }

    /**
     * Sellers performance aggregates.
     */
    public function getSellersPerformance(array $filters): \Illuminate\Support\Collection
    {
        $cacheKey = $this->cacheKey('sellers_performance', $filters);

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($filters): \Illuminate\Support\Collection {
            $query = DB::table('sales')
                ->whereNull('sales.deleted_at');
            $this->applyDbFilters($query, $filters);
            $this->leaveCreditSalesOut($query, $filters);

            $sellers = $query->join('users', 'sales.seller_id', '=', 'users.id')
                ->when($this->tenantId(), fn ($q, $tid) => $q->where('users.tenant_id', $tid))
                ->select([
                    'users.id',
                    'users.name',
                    'users.email',
                    DB::raw('COUNT(*) as total_sales'),
                    DB::raw('CAST(SUM(sales.total) AS DECIMAL(15,2)) as total_amount'),
                    DB::raw('CAST(AVG(sales.total) AS DECIMAL(15,2)) as average_sale'),
                    DB::raw('MIN(sales.date) as first_sale'),
                    DB::raw('MAX(sales.date) as last_sale'),
                ])
                ->groupBy('users.id', 'users.name', 'users.email')
                ->get()
                ->keyBy('id');

            return $this->withSellerAbonos($sellers, $filters, ['first_sale' => null, 'last_sale' => null])
                ->map(fn ($item) => [
                    'id' => $item->id,
                    'name' => $item->name,
                    'email' => $item->email,
                    'total_sales' => (int) $item->total_sales,
                    'total_amount' => (float) $item->total_amount,
                    'average_sale' => (float) $item->average_sale,
                    'first_sale' => $item->first_sale,
                    'last_sale' => $item->last_sale,
                ])
                ->values();
        });
    }

    /**
     * Sellers comparison: current vs previous period.
     */
    public function getSellersComparison(array $filters): \Illuminate\Support\Collection
    {
        $cacheKey = $this->cacheKey('sellers_comparison', $filters);

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($filters) {
            $currentPeriod = $this->getSellersPerformance($filters);
            $previousFilters = $this->getPreviousPeriod($filters);
            $previousPeriod = $this->getSellersPerformance($previousFilters);

            $result = [];

            foreach ($currentPeriod as $current) {
                $previous = collect($previousPeriod)->where('id', $current['id'])->first();
                $previousSales = $previous ? $previous['total_sales'] : 0;
                $currentSales = $current['total_sales'];

                $result[] = [
                    'id' => $current['id'],
                    'name' => $current['name'],
                    'current_period_sales' => $currentSales,
                    'previous_period_sales' => $previousSales,
                    'growth_percentage' => $this->calculateGrowth($currentSales, $previousSales),
                ];
            }

            return collect($result);
        });
    }

    /**
     * Sellers grouped by branch.
     */
    public function getSellersByBranch(array $filters): \Illuminate\Support\Collection
    {
        $cacheKey = $this->cacheKey('sellers_by_branch', $filters);

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($filters) {
            $query = DB::table('sales')->whereNull('sales.deleted_at');
            $this->applyDbFilters($query, $filters);
            $this->leaveCreditSalesOut($query, $filters);

            $rows = $query->join('users', 'sales.seller_id', '=', 'users.id')
                ->when($this->tenantId(), fn ($q, $tid) => $q->where('users.tenant_id', $tid))
                ->join('branches', 'sales.branch_id', '=', 'branches.id')
                ->when($this->tenantId(), fn ($q, $tid) => $q->where('branches.tenant_id', $tid))
                ->select([
                    'users.id',
                    'users.name',
                    'users.email',
                    'branches.id as branch_id',
                    'branches.name as branch_name',
                    DB::raw('COUNT(*) as total_sales'),
                    DB::raw('SUM(sales.total) as total_amount'),
                ])
                ->groupBy('users.id', 'users.name', 'users.email', 'branches.id', 'branches.name')
                ->get()
                ->keyBy(fn ($row) => $row->id.'-'.$row->branch_id);

            if ($this->countsCreditIncome($filters)) {
                // The abonos of a credit go to the seller who granted it, in the branch where it was granted.
                foreach (app(CreditPaymentIncome::class)->bySellerAndBranch(...$this->creditIncomeRange($filters, $filters['branch_id'] ?? null)) as $abonos) {
                    $key = $abonos->seller_id.'-'.$abonos->branch_id;
                    $row = $rows->get($key);

                    if ($row === null) {
                        $user = DB::table('users')->where('id', $abonos->seller_id)
                            ->when($this->tenantId(), fn ($q, $tid) => $q->where('tenant_id', $tid))->first(['id', 'name', 'email']);
                        $branch = $this->emptyBranchRow($abonos->branch_id);

                        if ($user === null || $branch === null) {
                            continue;
                        }

                        $row = (object) [
                            'id' => (int) $user->id, 'name' => $user->name, 'email' => $user->email,
                            'branch_id' => $abonos->branch_id, 'branch_name' => $branch->name, 'total_sales' => 0, 'total_amount' => 0.0,
                        ];
                    }

                    $row->total_amount = (float) $row->total_amount + $abonos->total;
                    $rows->put($key, $row);
                }
            }

            return $rows->sortBy([['branch_name', 'asc'], ['total_amount', 'desc']])->values();
        });
    }

    /**
     * Branches performance aggregates.
     */
    public function getBranchesPerformance(array $filters): \Illuminate\Support\Collection
    {
        $cacheKey = $this->cacheKey('branches_performance', $filters);

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($filters) {
            $query = DB::table('sales')->whereNull('sales.deleted_at');
            $this->applyDbFilters($query, $filters);
            $this->leaveCreditSalesOut($query, $filters);

            $branches = $query->join('branches', 'sales.branch_id', '=', 'branches.id')
                ->when($this->tenantId(), fn ($q, $tid) => $q->where('branches.tenant_id', $tid))
                ->select([
                    'branches.id',
                    'branches.name',
                    'branches.business_name',
                    'branches.address',
                    DB::raw('COUNT(*) as total_sales'),
                    DB::raw('SUM(sales.total) as total_amount'),
                    DB::raw('AVG(sales.total) as average_sale'),
                    DB::raw('COUNT(DISTINCT sales.seller_id) as active_sellers'),
                ])
                ->groupBy('branches.id', 'branches.name', 'branches.business_name', 'branches.address')
                ->get()
                ->keyBy('id');

            return $this->withBranchAbonos($branches, $filters, ['address' => null, 'active_sellers' => 0]);
        });
    }

    /**
     * Branches comparison (sales count, totals, active days).
     */
    public function getBranchesComparison(array $filters): \Illuminate\Support\Collection
    {
        $cacheKey = $this->cacheKey('branches_comparison', $filters);

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($filters) {
            $query = DB::table('sales')->whereNull('sales.deleted_at');
            $this->applyDbFilters($query, $filters);
            $this->leaveCreditSalesOut($query, $filters);

            $branches = $query->join('branches', 'sales.branch_id', '=', 'branches.id')
                ->when($this->tenantId(), fn ($q, $tid) => $q->where('branches.tenant_id', $tid))
                ->select([
                    'branches.id',
                    'branches.name',
                    DB::raw('COUNT(*) as sales_count'),
                    DB::raw('SUM(sales.total) as total_amount'),
                    DB::raw('AVG(sales.total) as average_sale'),
                    DB::raw('COUNT(DISTINCT DATE(sales.date)) as active_days'),
                ])
                ->groupBy('branches.id', 'branches.name')
                ->get()
                ->keyBy('id');

            return $this->withBranchAbonos($branches, $filters, ['sales_count' => 0, 'active_days' => 0]);
        });
    }

    /**
     * Branches by region (placeholder).
     */
    public function getBranchesByRegion(array $filters): \Illuminate\Support\Collection
    {
        return collect();
    }

    /**
     * Returns grouped by product.
     */
    public function getReturnsByProduct(array $filters): \Illuminate\Support\Collection
    {
        $cacheKey = $this->cacheKey('returns_by_product', $filters);

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($filters) {
            $query = SaleReturn::query()
                ->whereHas('sale', function ($q) use ($filters) {
                    $q->whereNull('deleted_at');
                    if ($filters['branch_id']) {
                        $q->where('branch_id', $filters['branch_id']);
                    }
                });

            if ($filters['date_from']) {
                $query->whereDate('sale_returns.created_at', '>=', $filters['date_from']);
            }
            if ($filters['date_to']) {
                $query->whereDate('sale_returns.created_at', '<=', $filters['date_to']);
            }

            return $query->join('sale_return_products', 'sale_returns.id', '=', 'sale_return_products.sale_return_id')
                ->join('products', 'sale_return_products.product_id', '=', 'products.id')
                ->join('sale_products as sp', function ($join) {
                    $join->on('sp.sale_id', '=', 'sale_returns.sale_id')
                        ->on('sp.product_id', '=', 'sale_return_products.product_id');
                })
                ->select([
                    'products.id',
                    'products.name',
                    'products.code',
                    DB::raw('SUM(sale_return_products.quantity) as returned_quantity'),
                    DB::raw('COUNT(DISTINCT sale_returns.id) as return_count'),
                    DB::raw('SUM(sale_return_products.refund_amount) as total_amount'),
                ])
                ->groupBy('products.id', 'products.name', 'products.code')
                ->orderBy('returned_quantity', 'desc')
                ->limit(20)
                ->get();
        });
    }

    /**
     * Returns grouped by reason.
     */
    public function getReturnsByReason(array $filters): \Illuminate\Support\Collection
    {
        $cacheKey = $this->cacheKey('returns_by_reason', $filters);

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($filters) {
            $query = SaleReturn::query()
                ->whereHas('sale', function ($q) use ($filters) {
                    $q->whereNull('deleted_at');
                    if ($filters['branch_id']) {
                        $q->where('branch_id', $filters['branch_id']);
                    }
                });

            if ($filters['date_from']) {
                $query->whereDate('sale_returns.created_at', '>=', $filters['date_from']);
            }
            if ($filters['date_to']) {
                $query->whereDate('sale_returns.created_at', '<=', $filters['date_to']);
            }

            return $query->join('sale_return_products', 'sale_returns.id', '=', 'sale_return_products.sale_return_id')
                ->join('sale_products as sp', function ($join) {
                    $join->on('sp.sale_id', '=', 'sale_returns.sale_id')
                        ->on('sp.product_id', '=', 'sale_return_products.product_id');
                })
                ->select([
                    DB::raw('COALESCE(sale_returns.reason, "Sin motivo") as reason'),
                    DB::raw('COUNT(DISTINCT sale_returns.id) as return_count'),
                    DB::raw('SUM(sale_return_products.refund_amount) as total_amount'),
                ])
                ->groupBy('reason')
                ->orderBy('return_count', 'desc')
                ->get();
        });
    }

    /**
     * Returns trend over time (daily).
     */
    public function getReturnsTrend(array $filters): \Illuminate\Support\Collection
    {
        $cacheKey = $this->cacheKey('returns_trend', $filters);

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($filters) {
            $query = SaleReturn::query()
                ->whereHas('sale', function ($q) use ($filters) {
                    $q->whereNull('deleted_at');
                    if ($filters['branch_id']) {
                        $q->where('branch_id', $filters['branch_id']);
                    }
                });

            if ($filters['date_from']) {
                $query->whereDate('sale_returns.created_at', '>=', $filters['date_from']);
            }
            if ($filters['date_to']) {
                $query->whereDate('sale_returns.created_at', '<=', $filters['date_to']);
            }

            return $query->join('sale_return_products', 'sale_returns.id', '=', 'sale_return_products.sale_return_id')
                ->join('sale_products as sp', function ($join) {
                    $join->on('sp.sale_id', '=', 'sale_returns.sale_id')
                        ->on('sp.product_id', '=', 'sale_return_products.product_id');
                })
                ->select([
                    DB::raw('DATE(sale_returns.created_at) as date'),
                    DB::raw('COUNT(DISTINCT sale_returns.id) as return_count'),
                    DB::raw('SUM(sale_return_products.refund_amount) as return_amount'),
                ])
                ->groupBy('date')
                ->orderBy('date')
                ->get();
        });
    }

    /**
     * Individual return records with their originating sale and products.
     *
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    public function getReturnsDetail(array $filters): \Illuminate\Support\Collection
    {
        $cacheKey = $this->cacheKey('returns_detail', $filters);

        /** @var \Illuminate\Support\Collection<int, array<string, mixed>> $result */
        $result = Cache::remember($cacheKey, self::CACHE_TTL, function () use ($filters) {
            return SaleReturn::with([
                'sale' => fn ($q) => $q->withTrashed()->select('id', 'code', 'deleted_at'),
                'user:id,name',
                'products:id,name,sale_price',
            ])
                ->when($filters['date_from'], fn ($q) => $q->whereDate('sale_returns.created_at', '>=', $filters['date_from']))
                ->when($filters['date_to'], fn ($q) => $q->whereDate('sale_returns.created_at', '<=', $filters['date_to']))
                ->when($filters['branch_id'], fn ($q) => $q->whereHas('sale', fn ($sq) => $sq->withTrashed()->where('branch_id', $filters['branch_id'])))
                ->orderBy('sale_returns.created_at', 'desc')
                ->get()
                ->map(fn ($ret) => [
                    'id' => $ret->id,
                    'sale_id' => $ret->sale_id,
                    'sale_code' => $ret->sale === null ? null : $ret->sale->code,
                    'sale_deleted' => $ret->sale !== null && $ret->sale->deleted_at !== null,
                    'reason' => $ret->reason,
                    'created_at' => $ret->created_at->format('d/m/Y H:i'),
                    'user' => $ret->user === null ? null : $ret->user->name,
                    'total' => $ret->products->sum(fn ($p) => (float) $p->pivot->refund_amount),
                    'products' => $ret->products->map(fn ($p) => [
                        'name' => $p->name,
                        'quantity' => $p->pivot->quantity,
                    ]),
                ]);
        });

        return $result;
    }

    /**
     * Payment methods summary.
     */
    public function getPaymentMethodsSummary(array $filters): \Illuminate\Support\Collection
    {
        $cacheKey = $this->cacheKey('payment_methods_summary', $filters);

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($filters) {
            $query = DB::table('sales')->whereNull('sales.deleted_at');
            $this->applyDbFilters($query, $filters);
            $this->leaveCreditSalesOut($query, $filters);

            $methods = $query->select([
                'sales.payment_method',
                DB::raw('COUNT(*) as transaction_count'),
                DB::raw('SUM(sales.total) as total_amount'),
                DB::raw('AVG(sales.total) as average_amount'),
            ])
                ->groupBy('sales.payment_method')
                ->get()
                ->keyBy('payment_method');

            if ($this->countsCreditIncome($filters)) {
                foreach (app(CreditPaymentIncome::class)->byMethod(...$this->creditIncomeRange($filters, $filters['branch_id'] ?? null)) as $abonos) {
                    $row = $methods->get($abonos->payment_method) ?? (object) [
                        'payment_method' => $abonos->payment_method,
                        'transaction_count' => 0,
                        'total_amount' => 0.0,
                        'average_amount' => 0.0,
                    ];
                    $row->transaction_count = (int) $row->transaction_count + $abonos->count;
                    $row->total_amount = (float) $row->total_amount + $abonos->total;
                    $row->average_amount = $row->transaction_count > 0 ? $row->total_amount / $row->transaction_count : 0.0;
                    $methods->put($abonos->payment_method, $row);
                }
            }

            return $methods->sortByDesc('total_amount')->values();
        });
    }

    /**
     * Abonos count as income only in the default view of completed sales; with a status, seller or
     * category filter the report stays a view of sales, which an abono cannot be attributed to.
     */
    private function countsCreditIncome(array $filters): bool
    {
        return ($filters['status'] ?: 'completed') === 'completed'
            && empty($filters['seller_id'])
            && empty($filters['category_id']);
    }

    /**
     * Where income is reported, the sale of a credit brings none: its abonos do.
     */
    private function leaveCreditSalesOut(\Illuminate\Database\Query\Builder $query, array $filters): void
    {
        if ($this->countsCreditIncome($filters)) {
            $query->whereNull('sales.credit_sale_id');
        }
    }

    private function creditIncomeTotal(array $filters): float
    {
        if (! $this->countsCreditIncome($filters)) {
            return 0.0;
        }

        return app(CreditPaymentIncome::class)->total(...$this->creditIncomeRange($filters, $filters['branch_id'] ?? null));
    }

    /**
     * @return array{0: string, 1: string, 2?: int|null}
     */
    private function creditIncomeRange(array $filters, mixed $branchId = null): array
    {
        $range = [
            $filters['date_from'] ? $filters['date_from'].' 00:00:00' : '1000-01-01 00:00:00',
            $filters['date_to'] ? $filters['date_to'].' 23:59:59' : '9999-12-31 23:59:59',
        ];

        return $branchId ? [...$range, (int) $branchId] : $range;
    }

    /**
     * Adds the abonos of the period to the branch that granted each credit, as the general report does, so the
     * branch reports add up to its headline. A branch with only abonos gets a row of its own.
     *
     * @param  \Illuminate\Support\Collection<int, \stdClass>  $branches  keyed by branch id
     * @param  array<string, mixed>  $extras  the columns an empty row needs besides the common ones
     * @return \Illuminate\Support\Collection<int, \stdClass>
     */
    private function withBranchAbonos(\Illuminate\Support\Collection $branches, array $filters, array $extras = []): \Illuminate\Support\Collection
    {
        if ($this->countsCreditIncome($filters)) {
            $abonosByBranch = app(CreditPaymentIncome::class)->byBranch(...$this->creditIncomeRange($filters))
                ->when($filters['branch_id'] ?? null, fn ($byBranch, $only) => $byBranch->only([(int) $only]));

            foreach ($abonosByBranch as $branchId => $abonos) {
                $row = $branches->get($branchId);

                if ($row === null && ($empty = $this->emptyBranchRow($branchId))) {
                    $row = (object) [...(array) $empty, ...$extras];
                }

                if ($row) {
                    $row->total_amount = (float) $row->total_amount + $abonos;
                    $branches->put($branchId, $row);
                }
            }
        }

        return $branches->sortByDesc('total_amount')->values();
    }

    /**
     * As in the headline, a credit sale brings no income by itself: its abonos go to the seller who granted it.
     *
     * @param  \Illuminate\Support\Collection<int, \stdClass>  $sellers  keyed by user id
     * @param  array<string, mixed>  $extras
     * @return \Illuminate\Support\Collection<int, \stdClass>
     */
    private function withSellerAbonos(\Illuminate\Support\Collection $sellers, array $filters, array $extras = []): \Illuminate\Support\Collection
    {
        if ($this->countsCreditIncome($filters)) {
            $abonosBySeller = app(CreditPaymentIncome::class)->bySeller(...$this->creditIncomeRange($filters, $filters['branch_id'] ?? null));
            $missing = $abonosBySeller->keys()->diff($sellers->keys());
            $users = $missing->isEmpty() ? collect() : DB::table('users')
                ->whereIn('id', $missing->all())
                ->when($this->tenantId(), fn ($q, $tid) => $q->where('tenant_id', $tid))
                ->get(['id', 'name', 'email'])
                ->keyBy('id');

            foreach ($abonosBySeller as $sellerId => $abonos) {
                $row = $sellers->get($sellerId);

                if ($row === null && ($user = $users->get($sellerId))) {
                    $row = (object) ['id' => (int) $user->id, 'name' => $user->name, 'email' => $user->email, 'total_sales' => 0, 'total_amount' => 0.0, 'average_sale' => 0.0, ...$extras];
                }

                if ($row) {
                    $row->total_amount = (float) $row->total_amount + $abonos;
                    $sellers->put($sellerId, $row);
                }
            }
        }

        return $sellers->sortByDesc('total_amount')->values();
    }

    private function emptyBranchRow(int $branchId): ?object
    {
        $branch = DB::table('branches')
            ->where('id', $branchId)
            ->when($this->tenantId(), fn ($q, $tid) => $q->where('tenant_id', $tid))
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
     * Calculate growth percentage between two values.
     */
    public function calculateGrowth(float|int $current, float|int $previous): float
    {
        if ($previous == 0) {
            return $current > 0 ? 100.0 : 0.0;
        }

        return round((($current - $previous) / $previous) * 100, 2);
    }

    /**
     * Filters of the period right before the chosen one: whole calendar months are compared
     * with the same number of months before, anything else with as many days before.
     */
    public function getPreviousPeriod(array $filters): array
    {
        $dateFrom = $filters['date_from'] ? Carbon::parse($filters['date_from']) : Carbon::now()->subMonth();
        $dateTo = $filters['date_to'] ? Carbon::parse($filters['date_to']) : Carbon::now();

        $previousTo = $dateFrom->copy()->subDay();
        $wholeMonths = $dateFrom->day === 1 && $dateTo->isSameDay($dateTo->copy()->endOfMonth());
        $previousFrom = $wholeMonths
            ? $dateFrom->copy()->subMonthsNoOverflow(($dateTo->year - $dateFrom->year) * 12 + $dateTo->month - $dateFrom->month + 1)
            : $dateFrom->copy()->subDays((int) $dateFrom->copy()->startOfDay()->diffInDays($dateTo->copy()->startOfDay()) + 1);

        return [
            'date_from' => $previousFrom->format('Y-m-d'),
            'date_to' => $previousTo->format('Y-m-d'),
            'branch_id' => $filters['branch_id'],
            'seller_id' => $filters['seller_id'],
            'category_id' => $filters['category_id'],
            'status' => $filters['status'],
            'tenant_id' => $filters['tenant_id'] ?? $this->tenantId(),
        ];
    }

    /**
     * Apply standard sales filters to a DB query builder.
     */
    public function applyDbFilters(\Illuminate\Database\Query\Builder $query, array $filters): void
    {
        // Tenant isolation for raw DB::table('sales') queries.
        if ($tid = $this->tenantId()) {
            $query->where('sales.tenant_id', $tid);
        }
        if ($filters['date_from']) {
            $query->whereDate('sales.date', '>=', $filters['date_from']);
        }
        if ($filters['date_to']) {
            $query->whereDate('sales.date', '<=', $filters['date_to']);
        }
        if ($filters['branch_id']) {
            $query->where('sales.branch_id', $filters['branch_id']);
        }
        if ($filters['seller_id']) {
            $query->where('sales.seller_id', $filters['seller_id']);
        }
        if ($filters['category_id']) {
            $query->whereExists(function ($sub) use ($filters) {
                $sub->select(DB::raw(1))
                    ->from('sale_products')
                    ->join('products', 'sale_products.product_id', '=', 'products.id')
                    ->whereColumn('sale_products.sale_id', 'sales.id')
                    ->where('products.category_id', $filters['category_id']);
            });
        }
        $status = $filters['status'] ?: 'completed';

        if ($status === 'completed') {
            SaleRefunds::onlyCountedSales($query);
        } elseif ($status !== 'all') {
            $query->where('sales.status', $status);
        }
    }

    /**
     * Get the MySQL DATE_FORMAT string for a groupBy interval.
     */
    public function getDateFormat(string $groupBy): string
    {
        return match ($groupBy) {
            'week' => '%Y-%u',
            'month' => '%Y-%m',
            'year' => '%Y',
            default => '%Y-%m-%d',
        };
    }
}
