<?php

namespace App\Services;

use App\Models\CreditPayment;
use App\Models\Sale;
use App\Support\PaymentMethodGroup;
use Illuminate\Database\Eloquent\Builder;

/**
 * Cash that no drawer accounts for: sales charged and abonos taken in cash while
 * whoever registered them had no cash session open. Only possible in a business
 * that does not require one (require_cash_session).
 */
class CashOutsideDrawers
{
    public const MAX_ROWS = 500;

    /**
     * @return array{rows: list<array<string, mixed>>, totals: array{sales: float, credit_payments: float, total: float}, truncated: bool}
     */
    public function between(string $from, string $to, ?int $branchId = null): array
    {
        $range = [$from.' 00:00:00', $to.' 23:59:59'];

        $sales = Sale::query()
            ->tap(fn ($query) => SaleRefunds::onlyCountedSales($query))
            ->whereNull('credit_sale_id')
            ->whereNull('session_id')
            ->whereIn('payment_method', PaymentMethodGroup::CASH_CODES)
            ->whereBetween('date', $range)
            ->when($branchId, fn ($query) => $query->where('branch_id', $branchId));

        $abonos = CreditPayment::query()
            ->whereNull('cash_movement_id')
            ->whereIn('payment_method', PaymentMethodGroup::CASH_CODES)
            ->whereBetween('payment_date', $range)
            ->when($branchId, fn (Builder $query) => $query->whereHas('creditSale', fn (Builder $credit) => $credit->where('branch_id', $branchId)));

        $salesTotal = (float) (clone $sales)->sum('total');
        $abonosTotal = (float) (clone $abonos)->sum('amount');

        $rows = (clone $sales)->with(['branch:id,name', 'seller:id,name'])->latest('date')->limit(self::MAX_ROWS + 1)->get()
            ->map(fn (Sale $sale) => [
                'type' => 'sale',
                'id' => $sale->id,
                'code' => $sale->code,
                'date' => $sale->date,
                'branch' => $sale->branch?->name,
                'user' => $sale->seller?->name,
                'amount' => (float) $sale->total,
            ])
            ->toBase()
            ->concat((clone $abonos)->with(['creditSale:id,code,branch_id', 'creditSale.branch:id,name', 'registeredBy:id,name'])
                ->latest('payment_date')->limit(self::MAX_ROWS + 1)->get()
                ->map(fn (CreditPayment $abono) => [
                    'type' => 'credit_payment',
                    'id' => $abono->credit_sale_id,
                    'code' => $abono->creditSale->code,
                    'date' => $abono->payment_date,
                    'branch' => $abono->creditSale->branch->name,
                    'user' => $abono->registeredBy->name,
                    'amount' => (float) $abono->amount,
                ]))
            ->sortByDesc('date')
            ->values();

        return [
            'rows' => $rows->take(self::MAX_ROWS)->all(),
            'totals' => ['sales' => $salesTotal, 'credit_payments' => $abonosTotal, 'total' => $salesTotal + $abonosTotal],
            'truncated' => $rows->count() > self::MAX_ROWS,
        ];
    }
}
