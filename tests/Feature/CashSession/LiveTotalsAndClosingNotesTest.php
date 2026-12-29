<?php

use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\CashSession;
use App\Models\Category;
use App\Models\Client;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleProduct;
use App\Models\SaleReturn;
use App\Models\SaleReturnProduct;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-24 15:00:00'));
    BusinessSetting::factory()->create(['require_cash_session' => false]);
    foreach (['cash' => 'Efectivo', 'debit_card' => 'Tarjeta débito'] as $code => $name) {
        PaymentMethod::factory()->create(['code' => $code, 'name' => $name, 'is_active' => true]);
    }

    $this->branch = Branch::factory()->create(['status' => true]);
    $this->seller = vendedorUser($this->branch);
    $this->admin = adminUser($this->branch);
    $this->admin->update(['name' => 'Ana Admin']);
    $this->client = Client::factory()->create();
    $this->product = Product::factory()->create([
        'branch_id' => $this->branch->id, 'category_id' => Category::factory()->create()->id,
        'sale_price' => 5000, 'tax' => 0, 'stock' => 50, 'reserved_stock' => 0, 'type' => 'producto', 'status' => true,
    ]);
    $this->session = CashSession::factory()->create([
        'branch_id' => $this->branch->id, 'opened_by_user_id' => $this->seller->id, 'status' => 'open',
        'opening_amount' => 70000, 'opened_at' => now()->subHour(),
    ]);
});

afterEach(function () {
    Carbon::setTestNow();
});

function shiftSale(float $total, string $method): Sale
{
    $sale = Sale::factory()->create([
        'branch_id' => test()->branch->id, 'seller_id' => test()->seller->id, 'client_id' => test()->client->id,
        'status' => 'completed', 'payment_method' => $method, 'net' => $total, 'tax' => 0, 'total' => $total,
        'amount_paid' => $total, 'change_amount' => 0, 'date' => now(), 'session_id' => test()->session->id,
    ]);
    SaleProduct::factory()->create(['sale_id' => $sale->id, 'product_id' => test()->product->id, 'quantity' => 1, 'price' => $total, 'subtotal' => $total]);

    return $sale;
}

describe('C-08 open shifts in the history', function () {
    it('shows the sales already made in a shift that is still open', function () {
        shiftSale(50000, 'cash');
        shiftSale(30000, 'debit_card');

        $this->actingAs($this->admin)->get(route('cash-sessions.index'))
            ->assertInertia(function ($page) {
                $row = $page->toArray()['props']['sessions']['data'][0];
                $shown = (float) $row['total_sales_cash'] + (float) $row['total_sales_card'] + (float) $row['total_sales_transfer'] + (float) $row['total_sales_other'];

                expect($row['status'])->toBe('open')
                    ->and($shown)->toBe(80000.0);
            });
    });
});

describe('live totals of an open shift by role', function () {
    it('does not show the sales of an open shift to whoever closes blind', function () {
        shiftSale(50000, 'cash');

        $this->actingAs($this->seller)->get(route('cash-sessions.index'))
            ->assertInertia(fn ($page) => expect((float) $page->toArray()['props']['sessions']['data'][0]['total_sales_cash'])->toBe(0.0));
    });

    it('leaves a closed shift with its saved totals and does not count returned sales', function () {
        shiftSale(50000, 'cash');
        shiftSale(7000, 'Nequi')->update(['status' => 'cancelled']);
        $this->actingAs($this->admin)->post(route('cash-sessions.close', $this->session), ['closing_amount_declared' => 120000]);

        $this->actingAs($this->admin)->get(route('cash-sessions.index'))
            ->assertInertia(function ($page) {
                $row = $page->toArray()['props']['sessions']['data'][0];

                expect([(float) $row['total_sales_cash'], (float) $row['total_sales_transfer']])->toBe([50000.0, 0.0]);
            });
    });
});

describe('C-19 closing notes and who closed', function () {
    beforeEach(function () {
        shiftSale(10000, 'cash');
        $this->actingAs($this->admin)->post(route('cash-sessions.close', $this->session), [
            'closing_amount_declared' => 79850,
            'closing_notes' => 'Faltan 150 de menudo',
        ]);
    });

    it('keeps the note and the closer in the database', function () {
        expect($this->session->fresh())
            ->closing_notes->toBe('Faltan 150 de menudo')
            ->closed_by_user_id->toBe($this->admin->id);
    });

    it('shows the closer and the note on the shift page', function () {
        $this->actingAs($this->admin)->get(route('cash-sessions.show', $this->session))
            ->assertInertia(fn ($page) => $page->where('session.closing_notes', 'Faltan 150 de menudo')->where('session.closed_by.name', $this->admin->name));
    });

    it('prints a note with accents and enye on the ticket as plain ASCII, never cut in the middle of a letter', function () {
        $this->session->update(['closing_notes' => 'Faltó cambio, número de ñandú y otras cosas que hacen que la nota ocupe varias líneas del ticket']);

        $bytes = base64_decode($this->actingAs($this->admin)->getJson("/print/cash-session/{$this->session->id}?width=58")->json('data'));

        expect($bytes)->toContain('Falto cambio, numero de nandu')
            ->and(mb_check_encoding($bytes, 'UTF-8') && ! preg_match('/[\x80-\xFF]/', substr($bytes, strpos($bytes, 'NOTAS DE CIERRE'))))->toBeTrue();
    });

    it('prints the closing note and the closer on the cash-count ticket', function () {
        $response = $this->actingAs($this->admin)->getJson("/print/cash-session/{$this->session->id}")->assertOk();
        $bytes = base64_decode($response->json('data'));

        expect($bytes)->toContain('Faltan 150 de menudo')
            ->and($bytes)->toContain('Ana Admin');
    });

    it('cuts a long closer name on the ticket to the line width without splitting a letter', function (string $name) {
        $this->admin->update(['name' => $name]);

        $bytes = base64_decode($this->actingAs($this->admin)->getJson("/print/cash-session/{$this->session->id}?width=58")->json('data'));

        expect($bytes)->toContain('Cerro:   ')
            ->toContain(mb_substr($name, 0, 22).'.')
            ->not->toContain(mb_substr($name, 0, 23));
    })->with([
        'plain' => ['Administradora Con Nombre Muy Largo Para El Ticket'],
        'one word' => ['Maximiliano-Bartolomeo-Fernandez-Rodriguez'],
    ]);
});

describe('C-38 closing a shift that is already closed', function () {
    it('answers with the error in the session so the page can show it', function () {
        $this->actingAs($this->seller)->post(route('cash-sessions.close', $this->session), ['closing_amount_declared' => 70000]);

        $this->actingAs($this->seller)->from(route('cash-sessions.close.form', $this->session))
            ->post(route('cash-sessions.close', $this->session), ['closing_amount_declared' => 1])
            ->assertSessionHasErrors(['session' => 'Esta sesión ya fue cerrada.']);

        expect((float) $this->session->fresh()->closing_amount_declared)->toBe(70000.0);
    });
});

describe('open shifts are not modified to show their live totals', function () {
    it('lists live totals for several open shifts in one pass', function () {
        $other = CashSession::factory()->create([
            'branch_id' => $this->branch->id, 'opened_by_user_id' => $this->admin->id, 'status' => 'open', 'opening_amount' => 0, 'opened_at' => now()->subMinutes(30),
        ]);
        shiftSale(10000, 'cash');
        Sale::factory()->create(['branch_id' => $this->branch->id, 'seller_id' => $this->seller->id, 'client_id' => $this->client->id, 'status' => 'completed', 'payment_method' => 'Efectivo', 'net' => 4000, 'tax' => 0, 'total' => 4000, 'date' => now(), 'session_id' => $other->id]);

        $this->actingAs($this->admin)->get(route('cash-sessions.index'))
            ->assertInertia(function ($page) use ($other) {
                $rows = collect($page->toArray()['props']['sessions']['data'])->keyBy('id');

                expect([(float) $rows[$this->session->id]['total_sales_cash'], (float) $rows[$other->id]['total_sales_cash']])->toBe([10000.0, 4000.0]);
            });

        expect($this->session->fresh()->getDirty())->toBe([]);
    });
});

describe('C-28 fully returned sale in the other-methods summary', function () {
    it('does not count a card sale returned in full as card money collected', function () {
        shiftSale(20000, 'debit_card');
        $returned = shiftSale(15000, 'debit_card');
        $return = SaleReturn::create(['sale_id' => $returned->id, 'user_id' => $this->seller->id, 'reason' => 'x']);
        $return->forceFill(['cash_session_id' => $this->session->id])->save();
        SaleReturnProduct::create(['sale_return_id' => $return->id, 'product_id' => $this->product->id, 'quantity' => 1, 'effective_price' => 15000, 'refund_amount' => 15000]);
        $returned->update(['status' => 'cancelled']);

        $this->actingAs($this->admin)->get(route('cash-sessions.index'))
            ->assertInertia(fn ($page) => expect((float) $page->toArray()['props']['sessions']['data'][0]['total_sales_card'])->toBe(20000.0));

        $this->actingAs($this->seller)->post(route('cash-sessions.close', $this->session), ['closing_amount_declared' => 70000]);

        expect($this->session->fresh()->total_sales_card)->toEqual(20000);
    });

    it('keeps a negative net when a group gave back more than it sold in the shift, in history and on the page', function () {
        $earlier = shiftSale(8000, 'debit_card');
        $earlier->update(['session_id' => null]);
        $return = SaleReturn::create(['sale_id' => $earlier->id, 'user_id' => $this->seller->id, 'reason' => 'x']);
        $return->forceFill(['cash_session_id' => $this->session->id])->save();
        SaleReturnProduct::create(['sale_return_id' => $return->id, 'product_id' => $this->product->id, 'quantity' => 1, 'effective_price' => 8000, 'refund_amount' => 8000]);
        $earlier->update(['status' => 'cancelled']);

        $this->actingAs($this->admin)->get(route('cash-sessions.index'))
            ->assertInertia(fn ($page) => expect((float) $page->toArray()['props']['sessions']['data'][0]['total_sales_card'])->toBe(-8000.0));

        $this->actingAs($this->seller)->post(route('cash-sessions.close', $this->session), ['closing_amount_declared' => 70000]);

        expect($this->session->fresh()->total_sales_card)->toEqual(-8000);
    });
});

describe('one source for the totals by family', function () {
    function returnedInFull(Sale $sale): void
    {
        $return = SaleReturn::create(['sale_id' => $sale->id, 'user_id' => test()->seller->id, 'reason' => 'x']);
        $return->forceFill(['cash_session_id' => test()->session->id])->save();
        SaleReturnProduct::create(['sale_return_id' => $return->id, 'product_id' => test()->product->id, 'quantity' => 1, 'effective_price' => $sale->total, 'refund_amount' => $sale->total]);
        $sale->update(['status' => 'cancelled']);
    }

    beforeEach(function () {
        shiftSale(30000, 'cash');
        shiftSale(20000, 'debit_card');
        returnedInFull(shiftSale(1800, 'debit_card'));
        shiftSale(900, 'Nequi');
    });

    it('gives the live history, the open shift page and the close the same figures', function () {
        $live = $this->actingAs($this->admin)->get(route('cash-sessions.index'))->viewData('page')['props']['sessions']['data'][0];
        $page = $this->actingAs($this->admin)->get(route('cash-sessions.show', $this->session))->viewData('page')['props']['session'];

        $this->actingAs($this->admin)->post(route('cash-sessions.close', $this->session), ['closing_amount_declared' => 100000]);
        $saved = $this->session->fresh();

        foreach (['total_sales_cash' => 30000.0, 'total_sales_card' => 20000.0, 'total_sales_transfer' => 900.0, 'total_sales_other' => 0.0] as $column => $expected) {
            expect([(float) $live[$column], (float) $page[$column], (float) $saved->{$column}])->toBe([$expected, $expected, $expected]);
        }
    });

    it('keeps the open shift page blind for whoever closes blind', function () {
        $page = $this->actingAs($this->seller)->get(route('cash-sessions.show', $this->session))->viewData('page')['props']['session'];

        expect((float) $page['total_sales_card'])->toBe(0.0);
    });

    it('keeps a shift closed net as it was closed when a sale of it is changed afterwards', function () {
        $this->actingAs($this->admin)->post(route('cash-sessions.close', $this->session), ['closing_amount_declared' => 100000]);
        $this->session->sales()->where('payment_method', 'Nequi')->update(['total' => 5000]);

        $shown = $this->actingAs($this->admin)->get(route('cash-sessions.show', $this->session))->viewData('page')['props']['session'];
        $row = $this->actingAs($this->admin)->get(route('cash-sessions.index'))->viewData('page')['props']['sessions']['data'][0];

        expect($shown['totals_are_net'])->toBeTrue()
            ->and([(float) $shown['total_sales_card'], (float) $shown['total_sales_transfer']])->toBe([20000.0, 900.0])
            ->and((float) $row['total_sales_transfer'])->toBe(900.0);
    });

    it('shows a shift closed before the totals were net as it was saved, not marked as net', function () {
        $old = CashSession::factory()->create([
            'branch_id' => $this->branch->id, 'opened_by_user_id' => $this->seller->id, 'status' => 'closed', 'opening_amount' => 0,
            'closed_at' => now()->subDay(), 'total_sales_cash' => 30000, 'total_sales_card' => 21800, 'total_sales_transfer' => 900, 'total_sales_other' => 0,
        ]);

        $shown = $this->actingAs($this->admin)->get(route('cash-sessions.show', $old))->viewData('page')['props']['session'];

        expect($shown['totals_are_net'])->toBeFalse()
            ->and((float) $shown['total_sales_card'])->toBe(21800.0);
    });

    it('prints the legacy refund lines for a shift closed before the totals were net', function () {
        $this->session->update(['status' => 'closed', 'closed_at' => now(), 'total_sales_card' => 21800, 'totals_are_net' => false, 'expected_cash' => 100000, 'closing_amount_declared' => 100000, 'discrepancy' => 0]);

        $bytes = base64_decode($this->actingAs($this->admin)->getJson("/print/cash-session/{$this->session->id}?width=80")->json('data'));

        expect($bytes)->toContain('- Dev. tarjeta:')->not->toContain('OTROS METODOS (NETO)');
    });

    it('prints collected, given back and net together on the ticket', function () {
        $this->actingAs($this->admin)->post(route('cash-sessions.close', $this->session), ['closing_amount_declared' => 100000]);

        $bytes = base64_decode($this->actingAs($this->admin)->getJson("/print/cash-session/{$this->session->id}?width=80")->json('data'));
        $block = substr($bytes, strpos($bytes, 'OTROS METODOS (NETO)'));

        expect($bytes)->toContain('OTROS METODOS (NETO)')
            ->and($block)->toMatch('/Tarjeta cobrado:\s+\$?\s?21\.800.*- Dev\. tarjeta:\s+\$?\s?1\.800.*= Tarjeta neto:\s+\$?\s?20\.000/s')
            ->and(substr_count($bytes, 'OTROS METODOS'))->toBe(1);
    });

    it('gives the history, the shift page and the ticket the same net sales with a cash and a card return', function () {
        returnedInFull(shiftSale(4000, 'cash'));
        $expected = 30000 + 4000 + 20000 + 900 - 4000;

        $row = $this->actingAs($this->admin)->get(route('cash-sessions.index'))->viewData('page')['props']['sessions']['data'][0];
        $page = $this->actingAs($this->admin)->get(route('cash-sessions.show', $this->session))->viewData('page')['props']['session'];
        $ticket = fn () => base64_decode($this->actingAs($this->admin)->getJson("/print/cash-session/{$this->session->id}?width=80")->json('data'));

        expect([(float) $row['net_sales'], (float) $page['net_sales']])->toBe([(float) $expected, (float) $expected])
            ->and($ticket())->toContain('Ventas netas de dev.')->toContain('50.900');

        $this->actingAs($this->admin)->post(route('cash-sessions.close', $this->session), ['closing_amount_declared' => 100000]);
        $closed = $this->actingAs($this->admin)->get(route('cash-sessions.index'))->viewData('page')['props']['sessions']['data'][0];

        expect((float) $closed['net_sales'])->toBe((float) $expected)->and($ticket())->toContain('50.900');
    });

    it('marks the live totals of an open shift as net, so the page does not read them as gross', function () {
        $row = $this->actingAs($this->admin)->get(route('cash-sessions.index'))->viewData('page')['props']['sessions']['data'][0];
        $page = $this->actingAs($this->admin)->get(route('cash-sessions.show', $this->session))->viewData('page')['props']['session'];

        expect([$row['totals_are_net'], $page['totals_are_net'], (float) $page['total_sales_card']])->toBe([true, true, 20000.0]);
    });

    it('gives a shift closed before the totals were net the net sales with every refund taken off', function () {
        $old = CashSession::factory()->create([
            'branch_id' => $this->branch->id, 'opened_by_user_id' => $this->seller->id, 'status' => 'closed', 'opening_amount' => 0, 'closed_at' => now(),
            'total_sales_cash' => 30000, 'total_sales_card' => 21800, 'total_sales_transfer' => 900, 'total_sales_other' => 0, 'total_refunds_cash' => 0,
        ]);
        DB::table('sale_returns')->update(['cash_session_id' => $old->id]);

        $row = $this->actingAs($this->admin)->get(route('cash-sessions.index'))->viewData('page')['props']['sessions']['data'];

        expect((float) collect($row)->firstWhere('id', $old->id)['net_sales'])->toBe(50900.0);
    });
});
