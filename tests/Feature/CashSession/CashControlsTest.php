<?php

use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\CashMovement;
use App\Models\CashSession;
use App\Models\Category;
use App\Models\Client;
use App\Models\CreditPayment;
use App\Models\CreditSale;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleProduct;
use App\Models\SaleReturn;
use App\Models\SaleReturnProduct;
use Carbon\Carbon;

/**
 * Money that leaves the drawer, drawers of other people, and cash that no
 * drawer accounts for.
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-24 15:00:00'));
    BusinessSetting::factory()->create(['require_cash_session' => false]);
    foreach (['cash' => 'Efectivo', 'debit_card' => 'Tarjeta débito', 'nequi' => 'Nequi', 'bank_transfer' => 'Transferencia Bancaria'] as $code => $name) {
        PaymentMethod::factory()->create(['code' => $code, 'name' => $name, 'is_active' => true]);
    }

    $this->branch = Branch::factory()->create(['status' => true]);
    $this->seller = vendedorUser($this->branch);
    $this->manager = managerUser($this->branch);
    $this->admin = adminUser($this->branch);
    $this->client = Client::factory()->create();
    $this->product = Product::factory()->create([
        'branch_id' => $this->branch->id, 'category_id' => Category::factory()->create()->id,
        'sale_price' => 5000, 'tax' => 0, 'stock' => 50, 'reserved_stock' => 0, 'type' => 'producto', 'status' => true,
    ]);
    $this->session = controlsSession($this->seller);
});

afterEach(function () {
    Carbon::setTestNow();
});

function controlsSession($user, array $attributes = []): CashSession
{
    return CashSession::factory()->create([
        'branch_id' => $user->branch_id, 'opened_by_user_id' => $user->id, 'status' => 'open',
        'opening_amount' => 70000, 'opened_at' => now()->subHour(), ...$attributes,
    ]);
}

function controlsSale(float $total, string $method, array $attributes = []): Sale
{
    $sale = Sale::factory()->create([
        'branch_id' => test()->branch->id, 'seller_id' => test()->seller->id, 'client_id' => test()->client->id,
        'status' => 'completed', 'payment_method' => $method, 'net' => $total, 'tax' => 0, 'total' => $total,
        'amount_paid' => $total, 'change_amount' => 0, 'date' => now(), 'session_id' => test()->session->id, ...$attributes,
    ]);
    SaleProduct::factory()->create(['sale_id' => $sale->id, 'product_id' => test()->product->id, 'quantity' => 1, 'price' => $total, 'subtotal' => $total]);

    return $sale;
}

function controlsReturn(Sale $sale): void
{
    $return = SaleReturn::create(['sale_id' => $sale->id, 'user_id' => test()->seller->id, 'reason' => 'x']);
    $return->forceFill(['cash_session_id' => test()->session->id])->save();
    SaleReturnProduct::create([
        'sale_return_id' => $return->id, 'product_id' => test()->product->id, 'quantity' => 1,
        'effective_price' => $sale->total, 'refund_amount' => $sale->total,
    ]);
    $sale->update(['status' => 'cancelled']);
}

function controlsCredit(array $attributes = []): CreditSale
{
    return CreditSale::create([
        'client_id' => test()->client->id, 'branch_id' => test()->branch->id, 'seller_id' => test()->seller->id,
        'code' => 'CR-'.(CreditSale::max('id') + 1), 'type' => 'due_date', 'status' => 'active',
        'total_amount' => 50000, 'balance' => 50000, ...$attributes,
    ]);
}

function controlsWithdraw($user, CashSession $session, float $amount, array $extra = [])
{
    return test()->actingAs($user)->post(route('cash-sessions.movements.store', $session), [
        'type' => 'cash_out', 'amount' => $amount, 'concept' => 'Pago proveedor', ...$extra,
    ]);
}

describe('withdrawals above the cash in the drawer', function () {
    it('rejects them on a blind close without telling how much there is', function () {
        controlsWithdraw($this->seller, $this->session, 9000000, ['confirm_over_expected' => true])
            ->assertSessionHasErrors('amount');

        expect(session('errors')->first('amount'))->not->toContain('70')
            ->and(CashMovement::count())->toBe(0);
    });

    it('asks whoever sees the expected cash to confirm', function (string $role) {
        $user = $this->{$role};
        $session = controlsSession($user);

        controlsWithdraw($user, $session, 80000)->assertSessionHasErrors('over_expected');
        expect(session('errors')->first('over_expected'))->toContain('$70.000')
            ->and(CashMovement::count())->toBe(0);

        controlsWithdraw($user, $session, 80000, ['confirm_over_expected' => true])->assertSessionHasNoErrors();
        expect(CashMovement::count())->toBe(1);
    })->with(['manager', 'admin']);

    it('allows them up to the last peso, counting sales, deposits and refunds', function () {
        controlsSale(10000, 'cash');
        controlsSale(99000, 'nequi');
        controlsReturn(controlsSale(4000, 'cash'));
        CashMovement::create(['session_id' => $this->session->id, 'user_id' => $this->seller->id, 'type' => 'cash_in', 'amount' => 5000, 'concept' => 'x']);

        controlsWithdraw($this->seller, $this->session, 85001)->assertSessionHasErrors('amount');
        controlsWithdraw($this->seller, $this->session, 85000)->assertSessionHasNoErrors();
    });
});

describe('drawers of other people', function () {
    it('lists the open ones to who can close any, and never the closed ones', function () {
        controlsSession($this->admin, ['status' => 'closed', 'closed_at' => now()]);
        controlsSession(vendedorUser(Branch::factory()->create()));

        $this->actingAs($this->manager)->get(route('cash-sessions.index'))
            ->assertInertia(fn ($page) => $page->where('sessions.total', 1)->where('sessions.data.0.id', $this->session->id));
        $this->actingAs($this->manager)->get(route('cash-sessions.show', $this->session))
            ->assertOk()->assertInertia(fn ($page) => $page->where('canClose', true));

        $this->session->update(['status' => 'closed', 'closed_at' => now(), 'closed_by_user_id' => $this->seller->id]);
        $this->actingAs($this->manager)->get(route('cash-sessions.show', $this->session))->assertForbidden();
    });

    it('closes one of them and still sees its result', function () {
        controlsSale(10000, 'cash');

        $this->actingAs($this->manager)->followingRedirects()
            ->post(route('cash-sessions.close', $this->session), ['closing_amount_declared' => 80000])
            ->assertOk()->assertInertia(fn ($page) => $page->component('cash-sessions/show')->where('canClose', false));

        expect($this->session->fresh())
            ->status->toBe('closed')
            ->closed_by_user_id->toBe($this->manager->id)
            ->discrepancy->toEqual(0);
        $this->actingAs($this->manager)->get(route('cash-sessions.index'))
            ->assertInertia(fn ($page) => $page->where('sessions.data.0.id', $this->session->id));
        $this->actingAs($this->manager)->get("/print/cash-session/{$this->session->id}")->assertOk();
    });

    it('stays inside the branch of who closes', function () {
        $elsewhere = controlsSession(vendedorUser(Branch::factory()->create()));

        $this->actingAs($this->manager)->get(route('cash-sessions.close.form', $elsewhere))->assertForbidden();
        $this->actingAs($this->manager)
            ->post(route('cash-sessions.close', $elsewhere), ['closing_amount_declared' => 0])->assertForbidden();
        expect($elsewhere->fresh()->status)->toBe('open');
    });

    it('hides them from a seller', function () {
        controlsSession($this->manager);

        $this->actingAs($this->seller)->get(route('cash-sessions.index'))
            ->assertInertia(fn ($page) => $page->where('sessions.total', 1)->where('sessions.data.0.id', $this->session->id));
    });
});

describe('what the drawer count says about other methods', function () {
    beforeEach(function () {
        controlsSale(20000, 'debit_card');
        controlsReturn(controlsSale(1800, 'debit_card'));
        controlsSale(1200, 'bank_transfer');
        CreditPayment::create([
            'credit_sale_id' => controlsCredit()->id, 'amount' => 3000, 'payment_method' => 'nequi',
            'registered_by' => $this->seller->id, 'payment_date' => now(),
        ]);
    });

    it('counts a bank transfer as a transfer when it closes', function () {
        $this->actingAs($this->seller)->post(route('cash-sessions.close', $this->session), ['closing_amount_declared' => 70000]);

        expect($this->session->fresh())
            ->total_sales_transfer->toEqual(1200)
            ->total_sales_other->toEqual(0)
            ->total_sales_card->toEqual(20000)
            ->discrepancy->toEqual(0);
    });

    it('counts a bank transfer as a transfer on the dashboard', function () {
        $rows = collect($this->actingAs($this->admin)->get(route('dashboard'))->viewData('page')['props']['paymentBreakdown']);

        expect($rows->firstWhere('method', 'bank_transfer')['group'])->toBe('transfer');
    });

    it('shows the card refund and the abono with its method', function (string $route) {
        $this->actingAs($this->admin)->get(route($route, $this->session))
            ->assertInertia(fn ($page) => $page
                ->where('refundsByGroup', ['cash' => 0, 'card' => 1800, 'transfer' => 0, 'other' => 0])
                ->has('creditPaymentRows', 1)
                ->where('creditPaymentRows.0.name', 'Nequi')
                ->where('creditPaymentRows.0.total', 3000));
    })->with(['cash-sessions.show', 'cash-sessions.close.form']);

    it('keeps those amounts from a blind cashier', function (string $route) {
        $this->actingAs($this->seller)->get(route($route, $this->session))
            ->assertInertia(fn ($page) => $page
                ->where('refundsByGroup', null)
                ->where('creditPaymentRows.0.count', 1)
                ->missing('creditPaymentRows.0.total'));
    })->with(['cash-sessions.show', 'cash-sessions.close.form']);

    it('prints them on the closing ticket', function () {
        $this->actingAs($this->seller)->post(route('cash-sessions.close', $this->session), ['closing_amount_declared' => 70000]);

        $ticket = base64_decode($this->actingAs($this->admin)->get("/print/cash-session/{$this->session->id}")->json('data'));

        expect($ticket)->toContain('Tarjeta')->toContain('21.800')->toContain('- Dev. tarjeta:')->toContain('1.800')
            ->toContain('OTROS METODOS (NETO)')->toContain('20.000')
            ->toContain('ABONOS')->toContain('3.000');
    });
});

describe('cash outside every drawer', function () {
    beforeEach(function () {
        $this->outside = controlsSale(43145, 'cash', ['session_id' => null]);
        controlsSale(8000, 'cash');
        controlsSale(6000, 'nequi', ['session_id' => null]);
        controlsSale(7000, 'cash', ['session_id' => null, 'date' => now()->subDays(3)]);
        controlsSale(9000, 'cash', ['session_id' => null, 'status' => 'pending']);
        $credit = controlsCredit();
        foreach ([['cash', 250], ['nequi', 900]] as [$method, $amount]) {
            CreditPayment::create([
                'credit_sale_id' => $credit->id, 'amount' => $amount, 'payment_method' => $method,
                'registered_by' => $this->manager->id, 'payment_date' => now(),
            ]);
        }
    });

    it('lists the cash sales and abonos without a session of the chosen days', function () {
        $this->actingAs($this->admin)
            ->get(route('reports.cash-outside', ['date_from' => '2026-12-24', 'date_to' => '2026-12-24']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('reports/cash-outside')
                ->has('rows', 2)
                ->where('totals', ['sales' => 43145, 'credit_payments' => 250, 'total' => 43395])
                ->where('rows', fn ($rows) => collect($rows)->pluck('type')->sort()->values()->all() === ['credit_payment', 'sale']
                    && collect($rows)->firstWhere('type', 'sale')['id'] === $this->outside->id));
    });

    it('keeps other branches out for who is held to one', function () {
        $elsewhere = managerUser(Branch::factory()->create());

        $this->actingAs($elsewhere)->get(route('reports.cash-outside', ['branch_id' => $this->branch->id]))
            ->assertInertia(fn ($page) => $page->has('rows', 0));
    });

    it('is not for a seller', function () {
        $this->actingAs($this->seller)->get(route('reports.cash-outside'))->assertForbidden();
    });

    it('tells the abono dialog whether the drawer is open', function () {
        $credit = CreditSale::first();

        $this->actingAs($this->seller)->get(route('credits.show', $credit))
            ->assertInertia(fn ($page) => $page->where('hasOpenCashSession', true));
        $this->actingAs($this->manager)->get(route('credits.show', $credit))
            ->assertInertia(fn ($page) => $page->where('hasOpenCashSession', false));
    });
});

describe('first abono of a credit', function () {
    function controlsStoreCredit(string $type, float $initial)
    {
        return test()->actingAs(test()->seller)->post(route('credits.store'), [
            'type' => $type, 'client_id' => test()->client->id, 'branch_id' => test()->branch->id,
            'initial_payment' => $initial, 'initial_payment_method' => 'cash',
            'items' => [['product_id' => test()->product->id, 'quantity' => 2, 'unit_price' => 5000, 'subtotal' => 10000]],
        ]);
    }

    it('is refused with words on a reservation, which takes no money', function () {
        controlsStoreCredit('hold', 500)->assertSessionHasErrors('initial_payment');

        expect(CreditSale::count())->toBe(0)->and($this->product->fresh()->reserved_stock)->toBe(0);
    });

    it('is registered on a layaway', function () {
        controlsStoreCredit('layaway', 500)->assertSessionHasNoErrors();

        expect(CreditPayment::sole()->amount)->toEqual(500);
    });

    it('leaves no credit behind when it is more than the total', function () {
        controlsStoreCredit('layaway', 10001)->assertSessionHasErrors();

        expect(CreditSale::count())->toBe(0)->and($this->product->fresh()->reserved_stock)->toBe(0);
    });
});

describe('credit balance on the client page', function () {
    it('adds up what is owed on the active credits', function () {
        controlsCredit(['balance' => 12000]);
        controlsCredit(['balance' => 3000, 'status' => 'overdue']);
        controlsCredit(['balance' => 0, 'status' => 'completed']);
        controlsCredit(['balance' => 7000, 'status' => 'cancelled']);

        $this->actingAs($this->seller)->get(route('clients.show', $this->client))
            ->assertInertia(fn ($page) => $page->where('credit', ['balance' => 15000, 'active' => 2]));
    });
});
