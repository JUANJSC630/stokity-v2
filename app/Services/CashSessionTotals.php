<?php

namespace App\Services;

use App\Models\Sale;
use App\Support\PaymentMethodGroup;

/**
 * What a cash session collected by payment family. Cash is what was sold; the other families are net of the
 * money given back on returns registered in the session, which is listed apart. The close writes these figures and
 * every screen reads them from here, so a shift closed before they were saved net shows the same as a new one.
 */
class CashSessionTotals
{
    public function __construct(private readonly SaleRefunds $refunds) {}

    /**
     * @return array{cash: float, card: float, transfer: float, other: float}
     */
    public function forSession(int $sessionId): array
    {
        return $this->forSessions([$sessionId])[$sessionId];
    }

    /**
     * @param  list<int>  $sessionIds
     * @return array<int, array{cash: float, card: float, transfer: float, other: float}>
     */
    public function forSessions(array $sessionIds): array
    {
        if ($sessionIds === []) {
            return [];
        }

        $totals = array_fill_keys($sessionIds, [
            PaymentMethodGroup::CASH => 0.0, PaymentMethodGroup::CARD => 0.0, PaymentMethodGroup::TRANSFER => 0.0, PaymentMethodGroup::OTHER => 0.0,
        ]);

        $rows = Sale::whereIn('session_id', $sessionIds)
            ->tap(fn ($q) => SaleRefunds::onlyCountedSales($q))
            ->whereNull('credit_sale_id')
            ->selectRaw('session_id, payment_method, SUM(total) as total')
            ->groupBy('session_id', 'payment_method')
            ->get();

        foreach ($rows as $row) {
            $totals[(int) data_get($row, 'session_id')][PaymentMethodGroup::of((string) data_get($row, 'payment_method', ''))] += (float) data_get($row, 'total', 0);
        }

        foreach ($this->refunds->forSessionsByGroup($sessionIds) as $id => $given) {
            foreach ([PaymentMethodGroup::CARD, PaymentMethodGroup::TRANSFER, PaymentMethodGroup::OTHER] as $group) {
                $totals[$id][$group] = round($totals[$id][$group] - $given[$group], 2);
            }
        }

        return $totals;
    }

    /**
     * The columns of cash_sessions each family is saved in.
     *
     * @param  array{cash: float, card: float, transfer: float, other: float}  $totals
     * @return array{total_sales_cash: float, total_sales_card: float, total_sales_transfer: float, total_sales_other: float}
     */
    public static function asColumns(array $totals): array
    {
        return [
            'total_sales_cash' => $totals[PaymentMethodGroup::CASH],
            'total_sales_card' => $totals[PaymentMethodGroup::CARD],
            'total_sales_transfer' => $totals[PaymentMethodGroup::TRANSFER],
            'total_sales_other' => $totals[PaymentMethodGroup::OTHER],
        ];
    }
}
