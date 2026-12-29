<?php

namespace App\Services\Credit;

use App\Models\CashSession;
use App\Support\PaymentMethodGroup;
use App\Tenancy\TenantManager;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Income that credit payments (abonos) bring in, counted on the day each abono
 * is registered. A credit sale itself brings no income: its money arrives only
 * through its abonos, so every revenue report leaves sales linked to a credit
 * out (sales.credit_sale_id) and adds what this class reports instead.
 *
 * The queries are raw DB::table() ones, so they scope the tenant by hand.
 */
class CreditPaymentIncome
{
    public function __construct(private TenantManager $tenants) {}

    public function total(DateTimeInterface|string $from, DateTimeInterface|string $to, ?int $branchId = null): float
    {
        return (float) $this->payments($from, $to, $branchId)->sum('cp.amount');
    }

    /**
     * @return Collection<int, \stdClass> rows of payment_method (string), count (int) and total (float)
     */
    public function byMethod(DateTimeInterface|string $from, DateTimeInterface|string $to, ?int $branchId = null): Collection
    {
        /** @var Collection<int, \stdClass> $rows */
        $rows = $this->payments($from, $to, $branchId)
            ->selectRaw('cp.payment_method as payment_method, COUNT(*) as count, SUM(cp.amount) as total')
            ->groupBy('cp.payment_method')
            ->get()
            ->map(fn ($row) => (object) [
                'payment_method' => (string) $row->payment_method,
                'count' => (int) $row->count,
                'total' => (float) $row->total,
            ]);

        return $rows;
    }

    /**
     * @return Collection<string, float> Y-m-d => income of that day
     */
    public function byDay(DateTimeInterface|string $from, DateTimeInterface|string $to, ?int $branchId = null): Collection
    {
        return $this->payments($from, $to, $branchId)
            ->selectRaw('DATE(cp.payment_date) as day, SUM(cp.amount) as total')
            ->groupBy(DB::raw('DATE(cp.payment_date)'))
            ->get()
            ->mapWithKeys(fn ($row) => [(string) $row->day => (float) $row->total]);
    }

    /**
     * @return Collection<int, float> branch id => income of that branch
     */
    public function byBranch(DateTimeInterface|string $from, DateTimeInterface|string $to): Collection
    {
        return $this->payments($from, $to)
            ->selectRaw('cs.branch_id as branch_id, SUM(cp.amount) as total')
            ->groupBy('cs.branch_id')
            ->get()
            ->mapWithKeys(fn ($row) => [(int) $row->branch_id => (float) $row->total]);
    }

    /**
     * Abonos are credited to the seller who granted the credit.
     *
     * @return Collection<int, float> seller id => income of that seller's credits
     */
    public function bySeller(DateTimeInterface|string $from, DateTimeInterface|string $to, ?int $branchId = null): Collection
    {
        return $this->payments($from, $to, $branchId)
            ->selectRaw('cs.seller_id as seller_id, SUM(cp.amount) as total')
            ->groupBy('cs.seller_id')
            ->get()
            ->mapWithKeys(fn ($row) => [(int) $row->seller_id => (float) $row->total]);
    }

    /**
     * @return Collection<int, \stdClass> rows of seller_id (int), branch_id (int) and total (float)
     */
    public function bySellerAndBranch(DateTimeInterface|string $from, DateTimeInterface|string $to, ?int $branchId = null): Collection
    {
        /** @var Collection<int, \stdClass> $rows */
        $rows = $this->payments($from, $to, $branchId)
            ->selectRaw('cs.seller_id as seller_id, cs.branch_id as branch_id, SUM(cp.amount) as total')
            ->groupBy('cs.seller_id', 'cs.branch_id')
            ->get()
            ->map(fn ($row) => (object) ['seller_id' => (int) $row->seller_id, 'branch_id' => (int) $row->branch_id, 'total' => (float) $row->total]);

        return $rows;
    }

    /**
     * @return Collection<int, \stdClass> rows of branch_id (int), payment_method (string), count (int) and total (float)
     */
    public function byBranchAndMethod(DateTimeInterface|string $from, DateTimeInterface|string $to, ?int $branchId = null): Collection
    {
        /** @var Collection<int, \stdClass> $rows */
        $rows = $this->payments($from, $to, $branchId)
            ->selectRaw('cs.branch_id as branch_id, cp.payment_method as payment_method, COUNT(*) as count, SUM(cp.amount) as total')
            ->groupBy('cs.branch_id', 'cp.payment_method')
            ->get()
            ->map(fn ($row) => (object) [
                'branch_id' => (int) $row->branch_id,
                'payment_method' => (string) $row->payment_method,
                'count' => (int) $row->count,
                'total' => (float) $row->total,
            ]);

        return $rows;
    }

    /**
     * Cost of the goods behind the abonos of the period: each abono carries the
     * share of the credit's cost that it pays for, so margin follows the money.
     */
    public function cost(DateTimeInterface|string $from, DateTimeInterface|string $to, ?int $branchId = null): float
    {
        $itemsCost = '(SELECT COALESCE(SUM(csi.quantity * COALESCE(csi.purchase_price_snapshot, p.purchase_price)), 0)
            FROM credit_sale_items csi LEFT JOIN products p ON p.id = csi.product_id
            WHERE csi.credit_sale_id = cs.id)';

        return (float) $this->payments($from, $to, $branchId)
            ->selectRaw("COALESCE(SUM(cp.amount * {$itemsCost} / NULLIF(cs.total_amount, 0)), 0) as cost")
            ->value('cost');
    }

    /**
     * Abonos a cashier took during a cash session: the same user, in the
     * session's branch, while it was open.
     */
    public function forSession(CashSession $session): Builder
    {
        return $this->query()
            ->where('cp.registered_by', $session->opened_by_user_id)
            ->where('cs.branch_id', $session->branch_id)
            ->where('cp.payment_date', '>=', $session->opened_at)
            ->when($session->closed_at, fn ($q, $closedAt) => $q->where('cp.payment_date', '<=', $closedAt));
    }

    /**
     * @return Collection<int, \stdClass> rows of payment_method (string), count (int) and total (float)
     */
    public function forSessionByMethod(CashSession $session): Collection
    {
        /** @var Collection<int, \stdClass> $rows */
        $rows = $this->forSession($session)
            ->selectRaw('cp.payment_method as payment_method, COUNT(*) as count, SUM(cp.amount) as total')
            ->groupBy('cp.payment_method')
            ->get()
            ->map(fn ($row) => (object) [
                'payment_method' => (string) $row->payment_method,
                'count' => (int) $row->count,
                'total' => (float) $row->total,
            ]);

        return $rows;
    }

    /**
     * Ids of the cash-in movements that older abonos left in a session although
     * their money never went into the drawer (anything but cash). Expected cash
     * and the movement lists leave them out.
     *
     * @return list<int>
     */
    public function nonCashMovementIds(int $sessionId): array
    {
        return DB::table('cash_movements as cm')
            ->join('credit_payments as cp', 'cp.id', '=', 'cm.reference_id')
            ->where('cm.session_id', $sessionId)
            ->where('cm.type', 'cash_in')
            ->where('cm.reference_type', 'credit_payment')
            ->tap(fn ($query) => PaymentMethodGroup::whereCash($query, 'cp.payment_method', true))
            ->pluck('cm.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function payments(DateTimeInterface|string $from, DateTimeInterface|string $to, ?int $branchId = null): Builder
    {
        return $this->query()
            ->whereBetween('cp.payment_date', [$from, $to])
            ->when($branchId, fn ($q) => $q->where('cs.branch_id', $branchId));
    }

    private function query(): Builder
    {
        return DB::table('credit_payments as cp')
            ->join('credit_sales as cs', 'cs.id', '=', 'cp.credit_sale_id')
            ->when($this->tenants->id(), fn ($q, $tid) => $q->where('cp.tenant_id', $tid));
    }
}
