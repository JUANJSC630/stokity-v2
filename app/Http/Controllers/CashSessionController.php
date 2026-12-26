<?php

namespace App\Http\Controllers;

use App\Models\BusinessSetting;
use App\Models\CashMovement;
use App\Models\CashSession;
use App\Models\PaymentMethod;
use App\Models\Sale;
use App\Models\User;
use App\Services\Credit\CreditPaymentIncome;
use App\Services\SaleRefunds;
use App\Support\PaymentMethodGroup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class CashSessionController extends Controller
{
    /**
     * GET /cash-sessions/current — JSON for POS
     */
    public function currentSession()
    {
        $user = Auth::user();
        $settings = BusinessSetting::getSettings();

        $session = $user->branch_id
            ? CashSession::getOpenForUser($user->id, $user->branch_id)
            : null;

        return response()->json([
            'session' => $session ? $session->load(['branch:id,name', 'openedBy:id,name']) : null,
            'requireCashSession' => (bool) $settings->require_cash_session,
        ]);
    }

    /**
     * GET /cash-sessions — History list
     */
    public function index(Request $request)
    {
        $user = Auth::user();
        $query = CashSession::with(['branch:id,name', 'openedBy:id,name', 'closedBy:id,name'])
            ->latest('opened_at');

        // cash_sessions.view_all controls whose sessions, data_scope which branch(es), and
        // cash_sessions.close_any adds the open ones of others — see CashSession::scopeVisibleTo().
        $query->visibleTo($user);

        if (! $user->isRestrictedToOwnBranch() && $request->filled('branch_id')) {
            $query->where('branch_id', $request->branch_id);
        }

        if ($request->filled('date_from')) {
            $query->whereDate('opened_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('opened_at', '<=', $request->date_to);
        }

        $sessions = $query->paginate(20)->withQueryString();

        $liveTotals = $this->liveTotals($sessions->getCollection(), $user->can('cash_sessions.view_expected'));
        $sessions->through(fn (CashSession $session) => array_merge($session->toArray(), $liveTotals[$session->id] ?? []));

        $availableBranches = ! $user->isRestrictedToOwnBranch()
            ? \App\Models\Branch::where('status', true)->get(['id', 'name'])
            : [];

        return Inertia::render('cash-sessions/index', [
            'sessions' => $sessions,
            'filters' => $request->only(['date_from', 'date_to', 'branch_id']),
            'availableBranches' => $availableBranches,
            'isAdmin' => ! $user->isRestrictedToOwnBranch(),
        ]);
    }

    /**
     * POST /cash-sessions — Open a new session (apertura)
     */
    public function store(Request $request)
    {
        $user = Auth::user();

        if (! $user->branch_id) {
            return back()->withErrors(['branch' => 'Tu usuario no tiene sucursal asignada.']);
        }

        $validated = $request->validate([
            'opening_amount' => 'required|numeric|min:0',
            'opening_notes' => 'nullable|string|max:500',
        ]);

        try {
            DB::transaction(function () use ($user, $validated) {
                // Lock para serializar apertura — evita dos sesiones abiertas simultáneas
                $existing = CashSession::where('opened_by_user_id', $user->id)
                    ->where('branch_id', $user->branch_id)
                    ->where('status', 'open')
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    throw new \RuntimeException('Ya tienes una sesión de caja abierta.');
                }

                CashSession::create([
                    'branch_id' => $user->branch_id,
                    'opened_by_user_id' => $user->id,
                    'status' => 'open',
                    'opening_amount' => $validated['opening_amount'],
                    'opening_notes' => $validated['opening_notes'] ?? null,
                    'opened_at' => now()->setTimezone('America/Bogota'),
                ]);
            });
        } catch (\RuntimeException $e) {
            return back()->withErrors(['session' => $e->getMessage()]);
        }

        return redirect()->route('pos.index')->with('success', 'Caja abierta correctamente.');
    }

    /**
     * GET /cash-sessions/{session} — Arqueo / reporte de sesión
     */
    public function show(CashSession $session)
    {
        $user = Auth::user();

        abort_unless($session->isVisibleTo($user), 403, 'No tienes acceso a esta sesión.');

        $session->load(['branch:id,name', 'openedBy:id,name', 'closedBy:id,name']);

        $movements = $this->drawerMovements($session);

        // Build sales detail by payment method
        $paymentMethodNames = PaymentMethod::pluck('name', 'code');
        $salesDetail = $this->buildSalesDetail($session->id, $paymentMethodNames->toArray());

        $isBlind = $session->status === 'open' && ! $user->can('cash_sessions.view_expected');

        return Inertia::render('cash-sessions/show', [
            'session' => $session,
            'movements' => $isBlind ? $this->withoutAmounts($movements) : $movements,
            'salesDetail' => $isBlind ? $this->withoutSalesTotals($salesDetail) : $salesDetail,
            'refundsByGroup' => $isBlind ? null : $this->refundsByGroup($session->id),
            'creditPaymentRows' => $this->creditPaymentRows($session, $paymentMethodNames->toArray(), $isBlind),
            'isBlind' => $isBlind,
            'canClose' => $session->canBeClosedBy($user),
        ]);
    }

    /**
     * GET /cash-sessions/{session}/close — Cierre form
     */
    public function closeForm(CashSession $session)
    {
        $user = Auth::user();

        if ($session->status !== 'open') {
            return redirect()->route('cash-sessions.show', $session)->withErrors(['session' => 'Esta sesión ya fue cerrada.']);
        }

        abort_unless($session->canBeClosedBy($user), 403, 'No tienes acceso a esta sesión.');

        $session->load(['branch:id,name', 'openedBy:id,name']);
        $movements = $this->drawerMovements($session);
        $paymentMethodNames = PaymentMethod::pluck('name', 'code');
        $salesSummary = $this->buildSalesDetail($session->id, $paymentMethodNames->toArray());
        $totalSales = collect($salesSummary)->sum('total');

        // Expected cash (for non-blind display) — includes refunds
        $totalRefunds = $this->calculateCashRefunds($session->id);
        $expectedCash = $this->expectedCash($session);

        $isBlind = ! $user->can('cash_sessions.view_expected');

        return Inertia::render('cash-sessions/close', [
            'session' => $session,
            'movements' => $isBlind ? $this->withoutAmounts($movements) : $movements,
            'salesSummary' => $isBlind ? $this->withoutSalesTotals($salesSummary) : $salesSummary,
            'totalSales' => $isBlind ? null : $totalSales,
            'expectedCash' => $isBlind ? null : $expectedCash,
            'cashRefunds' => $isBlind ? null : $totalRefunds,
            'refundsByGroup' => $isBlind ? null : $this->refundsByGroup($session->id),
            'creditPaymentRows' => $this->creditPaymentRows($session, $paymentMethodNames->toArray(), $isBlind),
            'isBlind' => $isBlind,
        ]);
    }

    /**
     * POST /cash-sessions/{session}/close — Process cierre
     */
    public function close(Request $request, CashSession $session)
    {
        $user = Auth::user();

        if ($session->status !== 'open') {
            return back()->withErrors(['session' => 'Esta sesión ya fue cerrada.']);
        }

        abort_unless($session->canBeClosedBy($user), 403, 'No tienes acceso a esta sesión.');

        $validated = $request->validate([
            'closing_amount_declared' => 'required|numeric|min:0',
            'closing_notes' => 'nullable|string|max:500',
        ]);

        DB::transaction(function () use ($session, $user, $validated) {
            // Lock session to prevent concurrent close and ensure consistent totals
            $session = CashSession::lockForUpdate()->findOrFail($session->id);

            if ($session->status !== 'open') {
                throw new \RuntimeException('Esta sesión ya fue cerrada.');
            }

            // Aggregate sales by payment method group
            $salesByMethod = Sale::where('session_id', $session->id)
                ->tap(fn ($q) => SaleRefunds::onlyCountedSales($q))
                ->whereNull('credit_sale_id')
                ->selectRaw('payment_method, SUM(total) as total, COUNT(*) as count')
                ->groupBy('payment_method')
                ->get()
                ->keyBy('payment_method');

            $totalSalesCash = 0;
            $totalSalesCard = 0;
            $totalSalesTransfer = 0;
            $totalSalesOther = 0;

            foreach ($salesByMethod as $method => $row) {
                $t = (float) $row->total;
                match (PaymentMethodGroup::of((string) $method)) {
                    PaymentMethodGroup::CASH => $totalSalesCash += $t,
                    PaymentMethodGroup::CARD => $totalSalesCard += $t,
                    PaymentMethodGroup::TRANSFER => $totalSalesTransfer += $t,
                    default => $totalSalesOther += $t,
                };
            }

            // Money given back on other methods comes off what each one collected; the refunds are listed apart
            $refundsByGroup = $this->refundsByGroup($session->id);
            $totalSalesCard -= $refundsByGroup[PaymentMethodGroup::CARD];
            $totalSalesTransfer -= $refundsByGroup[PaymentMethodGroup::TRANSFER];
            $totalSalesOther -= $refundsByGroup[PaymentMethodGroup::OTHER];

            // Cash movements
            $movements = CashMovement::where('session_id', $session->id)->get();
            $nonCashIds = app(CreditPaymentIncome::class)->nonCashMovementIds($session->id);
            $totalCashIn = (float) $movements->where('type', 'cash_in')->whereNotIn('id', $nonCashIds)->sum('amount');
            $totalCashOut = (float) $movements->where('type', 'cash_out')->sum('amount');

            // Cash given back on returns registered while this drawer was open
            $totalRefundsCash = $this->calculateCashRefunds($session->id);

            $expectedCash = (float) $session->opening_amount
                + $totalSalesCash
                + $totalCashIn
                - $totalCashOut
                - $totalRefundsCash;

            $discrepancy = (float) $validated['closing_amount_declared'] - $expectedCash;

            $session->update([
                'closed_by_user_id' => $user->id,
                'status' => 'closed',
                'closed_at' => now()->setTimezone('America/Bogota'),
                'closing_amount_declared' => $validated['closing_amount_declared'],
                'closing_notes' => $validated['closing_notes'] ?? null,
                'total_sales_cash' => $totalSalesCash,
                'total_sales_card' => $totalSalesCard,
                'total_sales_transfer' => $totalSalesTransfer,
                'total_sales_other' => $totalSalesOther,
                'total_cash_in' => $totalCashIn,
                'total_cash_out' => $totalCashOut,
                'total_refunds_cash' => $totalRefundsCash,
                'expected_cash' => $expectedCash,
                'discrepancy' => $discrepancy,
            ]);
        });

        return redirect()->route('cash-sessions.show', $session)->with('success', 'Caja cerrada correctamente.');
    }

    /**
     * POST /cash-sessions/{session}/movements — Add manual cash movement
     */
    public function addMovement(Request $request, CashSession $session)
    {
        $user = Auth::user();

        if (! $user->can('cash_sessions.view_all') && $session->opened_by_user_id !== $user->id) {
            abort(403, 'No tienes acceso a esta sesión.');
        }
        abort_if($user->isRestrictedToOwnBranch() && $session->branch_id !== $user->branch_id, 403, 'No tienes acceso a esta sesión.');

        $validated = $request->validate([
            'type' => 'required|in:cash_in,cash_out',
            'amount' => 'required|numeric|min:1',
            'concept' => 'required|string|max:255',
            'notes' => 'nullable|string|max:500',
        ]);
        $confirmed = $request->boolean('confirm_over_expected');

        try {
            DB::transaction(function () use ($session, $user, $validated, $confirmed) {
                // Re-verify session is still open inside lock to prevent adding movements to a closed session
                $session = CashSession::lockForUpdate()->findOrFail($session->id);

                if ($session->status !== 'open') {
                    throw new \RuntimeException('La sesión ya está cerrada.');
                }

                if ($validated['type'] === 'cash_out') {
                    $this->guardWithdrawal($session, $user, (float) $validated['amount'], $confirmed);
                }

                CashMovement::create([
                    'session_id' => $session->id,
                    'user_id' => $user->id,
                    ...$validated,
                ]);
            });
        } catch (\RuntimeException $e) {
            return back()->withErrors(['session' => $e->getMessage()]);
        }

        $label = $validated['type'] === 'cash_in' ? 'Ingreso registrado.' : 'Retiro registrado.';

        return back()->with('success', $label);
    }

    /**
     * A withdrawal cannot take more than the drawer should hold. Whoever closes blind is refused, without being
     * told how much there is; whoever sees the expected cash may go ahead after confirming it.
     *
     * @throws ValidationException
     */
    private function guardWithdrawal(CashSession $session, User $user, float $amount, bool $confirmed): void
    {
        $expected = $this->expectedCash($session);

        if (round($amount - $expected, 2) <= 0) {
            return;
        }

        if (! $user->can('cash_sessions.view_expected')) {
            throw ValidationException::withMessages([
                'amount' => 'El egreso es mayor que el efectivo de esta caja. Revisa el monto o pídele ayuda a un encargado.',
            ]);
        }

        if (! $confirmed) {
            throw ValidationException::withMessages([
                'over_expected' => 'En esta caja debería haber $'.number_format($expected, 0, ',', '.').' y vas a retirar $'.number_format($amount, 0, ',', '.').'.',
            ]);
        }
    }

    /**
     * A shift that is still open has no saved totals yet (they are written when it closes), so the history shows
     * what it has sold so far, net of what was given back by card, transfer and others like a closed one. Whoever
     * closes blind does not get them, as on the shift page. Sessions are not modified: the figures come apart.
     *
     * @param  \Illuminate\Support\Collection<int, CashSession>  $sessions
     * @return array<int, array{total_sales_cash: float, total_sales_card: float, total_sales_transfer: float, total_sales_other: float}>
     */
    private function liveTotals(\Illuminate\Support\Collection $sessions, bool $canSeeTotals): array
    {
        $ids = $sessions->where('status', 'open')->pluck('id')->map(fn ($id) => (int) $id)->all();

        if (! $canSeeTotals || $ids === []) {
            return [];
        }

        $totals = array_fill_keys($ids, [
            PaymentMethodGroup::CASH => 0.0, PaymentMethodGroup::CARD => 0.0, PaymentMethodGroup::TRANSFER => 0.0, PaymentMethodGroup::OTHER => 0.0,
        ]);

        $rows = Sale::whereIn('session_id', $ids)
            ->tap(fn ($q) => SaleRefunds::onlyCountedSales($q))
            ->whereNull('credit_sale_id')
            ->selectRaw('session_id, payment_method, SUM(total) as total')
            ->groupBy('session_id', 'payment_method')
            ->get();

        foreach ($rows as $row) {
            $totals[(int) data_get($row, 'session_id')][PaymentMethodGroup::of((string) data_get($row, 'payment_method', ''))] += (float) data_get($row, 'total', 0);
        }

        $live = [];
        foreach (app(SaleRefunds::class)->forSessionsByGroup($ids) as $id => $refunds) {
            $live[$id] = [
                'total_sales_cash' => $totals[$id][PaymentMethodGroup::CASH],
                'total_sales_card' => $totals[$id][PaymentMethodGroup::CARD] - $refunds[PaymentMethodGroup::CARD],
                'total_sales_transfer' => $totals[$id][PaymentMethodGroup::TRANSFER] - $refunds[PaymentMethodGroup::TRANSFER],
                'total_sales_other' => $totals[$id][PaymentMethodGroup::OTHER] - $refunds[PaymentMethodGroup::OTHER],
            ];
        }

        return $live;
    }

    /** Cash that should be in the drawer right now: base + cash sales + cash in − cash out − cash refunds. */
    private function expectedCash(CashSession $session): float
    {
        $movements = $this->drawerMovements($session);
        $cashSales = collect($this->buildSalesDetail($session->id))->where('group', PaymentMethodGroup::CASH)->sum('total');

        return round((float) $session->opening_amount
            + $cashSales
            + (float) $movements->where('type', 'cash_in')->sum('amount')
            - (float) $movements->where('type', 'cash_out')->sum('amount')
            - $this->calculateCashRefunds($session->id), 2);
    }

    /**
     * Money given back on the returns registered in the session, by the family of the method each sale was paid with.
     *
     * @return array{cash: float, card: float, transfer: float, other: float}
     */
    private function refundsByGroup(int $sessionId): array
    {
        return app(SaleRefunds::class)->forSessionByGroup($sessionId);
    }

    /**
     * Abonos taken in the session by payment method; a blind cashier gets only how many.
     *
     * @param  array<string, string>  $names
     * @return list<array{method: string, name: string, count: int, total?: float}>
     */
    private function creditPaymentRows(CashSession $session, array $names, bool $isBlind): array
    {
        return app(CreditPaymentIncome::class)->forSessionByMethod($session)
            ->map(fn ($row) => [
                'method' => $row->payment_method,
                'name' => $names[$row->payment_method] ?? ucfirst($row->payment_method),
                'count' => $row->count,
                ...($isBlind ? [] : ['total' => $row->total]),
            ])->values()->all();
    }

    /**
     * The movements of a session that touched the drawer. Abonos paid by any
     * other method than cash no longer create a movement, and the ones older
     * versions did create are left out so the lists and the expected cash agree.
     *
     * @return \Illuminate\Support\Collection<int, \Illuminate\Database\Eloquent\Model>
     */
    private function drawerMovements(CashSession $session): \Illuminate\Support\Collection
    {
        $nonCashIds = app(CreditPaymentIncome::class)->nonCashMovementIds($session->id);

        return $session->movements()->with('user:id,name')->orderBy('created_at')->get()
            ->reject(fn (\Illuminate\Database\Eloquent\Model $movement) => in_array($movement->getKey(), $nonCashIds, true))
            ->values();
    }

    /**
     * Cash given back from this drawer: the refunds of the returns registered while it was open
     * (sale_returns.cash_session_id) of sales paid in cash, with the money each one gave back
     * (SaleRefunds). A return registered on another day leaves from the drawer open that day.
     */
    private function calculateCashRefunds(int $sessionId): float
    {
        return $this->refundsByGroup($sessionId)['cash'];
    }

    /**
     * Build sales detail array grouped by payment method for a session.
     */
    /**
     * A blind close must not let the cashier derive the expected cash, so the
     * per-method totals are dropped and only the number of sales is kept.
     *
     * @param  list<array{method: string, name: string, group: string, count: int, total: float}>  $salesDetail
     * @return list<array{method: string, name: string, count: int}>
     */
    private function withoutSalesTotals(array $salesDetail): array
    {
        return array_map(fn (array $row) => [
            'method' => $row['method'],
            'name' => $row['name'],
            'count' => $row['count'],
        ], $salesDetail);
    }

    /**
     * @param  \Illuminate\Support\Collection<int, \Illuminate\Database\Eloquent\Model>  $movements
     * @return list<array<string, mixed>>
     */
    private function withoutAmounts(\Illuminate\Support\Collection $movements): array
    {
        return $movements->map(fn ($movement) => collect($movement->toArray())->except('amount')->all())->values()->all();
    }

    private function buildSalesDetail(int $sessionId, array $paymentMethodNames = []): array
    {
        $rows = Sale::where('session_id', $sessionId)
            ->tap(fn ($q) => SaleRefunds::onlyCountedSales($q))
            ->whereNull('credit_sale_id')
            ->selectRaw('payment_method, SUM(total) as total, COUNT(*) as count')
            ->groupBy('payment_method')
            ->get();

        return $rows->map(function ($row) use ($paymentMethodNames) {
            $method = (string) data_get($row, 'payment_method', '');

            return [
                'method' => $method,
                'name' => $paymentMethodNames[$method] ?? ucfirst($method),
                'group' => PaymentMethodGroup::of($method),
                'count' => (int) data_get($row, 'count', 0),
                'total' => (float) data_get($row, 'total', 0),
            ];
        })->toArray();
    }
}
