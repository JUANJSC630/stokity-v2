<?php

use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\Client;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\StockMovement;
use App\Support\LockedTransaction;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;

/*
 * Laravel only repeats an outermost transaction, so these tests leave the one
 * RefreshDatabase wraps them in; the next test migrates again.
 */
beforeEach(function () {
    DB::rollBack();

    $this->branch = Branch::factory()->create();
    $this->seller = vendedorUser($this->branch);
    BusinessSetting::factory()->create(['require_cash_session' => false]);
    PaymentMethod::factory()->create(['code' => 'cash', 'is_active' => true]);
    $this->customer = Client::factory()->create();
    $this->product = Product::factory()->create(['branch_id' => $this->branch->id, 'stock' => 10, 'tax' => 0, 'sale_price' => 1000, 'status' => true]);
});

afterEach(function () {
    StockMovement::flushEventListeners();
    RefreshDatabaseState::$migrated = false;
    RefreshDatabaseState::$inMemoryConnections = [];
});

function deadlock(): QueryException
{
    return new QueryException('mysql', 'select * from `products` for update', [], new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock'));
}

/** Each of the first $times sales fails once its stock was already taken, as the loser of a race does. */
function deadlockOnStock(int $times): void
{
    $left = $times;
    StockMovement::created(function () use (&$left) {
        if ($left-- > 0) {
            throw deadlock();
        }
    });
}

function sellTwo(): Illuminate\Testing\TestResponse
{
    $test = test();

    return $test->actingAs($test->seller)->from('/pos')->post(route('sales.store'), [
        'branch_id' => $test->branch->id, 'client_id' => $test->customer->id, 'seller_id' => $test->seller->id,
        'tax' => 0, 'net' => 2000, 'total' => 2000, 'amount_paid' => 2000, 'change_amount' => 0,
        'payment_method' => 'cash', 'date' => now()->toDateTimeString(), 'status' => 'completed', 'source' => 'pos',
        'discount_type' => 'none', 'discount_value' => 0,
        'products' => [['id' => $test->product->id, 'quantity' => 2, 'price' => 1000, 'subtotal' => 2000]],
    ]);
}

it('repeats the sale that lost a deadlock without duplicating anything', function () {
    deadlockOnStock(1);

    sellTwo()->assertSessionHasNoErrors()->assertSessionHas('last_sale_id', Sale::query()->sole()->id);

    expect(Sale::withTrashed()->count())->toBe(1)
        ->and(Sale::query()->sole()->saleProducts()->count())->toBe(1)
        ->and(StockMovement::query()->count())->toBe(1)
        ->and($this->product->fresh()->stock)->toBe(8);
});

it('gives up with a readable message and leaves nothing behind', function () {
    deadlockOnStock(99);

    $error = sellTwo()->assertRedirect('/pos')->assertSessionHasErrors('stock')->getSession()->get('errors')->first('stock');

    expect($error)->toContain('al mismo tiempo')->not->toContain('SQLSTATE')->not->toContain('select')
        ->and(Sale::withTrashed()->count())->toBe(0)
        ->and(StockMovement::query()->count())->toBe(0)
        ->and($this->product->fresh()->stock)->toBe(10);
});

it('repeats a return once', function () {
    sellTwo();
    $sale = Sale::query()->sole();
    deadlockOnStock(1);

    $this->actingAs($this->seller)->from(route('sales.show', $sale))->post(route('sales.returns.store', $sale), [
        'products' => [['product_id' => $this->product->id, 'quantity' => 1]],
    ])->assertSessionHasNoErrors()->assertSessionHas('success');

    expect(SaleReturn::query()->count())->toBe(1)
        ->and($this->product->fresh()->stock)->toBe(9);
});

it('does not repeat other database errors, nor shows them', function () {
    $runs = 0;

    expect(function () use (&$runs) {
        LockedTransaction::run(function () use (&$runs) {
            $runs++;
            DB::table('no_such_table')->get();
        });
    })->toThrow(RuntimeException::class, 'No se pudo guardar');
    expect($runs)->toBe(1);
});

it('lets the messages meant for the user through', function () {
    expect(fn () => LockedTransaction::run(fn () => throw new RuntimeException('Stock insuficiente')))->toThrow(RuntimeException::class, 'Stock insuficiente');
});
