<?php

use App\Authorization\DefaultRoleProvisioner;
use App\Authorization\PermissionCatalog;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleProduct;
use App\Models\SaleReturn;
use App\Models\SaleReturnProduct;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Commissions\CommissionReport;
use App\Tenancy\TenantManager;
use App\Tenancy\TenantProvisioner;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;

/**
 * M7a of PLAN-MODULOS-DROGUERIA: the optional "commissions" module. A product carries a commission percentage;
 * when a seller marked as an earner sells it, the line keeps what it earned (on the list price, only for products
 * without tax); a report adds it up by seller and period, net of returns. With the module off nothing changes.
 */
beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->mock(\App\Services\BlobStorageService::class, function ($mock) {
        $mock->shouldReceive('upload')->andReturn('https://fake.vercel.app/test.webp');
        $mock->shouldReceive('delete')->andReturn(true);
        $mock->shouldReceive('scheduleDelete')->andReturn(null);
    });
});

afterEach(function () {
    Carbon::setTestNow();
    app(TenantManager::class)->forget();
});

/**
 * @return array{tenant: Tenant, admin: User, branch: Branch, category: Category}
 */
function commWorld(string $name, array $features = ['commissions' => true]): array
{
    $tenant = app(TenantProvisioner::class)->create([
        'business_name' => $name,
        'admin_name' => "{$name} Admin",
        'admin_email' => str($name)->slug().'@comm.test',
        'admin_password' => 'password123',
    ]);
    $tenant->forceFill(['features' => $features ?: null])->save();

    $admin = User::allTenants()->where('tenant_id', $tenant->id)->where('role', 'administrador')->firstOrFail();
    $category = app(TenantManager::class)->runAs($tenant, fn () => Category::factory()->create());

    return ['tenant' => $tenant->fresh(), 'admin' => $admin, 'branch' => Branch::allTenants()->findOrFail($admin->branch_id), 'category' => $category];
}

function commSeller(array $world, string $name = 'Vendedora', bool $earns = true, string $role = DefaultRoleProvisioner::VENDEDOR): User
{
    return app(TenantManager::class)->runAs($world['tenant'], function () use ($world, $name, $earns, $role) {
        $user = User::create([
            'name' => $name, 'email' => str($name)->slug().uniqid().'@comm.test', 'password' => bcrypt('x'), 'role' => 'vendedor',
            'branch_id' => $world['branch']->id, 'status' => true, 'earns_commission' => $earns, 'email_verified_at' => now(),
        ]);
        $user->assignRole(Role::where('tenant_id', $world['tenant']->id)->where('name', $role)->firstOrFail());

        return $user;
    });
}

function commProduct(array $world, array $attributes = []): Product
{
    return app(TenantManager::class)->runAs($world['tenant'], fn () => Product::factory()->create(array_merge([
        'name' => 'Aspirina', 'code' => 'ASP-'.uniqid(), 'branch_id' => $world['branch']->id, 'category_id' => $world['category']->id,
        'sale_price' => 100, 'stock' => 100, 'tax' => 0, 'commission_percent' => 10, 'status' => true, 'type' => 'producto',
    ], $attributes)));
}

/** Sells units of a product as the seller, on a date, and returns the line as it was saved. */
function commSell(array $world, User $seller, Product $product, int $quantity = 2, array $line = [], array $sale = []): SaleProduct
{
    return app(TenantManager::class)->runAs($world['tenant'], function () use ($world, $seller, $product, $quantity, $line, $sale) {
        $sold = Sale::factory()->create(array_merge([
            'branch_id' => $world['branch']->id, 'seller_id' => $seller->id, 'status' => 'completed',
            'date' => now('America/Bogota')->toDateTimeString(), 'total' => 1, 'net' => 1,
        ], $sale));

        return SaleProduct::create(array_merge([
            'sale_id' => $sold->id, 'product_id' => $product->id, 'quantity' => $quantity, 'price' => 100, 'subtotal' => 100 * $quantity,
        ], $line))->fresh();
    });
}

function commReturn(array $world, SaleProduct $line, int $units): void
{
    app(TenantManager::class)->runAs($world['tenant'], function () use ($line, $units) {
        $return = SaleReturn::create(['sale_id' => $line->sale_id, 'user_id' => null, 'reason' => 'test']);
        SaleReturnProduct::create(['sale_return_id' => $return->id, 'product_id' => $line->product_id, 'quantity' => $units, 'effective_price' => 100]);
    });
}

function commReport(array $world, User $as, array $query = []): AssertableInertia
{
    $response = test()->actingAs($as)->get(route('commissions.index', $query))->assertOk();

    return AssertableInertia::fromTestResponse($response);
}

describe('what a line earns', function () {
    it('is a percentage of the list price times the units, kept on the line', function () {
        $world = commWorld('Calculo');
        $line = commSell($world, commSeller($world), commProduct($world), 2, ['price' => 90, 'list_price' => 100]);

        expect((float) $line->commission_percent)->toBe(10.0)->and((float) $line->commission_amount)->toBe(20.0);
    });

    it('uses the price when the line was not sold with a promotion', function () {
        $world = commWorld('Sin Promo');
        $line = commSell($world, commSeller($world), commProduct($world, ['commission_percent' => 5]), 4, ['price' => 100]);

        expect((float) $line->commission_amount)->toBe(20.0);
    });

    it('rounds to cents', function () {
        $world = commWorld('Redondeo');
        $line = commSell($world, commSeller($world), commProduct($world, ['commission_percent' => 12.5]), 1, ['price' => 33.33]);

        expect((float) $line->commission_amount)->toBe(4.17);
    });

    it('earns nothing when', function (array $product, bool $earns) {
        $world = commWorld('Nada '.uniqid());
        $line = commSell($world, commSeller($world, earns: $earns), commProduct($world, $product));

        expect($line->commission_amount)->toBeNull()->and($line->commission_percent)->toBeNull();
    })->with([
        'the product has no percentage' => [['commission_percent' => null], true],
        'the percentage is zero' => [['commission_percent' => 0], true],
        'the product carries tax' => [['tax' => 19], true],
        'the seller is not marked as an earner' => [[], false],
    ]);

    it('earns nothing with the module off, whatever the product and the seller say', function () {
        $world = commWorld('Sin Modulo', features: []);
        $line = commSell($world, commSeller($world), commProduct($world));

        expect($line->commission_amount)->toBeNull();
    });

    it('does not rewrite a sale when the percentage of the product changes later', function () {
        $world = commWorld('Historia');
        $product = commProduct($world);
        $line = commSell($world, commSeller($world), $product);

        app(TenantManager::class)->runAs($world['tenant'], fn () => $product->update(['commission_percent' => 50]));

        expect((float) $line->fresh()->commission_amount)->toBe(20.0);
    });

    it('goes to the seller of the sale, not to whoever else is an earner', function () {
        $world = commWorld('Dos Vendedoras');
        $earner = commSeller($world, 'Ana');
        $other = commSeller($world, 'Luisa', earns: false);

        expect(commSell($world, $earner, commProduct($world))->commission_amount)->not->toBeNull()
            ->and(commSell($world, $other, commProduct($world))->commission_amount)->toBeNull();
    });

    it('keeps the amount a line was created with', function () {
        $world = commWorld('Explicita');
        $line = commSell($world, commSeller($world), commProduct($world), 2, ['commission_percent' => 3, 'commission_amount' => 6]);

        expect((float) $line->commission_amount)->toBe(6.0);
    });
});

describe('the report', function () {
    it('adds up each seller in the period, with the detail by product', function () {
        $world = commWorld('Reporte');
        $ana = commSeller($world, 'Ana');
        $luisa = commSeller($world, 'Luisa');
        $aspirin = commProduct($world, ['name' => 'Aspirina']);
        $ibuprofen = commProduct($world, ['name' => 'Ibuprofeno', 'commission_percent' => 5]);
        commSell($world, $ana, $aspirin, 3);
        commSell($world, $ana, $ibuprofen, 2);
        commSell($world, $luisa, $aspirin, 1);

        $page = commReport($world, $world['admin']);

        $page->component('commissions/index')
            ->where('report.totals.net', fn ($value) => (float) $value === 50.0)
            ->where('report.totals.sales', 3)
            ->has('report.sellers', 2)
            ->where('report.sellers.0.seller', 'Ana')
            ->where('report.sellers.0.net', fn ($value) => (float) $value === 40.0)
            ->where('report.sellers.0.sales', 2)
            ->where('report.sellers.0.base', fn ($value) => (float) $value === 500.0)
            ->where('report.sellers.0.products.0.product', 'Aspirina')
            ->where('report.sellers.0.products.0.units', 3)
            ->where('report.sellers.0.products.0.percent', fn ($value) => (float) $value === 10.0)
            ->where('report.sellers.1.seller', 'Luisa');
    });

    it('counts the sales of the period, both ends included, and no others', function () {
        $world = commWorld('Periodo');
        $ana = commSeller($world);
        $product = commProduct($world);
        foreach (['2026-12-14 23:59:00', '2026-12-15 00:00:00', '2026-12-31 23:59:00', '2027-01-01 00:00:00', '2026-11-30 10:00:00'] as $date) {
            commSell($world, $ana, $product, 1, [], ['date' => $date]);
        }

        $page = commReport($world, $world['admin'], ['from' => '2026-12-15', 'to' => '2026-12-31']);

        $page->where('report.totals.sales', 2)->where('report.totals.net', fn ($value) => (float) $value === 20.0);
    });

    it('counts only completed sales: a quote, a cancelled sale and a deleted one earn nothing', function () {
        $world = commWorld('Estados');
        $ana = commSeller($world);
        $product = commProduct($world);
        commSell($world, $ana, $product, 1, [], ['status' => 'completed']);
        commSell($world, $ana, $product, 1, [], ['status' => 'pending']);
        commSell($world, $ana, $product, 1, [], ['status' => 'cancelled']);
        $deleted = commSell($world, $ana, $product, 1);
        app(TenantManager::class)->runAs($world['tenant'], fn () => Sale::findOrFail($deleted->sale_id)->delete());

        commReport($world, $world['admin'])->where('report.totals.sales', 1)->where('report.totals.net', fn ($value) => (float) $value === 10.0);
    });

    it('takes off what was returned, in proportion to the units', function () {
        $world = commWorld('Devoluciones');
        $line = commSell($world, commSeller($world), commProduct($world), 4);
        commReturn($world, $line, 1);

        commReport($world, $world['admin'])
            ->where('report.sellers.0.gross', fn ($value) => (float) $value === 40.0)
            ->where('report.sellers.0.returned', fn ($value) => (float) $value === 10.0)
            ->where('report.sellers.0.net', fn ($value) => (float) $value === 30.0)
            ->where('report.sellers.0.products.0.returned', fn ($value) => (float) $value === 10.0);
    });

    it('takes off every return of the line, never more than was sold', function () {
        $world = commWorld('Varias Devoluciones');
        $line = commSell($world, commSeller($world), commProduct($world), 4);
        commReturn($world, $line, 1);
        commReturn($world, $line, 1);
        commReturn($world, $line, 9);

        commReport($world, $world['admin'])->where('report.sellers.0.net', fn ($value) => (float) $value === 0.0);
    });

    it('lowers the period of the sale when it is returned later, not the period of the return', function () {
        $world = commWorld('Devolucion Tardia');
        $line = commSell($world, commSeller($world), commProduct($world), 2, [], ['date' => '2026-11-05 10:00:00']);
        commReturn($world, $line, 2);

        commReport($world, $world['admin'], ['from' => '2026-11-01', 'to' => '2026-11-15'])->where('report.totals.net', fn ($value) => (float) $value === 0.0);
        commReport($world, $world['admin'], ['from' => '2026-12-01', 'to' => '2026-12-31'])->where('report.totals.sales', 0);
    });

    it('shows the percentage only when it was the same on every line of the product', function () {
        $world = commWorld('Porcentajes');
        $ana = commSeller($world);
        $product = commProduct($world);
        commSell($world, $ana, $product, 1);
        commSell($world, $ana, $product, 1, ['commission_percent' => 20, 'commission_amount' => 20]);

        commReport($world, $world['admin'])->where('report.sellers.0.products.0.percent', null);
    });

    it('answers a seller who was deleted with a name instead of failing', function () {
        $world = commWorld('Vendedor Borrado');
        $ana = commSeller($world, 'Ana');
        commSell($world, $ana, commProduct($world));
        app(TenantManager::class)->runAs($world['tenant'], fn () => $ana->delete());

        commReport($world, $world['admin'])->where('report.sellers.0.seller', 'Ana');
    });

    it('is empty for a period with no sales', function () {
        $world = commWorld('Vacio');

        commReport($world, $world['admin'])->where('report.sellers', [])->where('report.totals.sales', 0);
    });

    it('defaults to the fortnight of today in Bogotá', function (string $today, string $from, string $to) {
        Carbon::setTestNow(CarbonImmutable::parse($today, 'America/Bogota'));
        $world = commWorld('Quincena '.uniqid());

        commReport($world, $world['admin'])->where('period.from', $from)->where('period.to', $to);
    })->with([
        'first half' => ['2026-12-10 10:00:00', '2026-12-01', '2026-12-15'],
        'the 15th' => ['2026-12-15 23:30:00', '2026-12-01', '2026-12-15'],
        'second half' => ['2026-12-16 08:00:00', '2026-12-16', '2026-12-31'],
        'a short month' => ['2027-02-20 08:00:00', '2027-02-16', '2027-02-28'],
    ]);

    it('offers the fortnights and months people pay by', function () {
        $today = CarbonImmutable::parse('2026-12-20', 'America/Bogota');

        $presets = collect(CommissionReport::presets($today))->keyBy('key');

        expect($presets['fortnight']['from'])->toBe('2026-12-16')->and($presets['fortnight']['to'])->toBe('2026-12-31')
            ->and($presets['previous_fortnight']['from'])->toBe('2026-12-01')->and($presets['previous_fortnight']['to'])->toBe('2026-12-15')
            ->and($presets['month']['from'])->toBe('2026-12-01')->and($presets['month']['to'])->toBe('2026-12-31')
            ->and($presets['previous_month']['from'])->toBe('2026-11-01')->and($presets['previous_month']['to'])->toBe('2026-11-30');
        expect(CommissionReport::presets(CarbonImmutable::parse('2027-01-10'))[1])->toMatchArray(['from' => '2026-12-16', 'to' => '2026-12-31']);
    });

    it('rejects a period that ends before it starts and a date that is not a date', function () {
        $world = commWorld('Fechas');

        test()->actingAs($world['admin'])->get(route('commissions.index', ['from' => '2026-12-20', 'to' => '2026-12-10']))->assertSessionHasErrors('to');
        test()->actingAs($world['admin'])->get(route('commissions.index', ['from' => 'ayer']))->assertSessionHasErrors('from');
    });
});

describe('who sees what', function () {
    it('shows a seller only their own, whatever seller they ask for', function () {
        $world = commWorld('Privacidad');
        $ana = commSeller($world, 'Ana');
        $luisa = commSeller($world, 'Luisa');
        $product = commProduct($world);
        commSell($world, $ana, $product, 3);
        commSell($world, $luisa, $product, 1);

        commReport($world, $ana, ['seller_id' => $luisa->id])
            ->where('canViewAll', false)
            ->has('report.sellers', 1)
            ->where('report.sellers.0.seller', 'Ana')
            ->where('report.totals.net', fn ($value) => (float) $value === 30.0);
    });

    it('lets whoever sees everyone narrow it to one seller', function () {
        $world = commWorld('Filtro');
        $ana = commSeller($world, 'Ana');
        $luisa = commSeller($world, 'Luisa');
        $product = commProduct($world);
        commSell($world, $ana, $product, 3);
        commSell($world, $luisa, $product, 1);

        commReport($world, $world['admin'], ['seller_id' => $luisa->id])
            ->where('canViewAll', true)
            ->has('report.sellers', 1)
            ->where('report.sellers.0.seller', 'Luisa');
    });

    it('is forbidden to whoever holds neither permission', function () {
        $world = commWorld('Sin Permiso');
        $manager = commSeller($world, 'Encargada', role: DefaultRoleProvisioner::ENCARGADO);

        test()->actingAs($manager)->get(route('commissions.index'))->assertForbidden();
    });

    it('is not found without the module, even for the administrator', function () {
        $world = commWorld('Apagado', features: []);

        test()->actingAs($world['admin'])->get(route('commissions.index'))->assertNotFound();
    });

    it('asks a guest to log in', function () {
        test()->get(route('commissions.index'))->assertRedirect(route('login'));
    });

    it('never shows what another business earned', function () {
        $mine = commWorld('Mi Negocio');
        $theirs = commWorld('Otro Negocio');
        commSell($theirs, commSeller($theirs, 'Ajena'), commProduct($theirs), 5);
        commSell($mine, commSeller($mine, 'Mia'), commProduct($mine), 1);

        commReport($mine, $mine['admin'])->has('report.sellers', 1)->where('report.sellers.0.seller', 'Mia')->where('report.totals.net', fn ($value) => (float) $value === 10.0);
    });
});

describe('permissions', function () {
    it('gives the administrator and the seller the new permissions and the branch manager none', function () {
        $world = commWorld('Roles');

        $held = fn (string $role) => app(TenantManager::class)->runAs($world['tenant'], fn () => Role::where('tenant_id', $world['tenant']->id)->where('name', $role)->firstOrFail()->permissions->pluck('name')->all());

        expect($held(DefaultRoleProvisioner::ADMINISTRADOR))->toContain('commissions.view', 'commissions.view_own')
            ->and($held(DefaultRoleProvisioner::VENDEDOR))->toContain('commissions.view_own')->not->toContain('commissions.view')
            ->and($held(DefaultRoleProvisioner::ENCARGADO))->not->toContain('commissions.view')->not->toContain('commissions.view_own');
    });

    it('hides them from a business without the module and shows them with it', function () {
        $with = commWorld('Con Modulo');
        $without = commWorld('Sin Modulo Roles', features: []);

        expect(PermissionCatalog::hiddenFor($without['tenant']))->toContain('commissions.view', 'commissions.view_own')
            ->and(PermissionCatalog::hiddenFor($with['tenant']))->not->toContain('commissions.view');
        test()->actingAs($with['admin'])->get(route('settings.roles.create'))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('permissionsByModule.commissions'));
    });

    it('is granted to the default roles additively on a deploy, keeping every customization', function () {
        $world = commWorld('Despliegue', features: []);
        $seller = app(TenantManager::class)->runAs($world['tenant'], function () use ($world) {
            $role = Role::where('tenant_id', $world['tenant']->id)->where('name', DefaultRoleProvisioner::VENDEDOR)->firstOrFail();
            $role->syncPermissions([...$role->permissions->pluck('name')->reject(fn ($name) => in_array($name, ['commissions.view_own', 'sales.refund'], true))->all(), 'reports.view']);

            return $role;
        });
        $migration = require database_path('migrations/2026_12_21_172009_grant_commissions_permissions_to_default_roles.php');

        $migration->up();
        $migration->up();

        $names = app(TenantManager::class)->runAs($world['tenant'], fn () => $seller->fresh()->permissions->pluck('name'));
        expect($names)->toContain('commissions.view_own')->toContain('reports.view')->not->toContain('sales.refund')->not->toContain('commissions.view');

        $migration->down();
        expect(\Spatie\Permission\Models\Permission::where('name', 'commissions.view_own')->exists())->toBeFalse();
    });
});

describe('the fields', function () {
    function commPayload(array $world, array $overrides = []): array
    {
        return array_merge([
            'name' => 'Aspirina', 'code' => 'ASP500', 'purchase_price' => 50, 'sale_price' => 100, 'tax' => 0, 'stock' => 0, 'min_stock' => 5,
            'category_id' => $world['category']->id, 'branch_id' => $world['branch']->id,
        ], $overrides);
    }

    it('saves the commission of a product with the module on', function () {
        $world = commWorld('Campo Producto');
        $product = commProduct($world, ['commission_percent' => null]);

        test()->actingAs($world['admin'])->put(route('products.update', $product), commPayload($world, ['code' => $product->code, 'commission_percent' => 12.5]))->assertSessionHasNoErrors();

        expect((float) Product::allTenants()->findOrFail($product->id)->commission_percent)->toBe(12.5);
    });

    it('saves it on a new product too', function () {
        $world = commWorld('Campo Nuevo');

        test()->actingAs($world['admin'])->post(route('products.store'), commPayload($world, ['commission_percent' => 7]))->assertSessionHasNoErrors();

        expect((float) Product::allTenants()->where('code', 'ASP500')->firstOrFail()->commission_percent)->toBe(7.0);
    });

    it('ignores it without the module', function () {
        $world = commWorld('Campo Apagado', features: []);
        $product = commProduct($world, ['commission_percent' => null]);

        test()->actingAs($world['admin'])->put(route('products.update', $product), commPayload($world, ['code' => $product->code, 'commission_percent' => 12.5]))->assertSessionHasNoErrors();

        expect(Product::allTenants()->findOrFail($product->id)->commission_percent)->toBeNull();
    });

    it('rejects a percentage that is not valid', function (mixed $percent) {
        $world = commWorld('Campo Invalido '.uniqid());
        $product = commProduct($world, ['commission_percent' => 5]);

        test()->actingAs($world['admin'])->put(route('products.update', $product), commPayload($world, ['code' => $product->code, 'commission_percent' => $percent]))->assertSessionHasErrors('commission_percent');

        expect((float) Product::allTenants()->findOrFail($product->id)->commission_percent)->toBe(5.0);
    })->with([-1, 101, 'abc']);

    it('marks a user as an earner with the module on', function () {
        $world = commWorld('Campo Usuario');
        $seller = commSeller($world, earns: false);
        $role = Role::where('tenant_id', $world['tenant']->id)->where('name', DefaultRoleProvisioner::VENDEDOR)->firstOrFail();

        test()->actingAs($world['admin'])->put(route('users.update', $seller), [
            'name' => $seller->name, 'email' => $seller->email, 'role_id' => $role->id, 'branch_id' => $world['branch']->id, 'status' => true, 'earns_commission' => true,
        ])->assertSessionHasNoErrors();

        expect(User::allTenants()->findOrFail($seller->id)->earns_commission)->toBeTrue();
    });

    it('creates a user who earns commission', function () {
        $world = commWorld('Usuario Nuevo');
        $role = Role::where('tenant_id', $world['tenant']->id)->where('name', DefaultRoleProvisioner::VENDEDOR)->firstOrFail();

        test()->actingAs($world['admin'])->post(route('users.store'), [
            'name' => 'Nueva', 'email' => 'nueva@comm.test', 'role_id' => $role->id, 'branch_id' => $world['branch']->id,
            'password' => 'password123', 'password_confirmation' => 'password123', 'earns_commission' => true,
        ])->assertSessionHasNoErrors();

        expect(User::allTenants()->where('email', 'nueva@comm.test')->firstOrFail()->earns_commission)->toBeTrue();
    });

    it('ignores the user mark without the module', function () {
        $world = commWorld('Usuario Apagado', features: []);
        $seller = commSeller($world, earns: false);
        $role = Role::where('tenant_id', $world['tenant']->id)->where('name', DefaultRoleProvisioner::VENDEDOR)->firstOrFail();

        test()->actingAs($world['admin'])->put(route('users.update', $seller), [
            'name' => $seller->name, 'email' => $seller->email, 'role_id' => $role->id, 'branch_id' => $world['branch']->id, 'status' => true, 'earns_commission' => true,
        ])->assertSessionHasNoErrors();

        expect(User::allTenants()->findOrFail($seller->id)->earns_commission)->toBeFalse();
    });

    it('keeps the mark of a user when an edit does not send it', function () {
        $world = commWorld('Usuario Conserva');
        $seller = commSeller($world, earns: true);
        $role = Role::where('tenant_id', $world['tenant']->id)->where('name', DefaultRoleProvisioner::VENDEDOR)->firstOrFail();

        test()->actingAs($world['admin'])->put(route('users.update', $seller), [
            'name' => 'Otro nombre', 'email' => $seller->email, 'role_id' => $role->id, 'branch_id' => $world['branch']->id, 'status' => true,
        ])->assertSessionHasNoErrors();

        expect(User::allTenants()->findOrFail($seller->id)->earns_commission)->toBeTrue();
    });
});

describe('the commission of many products at once', function () {
    function commBulk(array $payload, User $as)
    {
        return test()->actingAs($as)->post(route('products.bulk-commission'), $payload);
    }

    function commOf(Product $product): ?float
    {
        $percent = Product::allTenants()->findOrFail($product->id)->commission_percent;

        return $percent === null ? null : (float) $percent;
    }

    /** @return array{world: array, aspirin: Product, ibuprofen: Product, shampoo: Product, other: Product} */
    function commCatalog(string $name, array $features = ['commissions' => true]): array
    {
        $world = commWorld($name, $features);
        $care = app(TenantManager::class)->runAs($world['tenant'], fn () => Category::factory()->create());
        $otherBranch = app(TenantManager::class)->runAs($world['tenant'], fn () => Branch::factory()->create());

        return [
            'world' => $world,
            'aspirin' => commProduct($world, ['name' => 'Aspirina', 'commission_percent' => null]),
            'ibuprofen' => commProduct($world, ['name' => 'Ibuprofeno', 'commission_percent' => null]),
            'shampoo' => commProduct($world, ['name' => 'Champú', 'commission_percent' => null, 'tax' => 19, 'category_id' => $care->id]),
            'other' => commProduct($world, ['name' => 'De otra sede', 'commission_percent' => null, 'branch_id' => $otherBranch->id]),
        ];
    }

    it('puts the percentage on the products ticked, and only on them', function () {
        $c = commCatalog('Masiva Marcados');

        commBulk(['scope' => 'selected', 'product_ids' => [$c['aspirin']->id, $c['ibuprofen']->id], 'commission_percent' => 10], $c['world']['admin'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Comisión de 10 % puesta a 2 productos');

        expect(commOf($c['aspirin']))->toBe(10.0)->and(commOf($c['ibuprofen']))->toBe(10.0)->and(commOf($c['shampoo']))->toBeNull();
    });

    it('puts it on every product of a category, the way the catalog filters', function () {
        $c = commCatalog('Masiva Categoria');

        commBulk(['scope' => 'filtered', 'filters' => ['category' => $c['world']['category']->id], 'commission_percent' => 10], $c['world']['admin'])->assertSessionHasNoErrors();

        expect(commOf($c['aspirin']))->toBe(10.0)->and(commOf($c['ibuprofen']))->toBe(10.0)->and(commOf($c['shampoo']))->toBeNull();
    });

    it('says how many of the products carry tax, since those earn nothing', function () {
        $c = commCatalog('Masiva Con IVA');

        commBulk(['scope' => 'selected', 'product_ids' => [$c['aspirin']->id, $c['shampoo']->id], 'commission_percent' => 10], $c['world']['admin'])
            ->assertSessionHas('success', 'Comisión de 10 % puesta a 2 productos. 1 lleva IVA y no la generará hasta que les pongas «Sin IVA»');
    });

    it('takes the commission off, with an empty or zero percentage', function (mixed $percent) {
        $c = commCatalog('Masiva Quitar '.uniqid());
        Product::allTenants()->whereIn('id', [$c['aspirin']->id, $c['ibuprofen']->id])->update(['commission_percent' => 10]);

        commBulk(['scope' => 'selected', 'product_ids' => [$c['aspirin']->id], 'commission_percent' => $percent], $c['world']['admin'])
            ->assertSessionHas('success', 'Comisión quitada de 1 producto');

        expect(commOf($c['aspirin']))->toBeNull()->and(commOf($c['ibuprofen']))->toBe(10.0);
    })->with([null, 0, '0']);

    it('keeps the decimals', function () {
        $c = commCatalog('Masiva Decimales');

        commBulk(['scope' => 'selected', 'product_ids' => [$c['aspirin']->id], 'commission_percent' => 7.5], $c['world']['admin'])->assertSessionHas('success', 'Comisión de 7,5 % puesta a 1 producto');

        expect(commOf($c['aspirin']))->toBe(7.5);
    });

    it('also reaches a service priced at each sale, which can earn commission', function () {
        $c = commCatalog('Masiva Servicio');
        $service = commProduct($c['world'], ['type' => 'servicio', 'variable_price' => true, 'commission_percent' => null]);

        commBulk(['scope' => 'selected', 'product_ids' => [$service->id], 'commission_percent' => 15], $c['world']['admin'])->assertSessionHasNoErrors();

        expect(commOf($service))->toBe(15.0);
    });

    it('rejects a percentage that is not valid and changes nothing', function (mixed $percent) {
        $c = commCatalog('Masiva Invalida '.uniqid());

        commBulk(['scope' => 'selected', 'product_ids' => [$c['aspirin']->id], 'commission_percent' => $percent], $c['world']['admin'])->assertSessionHasErrors('commission_percent');

        expect(commOf($c['aspirin']))->toBeNull();
    })->with([101, -1, 'abc']);

    it('rejects an empty selection and a filter that matches nothing', function () {
        $c = commCatalog('Masiva Vacia');

        commBulk(['scope' => 'selected', 'product_ids' => [], 'commission_percent' => 10], $c['world']['admin'])->assertSessionHasErrors('product_ids');
        commBulk(['scope' => 'filtered', 'filters' => ['search' => 'zzzz'], 'commission_percent' => 10], $c['world']['admin'])->assertSessionHasErrors('scope');
    });

    it('is not found without the module, and changes nothing', function () {
        $c = commCatalog('Masiva Apagada', features: []);

        commBulk(['scope' => 'selected', 'product_ids' => [$c['aspirin']->id], 'commission_percent' => 10], $c['world']['admin'])->assertNotFound();

        expect(commOf($c['aspirin']))->toBeNull();
    });

    it('is not for a seller', function () {
        $c = commCatalog('Masiva Vendedor');

        commBulk(['scope' => 'selected', 'product_ids' => [$c['aspirin']->id], 'commission_percent' => 10], commSeller($c['world']))->assertForbidden();

        expect(commOf($c['aspirin']))->toBeNull();
    });

    it('keeps a branch manager to the products of their own branch', function () {
        $c = commCatalog('Masiva Sede');
        $manager = commSeller($c['world'], 'Encargada', role: DefaultRoleProvisioner::ENCARGADO);

        commBulk(['scope' => 'selected', 'product_ids' => [$c['aspirin']->id, $c['other']->id], 'commission_percent' => 10], $manager)->assertForbidden();
        commBulk(['scope' => 'filtered', 'filters' => ['branch' => $c['other']->branch_id], 'commission_percent' => 10], $manager);

        expect(commOf($c['other']))->toBeNull()->and(commOf($c['aspirin']))->toBe(10.0);
    });

    it('rejects ids of another business', function () {
        $mine = commCatalog('Masiva Mia');
        $theirs = commCatalog('Masiva Ajena');

        commBulk(['scope' => 'selected', 'product_ids' => [$theirs['aspirin']->id], 'commission_percent' => 10], $mine['world']['admin'])->assertSessionHasErrors('product_ids.0');

        expect(commOf($theirs['aspirin']))->toBeNull();
    });

    it('leaves the bulk discount working as before', function () {
        $c = commCatalog('Masiva Descuento');

        test()->actingAs($c['world']['admin'])->post(route('products.bulk-discount'), ['scope' => 'selected', 'product_ids' => [$c['aspirin']->id], 'discount_percent' => 10])->assertSessionHasNoErrors();

        expect((float) Product::allTenants()->findOrFail($c['aspirin']->id)->discount_percent)->toBe(10.0);
    });
});
