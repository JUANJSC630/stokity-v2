<?php

namespace App\Services\Commissions;

use App\Models\Product;
use App\Models\SaleProduct;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What each seller earned in a period, from the commission kept on every sold line.
 *
 * A sale counts in the period of its date, net of what was returned from it to date: a return of a sale
 * from an earlier period lowers that period, not today's. Only completed sales count (a quote is not a sale,
 * and a sale that was returned in full is cancelled).
 */
class CommissionReport
{
    public function __construct(private readonly CommissionService $commissions) {}

    /**
     * The fortnight a day falls in: the 1st to the 15th, or the 16th to the end of the month.
     *
     * @return array{from: string, to: string}
     */
    public static function fortnight(CarbonImmutable $day): array
    {
        return $day->day <= 15
            ? ['from' => $day->startOfMonth()->toDateString(), 'to' => $day->startOfMonth()->addDays(14)->toDateString()]
            : ['from' => $day->startOfMonth()->addDays(15)->toDateString(), 'to' => $day->endOfMonth()->toDateString()];
    }

    /**
     * @return list<array{key: string, label: string, from: string, to: string}>
     */
    public static function presets(CarbonImmutable $today): array
    {
        $fortnight = self::fortnight($today);
        $previous = self::fortnight(CarbonImmutable::parse($fortnight['from'])->subDay());
        $lastMonth = $today->subMonthNoOverflow();

        return [
            ['key' => 'fortnight', 'label' => 'Esta quincena', ...$fortnight],
            ['key' => 'previous_fortnight', 'label' => 'Quincena anterior', ...$previous],
            ['key' => 'month', 'label' => 'Este mes', 'from' => $today->startOfMonth()->toDateString(), 'to' => $today->endOfMonth()->toDateString()],
            ['key' => 'previous_month', 'label' => 'Mes anterior', 'from' => $lastMonth->startOfMonth()->toDateString(), 'to' => $lastMonth->endOfMonth()->toDateString()],
        ];
    }

    /**
     * @return array{sellers: list<array<string, mixed>>, totals: array<string, int|float>}
     */
    public function between(string $from, string $to, ?int $sellerId = null): array
    {
        $lines = SaleProduct::query()
            ->join('sales', 'sales.id', '=', 'sale_products.sale_id')
            ->whereNull('sales.deleted_at')
            ->where('sales.status', 'completed')
            ->whereNotNull('sale_products.commission_amount')
            ->whereDate('sales.date', '>=', $from)
            ->whereDate('sales.date', '<=', $to)
            ->when($sellerId, fn ($query) => $query->where('sales.seller_id', $sellerId))
            ->get([
                'sale_products.sale_id', 'sale_products.product_id', 'sale_products.quantity', 'sale_products.price',
                'sale_products.list_price', 'sale_products.commission_percent', 'sale_products.commission_amount', 'sales.seller_id',
            ]);

        $returned = $this->returnedUnits($lines->pluck('sale_id')->unique()->values());
        $products = Product::withTrashed()->whereIn('id', $lines->pluck('product_id')->unique())->pluck('name', 'id');
        $names = User::withTrashed()->whereIn('id', $lines->pluck('seller_id')->unique())->pluck('name', 'id');

        $sellers = $lines->groupBy('seller_id')->map(function (Collection $sellerLines, $id) use ($returned, $products, $names) {
            $detail = $sellerLines->groupBy('product_id')->map(fn (Collection $rows, $productId) => $this->productRow($rows, (int) $productId, $products, $returned))->values();

            return [
                'seller_id' => (int) $id,
                'seller' => $names[$id] ?? 'Vendedor eliminado',
                'sales' => $sellerLines->pluck('sale_id')->unique()->count(),
                'base' => round($detail->sum('base'), 2),
                'gross' => round($detail->sum('gross'), 2),
                'returned' => round($detail->sum('returned'), 2),
                'net' => round($detail->sum('net'), 2),
                'products' => $detail->sortByDesc('net')->values()->all(),
            ];
        })->sortByDesc('net')->values();

        return [
            'sellers' => $sellers->all(),
            'totals' => [
                'sales' => $sellers->sum('sales'),
                'base' => round($sellers->sum('base'), 2),
                'gross' => round($sellers->sum('gross'), 2),
                'returned' => round($sellers->sum('returned'), 2),
                'net' => round($sellers->sum('net'), 2),
            ],
        ];
    }

    /**
     * One product of one seller: units and base net of the returns, and the commission, whole and net.
     *
     * @param  Collection<int, SaleProduct>  $rows
     * @param  Collection<int, string>  $products
     * @param  array<string, int>  $returned  "saleId:productId" => units returned
     * @return array<string, mixed>
     */
    private function productRow(Collection $rows, int $productId, Collection $products, array $returned): array
    {
        $units = 0;
        $base = 0.0;
        $gross = 0.0;
        $back = 0.0;

        foreach ($rows as $row) {
            $quantity = (int) $row->quantity;
            $units += $quantity;
            $lineBase = $this->commissions->base($row);
            $lineCommission = (float) $row->commission_amount;
            $share = $quantity > 0 ? min($returned["{$row->sale_id}:{$productId}"] ?? 0, $quantity) / $quantity : 0;

            $base += $lineBase;
            $gross += $lineCommission;
            $back += round($lineCommission * $share, 2);
        }

        $percents = $rows->pluck('commission_percent')->map(fn ($percent) => (float) $percent)->unique();

        return [
            'product_id' => $productId,
            'product' => $products[$productId] ?? 'Producto eliminado',
            'units' => $units,
            'percent' => $percents->count() === 1 ? $percents->first() : null,
            'base' => round($base, 2),
            'gross' => round($gross, 2),
            'returned' => round($back, 2),
            'net' => round($gross - $back, 2),
        ];
    }

    /**
     * Units returned so far of each product of each sale.
     *
     * @param  Collection<int, mixed>  $saleIds
     * @return array<string, int> "saleId:productId" => units
     */
    private function returnedUnits(Collection $saleIds): array
    {
        $units = [];

        foreach ($saleIds->chunk(500) as $chunk) {
            $rows = DB::table('sale_return_products')
                ->join('sale_returns', 'sale_returns.id', '=', 'sale_return_products.sale_return_id')
                ->whereIn('sale_returns.sale_id', $chunk)
                ->groupBy('sale_returns.sale_id', 'sale_return_products.product_id')
                ->get(['sale_returns.sale_id', 'sale_return_products.product_id', DB::raw('SUM(sale_return_products.quantity) as units')]);

            foreach ($rows as $row) {
                $units["{$row->sale_id}:{$row->product_id}"] = (int) $row->units;
            }
        }

        return $units;
    }
}
