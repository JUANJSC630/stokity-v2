<?php

use App\Authorization\DefaultRoleProvisioner;
use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\Client;
use App\Models\CreditPayment;
use App\Models\CreditSale;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Role;
use App\Models\Sale;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantManager;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Permissions of the dashboard, the credits, the product page and the payment
 * methods used to only hide a menu item: the server answered anyone. Every
 * case here goes through the real routes with real roles.
 */
beforeEach(function () {
    if (DB::connection()->getDriverName() === 'sqlite') {
        // The credits list orders with MySQL's FIELD(), which SQLite lacks.
        DB::connection()->getPdo()->sqliteCreateFunction('FIELD', function ($value, ...$options): int {
            $position = array_search($value, $options, true);

            return $position === false ? 0 : $position + 1;
        });
    }

    $this->seed(PermissionSeeder::class);
    $this->tenant = Tenant::create(['name' => 'Acme', 'slug' => 'acme', 'status' => 'active']);
    app(DefaultRoleProvisioner::class)->seedFor($this->tenant);

    app(TenantManager::class)->runAs($this->tenant, function () {
        $this->branch = Branch::factory()->create();
        BusinessSetting::factory()->create(['require_cash_session' => false]);
        $this->method = PaymentMethod::factory()->create(['code' => 'cash', 'is_active' => true]);
        $this->product = Product::factory()->create([
            'branch_id' => $this->branch->id, 'purchase_price' => 1234, 'stock' => 10, 'min_stock' => 1,
        ]);
        $client = Client::factory()->create();
        $seller = User::factory()->create(['role' => 'vendedor', 'branch_id' => $this->branch->id]);
        $this->credit = CreditSale::create([
            'code' => 'CR-1', 'type' => CreditSale::TYPE_DUE_DATE, 'status' => CreditSale::STATUS_ACTIVE,
            'client_id' => $client->id, 'seller_id' => $seller->id, 'branch_id' => $this->branch->id,
            'total_amount' => 10000, 'amount_paid' => 0, 'balance' => 10000, 'due_date' => now()->addMonth(),
        ]);
        Sale::factory()->create([
            'branch_id' => $this->branch->id, 'status' => 'completed', 'total' => 50000, 'date' => now(),
        ]);
    });
});

/** A user of the test tenant holding a default role, or a custom role with exactly the given permissions. */
function serverPermissionsUser(string|array $role): User
{
    $test = test();

    return app(TenantManager::class)->runAs($test->tenant, function () use ($test, $role) {
        $user = User::factory()->create(['role' => 'encargado', 'branch_id' => $test->branch->id, 'status' => true]);

        if (is_array($role)) {
            $custom = Role::findOrCreate('Custom '.uniqid(), 'web');
            $custom->forceFill(['data_scope' => 'branch', 'is_system' => false])->save();
            $role = $custom->syncPermissions($role);
        }

        $user->assignRole($role);

        return $user;
    });
}

/** The permissions of a plain cashier: they sell, but hold no dashboard.* nor credits.* permission. */
const CASHIER = [
    'pos.access', 'products.view', 'clients.view', 'clients.create', 'sales.view', 'sales.create',
    'payment_methods.view', 'cash_sessions.view', 'cash_sessions.open', 'cash_sessions.close',
];

describe('route × role', function () {
    it('answers what the permission says', function (string $url, array $expected) {
        $url = strtr($url, ['{credit}' => $this->credit->id, '{product}' => $this->product->id, '{method}' => $this->method->id]);

        $roles = [
            'Administrador' => DefaultRoleProvisioner::ADMINISTRADOR,
            'Encargado' => DefaultRoleProvisioner::ENCARGADO,
            'Vendedor' => DefaultRoleProvisioner::VENDEDOR,
            'cashier' => CASHIER,
            'nothing' => ['clients.view'],
        ];

        $actual = [];
        foreach ($roles as $name => $role) {
            $actual[$name] = $this->actingAs(serverPermissionsUser($role))->get($url)->status();
        }

        expect($actual)->toBe(array_combine(array_keys($roles), $expected));
    })->with([
        // url, [Administrador, Encargado, Vendedor, cashier, nothing]
        'credits' => ['/credits', [200, 200, 200, 403, 403]],
        'credit detail' => ['/credits/{credit}', [200, 200, 200, 403, 403]],
        'new credit' => ['/credits/create', [200, 200, 200, 403, 403]],
        'receivables' => ['/credits/receivables', [200, 200, 200, 403, 403]],
        'overdue count' => ['/credits/overdue-count', [200, 200, 200, 403, 403]],
        'catalog' => ['/products', [200, 200, 200, 200, 403]],
        'product page' => ['/products/{product}', [200, 200, 200, 200, 403]],
        'new product' => ['/products/create', [200, 200, 403, 403, 403]],
        'edit product' => ['/products/{product}/edit', [200, 200, 403, 403, 403]],
        'payment methods' => ['/payment-methods', [200, 200, 200, 200, 403]],
        'new payment method' => ['/payment-methods/create', [200, 403, 403, 403, 403]],
        'edit payment method' => ['/payment-methods/{method}/edit', [200, 403, 403, 403, 403]],
    ]);

    it('separates seeing credits from the receivables total and from creating one', function () {
        $user = serverPermissionsUser(['credits.view']);

        $this->actingAs($user)->get('/credits')->assertOk();
        $this->actingAs($user)->get('/credits/receivables')->assertForbidden();
        $this->actingAs($user)->get('/credits/create')->assertForbidden();
    });
});

describe('credit writes', function () {
    it('rejects an abono without credits.register_payment and leaves the balance alone', function (array $permissions) {
        $this->actingAs(serverPermissionsUser($permissions))
            ->post(route('credits.payments.store', $this->credit), ['amount' => 1000, 'payment_method' => 'cash'])
            ->assertForbidden();

        expect((float) $this->credit->fresh()->balance)->toBe(10000.0)
            ->and(CreditPayment::withoutGlobalScopes()->count())->toBe(0);
    })->with([
        'a cashier' => [CASHIER],
        'someone who may only look' => [['credits.view']],
    ]);

    it('still takes an abono from who may register it', function () {
        $this->actingAs(serverPermissionsUser(DefaultRoleProvisioner::VENDEDOR))
            ->post(route('credits.payments.store', $this->credit), ['amount' => 1000, 'payment_method' => 'cash'])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        expect((float) $this->credit->fresh()->balance)->toBe(9000.0);
    });

    it('rejects a new credit without credits.create', function () {
        $this->actingAs(serverPermissionsUser(CASHIER))
            ->post(route('credits.store'), [
                'type' => 'hold', 'client_id' => $this->credit->client_id, 'branch_id' => $this->branch->id,
                'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => $this->product->sale_price, 'subtotal' => $this->product->sale_price]],
            ])
            ->assertForbidden();

        expect(CreditSale::withoutGlobalScopes()->count())->toBe(1);
    });
});

describe('dashboard', function () {
    it('never sends the income to a Vendedor', function () {
        $this->actingAs(serverPermissionsUser(DefaultRoleProvisioner::VENDEDOR))->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('dashboard')
                ->where('metrics.total_sales_today', 1)
                ->missing('metrics.total_revenue_today')
                ->missing('metrics.total_revenue_month')
                ->missing('metrics.average_sale_today')
                ->missing('metrics.average_sale_month')
                ->missing('metrics.credit_payments_today')
                ->missing('metrics.credit_payments_month')
                ->missing('growth')
                ->missing('dailySales')
                ->missing('paymentBreakdown')
                ->missing('previousMonth')
                ->missing('topProducts')
                ->missing('salesByBranch')
                ->missing('pendingSales')
                ->has('recentSales', 1));
    });

    it('does not send it either when a partial reload asks for it by name', function () {
        $user = serverPermissionsUser(DefaultRoleProvisioner::VENDEDOR);
        $version = $this->actingAs($user)->get('/dashboard')->viewData('page')['version'];

        $props = $this->actingAs($user)->get('/dashboard', [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => $version,
            'X-Inertia-Partial-Component' => 'dashboard',
            'X-Inertia-Partial-Data' => 'metrics,growth,dailySales,paymentBreakdown,previousMonth',
        ])->assertOk()->json('props');

        // Inertia answers null for a requested prop the page did not send.
        expect($props['metrics'])->not->toHaveKey('total_revenue_today')
            ->and([$props['growth'], $props['dailySales'], $props['paymentBreakdown'], $props['previousMonth']])->each->toBeNull();
    });

    it('sends the income to an Encargado, without the sales by branch', function () {
        $this->actingAs(serverPermissionsUser(DefaultRoleProvisioner::ENCARGADO))->get('/dashboard')
            ->assertInertia(fn ($page) => $page
                ->has('metrics.total_revenue_today')
                ->has('paymentBreakdown')
                ->has('dailySales', 7)
                ->has('topProducts')
                ->has('pendingSales')
                ->missing('salesByBranch'));
    });

    it('sends everything to an Administrador', function () {
        $this->actingAs(serverPermissionsUser(DefaultRoleProvisioner::ADMINISTRADOR))->get('/dashboard')
            ->assertInertia(fn ($page) => $page
                ->where('metrics.total_revenue_today', fn ($revenue) => (float) $revenue === 50000.0)
                ->has('salesByBranch', 1)
                ->has('topProducts')
                ->has('pendingSales'));
    });

    it('sends the low stock alert only to who may see it', function (string|array $role, bool $sees) {
        app(TenantManager::class)->runAs($this->tenant, fn () => $this->product->update(['stock' => 0]));

        $this->actingAs(serverPermissionsUser($role))->get('/dashboard')
            ->assertInertia(fn ($page) => $sees
                ? $page->has('lowStockProducts', 1)->where('metrics.low_stock_products', 1)
                : $page->missing('lowStockProducts')->missing('metrics.low_stock_products'));
    })->with([
        'Administrador' => [DefaultRoleProvisioner::ADMINISTRADOR, true],
        'Encargado' => [DefaultRoleProvisioner::ENCARGADO, true],
        'Vendedor' => [DefaultRoleProvisioner::VENDEDOR, false],
        'custom role with it' => [['dashboard.view', 'dashboard.low_stock.view'], true],
        'custom role without it' => [['dashboard.view'], false],
    ]);

    it('grants the alert to the existing default Encargado roles without undoing their changes', function () {
        $role = fn (string $name) => Role::where('tenant_id', $this->tenant->id)->where('name', $name)->firstOrFail();
        app(TenantManager::class)->runAs($this->tenant, function () use ($role) {
            $role(DefaultRoleProvisioner::ENCARGADO)->revokePermissionTo(['dashboard.low_stock.view', 'expenses.view']);
            Role::findOrCreate('Bodega', 'web')->syncPermissions(['dashboard.view']);
        });

        $migration = require database_path('migrations/2026_12_25_120000_grant_low_stock_alert_to_encargado.php');
        $migration->up();
        $migration->up();

        $names = fn (string $name) => $role($name)->permissions()->pluck('name');
        expect($names(DefaultRoleProvisioner::ENCARGADO)->filter(fn (string $name) => $name === 'dashboard.low_stock.view'))->toHaveCount(1)
            ->and($names(DefaultRoleProvisioner::ENCARGADO))->not->toContain('expenses.view')
            ->and($names(DefaultRoleProvisioner::VENDEDOR))->not->toContain('dashboard.low_stock.view')
            ->and($names('Bodega')->all())->toBe(['dashboard.view']);
    });

    it('drops the money of the best sellers for who may see them but not the income', function () {
        app(TenantManager::class)->runAs($this->tenant, fn () => Sale::withoutGlobalScopes()->first()->saleProducts()->create([
            'product_id' => $this->product->id, 'quantity' => 2, 'price' => 25000, 'subtotal' => 50000,
        ]));

        $this->actingAs(serverPermissionsUser(['dashboard.view', 'dashboard.top_products.view']))->get('/dashboard')
            ->assertInertia(fn ($page) => $page
                ->has('topProducts', 1)
                ->missing('topProducts.0.total_amount')
                ->missing('recentSales'));
    });

    it('sends whoever cannot see it to the first section they may open', function (array $permissions, string $route) {
        $this->actingAs(serverPermissionsUser($permissions))->get('/dashboard')->assertRedirect(route($route));
    })->with([
        'a cashier goes to the POS' => [CASHIER, 'pos.index'],
        'someone with only clients' => [['clients.view'], 'clients.index'],
        'someone with only reports' => [['reports.view'], 'reports.index'],
        'nothing to open: their own account' => [['expenses.view'], 'profile.edit'],
    ]);
});

describe('product page', function () {
    it('hides the purchase price from who may not see it', function () {
        $this->actingAs(serverPermissionsUser(DefaultRoleProvisioner::VENDEDOR))->get(route('products.show', $this->product))
            ->assertInertia(fn ($page) => $page->where('product.id', $this->product->id)->missing('product.purchase_price'));

        $this->actingAs(serverPermissionsUser(DefaultRoleProvisioner::ENCARGADO))->get(route('products.show', $this->product))
            ->assertInertia(fn ($page) => $page->has('product.purchase_price'));
    });

    it('still refuses a product of another branch', function () {
        $other = app(TenantManager::class)->runAs($this->tenant, fn () => Product::factory()->create([
            'branch_id' => Branch::factory()->create()->id,
        ]));

        $this->actingAs(serverPermissionsUser(DefaultRoleProvisioner::VENDEDOR))->get(route('products.show', $other))->assertForbidden();
    });
});

describe('payment method writes', function () {
    it('follows the permission of each action', function (array $permissions, array $expected) {
        $user = serverPermissionsUser(['payment_methods.view', ...$permissions]);
        $data = ['name' => 'Efectivo', 'code' => 'cash', 'is_active' => true];

        $actual = [
            'create' => $this->actingAs($user)->post('/payment-methods', ['code' => 'other'] + $data)->status(),
            'update' => $this->actingAs($user)->put("/payment-methods/{$this->method->id}", $data)->status(),
            'toggle' => $this->actingAs($user)->patch("/payment-methods/{$this->method->id}/toggle")->status(),
            'reorder' => $this->actingAs($user)->post('/payment-methods/reorder', ['order' => [['id' => $this->method->id, 'sort_order' => 0]]])->status(),
            'delete' => $this->actingAs($user)->delete("/payment-methods/{$this->method->id}")->status(),
        ];

        expect($actual)->toBe($expected);
    })->with([
        'only looking' => [[], ['create' => 403, 'update' => 403, 'toggle' => 403, 'reorder' => 403, 'delete' => 403]],
        'updating' => [['payment_methods.update'], ['create' => 403, 'update' => 302, 'toggle' => 302, 'reorder' => 302, 'delete' => 403]],
        'creating' => [['payment_methods.create'], ['create' => 302, 'update' => 403, 'toggle' => 403, 'reorder' => 403, 'delete' => 403]],
    ]);
});
