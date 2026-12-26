<?php

namespace App\Http\Controllers;

use App\Http\Requests\DateRangeRequest;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Sale;
use App\Models\SaleProduct;
use App\Services\CashOutsideDrawers;
use App\Services\ReportExportService;
use App\Services\ReportQueryService;
use App\Services\SaleRefunds;
use App\Support\PaymentMethodGroup;
use App\Tenancy\TenantManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class ReportController extends Controller
{
    public function __construct(
        private ReportQueryService $queries,
        private ReportExportService $exports,
    ) {}

    /**
     * Dashboard principal de reportes
     */
    public function index(DateRangeRequest $request)
    {
        $filters = $this->queries->getFilters($request);

        $dashboardData = [
            'sales_summary' => $this->queries->getSalesSummary($filters),
            'top_products' => $this->queries->getTopProducts($filters),
            'sales_by_branch' => $this->queries->getSalesByBranch($filters),
            'sales_by_seller' => $this->queries->getSalesBySeller($filters),
            'returns_summary' => $this->queries->getReturnsSummary($filters),
            'payment_methods' => $this->queries->getPaymentMethodsSummary($filters),
        ];

        $user = Auth::user();

        return Inertia::render('reports/index', [
            'dashboardData' => $dashboardData,
            'filters' => $filters,
            'branches' => ! $user->isRestrictedToOwnBranch() ? Branch::where('status', true)->get() : collect(),
            'categories' => Category::where('status', true)->get(),
            'user' => [
                'is_admin' => ! $user->isRestrictedToOwnBranch(),
                'branch_id' => $user->branch_id,
                'branch_name' => $user->branch ? ($user->branch->business_name || $user->branch->name) : null,
            ],
        ]);
    }

    /**
     * Reporte detallado de ventas por período
     */
    public function salesDetail(DateRangeRequest $request)
    {
        $filters = $this->queries->getFilters($request);
        $groupBy = $request->get('group_by', 'day');

        $salesData = $this->queries->getSalesByPeriod($filters, $groupBy);

        return Inertia::render('reports/sales-detail', [
            'salesData' => $salesData->toArray(),
            'salesSummary' => $this->queries->completedTotals($salesData),
            'filters' => $filters,
            'groupBy' => $groupBy,
            'branches' => Branch::where('status', true)->get(),
            'categories' => Category::where('status', true)->get(),
        ]);
    }

    /**
     * Reporte de productos más vendidos
     */
    public function productsReport(DateRangeRequest $request)
    {
        $filters = $this->queries->getFilters($request);

        $productsData = [
            'top_products' => $this->queries->getTopProducts($filters, 20),
            'products_by_category' => $this->queries->getProductsByCategory($filters),
            'low_stock_products' => $this->queries->getLowStockProducts($filters),
            'products_performance' => $this->queries->getProductsPerformance($filters),
        ];

        $user = Auth::user();

        return Inertia::render('reports/products-report', [
            'productsData' => $productsData,
            'filters' => $filters,
            'branches' => ! $user->isRestrictedToOwnBranch() ? Branch::where('status', true)->get() : collect(),
            'categories' => Category::where('status', true)->get(),
            'user' => [
                'is_admin' => ! $user->isRestrictedToOwnBranch(),
                'branch_id' => $user->branch_id,
                'branch_name' => $user->branch ? ($user->branch->business_name || $user->branch->name) : null,
            ],
        ]);
    }

    /**
     * Reporte de vendedores
     */
    public function sellersReport(DateRangeRequest $request)
    {
        $filters = $this->queries->getFilters($request);

        $sellersData = [
            'sellers_performance' => $this->queries->getSellersPerformance($filters),
            'sellers_comparison' => $this->queries->getSellersComparison($filters),
            'sellers_by_branch' => $this->queries->getSellersByBranch($filters),
            'previous_period' => collect($this->queries->getPreviousPeriod($filters))->only(['date_from', 'date_to']),
        ];

        $user = Auth::user();

        return Inertia::render('reports/sellers-report', [
            'sellersData' => $sellersData,
            'filters' => $filters,
            'branches' => ! $user->isRestrictedToOwnBranch() ? Branch::where('status', true)->get() : collect(),
            'categories' => Category::where('status', true)->get(),
            'user' => [
                'is_admin' => ! $user->isRestrictedToOwnBranch(),
                'branch_id' => $user->branch_id,
                'branch_name' => $user->branch ? ($user->branch->business_name || $user->branch->name) : null,
            ],
        ]);
    }

    /**
     * Reporte de sucursales
     */
    public function branchesReport(DateRangeRequest $request)
    {
        $filters = $this->queries->getFilters($request);

        $branchesData = [
            'branches_performance' => $this->queries->getBranchesPerformance($filters),
            'branches_comparison' => $this->queries->getBranchesComparison($filters),
            'branches_by_region' => $this->queries->getBranchesByRegion($filters),
        ];

        return Inertia::render('reports/branches-report', [
            'branchesData' => $branchesData,
            'filters' => $filters,
            'branches' => Branch::where('status', true)->get(),
            'categories' => Category::where('status', true)->get(),
        ]);
    }

    /**
     * Reporte de devoluciones
     */
    public function returnsReport(DateRangeRequest $request)
    {
        $filters = $this->queries->getFilters($request);

        $summary = $this->queries->getReturnsSummary($filters);
        $returnsByProduct = $this->queries->getReturnsByProduct($filters);
        $returnsByReason = $this->queries->getReturnsByReason($filters);
        $returnsTrend = $this->queries->getReturnsTrend($filters);
        $returnsDetail = $this->queries->getReturnsDetail($filters);

        // Return rate
        $totalSales = Sale::whereIn('status', ['completed', 'cancelled', 'credit_pending'])
            ->when($filters['date_from'], fn ($q, $d) => $q->whereDate('date', '>=', $d))
            ->when($filters['date_to'], fn ($q, $d) => $q->whereDate('date', '<=', $d))
            ->when($filters['branch_id'], fn ($q, $b) => $q->where('branch_id', $b))
            ->count();

        $returnRate = $totalSales > 0 ? ($summary->total_returns / $totalSales) * 100 : 0;

        // Pre-load product sales to avoid N+1
        $productIds = $returnsByProduct->pluck('id')->all();
        $salesByProduct = SaleProduct::join('sales', 'sale_products.sale_id', '=', 'sales.id')
            ->whereIn('sale_products.product_id', $productIds)
            ->when($filters['date_from'], fn ($q, $d) => $q->whereDate('sales.date', '>=', $d))
            ->when($filters['date_to'], fn ($q, $d) => $q->whereDate('sales.date', '<=', $d))
            ->when($filters['branch_id'], fn ($q, $b) => $q->where('sales.branch_id', $b))
            ->whereIn('sales.status', ['completed', 'cancelled'])
            ->groupBy('sale_products.product_id')
            ->selectRaw('sale_products.product_id, SUM(sale_products.quantity) as total_sold')
            ->pluck('total_sold', 'product_id');

        $returnsData = [
            'returns_summary' => [
                'total_returns' => $summary->total_returns,
                'total_amount' => $summary->total_amount,
                'average_return' => $summary->average_return,
                'return_rate' => round($returnRate, 2),
            ],
            'returns_by_product' => $returnsByProduct->map(function ($product) use ($salesByProduct) {
                $productSales = $salesByProduct[$product->id] ?? 0;
                $rate = $productSales > 0 ? ($product->returned_quantity / $productSales) * 100 : 0;

                return [
                    'id' => $product->id,
                    'name' => $product->name,
                    'code' => $product->code,
                    'total_returns' => $product->return_count,
                    'total_quantity' => $product->returned_quantity,
                    'total_amount' => $product->total_amount ?? 0,
                    'return_rate' => round($rate, 2),
                ];
            }),
            'returns_by_reason' => $returnsByReason->map(function ($reason) use ($summary) {
                $percentage = $summary->total_returns > 0 ? ($reason->return_count / $summary->total_returns) * 100 : 0;

                return [
                    'reason' => $reason->reason,
                    'count' => $reason->return_count,
                    'total_amount' => $reason->total_amount ?? 0,
                    'percentage' => round($percentage, 2),
                ];
            }),
            'returns_trend' => $returnsTrend->map(fn ($trend) => [
                'date' => $trend->date,
                'returns_count' => $trend->return_count,
                'returns_amount' => $trend->return_amount ?? 0,
            ]),
            'returns_detail' => $returnsDetail,
        ];

        $user = Auth::user();

        return Inertia::render('reports/returns-report', [
            'returnsData' => $returnsData,
            'filters' => $filters,
            'branches' => ! $user->isRestrictedToOwnBranch() ? Branch::where('status', true)->get() : collect(),
            'categories' => Category::where('status', true)->get(),
            'user' => [
                'is_admin' => ! $user->isRestrictedToOwnBranch(),
                'branch_id' => $user->branch_id,
                'branch_name' => $user->branch ? ($user->branch->business_name || $user->branch->name) : null,
            ],
        ]);
    }

    /**
     * Balance de caja por sucursal (resumen diario de efectivo)
     */
    public function cashBalance(Request $request)
    {
        $user = Auth::user();
        $date = $request->get('date', today()->toDateString());

        $branchFilter = ! $user->isRestrictedToOwnBranch() ? $request->get('branch_id') : $user->branch_id;

        // Ventas del día que trajeron dinero (sin las ventas a crédito: su dinero entra por los abonos), agrupadas por
        // sucursal y método de pago. Una venta devuelta entera también cuenta: sus devoluciones se restan aparte.
        // Las ventas viejas sin monto recibido cuentan por su total.
        $salesQuery = Sale::query()
            ->tap(fn ($q) => SaleRefunds::onlyCountedSales($q))
            ->whereNull('credit_sale_id')
            ->whereDate('date', $date)
            ->selectRaw('branch_id, payment_method, COUNT(*) as sale_count, SUM(total) as revenue, SUM(CASE WHEN amount_paid > 0 THEN amount_paid ELSE total END) as total_received, SUM(change_amount) as total_change')
            ->groupBy('branch_id', 'payment_method');

        if ($branchFilter) {
            $salesQuery->where('branch_id', $branchFilter);
        }

        $salesRows = $salesQuery->get()->keyBy(fn ($row) => $row->branch_id.'|'.$row->payment_method);

        // Los abonos de crédito registrados ese día son ingreso del día, por método de pago
        $abonos = app(\App\Services\Credit\CreditPaymentIncome::class)
            ->byBranchAndMethod($date.' 00:00:00', $date.' 23:59:59', $branchFilter ? (int) $branchFilter : null);

        foreach ($abonos as $abono) {
            $key = $abono->branch_id.'|'.$abono->payment_method;
            $row = $salesRows->get($key) ?? (new Sale)->setRawAttributes([
                'branch_id' => $abono->branch_id,
                'payment_method' => $abono->payment_method,
                'sale_count' => 0,
                'revenue' => 0,
                'total_received' => 0,
                'total_change' => 0,
            ]);
            $row->revenue = (float) $row->revenue + $abono->total;
            $row->total_received = (float) $row->total_received + $abono->total;
            $salesRows->put($key, $row);
        }

        $salesRows = $salesRows->values();

        // Devoluciones registradas ese día, sea cual sea la fecha de su venta, por sucursal y método de pago
        $refundRows = app(SaleRefunds::class)
            ->refundsBetween($date.' 00:00:00', $date.' 23:59:59', $branchFilter ? (int) $branchFilter : null, app(TenantManager::class)->id())
            ->selectRaw('s.branch_id, s.payment_method, COUNT(DISTINCT sr.id) as return_count, SUM(srp.refund_amount) as total')
            ->groupBy('s.branch_id', 's.payment_method')
            ->get()
            ->groupBy('branch_id');

        $branchIds = $salesRows->pluck('branch_id')->merge($refundRows->keys())->unique()->values();
        $branches = \App\Models\Branch::whereIn('id', $branchIds)->get()->keyBy('id');

        $availableBranches = ! $user->isRestrictedToOwnBranch() ? Branch::where('status', true)->get(['id', 'name']) : collect();

        $grouped = $branchIds->map(function ($branchId) use ($branches, $salesRows, $refundRows) {
            $rows = $salesRows->where('branch_id', $branchId);
            $refunds = $refundRows->get($branchId) ?? collect();
            $isCash = fn ($row) => PaymentMethodGroup::of((string) $row->payment_method) === PaymentMethodGroup::CASH;

            $cashRows = $rows->filter($isCash);
            $cashReceived = (float) $cashRows->sum('total_received');
            $cashChange = (float) $cashRows->sum('total_change');
            $cashRefunds = (float) $refunds->filter($isCash)->sum('total');
            $totalRevenue = (float) $rows->sum('revenue');
            $totalRefunds = (float) $refunds->sum('total');

            return [
                'branch_id' => $branchId,
                'branch_name' => $branches->get($branchId)?->name ?? "Sucursal #{$branchId}",
                'return_count' => (int) $refunds->sum('return_count'),
                'payment_rows' => $rows->map(fn ($r) => [
                    'payment_method' => $r->payment_method,
                    'sale_count' => (int) $r->sale_count,
                    'revenue' => (float) $r->revenue,
                    'total_received' => (float) $r->total_received,
                    'total_change' => (float) $r->total_change,
                ])->values(),
                'cash_received' => $cashReceived,
                'cash_change' => $cashChange,
                'cash_refunds' => $cashRefunds,
                'net_cash' => round($cashReceived - $cashChange - $cashRefunds, 2),
                'total_revenue' => $totalRevenue,
                'total_refunds' => $totalRefunds,
                'net_revenue' => round($totalRevenue - $totalRefunds, 2),
            ];
        })->values();

        return Inertia::render('reports/cash-balance', [
            'data' => $grouped,
            'filters' => ['date' => $date, 'branch_id' => $branchFilter],
            'availableBranches' => $availableBranches,
            'isAdmin' => ! $user->isRestrictedToOwnBranch(),
        ]);
    }

    /**
     * Efectivo fuera de caja: ventas y abonos en efectivo que ningún turno cuenta
     */
    public function cashOutside(Request $request, CashOutsideDrawers $outside)
    {
        $user = Auth::user();
        $today = today()->toDateString();
        $dates = $request->validate(['date_from' => 'nullable|date_format:Y-m-d', 'date_to' => 'nullable|date_format:Y-m-d']);
        $from = $dates['date_from'] ?? $today;
        $to = $dates['date_to'] ?? $today;
        $branchId = $user->isRestrictedToOwnBranch() ? $user->branch_id : $request->integer('branch_id');

        return Inertia::render('reports/cash-outside', [
            ...$outside->between($from, $to, $branchId ?: null),
            'filters' => ['date_from' => $from, 'date_to' => $to, 'branch_id' => $branchId ?: null],
            'availableBranches' => ! $user->isRestrictedToOwnBranch() ? Branch::where('status', true)->get(['id', 'name']) : [],
        ]);
    }

    // ────────────────────────────────────────────────────────────────────
    //  Export endpoints
    // ────────────────────────────────────────────────────────────────────

    /**
     * Exportar reporte general a PDF
     */
    public function exportPdf(DateRangeRequest $request)
    {
        $filters = $this->queries->getFilters($request);
        $salesData = $this->queries->getSalesByPeriod($filters, 'day', true);
        $topProducts = $this->queries->getTopProducts($filters, 20);
        $salesByBranch = $this->queries->getSalesByBranch($filters);
        $salesBySeller = $this->queries->getSalesBySeller($filters);
        $returnsData = $this->queries->getReturnsByProduct($filters);
        $paymentMethods = $this->queries->getPaymentMethodsSummary($filters);

        $totals = $this->queries->summaryTotals($filters);

        $html = $this->exports->generatePdfHtml($filters, $salesData, $totals, $topProducts, $salesByBranch, $salesBySeller, $returnsData, $paymentMethods);

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadHtml($html);
        $pdf->setPaper('A4', 'landscape');

        return $pdf->download('reporte-ventas-'.now()->format('Y-m-d-H-i-s').'.pdf');
    }

    /**
     * Exportar reporte general a CSV (streaming)
     */
    public function exportExcel(DateRangeRequest $request)
    {
        $filters = $this->queries->getFilters($request);
        $salesData = $this->queries->getSalesByPeriod($filters, 'day', true);
        $topProducts = $this->queries->getTopProducts($filters, 50);
        $salesByBranch = $this->queries->getSalesByBranch($filters);
        $salesBySeller = $this->queries->getSalesBySeller($filters);
        $returnsData = $this->queries->getReturnsByProduct($filters);
        $paymentMethods = $this->queries->getPaymentMethodsSummary($filters);

        $totals = $this->queries->summaryTotals($filters);

        return $this->exports->streamGeneralCsv(
            'reporte-ventas-'.now()->format('Y-m-d-H-i-s').'.csv',
            $filters, $salesData, $totals, $topProducts, $salesByBranch, $salesBySeller, $returnsData, $paymentMethods,
        );
    }

    /**
     * Exportar reporte detallado de ventas a PDF
     */
    public function exportSalesDetailPdf(DateRangeRequest $request)
    {
        $filters = $this->queries->getFilters($request);
        $groupBy = $request->get('group_by', 'day');
        $salesData = $this->queries->getSalesByPeriod($filters, $groupBy);

        $totals = $this->queries->completedTotals($salesData);

        $html = $this->exports->generateSalesDetailPdfHtml($filters, $salesData, $totals, $groupBy);

        $pdf = \PDF::loadHTML($html);
        $pdf->setPaper('a4', 'landscape');

        return $pdf->download('reporte-detalle-ventas-'.now()->format('Y-m-d-H-i-s').'.pdf');
    }

    /**
     * Exportar reporte detallado de ventas a CSV (streaming)
     */
    public function exportSalesDetailExcel(DateRangeRequest $request)
    {
        $filters = $this->queries->getFilters($request);
        $groupBy = $request->get('group_by', 'day');
        $salesData = $this->queries->getSalesByPeriod($filters, $groupBy);

        $totals = $this->queries->completedTotals($salesData);

        return $this->exports->streamSalesDetailCsv(
            'reporte-detalle-ventas-'.now()->format('Y-m-d-H-i-s').'.csv',
            $filters, $salesData, $totals, $groupBy,
        );
    }

    /**
     * Exportar reporte de productos a PDF
     */
    public function exportProductsPdf(DateRangeRequest $request)
    {
        $filters = $this->queries->getFilters($request);
        $productsData = $this->queries->getProductsPerformance($filters);
        $topProducts = $this->queries->getTopProducts($filters, 10);
        $productsByCategory = $this->queries->getProductsByCategory($filters);
        $lowStockProducts = $this->queries->getLowStockProducts();

        $html = $this->exports->generateProductsPdfHtml($filters, $productsData, $topProducts, $productsByCategory, $lowStockProducts);

        $pdf = \PDF::loadHTML($html);

        return $pdf->download('reporte_productos_'.now()->format('Y-m-d_H-i-s').'.pdf');
    }

    /**
     * Exportar reporte de productos a CSV (streaming)
     */
    public function exportProductsExcel(DateRangeRequest $request)
    {
        $filters = $this->queries->getFilters($request);
        $productsData = $this->queries->getProductsPerformance($filters);
        $topProducts = $this->queries->getTopProducts($filters, 10);
        $productsByCategory = $this->queries->getProductsByCategory($filters);
        $lowStockProducts = $this->queries->getLowStockProducts();

        return $this->exports->streamProductsCsv(
            'reporte_productos_'.now()->format('Y-m-d_H-i-s').'.csv',
            $filters, $productsData, $topProducts, $productsByCategory, $lowStockProducts,
        );
    }

    /**
     * Exportar reporte de vendedores a PDF
     */
    public function exportSellersPdf(DateRangeRequest $request)
    {
        $filters = $this->queries->getFilters($request);
        $sellersData = $this->queries->getSellersPerformance($filters);
        $sellersComparison = $this->queries->getSellersComparison($filters);
        $sellersByBranch = $this->queries->getSellersByBranch($filters);

        $html = $this->exports->generateSellersPdfHtml($filters, $sellersData, $sellersComparison, $sellersByBranch);

        $pdf = \PDF::loadHTML($html);

        return $pdf->download('reporte_vendedores_'.now()->format('Y-m-d_H-i-s').'.pdf');
    }

    /**
     * Exportar reporte de vendedores a CSV (streaming)
     */
    public function exportSellersExcel(DateRangeRequest $request)
    {
        $filters = $this->queries->getFilters($request);
        $sellersData = $this->queries->getSellersPerformance($filters);
        $sellersComparison = $this->queries->getSellersComparison($filters);
        $sellersByBranch = $this->queries->getSellersByBranch($filters);

        return $this->exports->streamSellersCsv(
            'reporte_vendedores_'.now()->format('Y-m-d_H-i-s').'.csv',
            $filters, $sellersData, $sellersComparison, $sellersByBranch,
        );
    }

    /**
     * Exportar reporte de sucursales a PDF
     */
    public function exportBranchesPdf(DateRangeRequest $request)
    {
        $filters = $this->queries->getFilters($request);
        $branchesData = $this->queries->getBranchesPerformance($filters);
        $branchesComparison = $this->queries->getBranchesComparison($filters);

        $html = $this->exports->generateBranchesPdfHtml($filters, $branchesData, $branchesComparison, collect());

        $pdf = \PDF::loadHTML($html);

        return $pdf->download('reporte_sucursales_'.now()->format('Y-m-d_H-i-s').'.pdf');
    }

    /**
     * Exportar reporte de sucursales a CSV (streaming)
     */
    public function exportBranchesExcel(DateRangeRequest $request)
    {
        $filters = $this->queries->getFilters($request);
        $branchesData = $this->queries->getBranchesPerformance($filters);
        $branchesComparison = $this->queries->getBranchesComparison($filters);
        $branchesByRegion = $this->queries->getBranchesByRegion($filters);

        return $this->exports->streamBranchesCsv(
            'reporte_sucursales_'.now()->format('Y-m-d_H-i-s').'.csv',
            $filters, $branchesData, $branchesComparison, $branchesByRegion,
        );
    }

    /**
     * Exportar reporte de devoluciones a PDF
     */
    public function exportReturnsPdf(DateRangeRequest $request)
    {
        $filters = $this->queries->getFilters($request);
        $returnsData = $this->queries->getReturnsSummary($filters);
        $returnsByProduct = $this->queries->getReturnsByProduct($filters);
        $returnsByReason = $this->queries->getReturnsByReason($filters);
        $returnsTrend = $this->queries->getReturnsTrend($filters);

        $html = $this->exports->generateReturnsPdfHtml($filters, $returnsData, $returnsByProduct, $returnsByReason, $returnsTrend);

        $pdf = \PDF::loadHTML($html);

        return $pdf->download('reporte_devoluciones_'.now()->format('Y-m-d_H-i-s').'.pdf');
    }

    /**
     * Exportar reporte de devoluciones a CSV (streaming)
     */
    public function exportReturnsExcel(DateRangeRequest $request)
    {
        $filters = $this->queries->getFilters($request);
        $returnsData = $this->queries->getReturnsSummary($filters);
        $returnsByProduct = $this->queries->getReturnsByProduct($filters);
        $returnsByReason = $this->queries->getReturnsByReason($filters);
        $returnsTrend = $this->queries->getReturnsTrend($filters);

        return $this->exports->streamReturnsCsv(
            'reporte_devoluciones_'.now()->format('Y-m-d_H-i-s').'.csv',
            $filters, $returnsData, $returnsByProduct, $returnsByReason, $returnsTrend,
        );
    }
}
