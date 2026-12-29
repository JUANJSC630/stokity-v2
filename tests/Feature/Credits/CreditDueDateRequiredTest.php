<?php

use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\Category;
use App\Models\Client;
use App\Models\CreditSale;
use App\Models\PaymentMethod;
use App\Models\Product;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->branch = Branch::factory()->create();
    $this->client = Client::factory()->create();
    $this->seller = vendedorUser($this->branch);

    BusinessSetting::factory()->create(['require_cash_session' => false]);
    PaymentMethod::factory()->create(['code' => 'efectivo', 'name' => 'Efectivo', 'is_active' => true]);

    $this->product = Product::factory()->create([
        'branch_id' => $this->branch->id,
        'category_id' => Category::factory()->create()->id,
        'sale_price' => 50000,
        'purchase_price' => 30000,
        'stock' => 10,
        'reserved_stock' => 0,
        'tax' => 0,
        'status' => true,
        'type' => 'producto',
    ]);
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * @param  array<string, mixed>  $overrides
 */
function storeCreditOfType(string $type, array $overrides = []): TestResponse
{
    return test()->actingAs(test()->seller)->post(route('credits.store'), array_merge([
        'type' => $type,
        'client_id' => test()->client->id,
        'branch_id' => test()->branch->id,
        'items' => [['product_id' => test()->product->id, 'quantity' => 1, 'unit_price' => 50000, 'subtotal' => 50000]],
    ], $overrides));
}

it('creates an agreed-date credit with its date', function () {
    storeCreditOfType('due_date', ['due_date' => now()->addDays(10)->toDateString()])->assertSessionHasNoErrors();

    expect(CreditSale::first()->due_date->toDateString())->toBe(now()->addDays(10)->toDateString());
});

it('accepts today as the agreed date', function () {
    storeCreditOfType('due_date', ['due_date' => now()->toDateString()])->assertSessionHasNoErrors();

    expect(CreditSale::count())->toBe(1);
});

it('refuses an agreed-date credit without its date', function (mixed $missing) {
    storeCreditOfType('due_date', ['due_date' => $missing])
        ->assertSessionHasErrors(['due_date' => 'Indica la fecha límite de pago del crédito.']);

    expect(CreditSale::count())->toBe(0)
        ->and($this->product->fresh()->stock)->toBe(10);
})->with([
    'null' => [null],
    'empty text' => [''],
]);

it('refuses an agreed-date credit with no date key at all', function () {
    storeCreditOfType('due_date')->assertSessionHasErrors('due_date');

    expect(CreditSale::count())->toBe(0);
});

it('refuses a date before today in Bogota', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-29 22:30:00', 'America/Bogota'));

    storeCreditOfType('due_date', ['due_date' => '2026-12-28'])
        ->assertSessionHasErrors(['due_date' => 'La fecha límite de pago no puede ser anterior a hoy.']);
    storeCreditOfType('due_date', ['due_date' => '2026-12-29'])->assertSessionHasNoErrors();
});

it('refuses a date that is not a date', function () {
    storeCreditOfType('due_date', ['due_date' => 'pronto'])
        ->assertSessionHasErrors(['due_date' => 'La fecha límite de pago no es válida.']);
});

it('does not ask for a date on the other types of credit', function (string $type, array $extra) {
    storeCreditOfType($type, $extra)->assertSessionHasNoErrors();

    expect(CreditSale::first()->due_date)->toBeNull();
})->with([
    'layaway' => ['layaway', []],
    'hold' => ['hold', []],
    'installments' => ['installments', ['installments_count' => 3]],
]);

it('still checks the date of an installments credit when one is sent', function () {
    storeCreditOfType('installments', ['installments_count' => 3, 'due_date' => '2020-01-01'])
        ->assertSessionHasErrors('due_date');
});

it('ignores a date left over on a layaway or a hold instead of refusing it for a field that is not shown', function (string $type) {
    storeCreditOfType($type, ['due_date' => '2020-01-01'])->assertSessionHasNoErrors();

    expect(CreditSale::first()->due_date)->toBeNull();
})->with(['layaway', 'hold']);
