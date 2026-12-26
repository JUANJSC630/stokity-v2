<?php

use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\CashSession;
use App\Models\Client;
use App\Models\PaymentMethod;
use App\Models\Sale;
use App\Support\PaymentMethodGroup;

beforeEach(function () {
    $this->branch = Branch::factory()->create();
    $this->admin = adminUser($this->branch);
    $this->client = Client::factory()->create();
    BusinessSetting::factory()->create(['require_cash_session' => false]);
    PaymentMethod::factory()->create(['code' => 'cash', 'name' => 'Efectivo']);
});

describe('payment method code', function () {
    it('stores the code lowercase with underscores instead of spaces', function (string $typed, string $stored) {
        $this->actingAs($this->admin)->post(route('payment-methods.store'), ['name' => 'Vale', 'code' => $typed, 'is_active' => true, 'sort_order' => 1])
            ->assertSessionHasNoErrors();

        expect(PaymentMethod::where('name', 'Vale')->value('code'))->toBe($stored);
    })->with([
        'spaces and capitals' => ['SIM A5b Vale', 'sim_a5b_vale'],
        'capital only' => ['Nequi', 'nequi'],
        'surrounding spaces' => ['  nequi 2 ', 'nequi_2'],
    ]);

    it('rejects a code with accents or symbols', function (string $code) {
        $this->actingAs($this->admin)->post(route('payment-methods.store'), ['name' => 'Vale', 'code' => $code, 'is_active' => true, 'sort_order' => 1])
            ->assertSessionHasErrors('code');
    })->with(['accent' => ['débito'], 'symbol' => ['vale-1'], 'only spaces' => ['   ']]);

    it('normalizes the code before checking it is unique', function () {
        $this->actingAs($this->admin)->post(route('payment-methods.store'), ['name' => 'Otro', 'code' => 'CASH', 'is_active' => true, 'sort_order' => 1])
            ->assertSessionHasErrors('code');
    });

    it('normalizes the code when a method is edited and lets it keep its own code', function () {
        $method = PaymentMethod::factory()->create(['code' => 'vale', 'name' => 'Vale']);

        $this->actingAs($this->admin)->put(route('payment-methods.update', $method), ['name' => 'Vale', 'code' => 'Vale Bono', 'is_active' => true, 'sort_order' => 1])
            ->assertSessionHasNoErrors();
        expect($method->fresh()->code)->toBe('vale_bono');

        $this->actingAs($this->admin)->put(route('payment-methods.update', $method), ['name' => 'Vale', 'code' => 'vale_bono', 'is_active' => true, 'sort_order' => 1])
            ->assertSessionHasNoErrors();
    });

    it('groups a known code typed with capitals or surrounding spaces with its family', function (string $code, string $group) {
        expect(PaymentMethodGroup::of($code))->toBe($group);
    })->with([
        'Nequi' => ['Nequi', PaymentMethodGroup::TRANSFER],
        'NEQUI' => ['NEQUI', PaymentMethodGroup::TRANSFER],
        'Efectivo' => ['Efectivo', PaymentMethodGroup::CASH],
        'Tarjeta_Debito' => ['Tarjeta_Debito', PaymentMethodGroup::CARD],
        'padded' => [' nequi ', PaymentMethodGroup::TRANSFER],
    ]);

    it('puts a sale paid with a capitalised Nequi into transfers at the close of the cash session', function () {
        PaymentMethod::factory()->create(['code' => 'Nequi', 'name' => 'Nequi']);
        $session = CashSession::factory()->create(['branch_id' => $this->branch->id, 'opened_by_user_id' => $this->admin->id, 'status' => 'open', 'opening_amount' => 0]);
        Sale::factory()->create([
            'branch_id' => $this->branch->id, 'session_id' => $session->id, 'status' => 'completed', 'payment_method' => 'Nequi',
            'total' => 7000, 'net' => 7000, 'client_id' => $this->client->id, 'seller_id' => $this->admin->id, 'date' => now(),
        ]);

        $this->actingAs($this->admin)->post(route('cash-sessions.close', $session), ['closing_amount_declared' => 0]);

        $session = $session->fresh();
        expect([(float) $session->total_sales_transfer, (float) $session->total_sales_other])->toBe([7000.0, 0.0]);
    });

    it('counts a sale saved with a capitalised Efectivo as cash at the close', function () {
        PaymentMethod::factory()->create(['code' => 'Efectivo', 'name' => 'Efectivo viejo']);
        $session = CashSession::factory()->create(['branch_id' => $this->branch->id, 'opened_by_user_id' => $this->admin->id, 'status' => 'open', 'opening_amount' => 1000]);
        Sale::factory()->create([
            'branch_id' => $this->branch->id, 'session_id' => $session->id, 'status' => 'completed', 'payment_method' => 'Efectivo',
            'total' => 4000, 'net' => 4000, 'client_id' => $this->client->id, 'seller_id' => $this->admin->id, 'date' => now(),
        ]);

        $this->actingAs($this->admin)->post(route('cash-sessions.close', $session), ['closing_amount_declared' => 5000]);

        $session = $session->fresh();
        expect([(float) $session->total_sales_cash, (float) $session->expected_cash, (float) $session->discrepancy])->toBe([4000.0, 5000.0, 0.0]);
    });

    it('a custom method code outside the fixed lists lands in other', function () {
        PaymentMethod::factory()->create(['code' => 'vale', 'name' => 'Vale']);
        $session = CashSession::factory()->create(['branch_id' => $this->branch->id, 'opened_by_user_id' => $this->admin->id, 'status' => 'open', 'opening_amount' => 0]);
        Sale::factory()->create([
            'branch_id' => $this->branch->id, 'session_id' => $session->id, 'status' => 'completed', 'payment_method' => 'vale',
            'total' => 7000, 'net' => 7000, 'client_id' => $this->client->id, 'seller_id' => $this->admin->id, 'date' => now(),
        ]);

        $this->actingAs($this->admin)->post(route('cash-sessions.close', $session), ['closing_amount_declared' => 0]);

        $session = $session->fresh();
        expect([(float) $session->total_sales_transfer, (float) $session->total_sales_other])->toBe([0.0, 7000.0]);
    });
});
