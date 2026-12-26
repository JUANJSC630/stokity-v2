<?php

use App\Authorization\DefaultRoleProvisioner;
use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\CashMovement;
use App\Models\CashSession;
use App\Models\Client;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantManager;
use Database\Seeders\PermissionSeeder;
use Spatie\Permission\Models\Role;

/**
 * The permissions of the role editor that used to do nothing: the server answered anyone who could reach the module.
 */
beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->tenant = Tenant::create(['name' => 'Acme', 'slug' => 'acme', 'status' => 'active']);
    app(DefaultRoleProvisioner::class)->seedFor($this->tenant);
    app(TenantManager::class)->set($this->tenant);

    $this->branch = Branch::factory()->create();
    $this->client = Client::factory()->create();
    BusinessSetting::factory()->create(['require_cash_session' => false]);
    PaymentMethod::factory()->create(['code' => 'cash', 'name' => 'Efectivo', 'is_active' => true]);
    $this->product = Product::factory()->create([
        'branch_id' => $this->branch->id, 'sale_price' => 1000, 'purchase_price' => 600, 'stock' => 20, 'type' => 'producto',
    ]);
});

afterEach(fn () => app(TenantManager::class)->forget());

/** A user holding a default role, or a custom role of one branch with exactly the given permissions. */
function permissionUser(string|array $role): User
{
    $user = User::factory()->create(['role' => 'vendedor', 'branch_id' => test()->branch->id, 'status' => true]);

    if (is_array($role)) {
        $custom = Role::findOrCreate('Custom '.uniqid(), 'web');
        $custom->forceFill(['data_scope' => 'branch', 'is_system' => false])->save();
        $role = $custom->syncPermissions($role);
    }

    return $user->assignRole($role);
}

it('opens each page only with its own permission', function (string $url, array $module, string $permission) {
    $url = str_replace(['{client}'], [(string) $this->client->id], $url);

    $this->actingAs(permissionUser([...$module, 'categories.view']))->get($url)->assertForbidden();
    $this->actingAs(permissionUser([...$module, $permission]))->get($url)->assertOk();
    $this->actingAs(permissionUser(DefaultRoleProvisioner::ADMINISTRADOR))->get($url)->assertOk();
})->with([
    'clients' => ['/clients', [], 'clients.view'],
    'a client' => ['/clients/{client}', [], 'clients.view'],
    'new client' => ['/clients/create', ['clients.view'], 'clients.create'],
    'edit a client' => ['/clients/{client}/edit', ['clients.view'], 'clients.update'],
    'new stock movement' => ['/stock-movements/create', ['stock_movements.view'], 'stock_movements.create'],
    'cash history' => ['/cash-sessions', [], 'cash_sessions.view'],
    'expenses' => ['/expenses', ['finances.view'], 'expenses.view'],
    'sales detail' => ['/reports/sales-detail', ['reports.view'], 'reports.sales_detail.view'],
    'products report' => ['/reports/products', ['reports.view'], 'reports.products.view'],
    'sellers report' => ['/reports/sellers', ['reports.view'], 'reports.sellers.view'],
    'cash balance' => ['/reports/cash-balance', ['reports.view'], 'reports.cash_balance.view'],
    'cash outside' => ['/reports/cash-outside', ['reports.view'], 'reports.cash_balance.view'],
    'returns report' => ['/reports/returns', ['reports.view'], 'reports.returns.view'],
]);

it('exports a report only with the export permission and that of the report', function () {
    $this->actingAs(permissionUser(['reports.view', 'reports.products.view']))->get('/reports/products/export/excel')->assertForbidden();
    $this->actingAs(permissionUser(['reports.view', 'reports.export']))->get('/reports/products/export/excel')->assertForbidden();
    $this->actingAs(permissionUser(['reports.view', 'reports.export', 'reports.products.view']))->get('/reports/products/export/excel')->assertOk();
    $this->actingAs(permissionUser(['reports.view']))->get('/reports/export/excel')->assertForbidden();
    $this->actingAs(permissionUser(['reports.view', 'reports.export']))->get('/reports/export/excel')->assertOk();
});

it('writes a client only with the permission of the action', function () {
    $data = ['name' => 'Otro nombre', 'document' => '900111'];

    $this->actingAs(permissionUser(['clients.view']));
    $this->post('/clients', $data)->assertForbidden();
    $this->put("/clients/{$this->client->id}", $data)->assertForbidden();
    $this->delete("/clients/{$this->client->id}")->assertForbidden();
    expect(Client::count())->toBe(1)->and($this->client->fresh()->name)->toBe($this->client->name);

    $this->actingAs(permissionUser(['clients.view', 'clients.update']))->put("/clients/{$this->client->id}", $data)->assertSessionHasNoErrors();
    expect($this->client->fresh()->name)->toBe('Otro nombre');
    $this->actingAs(permissionUser(DefaultRoleProvisioner::VENDEDOR))->delete("/clients/{$this->client->id}")->assertForbidden();
    $this->actingAs(permissionUser(DefaultRoleProvisioner::ENCARGADO))->delete("/clients/{$this->client->id}")->assertRedirect();
});

it('moves neither stock nor cash without the permission', function () {
    $movement = ['product_id' => $this->product->id, 'branch_id' => $this->branch->id, 'type' => 'out', 'quantity' => 1, 'movement_date' => now()->toDateTimeString()];
    $this->actingAs(permissionUser(['stock_movements.view', 'products.view']))->post('/stock-movements', $movement)->assertForbidden();
    expect(StockMovement::count())->toBe(0)->and($this->product->fresh()->stock)->toBe(20);

    $this->actingAs(permissionUser(['pos.access', 'cash_sessions.view']))->post('/cash-sessions', ['opening_amount' => 1000])->assertForbidden();
    expect(CashSession::count())->toBe(0);

    $cashier = permissionUser(['cash_sessions.view', 'cash_sessions.open']);
    $this->actingAs($cashier)->post('/cash-sessions', ['opening_amount' => 1000])->assertSessionHasNoErrors();
    $this->post('/cash-sessions/'.CashSession::firstOrFail()->id.'/movements', ['type' => 'cash_in', 'amount' => 500, 'concept' => 'x'])->assertForbidden();
    expect(CashMovement::count())->toBe(0);
});

it('lets the default seller work as before', function () {
    $this->actingAs(permissionUser(DefaultRoleProvisioner::VENDEDOR));

    $this->post('/cash-sessions', ['opening_amount' => 1000])->assertSessionHasNoErrors();
    $session = CashSession::firstOrFail();
    $this->post("/cash-sessions/{$session->id}/movements", ['type' => 'cash_in', 'amount' => 500, 'concept' => 'x'])->assertSessionHasNoErrors();
    $this->post("/cash-sessions/{$session->id}/close", ['closing_amount_declared' => 1500])->assertSessionHasNoErrors();
    $this->post('/clients', ['name' => 'Nuevo', 'document' => '1'])->assertSessionHasNoErrors();

    expect($session->fresh()->status)->toBe('closed')->and(Client::where('name', 'Nuevo')->exists())->toBeTrue();
});

it('closes a drawer only with cash_sessions.close, or close_any for that of someone else', function () {
    $owner = permissionUser(['cash_sessions.view', 'cash_sessions.open']);
    $this->actingAs($owner)->post('/cash-sessions', ['opening_amount' => 1000]);
    $session = CashSession::firstOrFail();

    $this->post("/cash-sessions/{$session->id}/close", ['closing_amount_declared' => 1000])->assertForbidden();
    expect($session->fresh()->status)->toBe('open');

    $this->actingAs(permissionUser(['cash_sessions.view', 'cash_sessions.close_any']))
        ->post("/cash-sessions/{$session->id}/close", ['closing_amount_declared' => 1000])->assertSessionHasNoErrors();
    expect($session->fresh()->status)->toBe('closed');
});

describe('figures', function () {
    it('hides the purchases of a client', function () {
        Sale::factory()->create(['client_id' => $this->client->id, 'branch_id' => $this->branch->id, 'status' => 'completed', 'total' => 5000]);

        $this->actingAs(permissionUser(['clients.view']))->get("/clients/{$this->client->id}")
            ->assertInertia(fn ($page) => $page->where('sales', null)->where('stats', null));
        $this->actingAs(permissionUser(DefaultRoleProvisioner::VENDEDOR))->get("/clients/{$this->client->id}")
            ->assertInertia(fn ($page) => $page->has('sales.data', 1)->where('stats.total_sales', 1));
    });

    it('hides the cost and the profit', function (array $permissions, bool $sees) {
        $this->actingAs(permissionUser(['finances.view', ...$permissions]))->get('/finances')
            ->assertInertia(fn ($page) => collect(['cogs', 'grossProfit', 'grossMarginPct', 'netProfit'])
                ->reduce(fn ($page, $key) => $sees ? $page->whereNot($key, null) : $page->where($key, null), $page->has('netRevenue')));
    })->with([
        'neither' => [[], false],
        'only the profit: with the income it gives the cost away' => [['finances.view_profit'], false],
        'only the cost: with the income it gives the profit away' => [['finances.view_cogs'], false],
        'both' => [['finances.view_cogs', 'finances.view_profit'], true],
    ]);

    it('hides what a supplier charges', function () {
        $supplier = Supplier::factory()->create(['branch_id' => $this->branch->id]);
        $supplier->products()->attach($this->product->id, ['purchase_price' => 600]);
        StockMovement::factory()->create([
            'product_id' => $this->product->id, 'branch_id' => $this->branch->id, 'supplier_id' => $supplier->id,
            'type' => 'ingreso', 'quantity' => 2, 'unit_cost' => 600,
        ]);

        $page = $this->actingAs(permissionUser(['suppliers.view']))->get("/suppliers/{$supplier->id}")->assertOk();
        expect(json_encode($page->viewData('page')['props']['supplier']))->not->toContain('purchase_price')
            ->and(json_encode($page->viewData('page')['props']['movements']))->not->toContain('unit_cost')
            ->and($page->viewData('page')['props']['totalCost'])->toBeNull();

        $this->actingAs(permissionUser(DefaultRoleProvisioner::ENCARGADO))->get("/suppliers/{$supplier->id}")
            ->assertInertia(fn ($page) => $page->where('totalCost', fn ($cost) => (float) $cost === 1200.0));
    });

    it('never shows the finances of another branch to someone restricted to their own', function (string $query) {
        $other = Branch::factory()->create();
        Sale::factory()->create(['branch_id' => $other->id, 'status' => 'completed', 'total' => 90000, 'date' => now()]);

        $this->actingAs(permissionUser(DefaultRoleProvisioner::ENCARGADO))->get('/finances?'.str_replace('{other}', (string) $other->id, $query))
            ->assertInertia(fn ($page) => $page->where('revenue', fn ($revenue) => (float) $revenue === 0.0)->where('selectedBranch', $this->branch->id));
    })->with(['all of them' => ['branch=0'], 'another one' => ['branch={other}']]);
});

it('changes the role of a user only with users.assign_role', function () {
    $employee = permissionUser(DefaultRoleProvisioner::VENDEDOR);
    $admin = Role::where('name', DefaultRoleProvisioner::ADMINISTRADOR)->firstOrFail();
    $data = ['name' => 'Renombrado', 'email' => $employee->email, 'branch_id' => $this->branch->id, 'status' => true];

    $this->actingAs(permissionUser(['users.view', 'users.update']));
    $this->put("/users/{$employee->id}", [...$data, 'role_id' => $admin->id])->assertSessionHasErrors('role_id');
    expect($employee->fresh()->hasRole($admin))->toBeFalse();

    $this->put("/users/{$employee->id}", [...$data, 'role_id' => $employee->roles()->first()->id])->assertSessionHasNoErrors();
    expect($employee->fresh()->name)->toBe('Renombrado');
});
