<?php

namespace App\Services;

use App\Models\CashSession;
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
     * The one figure for what a shift sold: every family net of the money given back on its returns, cash included.
     * An open shift is worked out from its sales, a closed one from what it was closed with (shifts closed before
     * card, transfer and other were saved net have those given back taken off here).
     *
     * @param  iterable<CashSession>  $sessions
     * @return array<int, float>
     */
    public function netSales(iterable $sessions): array
    {
        $sessions = collect($sessions);
        $ids = $sessions->pluck('id')->map(fn ($id) => (int) $id)->all();
        $refunds = $this->refunds->forSessionsByGroup($ids);
        $open = $this->forSessions($sessions->where('status', 'open')->pluck('id')->map(fn ($id) => (int) $id)->all());

        $net = [];
        foreach ($sessions as $session) {
            $id = (int) $session->id;
            $given = $refunds[$id];

            $net[$id] = round(match (true) {
                $session->status === 'open' => array_sum($open[$id]) - $given[PaymentMethodGroup::CASH],
                (bool) $session->totals_are_net => (float) $session->total_sales_cash + (float) $session->total_sales_card + (float) $session->total_sales_transfer + (float) $session->total_sales_other - (float) $session->total_refunds_cash,
                default => (float) $session->total_sales_cash + (float) $session->total_sales_card + (float) $session->total_sales_transfer + (float) $session->total_sales_other - array_sum($given),
            }, 2);
        }

        return $net;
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
