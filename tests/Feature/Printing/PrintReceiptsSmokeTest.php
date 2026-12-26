<?php

use App\Models\Branch;
use App\Models\BusinessSetting;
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
use App\Services\Credit\CreditPaymentService;

/**
 * Every ticket template the till can print had no test except the sale receipt and the
 * cash-session report (PrintController was at ~49 percent). Each one is rendered with
 * real data in both paper widths: it must be a real ESC/POS byte stream carrying the data
 * the customer expects, and another branch's user must not be able to read it.
 */
function printedBytes($response): string
{
    $response->assertOk();
    $bytes = base64_decode((string) $response->json('data'), true);

    expect($bytes)->not->toBeFalse();
    expect($bytes)->toContain("\x1b");
    expect(strlen($bytes))->toBeGreaterThan(150);

    return $bytes;
}

/** Prints the sale of the test on 58 mm paper with the given margins and cut of the computer. */
function printedReceipt(Tests\TestCase $test, array $profile = []): string
{
    return printedBytes($test->actingAs($test->admin)->getJson(route('print.receipt', [$test->sale, 'width' => 58] + $profile)));
}

beforeEach(function () {
    BusinessSetting::factory()->create(['name' => 'Tienda Prueba', 'ticket_config' => ['show_logo' => false]]);
    PaymentMethod::factory()->create(['code' => 'efectivo', 'name' => 'Efectivo', 'is_active' => true]);

    $this->branch = Branch::factory()->create(['name' => 'Sucursal Uno']);
    $this->otherBranch = Branch::factory()->create();
    $this->admin = adminUser($this->branch);
    $this->seller = vendedorUser($this->branch);
    $this->outsider = vendedorUser($this->otherBranch);
    $this->client = Client::factory()->create(['name' => 'Cliente Impreso']);

    $this->product = Product::factory()->create([
        'branch_id' => $this->branch->id, 'category_id' => Category::factory()->create()->id,
        'name' => 'Camiseta Azul', 'sale_price' => 50000, 'stock' => 10, 'tax' => 0, 'status' => true, 'type' => 'producto',
    ]);

    $this->sale = Sale::factory()->create([
        'branch_id' => $this->branch->id, 'seller_id' => $this->admin->id, 'client_id' => $this->client->id,
        'status' => 'completed', 'payment_method' => 'efectivo', 'total' => 100000, 'net' => 100000, 'amount_paid' => 100000,
    ]);
    SaleProduct::factory()->create(['sale_id' => $this->sale->id, 'product_id' => $this->product->id, 'quantity' => 2, 'price' => 50000, 'subtotal' => 100000]);

    $this->return = SaleReturn::create(['sale_id' => $this->sale->id, 'user_id' => $this->admin->id, 'reason' => 'Talla incorrecta']);
    SaleReturnProduct::create(['sale_return_id' => $this->return->id, 'product_id' => $this->product->id, 'quantity' => 1, 'effective_price' => 50000]);

    $this->actingAs($this->admin)->post(route('credits.store'), [
        'type' => 'layaway', 'client_id' => $this->client->id, 'branch_id' => $this->branch->id,
        'items' => [['product_id' => $this->product->id, 'quantity' => 2, 'unit_price' => 50000, 'subtotal' => 100000]],
    ]);
    $this->credit = CreditSale::firstOrFail();
    app(CreditPaymentService::class)->register($this->credit, 30000, 'efectivo', $this->admin, 'Abono de prueba');
    $this->payment = CreditPayment::firstOrFail();
});

describe('ticket templates render a real ESC/POS stream', function () {
    it('prints a sale receipt', function (int $width) {
        $bytes = printedBytes($this->actingAs($this->admin)->getJson(route('print.receipt', [$this->sale, 'width' => $width])));

        expect($bytes)->toContain('Camiseta')->toContain($this->sale->code);
    })->with([58, 80]);

    it('prints a return receipt', function (int $width) {
        $bytes = printedBytes($this->actingAs($this->admin)->getJson(route('print.return-receipt', [$this->return, 'width' => $width])));

        expect($bytes)->toContain('Camiseta');
    })->with([58, 80]);

    it('prints a credit receipt', function (int $width) {
        $bytes = printedBytes($this->actingAs($this->admin)->getJson(route('print.credit', [$this->credit, 'width' => $width])));

        expect($bytes)->toContain($this->credit->code)->toContain('Camiseta');
    })->with([58, 80]);

    it('prints a credit payment receipt', function (int $width) {
        $bytes = printedBytes($this->actingAs($this->admin)->getJson(route('print.credit-payment', [$this->payment, 'width' => $width])));

        expect($bytes)->toContain($this->credit->code);
    })->with([58, 80]);

    it('prints the test page', function (int $width) {
        $bytes = printedBytes($this->actingAs($this->admin)->getJson(route('print.test', ['width' => $width])));

    })->with([58, 80]);

    it('previews every template with the unsaved form configuration', function (string $template) {
        $response = $this->actingAs($this->admin)->postJson(route('print.test-template'), [
            'template_type' => $template, 'paper_width' => 80, 'show_logo' => false,
        ]);

        printedBytes($response);
    })->with(['sale', 'return']);
});

describe('another branch cannot read the tickets', function () {
    it('forbids a seller of a different branch', function (string $route) {
        $parameters = ['print.receipt' => $this->sale, 'print.return-receipt' => $this->return, 'print.credit' => $this->credit, 'print.credit-payment' => $this->payment];

        $this->actingAs($this->outsider)->getJson(route($route, $parameters[$route]))->assertForbidden();
    })->with(['print.receipt', 'print.return-receipt', 'print.credit', 'print.credit-payment']);

    it('lets the seller of the same branch read them', function () {
        $this->actingAs($this->seller)->getJson(route('print.receipt', $this->sale))->assertOk();
        $this->actingAs($this->seller)->getJson(route('print.credit', $this->credit))->assertOk();
    });
});

it('answers 401 to guests', function () {
    auth()->logout();

    $this->getJson(route('print.receipt', $this->sale))->assertUnauthorized();
});

describe('the sale receipt reads well on 58 mm paper', function () {
    it('prints the whole product name and puts quantity, price and total on the next line', function () {
        $this->product->update(['name' => 'Amoxicilina 500 mg capsula dura caja x 50 unidades']);

        $bytes = printedBytes($this->actingAs($this->admin)->getJson(route('print.receipt', [$this->sale, 'width' => 58])));

        expect($bytes)
            ->toContain("Amoxicilina 500 mg capsula dura\n")
            ->toContain("caja x 50 unidades\n")
            ->toContain(str_pad('  2 x $50.000', 32 - strlen('$100.000')).'$100.000'."\n");
    });

    it('says what was saved on a product sold with its promotion', function () {
        $this->sale->saleProducts()->firstOrFail()->update(['price' => 45000, 'list_price' => 50000, 'subtotal' => 90000]);

        $bytes = printedBytes($this->actingAs($this->admin)->getJson(route('print.receipt', [$this->sale, 'width' => 58])));

        expect($bytes)
            ->toContain(str_pad('  2 x $45.000', 32 - strlen('$90.000')).'$90.000'."\n")
            ->toContain("  Dcto 10 % (antes \$50.000)\n");
    });

    it('keeps the decimals of the percentage', function () {
        $this->sale->saleProducts()->firstOrFail()->update(['price' => 44750, 'list_price' => 50000, 'subtotal' => 89500]);

        $bytes = printedBytes($this->actingAs($this->admin)->getJson(route('print.receipt', [$this->sale, 'width' => 58])));

        expect($bytes)->toContain("  Dcto 10,5 % (antes \$50.000)\n");
    });

    it('prints nothing about a promotion when there was none or the list price is not higher', function (?float $listPrice) {
        $this->sale->saleProducts()->firstOrFail()->update(['list_price' => $listPrice]);

        $bytes = printedBytes($this->actingAs($this->admin)->getJson(route('print.receipt', [$this->sale, 'width' => 58])));

        expect($bytes)->not->toContain('Dcto');
    })->with([null, 50000.0, 40000.0]);

    it('never lets the promotion line go past the width of the paper', function () {
        $this->sale->saleProducts()->firstOrFail()->update(['quantity' => 1, 'price' => 89500000, 'list_price' => 99999999.99, 'subtotal' => 89500000]);

        $bytes = printedBytes($this->actingAs($this->admin)->getJson(route('print.receipt', [$this->sale, 'width' => 58])));

        preg_match('/^  Dcto[^\n]*$/m', $bytes, $line);
        expect($line)->not->toBeEmpty()->and(mb_strlen($line[0]))->toBeLessThanOrEqual(32);
    });

    it('prints the promotion line on 80 mm paper too', function () {
        $this->sale->saleProducts()->firstOrFail()->update(['price' => 45000, 'list_price' => 50000, 'subtotal' => 90000]);

        $bytes = printedBytes($this->actingAs($this->admin)->getJson(route('print.receipt', [$this->sale, 'width' => 80])));

        expect($bytes)->toContain("  Dcto 10 % (antes \$50.000)\n");
    });

    it('moves a long amount to its own line instead of pushing the columns', function () {
        $this->sale->saleProducts()->firstOrFail()->update(['quantity' => 1000, 'price' => 1250000, 'subtotal' => 1250000000]);

        $bytes = printedBytes($this->actingAs($this->admin)->getJson(route('print.receipt', [$this->sale, 'width' => 58])));

        expect($bytes)
            ->toContain("  1.000 x \$1.250.000\n")
            ->toContain(str_pad('$1.250.000.000', 32, ' ', STR_PAD_LEFT)."\n");
    });

    it('prints the whole note of the sale on several lines', function () {
        $this->sale->update(['notes' => 'Entregar en la portería del edificio después de las seis']);

        $bytes = mb_convert_encoding(printedReceipt($this), 'UTF-8', 'CP850');

        expect($bytes)->toContain("Nota: Entregar en la portería\n")->toContain("del edificio después de las seis\n");
    });

    it('names the payment method as the business does, not by its code', function () {
        PaymentMethod::factory()->create(['code' => 'bank_transfer', 'name' => 'Transferencia Bancaria', 'is_active' => true]);
        $this->sale->update(['payment_method' => 'bank_transfer']);

        $bytes = printedBytes($this->actingAs($this->admin)->getJson(route('print.receipt', [$this->sale, 'width' => 80])));

        expect($bytes)->toContain('Transferencia Bancaria')->not->toContain('Bank_transfer')->not->toContain('bank_transfer');
    });

    it('says on a reprint what was given back and what the sale is worth now', function () {
        $this->return->lines()->update(['refund_amount' => 50000]);

        $bytes = printedBytes($this->actingAs($this->admin)->getJson(route('print.receipt', [$this->sale, 'width' => 58])));

        expect($bytes)
            ->toContain(str_pad('Devuelto:', 32 - strlen('- $50.000')).'- $50.000'."\n")
            ->toContain(str_pad('Neto:', 32 - strlen('$50.000')).'$50.000'."\n");
    });

    it('prints no return lines for a sale without returns', function () {
        $this->return->lines()->delete();

        $bytes = printedBytes($this->actingAs($this->admin)->getJson(route('print.receipt', [$this->sale, 'width' => 58])));

        expect($bytes)->not->toContain('Devuelto:')->not->toContain('Neto:');
    });

    it('uses the same two lines per product on the return receipt', function () {
        $bytes = printedBytes($this->actingAs($this->admin)->getJson(route('print.return-receipt', [$this->return, 'width' => 58])));

        expect($bytes)->toContain("Camiseta Azul\n")->toContain('  1 x $50.000');
    });

    it('wraps a long business name instead of cutting it', function () {
        // Without a tenant in context the receipt uses the default settings, named after the app.
        config(['app.name' => 'Drogueria Santa Maria del Rosario']);

        $bytes = printedBytes($this->actingAs($this->admin)->getJson(route('print.receipt', [$this->sale, 'width' => 58])));

        expect($bytes)->toContain("\x1d!\x01Drogueria Santa Maria del\nRosario\n\x1d!\x00");
    });

    it('prints a business name big only when it fits on one line, and never cuts a word', function (string $name, int $width, string $printed) {
        config(['app.name' => $name]);

        $bytes = printedBytes($this->actingAs($this->admin)->getJson(route('print.receipt', [$this->sale, 'width' => $width])));

        expect($bytes)->toContain($printed."\x1d!\x00");
    })->with([
        'short, 58 mm' => ['Megafarma', 58, "\x1d!\x11Megafarma\n"],
        '18 letters, 58 mm' => ['Megafarma ensayo 4', 58, "\x1d!\x01Megafarma ensayo 4\n"],
        '18 letters, 80 mm' => ['Megafarma ensayo 4', 80, "\x1d!\x11Megafarma ensayo 4\n"],
        'a word longer than a big line, 58 mm' => ['Superdroguerias Farmacentroandina', 58, "\x1d!\x01Superdroguerias\nFarmacentroandina\n"],
        'a word longer than a big line, 80 mm' => ['Superdroguerias Farmacentroandina', 80, "\x1d!\x01Superdroguerias Farmacentroandina\n"],
    ]);

    it('names the method of a credit payment instead of its code', function () {
        $bytes = printedBytes($this->actingAs($this->admin)->getJson(route('print.credit-payment', [$this->payment, 'width' => 58])));

        expect($bytes)->toContain('Efectivo')->not->toContain(' efectivo');
    });
});

describe('receipt text helpers', function () {
    $call = fn (string $method, ...$arguments) => (fn () => $this->{$method}(...$arguments))->call(new App\Http\Controllers\PrintController);

    it('pads by letters, so accented words keep the columns aligned', function () use ($call) {
        expect(mb_strlen($call('padTo', 'Acetaminofén', 20)))->toBe(20)
            ->and($call('padTo', 'Niño', 6, STR_PAD_LEFT))->toBe('  Niño')
            ->and($call('padTo', 'demasiado largo', 5))->toBe('demasiado largo');
    });

    it('wraps a name by words over two lines and marks what does not fit', function () use ($call) {
        expect($call('wrapLines', 'Acetaminofén 500 mg tableta recubierta caja por cien unidades', 32, 2))
            ->toBe(['Acetaminofén 500 mg tableta', 'recubierta caja por cien.'])
            ->and($call('wrapLines', 'Gasa', 32, 2))->toBe(['Gasa']);
    });
});

describe('margins and cut of the computer that prints', function () {
    $feeds = fn (string $bytes) => substr_count($bytes, "\x1b\x4a\x18");

    it('uses the default margins and cut when the computer sends no profile', function () use ($feeds) {
        $bytes = printedReceipt($this);

        expect($feeds($bytes))->toBe(12)
            ->and($bytes)->toEndWith("\x1d\x56\x41\x03");
    });

    it('follows the margins and the cut of the profile', function (array $profile, int $feedCount, string $ending) use ($feeds) {
        $bytes = printedReceipt($this, $profile);

        expect($feeds($bytes))->toBe($feedCount);
        $ending === '' ? expect($bytes)->not->toContain("\x1d\x56") : expect($bytes)->toEndWith($ending);
    })->with([
        'cut in place' => [['top' => 2, 'feed' => 3, 'cut' => 'in_place'], 5, "\x1d\x56\x01"],
        'no cut' => [['top' => 4, 'feed' => 10, 'cut' => 'none'], 14, ''],
        'only the feed of the printer' => [['top' => 4, 'feed' => 0, 'cut' => 'to_blade'], 4, "\x1d\x56\x41\x03"],
        'more margin on top' => [['top' => 8, 'feed' => 8, 'cut' => 'to_blade'], 16, "\x1d\x56\x41\x03"],
        'no margins at all' => [['top' => 0, 'feed' => 0, 'cut' => 'none'], 0, ''],
    ]);

    it('keeps the margins within limits and ignores what is not valid', function (array $profile, int $feedCount, string $ending) use ($feeds) {
        $bytes = printedReceipt($this, $profile);

        expect($feeds($bytes))->toBe($feedCount)->and($bytes)->toEndWith($ending);
    })->with([
        'too large' => [['top' => 99, 'feed' => 99], 32, "\x1d\x56\x41\x03"],
        'negative' => [['top' => -5, 'feed' => -1], 0, "\x1d\x56\x41\x03"],
        'not a number' => [['top' => 'abc', 'feed' => '1; DROP'], 12, "\x1d\x56\x41\x03"],
        'unknown cut' => [['cut' => 'laser'], 12, "\x1d\x56\x41\x03"],
        'a list instead of a value' => [['top' => ['4'], 'cut' => ['none']], 12, "\x1d\x56\x41\x03"],
        'fractions are cut down' => [['top' => '2.9', 'feed' => '1.2'], 3, "\x1d\x56\x41\x03"],
    ]);

    it('applies to every ticket the till prints', function (string $route) use ($feeds) {
        $parameters = ['print.receipt' => $this->sale, 'print.return-receipt' => $this->return, 'print.credit' => $this->credit, 'print.credit-payment' => $this->payment];
        $profile = ['top' => 1, 'feed' => 2, 'cut' => 'none', 'width' => 58];

        $bytes = printedBytes($this->actingAs($this->admin)->getJson(route($route, [$parameters[$route], ...$profile])));

        expect($feeds($bytes))->toBe(3)->and($bytes)->not->toContain("\x1d\x56");
    })->with(['print.receipt', 'print.return-receipt', 'print.credit', 'print.credit-payment']);

    it('ends a credit ticket like any other when the computer sends no profile', function (string $route) use ($feeds) {
        $parameters = ['print.credit' => $this->credit, 'print.credit-payment' => $this->payment];

        $bytes = printedBytes($this->actingAs($this->admin)->getJson(route($route, $parameters[$route])));

        expect($feeds($bytes))->toBe(12)->and($bytes)->toEndWith("\x1d\x56\x41\x03");
    })->with(['print.credit', 'print.credit-payment']);

    it('applies to the test page and to price labels', function () use ($feeds) {
        $page = printedBytes($this->actingAs($this->admin)->getJson(route('print.test', ['top' => 1, 'feed' => 2, 'cut' => 'in_place', 'width' => 58])));
        expect($feeds($page))->toBe(3)->and($page)->toEndWith("\x1d\x56\x01");

        $labels = $this->actingAs($this->admin)->postJson(route('print.labels').'?cut=none', ['product_ids' => [$this->product->id]]);
        expect(base64_decode((string) $labels->json('data')))->not->toContain("\x1d\x56");
    });

    it('pads the start with 64 bytes when the computer sends no profile, and not at all when it asks for none', function () {
        expect(printedReceipt($this))->toStartWith(str_repeat("\x00", 64))
            ->and(printedReceipt($this, ['pad' => 0]))->not->toStartWith("\x00");
    });

    it('starts the ticket with blank bytes the printer can throw away, and changes nothing else', function (int $pad) {
        $plain = printedReceipt($this, ['pad' => 0]);
        $padded = printedReceipt($this, ['pad' => $pad]);

        expect($padded)->toStartWith(str_repeat("\x00", $pad).substr($plain, 0, 2))
            ->and(substr($padded, $pad))->toBe($plain);
    })->with([1, 64, 128, 256]);

    it('keeps the padding within limits and ignores what is not valid', function (mixed $pad, int $expected) {
        $bytes = printedReceipt($this, ['pad' => $pad]);

        expect(strlen($bytes) - strlen(ltrim($bytes, "\x00")))->toBe($expected);
    })->with([
        'too large' => [9999, 256],
        'negative' => [-5, 0],
        'not a number' => ['abc', 64],
        'a list instead of a value' => [['64'], 64],
        'fractions are cut down' => ['64.9', 64],
    ]);

    it('pads every ticket the till prints by default', function (string $route) {
        $parameters = ['print.receipt' => $this->sale, 'print.return-receipt' => $this->return, 'print.credit' => $this->credit, 'print.credit-payment' => $this->payment];

        $bytes = printedBytes($this->actingAs($this->admin)->getJson(route($route, [$parameters[$route], 'width' => 58])));

        expect($bytes)->toStartWith(str_repeat("\x00", 64))->and($bytes[64])->not->toBe("\x00");
    })->with(['print.receipt', 'print.return-receipt', 'print.credit', 'print.credit-payment']);

    it('prints a width ruler of 48 characters whatever width is asked, so a person can tell the paper', function (int $width) {
        $bytes = printedBytes($this->actingAs($this->admin)->getJson(route('print.test', ['ruler' => 1, 'width' => $width])));

        expect($bytes)->toContain("REGLA DE ANCHO\n")
            ->toContain(str_repeat('=', 48)."\n")
            ->toContain(str_repeat('1234567890', 4).'12345678'."\n")
            ->not->toContain('Stokity POS')
            ->not->toContain('Prueba de impresora');
    })->with([58, 80]);

    it('prints the same ruler on 58 and on 80 mm, and the ordinary page when the ruler is not asked for', function () {
        $ruler58 = printedBytes($this->actingAs($this->admin)->getJson(route('print.test', ['ruler' => 1, 'width' => 58])));
        $ruler80 = printedBytes($this->actingAs($this->admin)->getJson(route('print.test', ['ruler' => 1, 'width' => 80])));
        $plain = printedBytes($this->actingAs($this->admin)->getJson(route('print.test', ['width' => 58])));

        expect($ruler58)->toBe($ruler80)
            ->and($plain)->toContain('Prueba de impresora')->not->toContain('REGLA DE ANCHO');
    });

    it('treats the ruler flag like a boolean', function (mixed $flag, bool $expected) {
        $bytes = printedBytes($this->actingAs($this->admin)->getJson(route('print.test', ['ruler' => $flag, 'width' => 58])));

        expect(str_contains($bytes, 'REGLA DE ANCHO'))->toBe($expected);
    })->with([['1', true], ['true', true], ['0', false], ['false', false], ['', false]]);

    it('pads the ruler and cuts it like any other page', function () {
        $bytes = printedBytes($this->actingAs($this->admin)->getJson(route('print.test', ['ruler' => 1, 'pad' => 64, 'cut' => 'in_place', 'top' => 1, 'feed' => 2])));

        expect($bytes)->toStartWith(str_repeat("\x00", 64))->toEndWith("\x1d\x56\x01");
    });

    it('does not print the ruler on a calibration page that also names a variant', function () {
        $bytes = printedBytes($this->actingAs($this->admin)->getJson(route('print.test', ['variant' => 'F', 'width' => 58])));

        expect($bytes)->toContain('Prueba de corte: variante F')->not->toContain('REGLA DE ANCHO');
    });

    it('pads the test page and price labels by default', function () {
        $page = printedBytes($this->actingAs($this->admin)->getJson(route('print.test', ['variant' => 'F', 'width' => 58])));
        expect($page)->toStartWith(str_repeat("\x00", 64))->toContain('Prueba de corte: variante F');

        $labels = $this->actingAs($this->admin)->postJson(route('print.labels'), ['product_ids' => [$this->product->id]]);
        expect(base64_decode((string) $labels->json('data')))->toStartWith(str_repeat("\x00", 64));
    });

    it('names the padding variants on a calibration page', function (string $variant) {
        $named = printedBytes($this->actingAs($this->admin)->getJson(route('print.test', ['variant' => $variant, 'width' => 58])));
        expect($named)->toContain("Prueba de corte: variante {$variant}");
    })->with(['F', 'G']);

    it('does not carry the profile of one request over to the next', function () {
        expect(printedReceipt($this, ['cut' => 'none', 'pad' => 0]))->not->toContain("\x1d\x56")->not->toStartWith("\x00");
        expect(printedReceipt($this))->toEndWith("\x1d\x56\x41\x03")->toStartWith(str_repeat("\x00", 64));
    });

    it('names the variant on a calibration page and ignores anything else', function () {
        $named = printedBytes($this->actingAs($this->admin)->getJson(route('print.test', ['variant' => 'C', 'width' => 58])));
        expect($named)->toContain('Prueba de corte: variante C')->not->toContain('Prueba de impresora');

        foreach (['Z', 'c', 'CC', 'A B', '<b>', ['A']] as $invalid) {
            $plain = printedBytes($this->actingAs($this->admin)->getJson(route('print.test', ['variant' => $invalid, 'width' => 58])));
            expect($plain)->toContain('Prueba de impresora')->not->toContain('variante');
        }
    });

    it('prints the date of the test page inside the 32 columns of 58 mm paper', function () {
        $bytes = printedBytes($this->actingAs($this->admin)->getJson(route('print.test', ['width' => 58])));

        preg_match('/Fecha: [^\n]*\n/', $bytes, $line);
        expect(strlen(rtrim($line[0])))->toBeLessThanOrEqual(32);
    });
});
