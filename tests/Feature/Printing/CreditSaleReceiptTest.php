<?php

use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\Category;
use App\Models\Client;
use App\Models\CreditSale;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Services\Credit\CreditPaymentService;
use Carbon\Carbon;

function creditTicket(User $user, Sale $sale, int $width): string
{
    $response = test()->actingAs($user)->getJson(route('print.receipt', [$sale, 'width' => $width]))->assertOk();

    return (string) base64_decode((string) $response->json('data'), true);
}

/** The lines of the ticket without ESC/POS commands. */
function ticketLines(string $bytes): array
{
    $plain = preg_replace(['/[\x1b\x1d][\x20-\x7e][\x00-\x1f]?/', '/[\x00-\x09\x0b-\x1f]/'], '', $bytes);

    return explode("\n", (string) $plain);
}

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-28 10:00:00', 'America/Bogota'));
    BusinessSetting::factory()->create(['name' => 'Tienda', 'ticket_config' => ['show_logo' => false], 'require_cash_session' => false]);
    PaymentMethod::factory()->create(['code' => 'efectivo', 'name' => 'Efectivo', 'is_active' => true]);
    PaymentMethod::factory()->create(['code' => 'nequi', 'name' => 'Nequi', 'is_active' => true]);
    $this->branch = Branch::factory()->create();
    $this->admin = adminUser($this->branch);
    $this->client = Client::factory()->create();
    $this->product = Product::factory()->create(['branch_id' => $this->branch->id, 'category_id' => Category::factory()->create()->id, 'sale_price' => 27000, 'stock' => 10, 'tax' => 0, 'status' => true, 'type' => 'producto']);

    $this->credit = function (array $extra = []) {
        test()->actingAs($this->admin)->post(route('credits.store'), [
            'type' => 'due_date', 'client_id' => $this->client->id, 'branch_id' => $this->branch->id, 'due_date' => '2027-01-15',
            'initial_payment' => 5000, 'initial_payment_method' => 'efectivo',
            'items' => [['product_id' => $this->product->id, 'quantity' => 2, 'unit_price' => 27000, 'subtotal' => 54000]],
        ] + $extra)->assertSessionHasNoErrors();

        return CreditSale::latest('id')->firstOrFail();
    };
});

afterEach(fn () => Carbon::setTestNow());

function saleOfCredit(CreditSale $credit): Sale
{
    return Sale::where('credit_sale_id', $credit->id)->firstOrFail();
}

function payCredit(CreditSale $credit, float $amount, string $method = 'efectivo'): void
{
    app(CreditPaymentService::class)->register($credit->fresh(), $amount, $method, test()->admin);
}

describe('the ticket of a sale made on credit', function () {
    it('shows each abono, what was paid, the balance and the agreed date on both paper widths', function (int $width, int $cols) {
        $credit = ($this->credit)();
        $sale = saleOfCredit($credit);

        $lines = ticketLines(creditTicket($this->admin, $sale, $width));
        $text = implode("\n", $lines);

        expect($text)->toContain('Cr')->toContain($credit->code)
            ->and(collect($lines)->first(fn ($line) => str_starts_with($line, '28/12/26 Efectivo')))->toEndWith('$5.000')
            ->and(collect($lines)->first(fn ($line) => str_starts_with($line, 'Abonado:')))->toEndWith('$5.000')
            ->and(collect($lines)->first(fn ($line) => str_starts_with($line, 'Saldo:')))->toEndWith('$49.000')
            ->and(collect($lines)->first(fn ($line) => str_starts_with($line, 'Fecha l')))->toEndWith('15/01/2027');
        foreach ($lines as $line) {
            expect(strlen($line))->toBeLessThanOrEqual($cols);
        }
    })->with([[58, 32], [80, 48]]);

    it('adds up several abonos in different methods', function () {
        $credit = ($this->credit)();
        payCredit($credit, 10000, 'nequi');
        payCredit($credit, 4000);

        $lines = ticketLines(creditTicket($this->admin, saleOfCredit($credit), 58));
        $line = fn (string $start) => collect($lines)->first(fn ($candidate) => str_starts_with($candidate, $start));

        expect($line('28/12/26 Nequi'))->toEndWith('$10.000')
            ->and($line('Abonado:'))->toEndWith('$19.000')
            ->and($line('Saldo:'))->toEndWith('$35.000');
    });

    it('drops the agreed date once the credit is paid', function () {
        $credit = ($this->credit)();
        payCredit($credit, 49000);

        $lines = ticketLines(creditTicket($this->admin, saleOfCredit($credit), 58));

        expect(collect($lines)->first(fn ($line) => str_starts_with($line, 'Saldo:')))->toEndWith('$0')
            ->and(implode("\n", $lines))->not->toContain('Fecha l');
    });

    it('lists only the last six abonos and counts the earlier ones', function () {
        $credit = ($this->credit)();
        foreach (range(1, 7) as $index) {
            Carbon::setTestNow(Carbon::now()->addMinute());
            payCredit($credit, 1000 * $index);
        }

        $lines = ticketLines(creditTicket($this->admin, saleOfCredit($credit), 58));
        $rows = collect($lines)->filter(fn ($line) => str_starts_with($line, '28/12/26 '));

        $money = fn (string $line): int => (int) str_replace('.', '', substr($line, strrpos($line, '$') + 1));
        $omitted = $money(collect($lines)->first(fn ($line) => str_starts_with($line, 'Anteriores (2):')));
        $paid = $money(collect($lines)->first(fn ($line) => str_starts_with($line, 'Abonado:')));

        expect($omitted + $rows->sum($money))->toBe($paid)->and($paid)->toBe(33000);
        expect(collect($lines)->first(fn ($line) => str_starts_with($line, 'Anteriores (2):')))->toEndWith('$6.000')
            ->and($rows)->toHaveCount(6)
            ->and($rows->first())->toEndWith('$2.000')
            ->and($rows->last())->toEndWith('$7.000')
            ->and(collect($lines)->first(fn ($line) => str_starts_with($line, 'Abonado:')))->toEndWith('$33.000');
    });

    it('keeps long method names and big amounts inside the paper', function (int $width, int $cols) {
        PaymentMethod::factory()->create(['code' => 'bank', 'name' => 'Transferencia bancaria Bancolombia cuenta ahorros', 'is_active' => true]);
        $this->product->update(['sale_price' => 99999999, 'stock' => 5]);
        $this->actingAs($this->admin)->post(route('credits.store'), [
            'type' => 'due_date', 'client_id' => $this->client->id, 'branch_id' => $this->branch->id, 'due_date' => '2027-01-15',
            'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => 99999999, 'subtotal' => 99999999]],
        ])->assertSessionHasNoErrors();
        $credit = CreditSale::latest('id')->firstOrFail();
        foreach (range(1, 5) as $index) {
            Carbon::setTestNow(Carbon::now()->addMinute());
            payCredit($credit, 12345678, 'bank');
        }

        $lines = ticketLines(creditTicket($this->admin, saleOfCredit($credit), $width));
        $rows = collect($lines)->filter(fn ($line) => str_starts_with($line, '28/12/26 Transf'));

        expect($rows)->toHaveCount(5)
            ->and($rows->every(fn ($line) => str_ends_with($line, '$12.345.678')))->toBeTrue()
            ->and(collect($lines)->first(fn ($line) => str_starts_with($line, 'Abonado:')))->toEndWith('$61.728.390')
            ->and(collect($lines)->first(fn ($line) => str_starts_with($line, 'Saldo:')))->toEndWith('$38.271.609');
        foreach ($lines as $line) {
            expect(strlen($line))->toBeLessThanOrEqual($cols);
        }
    })->with([[58, 32], [80, 48]]);

    it('says when the credit was cancelled and no longer asks for a date', function () {
        $credit = ($this->credit)();
        $credit->update(['status' => CreditSale::STATUS_CANCELLED]);

        $text = implode("\n", ticketLines(creditTicket($this->admin, saleOfCredit($credit), 58)));

        expect($text)->toContain('cancelado')->not->toContain('Fecha l');
    });

    it('says what the credit is worth when it differs from the sale total because of IVA', function () {
        $this->product->update(['tax' => 19]);
        $credit = ($this->credit)();
        $sale = saleOfCredit($credit);

        $lines = ticketLines(creditTicket($this->admin, $sale, 58));

        expect((float) $sale->total)->not->toBe((float) $credit->total_amount)
            ->and(collect($lines)->first(fn ($line) => str_starts_with($line, 'Total cr')))->toEndWith('$54.000');
    });

    it('delivers the abonos of a layaway on the sale made when it is paid', function () {
        $this->actingAs($this->admin)->post(route('credits.store'), [
            'type' => 'layaway', 'client_id' => $this->client->id, 'branch_id' => $this->branch->id,
            'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => 27000, 'subtotal' => 27000]],
        ])->assertSessionHasNoErrors();
        $credit = CreditSale::latest('id')->firstOrFail();
        payCredit($credit, 10000);
        payCredit($credit, 17000, 'nequi');

        $lines = ticketLines(creditTicket($this->admin, saleOfCredit($credit), 80));
        $line = fn (string $start) => collect($lines)->first(fn ($candidate) => str_starts_with($candidate, $start));

        expect($line('28/12/26 Efectivo'))->toEndWith('$10.000')
            ->and($line('28/12/26 Nequi'))->toEndWith('$17.000')
            ->and($line('Abonado:'))->toEndWith('$27.000')
            ->and($line('Saldo:'))->toEndWith('$0');
    });

    it('prints nothing about credit on an ordinary sale', function () {
        $sale = Sale::factory()->create(['branch_id' => $this->branch->id, 'seller_id' => $this->admin->id, 'client_id' => $this->client->id, 'status' => 'completed', 'payment_method' => 'efectivo', 'total' => 1000, 'net' => 1000, 'amount_paid' => 1000]);

        $text = implode("\n", ticketLines(creditTicket($this->admin, $sale, 58)));

        expect($text)->not->toContain('Abonado')->not->toContain('Saldo');
    });
});

describe('the sale screen of a credit sale', function () {
    it('carries the same figures as the ticket', function () {
        $credit = ($this->credit)();
        payCredit($credit, 4000);
        $sale = saleOfCredit($credit);

        $page = $this->actingAs($this->admin)->get(route('sales.show', $sale))->assertOk()->viewData('page')['props']['sale'];
        $props = $page['credit'];

        expect($page['credit_sale_id'])->toBe($credit->id)
            ->and($props['code'])->toBe($credit->code)
            ->and($props['paid'])->toBe(9000.0)
            ->and($props['balance'])->toBe(45000.0)
            ->and($props['due_date'])->toBe('2027-01-15')
            ->and(array_column($props['payments'], 'amount'))->toBe([5000.0, 4000.0]);
    });

    it('has no credit block on an ordinary sale', function () {
        $sale = Sale::factory()->create(['branch_id' => $this->branch->id, 'seller_id' => $this->admin->id, 'client_id' => $this->client->id, 'status' => 'completed', 'payment_method' => 'efectivo']);

        $props = $this->actingAs($this->admin)->get(route('sales.show', $sale))->assertOk()->viewData('page')['props']['sale'];

        expect($props['credit'])->toBeNull();
    });
});
