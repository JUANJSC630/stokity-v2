<?php

use App\Authorization\DefaultRoleProvisioner;
use App\Http\Controllers\SaleController;
use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\CashSession;
use App\Models\Category;
use App\Models\Client;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantManager;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->tenant = Tenant::create(['name' => 'Acme', 'slug' => 'acme', 'status' => 'active']);
    app(DefaultRoleProvisioner::class)->seedFor($this->tenant);
    app(TenantManager::class)->set($this->tenant);

    $this->branch = Branch::factory()->create();
    $this->client = Client::factory()->create();
    BusinessSetting::factory()->create(['require_cash_session' => false]);
    PaymentMethod::factory()->create(['code' => 'cash', 'name' => 'Efectivo', 'is_active' => true]);
    PaymentMethod::factory()->create(['code' => 'nequi', 'name' => 'Nequi', 'is_active' => true]);
    $this->product = Product::factory()->create([
        'branch_id' => $this->branch->id, 'category_id' => Category::factory()->create()->id,
        'sale_price' => 1000, 'purchase_price' => 500, 'stock' => 20, 'tax' => 0,
        'status' => true, 'type' => 'producto', 'variable_price' => false,
    ]);

    $this->admin = sellerNamed('Admin', DefaultRoleProvisioner::ADMINISTRADOR);
    $this->juan = sellerNamed('Juan', DefaultRoleProvisioner::VENDEDOR);
    $this->kelly = sellerNamed('Kelly', DefaultRoleProvisioner::VENDEDOR);
});

afterEach(fn () => app(TenantManager::class)->forget());

function sellerNamed(string $name, string $role): User
{
    $user = User::create([
        'name' => $name, 'email' => uniqid().'@acme.test', 'password' => bcrypt('x'),
        'role' => strtolower($role), 'branch_id' => test()->branch->id, 'status' => true, 'email_verified_at' => now(),
    ]);
    $user->assignRole(Role::where('name', $role)->firstOrFail());

    return $user;
}

function counterSale(array $overrides = [], int $quantity = 3): array
{
    return array_merge([
        'source' => 'pos',
        'branch_id' => test()->branch->id,
        'client_id' => test()->client->id,
        'seller_id' => test()->juan->id,
        'date' => now()->format('Y-m-d\TH:i'),
        'net' => 1000 * $quantity, 'total' => 1000 * $quantity, 'amount_paid' => 1000 * $quantity, 'change_amount' => 0,
        'payment_method' => 'cash', 'status' => 'completed',
        'discount_type' => 'none', 'discount_value' => 0,
        'products' => [['id' => test()->product->id, 'quantity' => $quantity, 'price' => 1000, 'subtotal' => 1000 * $quantity]],
    ], $overrides);
}

function quoteOf(User $user): Sale
{
    test()->actingAs($user)->post(route('sales.store'), counterSale(['status' => 'pending', 'amount_paid' => 0, 'payment_method' => '']))->assertSessionHasNoErrors();

    return Sale::latest('id')->firstOrFail();
}

/** Runs a controller action with a model read before someone else changed the row, as in a race. */
function raceOnQuote(User $user, Sale $stale, string $method, array $data = []): mixed
{
    $request = Request::create('/pos', 'POST', $data);
    $request->setLaravelSession(app('session')->driver());
    $request->setUserResolver(fn () => $user);
    app()->instance('request', $request);
    test()->actingAs($user);

    return $method === 'destroyPending'
        ? app(SaleController::class)->destroyPending($stale)
        : app(SaleController::class)->{$method}($request, $stale);
}

describe('cash must cover the total', function () {
    it('rejects a cash sale paid with less than its total', function () {
        $this->actingAs($this->juan)->post(route('sales.store'), counterSale(['amount_paid' => 10]))
            ->assertSessionHasErrors(['amount_paid' => 'El monto recibido ($10) es menor que el total de la venta ($3.000).']);

        expect(Sale::count())->toBe(0)
            ->and($this->product->fresh()->stock)->toBe(20);
    });

    it('compares against the total of the server, not the one in the request', function () {
        $this->actingAs($this->juan)->post(route('sales.store'), counterSale(['total' => 10, 'net' => 10, 'amount_paid' => 10]))
            ->assertSessionHasErrors('amount_paid');
    });

    it('rejects it when a quote is charged', function () {
        $quote = quoteOf($this->juan);

        $this->actingAs($this->juan)->post(route('sales.complete', $quote), counterSale(['amount_paid' => 2999]))
            ->assertSessionHasErrors('amount_paid');

        expect($quote->fresh()->status)->toBe('pending')
            ->and($this->product->fresh()->stock)->toBe(20);
    });

    it('works out the change itself', function () {
        $this->actingAs($this->juan)->post(route('sales.store'), counterSale(['amount_paid' => 5000, 'change_amount' => 0]))
            ->assertSessionHasNoErrors();

        expect((float) Sale::sole()->change_amount)->toBe(2000.0);
    });

    it('charges any other method for exactly the total', function () {
        $this->actingAs($this->juan)->post(route('sales.store'), counterSale(['payment_method' => 'nequi', 'amount_paid' => 0, 'change_amount' => 700]))
            ->assertSessionHasNoErrors();

        expect((float) Sale::sole()->amount_paid)->toBe(3000.0)
            ->and((float) Sale::sole()->change_amount)->toBe(0.0);
    });

    it('does not ask for money to save a quote', function () {
        expect(quoteOf($this->juan)->status)->toBe('pending');
    });
});

describe('who sold it (sales.assign_seller)', function () {
    it('credits the sale to the user in session, whatever the request says', function () {
        $this->actingAs($this->kelly)->post(route('sales.store'), counterSale(['seller_id' => $this->juan->id]))->assertSessionHasNoErrors();

        expect(Sale::sole()->seller_id)->toBe($this->kelly->id);
    });

    it('lets an administrator sell on behalf of someone else', function () {
        $this->actingAs($this->admin)->post(route('sales.store'), counterSale(['seller_id' => $this->juan->id]))->assertSessionHasNoErrors();

        expect(Sale::sole()->seller_id)->toBe($this->juan->id);
    });

    it('keeps the seller when a user who can edit sales but not assign them changes it', function () {
        $this->actingAs($this->kelly)->post(route('sales.store'), counterSale())->assertSessionHasNoErrors();
        $sale = Sale::sole();
        $this->juan->roles->first()->givePermissionTo('sales.update');
        $edit = ['branch_id' => $sale->branch_id, 'client_id' => $sale->client_id, 'seller_id' => $this->juan->id, 'tax' => 0, 'net' => 3000, 'total' => 3000, 'payment_method' => 'cash', 'date' => $sale->date->format('Y-m-d\TH:i'), 'status' => 'completed'];

        $this->actingAs($this->juan->fresh())->put(route('sales.update', $sale), $edit)->assertSessionHasNoErrors();
        expect($sale->fresh()->seller_id)->toBe($this->kelly->id);

        $this->actingAs($this->admin)->put(route('sales.update', $sale), $edit)->assertSessionHasNoErrors();
        expect($sale->fresh()->seller_id)->toBe($this->juan->id);
    });

    it('is granted to the administrator only', function () {
        expect($this->admin->can('sales.assign_seller'))->toBeTrue()
            ->and($this->juan->can('sales.assign_seller'))->toBeFalse()
            ->and(sellerNamed('Ana', DefaultRoleProvisioner::ENCARGADO)->can('sales.assign_seller'))->toBeFalse();
    });

    it('reaches existing businesses without touching what they changed in their roles', function () {
        $admin = Role::where('name', 'Administrador')->firstOrFail();
        $seller = Role::where('name', 'Vendedor')->firstOrFail();
        $admin->revokePermissionTo('sales.assign_seller');
        $seller->revokePermissionTo('pos.apply_discount');
        $migration = require database_path('migrations/2026_12_25_120000_grant_assign_seller_permission_to_administrators.php');

        $migration->up();
        $migration->up();

        expect($admin->fresh()->hasPermissionTo('sales.assign_seller'))->toBeTrue()
            ->and($seller->fresh()->hasPermissionTo('sales.assign_seller'))->toBeFalse()
            ->and($seller->fresh()->hasPermissionTo('pos.apply_discount'))->toBeFalse();
    });
});

describe('when it was sold', function () {
    it('takes the time from the server and ignores the one in the request', function (string $sent) {
        $this->travelTo('2026-12-24 13:01:21');

        $this->actingAs($this->admin)->post(route('sales.store'), counterSale(['date' => $sent]))->assertSessionHasNoErrors();

        expect(Sale::sole()->date->format('Y-m-d H:i:s'))->toBe('2026-12-24 13:01:21');
    })->with(['minutes ahead' => '2026-12-24T13:05', 'another day' => '2020-01-01T10:00', 'not a date' => 'x']);
});

describe('quotes', function () {
    it('leaves the sale to whoever charges the quote and remembers who wrote it', function () {
        $quote = quoteOf($this->juan);
        $drawer = CashSession::factory()->create(['branch_id' => $this->branch->id, 'opened_by_user_id' => $this->kelly->id, 'status' => 'open']);

        $this->actingAs($this->kelly)->post(route('sales.complete', $quote), counterSale())->assertSessionHasNoErrors();

        expect($quote->fresh())
            ->seller_id->toBe($this->kelly->id)
            ->quoted_by_user_id->toBe($this->juan->id)
            ->session_id->toBe($drawer->id);
    });

    it('takes the seller as the author of a quote saved before authors were recorded', function () {
        $quote = quoteOf($this->juan);
        DB::table('sales')->where('id', $quote->id)->update(['quoted_by_user_id' => null]);

        $this->actingAs($this->kelly)->post(route('sales.complete', $quote), counterSale())->assertSessionHasNoErrors();

        expect($quote->fresh()->quoted_by_user_id)->toBe($this->juan->id);
    });

    it('charges a quote once and tells the second cashier who did it', function () {
        $quote = quoteOf($this->juan);
        $this->travelTo('2026-12-24 13:12:04');
        $this->actingAs($this->kelly)->post(route('sales.complete', $quote), counterSale())->assertSessionHasNoErrors();

        $this->actingAs($this->juan)->post(route('sales.complete', $quote), counterSale())
            ->assertRedirect()
            ->assertSessionHasErrors(['sale' => "Esta cotización ya la cobró Kelly el 24/12/2026 a las 13:12 (venta #{$quote->code}). No la cobres de nuevo."]);

        expect(Sale::count())->toBe(1)
            ->and($this->product->fresh()->stock)->toBe(17)
            ->and(StockMovement::where('type', 'out')->count())->toBe(1);
    });

    it('does not change the lines of a quote charged a moment before', function () {
        $quote = quoteOf($this->juan);
        $stale = Sale::find($quote->id);
        $this->actingAs($this->kelly)->post(route('sales.complete', $quote), counterSale())->assertSessionHasNoErrors();

        raceOnQuote($this->juan, $stale, 'updatePending', counterSale(quantity: 9));

        expect((int) $quote->fresh()->saleProducts->sum('quantity'))->toBe(3)
            ->and((float) $quote->fresh()->total)->toBe(3000.0);
    });

    it('does not delete a quote charged a moment before', function () {
        $quote = quoteOf($this->juan);
        $stale = Sale::find($quote->id);
        $this->actingAs($this->kelly)->post(route('sales.complete', $quote), counterSale())->assertSessionHasNoErrors();

        raceOnQuote($this->juan, $stale, 'destroyPending');

        expect(Sale::find($quote->id)?->status)->toBe('completed')
            ->and($quote->fresh()->saleProducts)->toHaveCount(1);
    });

    it('says whose each quote is and who may delete it', function () {
        quoteOf($this->juan);

        $this->actingAs($this->kelly)->getJson(route('sales.pending'))->assertOk()
            ->assertJsonFragment(['created_by' => 'Juan', 'is_own' => false, 'can_delete' => false]);
        $this->actingAs($this->juan)->getJson(route('sales.pending'))
            ->assertJsonFragment(['created_by' => 'Juan', 'is_own' => true, 'can_delete' => true]);
        $this->actingAs($this->admin)->getJson(route('sales.pending'))
            ->assertJsonFragment(['is_own' => false, 'can_delete' => true]);
    });

    it('only lets its author, or whoever deletes sales, delete a quote', function () {
        $quote = quoteOf($this->juan);

        $this->actingAs($this->kelly)->delete(route('sales.pending.destroy', $quote))->assertForbidden();
        expect($quote->fresh())->not->toBeNull();

        $this->actingAs($this->juan)->delete(route('sales.pending.destroy', $quote))->assertRedirect();
        expect($quote->fresh())->toBeNull();

        $other = quoteOf($this->juan);
        $this->actingAs($this->admin)->delete(route('sales.pending.destroy', $other))->assertRedirect();
        expect($other->fresh())->toBeNull();
    });
});

describe('quantity must be a whole number', function () {
    dataset('fractional quantities', [
        'decimal' => [2.5],
        'decimal text' => ['2.5'],
        'comma text' => ['2,5'],
        'whole number with a decimal part' => ['3.0'],
    ]);

    it('rejects a fractional quantity with a message in Spanish and sells nothing', function (mixed $quantity) {
        $payload = counterSale();
        $payload['products'][0]['quantity'] = $quantity;

        $this->actingAs($this->juan)->post(route('sales.store'), $payload)
            ->assertSessionHasErrors(['products.0.quantity' => 'La cantidad debe ser un número entero, sin decimales.']);

        expect(Sale::count())->toBe(0)
            ->and($this->product->fresh()->stock)->toBe(20);
    })->with('fractional quantities');

    it('rejects zero and negative quantities', function (int $quantity) {
        $payload = counterSale();
        $payload['products'][0]['quantity'] = $quantity;

        $this->actingAs($this->juan)->post(route('sales.store'), $payload)
            ->assertSessionHasErrors(['products.0.quantity' => 'La cantidad mínima es 1.']);

        expect(Sale::count())->toBe(0);
    })->with([0, -3]);

    it('rejects it as well when a quote is charged or saved', function () {
        $quote = quoteOf($this->juan);
        $payload = counterSale();
        $payload['products'][0]['quantity'] = 2.5;

        $this->actingAs($this->juan)->post(route('sales.complete', $quote), $payload)
            ->assertSessionHasErrors(['products.0.quantity' => 'La cantidad debe ser un número entero, sin decimales.']);
        $this->actingAs($this->juan)->patch(route('sales.pending.update', $quote), $payload)
            ->assertSessionHasErrors(['products.0.quantity' => 'La cantidad debe ser un número entero, sin decimales.']);

        expect($quote->fresh()->status)->toBe('pending');
    });

    it('still takes a whole quantity', function () {
        $this->actingAs($this->juan)->post(route('sales.store'), counterSale(quantity: 2))->assertSessionHasNoErrors();

        expect($this->product->fresh()->stock)->toBe(18);
    });
});
