<?php

namespace App\Services;

use App\Models\Sale;
use App\Models\SaleProduct;
use App\Models\SaleReturnProduct;
use App\Support\PaymentMethodGroup;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * How much money a return gives back to the customer: the one value the
 * sale detail, the return tickets, the cash close, Finanzas, Inicio and the
 * reports all use (stored in sale_return_products.refund_amount).
 *
 * Each line of the sale is worth its share of what the customer actually
 * paid (sales.total, after taxes and the sale discount), weighted by its
 * value with taxes (the price itself, when the prices carry their IVA). A return refunds that share in proportion to the units,
 * counted cumulatively and in whole cents, so returning everything gives
 * back exactly sales.total — never a peso more or less.
 */
class SaleRefunds
{
    /**
     * @param  array<int, int>  $quantities  product_id => units returned now
     * @param  array<int, int>  $alreadyReturned  product_id => units returned before
     * @return array<int, string> product_id => money refunded now, as "12345.67"
     */
    public function refundsFor(Sale $sale, array $quantities, array $alreadyReturned = []): array
    {
        $shares = $this->lineShares($sale);
        $refunds = [];

        foreach ($quantities as $productId => $quantity) {
            $line = $shares[$productId] ?? null;
            if ($line === null || $line['quantity'] <= 0) {
                $refunds[$productId] = '0.00';

                continue;
            }

            $before = min($line['quantity'], (int) ($alreadyReturned[$productId] ?? 0));
            $after = min($line['quantity'], $before + (int) $quantity);
            $cents = $this->portion($line['cents'], $after, $line['quantity']) - $this->portion($line['cents'], $before, $line['quantity']);

            $refunds[$productId] = self::money($cents);
        }

        return $refunds;
    }

    /**
     * What every return of a sale gave back, for the ones that did not store it (returns older than refund_amount),
     * worked out once for the whole sale. The figure of a return that already happened is never changed: a sale
     * priced with the IVA on top gave back the price plus the IVA of the product, as it did then, discount aside;
     * a sale priced with the IVA included was always returned with a stored refund, and is worked out like a new one.
     *
     * @return array<int, array<int, float>> return id => product id => money refunded
     */
    public function refundsOfStoredReturns(Sale $sale): array
    {
        $sale->loadMissing(['saleProducts', 'saleReturns.products']);
        $lines = $sale->saleProducts->keyBy('product_id');
        $before = [];
        $refunds = [];

        foreach ($sale->saleReturns->sortBy('id') as $return) {
            $units = [];
            foreach ($return->products as $product) {
                $units[(int) $product->id] = (int) $product->pivot->quantity;
            }

            if ($sale->prices_include_vat) {
                $refunds[$return->id] = array_map('floatval', $this->refundsFor($sale, $units, $before));
            } else {
                $refunds[$return->id] = [];
                foreach ($return->products as $product) {
                    $refunds[$return->id][(int) $product->id] = (float) ($lines->get($product->id)->price ?? 0) * $units[(int) $product->id] * (1 + ($product->tax ?? 0) / 100);
                }
            }

            foreach ($units as $productId => $quantity) {
                $before[$productId] = ($before[$productId] ?? 0) + $quantity;
            }
        }

        return $refunds;
    }

    /**
     * Limits a sales query to the sales whose money came in: completed ones and
     * those later returned in full (status «cancelled» because of their returns).
     * Their refunds are taken off separately, on the day each return happened,
     * so a sale returned in full adds up to zero instead of being taken off twice.
     *
     * @param  Builder|\Illuminate\Database\Eloquent\Builder<Sale>  $query
     */
    public static function onlyCountedSales($query, string $table = 'sales'): void
    {
        $query->where(fn ($q) => $q->where("{$table}.status", 'completed')->orWhere(fn ($q) => $q
            ->where("{$table}.status", 'cancelled')
            ->whereExists(fn ($sub) => $sub->select(DB::raw(1))->from('sale_returns')->whereColumn('sale_returns.sale_id', "{$table}.id"))));
    }

    /**
     * A subquery for ->addSelect(['returned_total' => ...]) on a sales query: the money given back
     * on each sale's returns, so lists can show what the sale is worth now.
     */
    public static function returnedTotalSubquery(): \Illuminate\Database\Eloquent\Builder
    {
        return SaleReturnProduct::query()
            ->join('sale_returns', 'sale_returns.id', '=', 'sale_return_products.sale_return_id')
            ->whereColumn('sale_returns.sale_id', 'sales.id')
            ->selectRaw('COALESCE(SUM(sale_return_products.refund_amount), 0)');
    }

    /**
     * Refunds registered in a period (by the date of the return), as money given back.
     *
     * @return Builder rows of sale_return_products joined to their return and sale
     */
    public function refundsBetween(\DateTimeInterface|string $from, \DateTimeInterface|string $to, ?int $branchId = null, ?int $tenantId = null): Builder
    {
        return DB::table('sale_return_products as srp')
            ->join('sale_returns as sr', 'srp.sale_return_id', '=', 'sr.id')
            ->join('sales as s', 'sr.sale_id', '=', 's.id')
            ->whereNull('s.deleted_at')
            ->whereNull('s.credit_sale_id')
            ->whereBetween('sr.created_at', [$from, $to])
            ->when($tenantId, fn ($q, $id) => $q->where('s.tenant_id', $id))
            ->when($branchId, fn ($q, $id) => $q->where('s.branch_id', $id));
    }

    /**
     * Money given back on the returns registered in a cash session, by the family of the method each sale was paid with.
     *
     * @return array{cash: float, card: float, transfer: float, other: float}
     */
    public function forSessionByGroup(int $sessionId): array
    {
        $byMethod = SaleReturnProduct::query()
            ->join('sale_returns', 'sale_returns.id', '=', 'sale_return_products.sale_return_id')
            ->join('sales', 'sales.id', '=', 'sale_returns.sale_id')
            ->whereNull('sales.deleted_at')
            ->where('sale_returns.cash_session_id', $sessionId)
            ->selectRaw('sales.payment_method as payment_method, SUM(sale_return_products.refund_amount) as total')
            ->groupBy('sales.payment_method')
            ->toBase()
            ->get();

        $totals = ['cash' => 0.0, 'card' => 0.0, 'transfer' => 0.0, 'other' => 0.0];
        foreach ($byMethod as $row) {
            $totals[PaymentMethodGroup::of((string) $row->payment_method)] += (float) $row->total;
        }

        return array_map(fn (float $total) => round($total, 2), $totals);
    }

    public function refundedBetween(\DateTimeInterface|string $from, \DateTimeInterface|string $to, ?int $branchId = null, ?int $tenantId = null): float
    {
        return (float) $this->refundsBetween($from, $to, $branchId, $tenantId)->sum('srp.refund_amount');
    }

    /** Purchase cost of the units that came back in a period: they no longer count as sold. */
    public function returnedCostBetween(\DateTimeInterface|string $from, \DateTimeInterface|string $to, ?int $branchId = null, ?int $tenantId = null): float
    {
        return (float) $this->refundsBetween($from, $to, $branchId, $tenantId)
            ->join('sale_products as sp', fn ($join) => $join->on('sp.sale_id', '=', 's.id')->on('sp.product_id', '=', 'srp.product_id'))
            ->join('products as p', 'p.id', '=', 'srp.product_id')
            ->sum(DB::raw('srp.quantity * COALESCE(sp.purchase_price_snapshot, p.purchase_price, 0)'));
    }

    /**
     * Units of each product already returned from a sale.
     *
     * @return array<int, int>
     */
    public function returnedQuantities(Sale $sale): array
    {
        return SaleReturnProduct::query()
            ->whereIn('sale_return_id', $sale->saleReturns()->pluck('id'))
            ->selectRaw('product_id, SUM(quantity) as units')
            ->groupBy('product_id')
            ->pluck('units', 'product_id')
            ->map(fn ($units) => (int) $units)
            ->all();
    }

    /**
     * Each line's share of sales.total in cents; the shares add up to it exactly.
     *
     * @return array<int, array{quantity: int, cents: int}>
     */
    private function lineShares(Sale $sale): array
    {
        $sale->loadMissing(['saleProducts.product' => fn ($query) => $query->withTrashed()]);
        $totalCents = self::cents($sale->total);

        $weights = $sale->saleProducts->mapWithKeys(fn (SaleProduct $line) => [
            $line->product_id => self::cents($line->price) * (int) $line->quantity * ($sale->prices_include_vat ? 100 : 100 + (float) ($line->tax_rate ?? $line->product?->tax ?? 0)),
        ])->all();
        $weightSum = array_sum($weights);

        $shares = [];
        $assigned = 0;
        $lastProductId = array_key_last($weights);
        foreach ($sale->saleProducts as $line) {
            $cents = $line->product_id === $lastProductId
                ? $totalCents - $assigned
                : ($weightSum > 0 ? (int) round($totalCents * $weights[$line->product_id] / $weightSum) : 0);
            $assigned += $cents;
            $shares[$line->product_id] = ['quantity' => (int) $line->quantity, 'cents' => $cents];
        }

        return $shares;
    }

    private function portion(int $cents, int $units, int $of): int
    {
        return $units >= $of ? $cents : (int) round($cents * $units / $of);
    }

    private static function cents(string|int|float|null $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    private static function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
