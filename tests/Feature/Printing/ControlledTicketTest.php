<?php

use App\Models\BusinessSetting;
use App\Models\Client;
use App\Models\ControlledDispensing;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductControl;
use App\Models\Sale;
use App\Models\User;
use App\Tenancy\TenantManager;
use App\Tenancy\TenantProvisioner;
use Carbon\Carbon;
use Database\Seeders\PermissionSeeder;
use Inertia\Testing\AssertableInertia;

/*
 * The ticket of a sale that handed over a controlled product (optional "controlled_drugs" module) carries the number
 * of the prescription and the lots the units left from, on the thermal ticket and on the one printed from the browser.
 * The patient is not on it: the register keeps that.
 */
beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    Carbon::setTestNow(Carbon::parse('2026-12-28 10:00:00', 'America/Bogota'));
    $this->world = controlledTicketWorld();
});

afterEach(function () {
    Carbon::setTestNow();
    app(TenantManager::class)->forget();
});

/**
 * @param  array<string, bool>  $features
 * @return array<string, mixed>
 */
function controlledTicketWorld(array $features = ['controlled_drugs' => true, 'batches' => true, 'batches.fefo' => true]): array
{
    $tenant = app(TenantProvisioner::class)->create(['business_name' => 'Droguería '.uniqid(), 'admin_name' => 'Admin', 'admin_email' => uniqid().'@ticket.test', 'admin_password' => 'password123']);
    $tenant->forceFill(['features' => $features])->save();

    return app(TenantManager::class)->runAs($tenant->fresh(), function () use ($tenant) {
        $admin = User::query()->where('role', 'administrador')->firstOrFail();
        BusinessSetting::getSettings()->forceFill(['name' => 'Droguería Central', 'require_cash_session' => false, 'ticket_config' => ['show_logo' => false]])->save();
        $make = fn (string $name) => Product::factory()->create(['name' => $name, 'branch_id' => $admin->branch_id, 'stock' => 0, 'sale_price' => 1000, 'tax' => 0, 'status' => true, 'type' => 'producto']);
        $controlled = $make('Tramadol 50 mg');
        ProductControl::factory()->create(['product_id' => $controlled->id, 'is_controlled' => true, 'requires_prescription' => true]);
        $plain = $make('Crema dental');
        foreach ([[$controlled, 'L-1', 3, now()->addMonth()], [$controlled, 'L-2', 17, now()->addYear()], [$plain, 'C-9', 20, now()->addYear()]] as [$product, $number, $units, $expires]) {
            ProductBatch::factory()->create(['product_id' => $product->id, 'batch_number' => $number, 'expires_at' => $expires, 'quantity_received' => $units, 'quantity_remaining' => $units]);
            $product->increment('stock', $units);
        }

        return [
            'tenant' => $tenant->fresh(), 'admin' => $admin, 'controlled' => $controlled, 'plain' => $plain,
            'patient' => Client::factory()->create(['name' => 'Paciente Ficticio', 'document' => '1020304050']),
        ];
    });
}

/**
 * @param  array<string, int>  $quantities  product key => units
 * @param  array<string, mixed>  $dispensing
 */
function sellControlled(array $quantities, array $dispensing = ['prescription_number' => 'RX-2026-001', 'prescriber_name' => 'Dra. Ficticia']): Sale
{
    $world = test()->world;
    $lines = collect($quantities)->map(fn (int $quantity, string $key) => ['id' => $world[$key]->id, 'quantity' => $quantity, 'price' => 1000, 'subtotal' => 1000 * $quantity])->values()->all();
    $total = 1000 * array_sum($quantities);

    test()->actingAs($world['admin'])->post(route('sales.store'), [
        'source' => 'pos', 'branch_id' => $world['admin']->branch_id, 'client_id' => $world['patient']->id, 'net' => $total, 'total' => $total,
        'amount_paid' => $total, 'change_amount' => 0, 'payment_method' => 'cash', 'status' => 'completed', 'discount_type' => 'none', 'discount_value' => 0,
        'dispensing' => $dispensing, 'products' => $lines,
    ])->assertSessionHasNoErrors();

    return app(TenantManager::class)->runAs($world['tenant'], fn () => Sale::query()->latest('id')->firstOrFail());
}

/** @return list<string> the lines of the ticket, without ESC/POS commands */
function controlledTicketLines(Sale $sale, int $width): array
{
    $response = test()->actingAs(test()->world['admin'])->getJson(route('print.receipt', [$sale, 'width' => $width]))->assertOk();
    $plain = preg_replace(['/[\x1b\x1d][\x20-\x7e][\x00-\x1f]?/', '/[\x00-\x09\x0b-\x1f]/'], '', (string) base64_decode((string) $response->json('data'), true));

    return explode("\n", mb_convert_encoding((string) $plain, 'UTF-8', 'CP850'));
}

/** @return list<string> the lines the thermal ticket printed under the product, joined back where the paper wrapped them */
function controlledTicketBlock(Sale $sale, int $width): array
{
    $lines = controlledTicketLines($sale, $width);
    $start = collect($lines)->search(fn (string $line) => str_starts_with($line, '  Fórmula:'));
    $block = [];
    foreach (array_slice($lines, $start) as $line) {
        if (! str_starts_with($line, '  ')) {
            break;
        }
        $block[] = substr($line, 2);
    }

    return $block;
}

describe('the thermal ticket of a controlled product', function () {
    it('prints the prescription number and the lot under the product on both paper widths', function (int $width, int $cols) {
        $sale = sellControlled(['controlled' => 2]);

        $lines = controlledTicketLines($sale, $width);
        $at = collect($lines)->search(fn (string $line) => str_starts_with($line, 'Tramadol'));

        expect($at)->not->toBeFalse()
            ->and($lines[$at + 2])->toBe('  Fórmula: RX-2026-001')
            ->and($lines[$at + 3])->toBe('  Lote: L-1 x2 vence 28/01/27');
        foreach ($lines as $line) {
            expect(mb_strlen($line))->toBeLessThanOrEqual($cols);
        }
    })->with([[58, 32], [80, 48]]);

    it('lists each lot when the units come from several (FEFO)', function () {
        $sale = sellControlled(['controlled' => 5]);

        $text = implode("\n", controlledTicketLines($sale, 58));

        expect($text)->toContain("  Lote: L-1 x3 vence 28/01/27\n  Lote: L-2 x2 vence 28/12/27");
        expect(substr_count($text, 'Fórmula:'))->toBe(1);
    });

    it('prints only under the controlled line when the sale carries other products', function () {
        $sale = sellControlled(['controlled' => 1, 'plain' => 2]);

        $lines = controlledTicketLines($sale, 58);
        $plainAt = collect($lines)->search(fn (string $line) => str_starts_with($line, 'Crema dental'));

        expect(implode("\n", $lines))->toContain('Fórmula: RX-2026-001')
            ->and($lines[$plainAt + 1])->toStartWith('  2 x')
            ->and($lines[$plainAt + 2])->toStartWith('---')
            ->and(substr_count(implode("\n", $lines), 'Lote:'))->toBe(1);
    });

    it('wraps a long prescription number and a long lot inside the paper', function (int $width, int $cols) {
        $long = 'RX-'.str_repeat('1234567890', 4).'-ABCDE';
        app(TenantManager::class)->runAs($this->world['tenant'], fn () => ProductBatch::query()->where('batch_number', 'L-1')->update(['batch_number' => 'LOTE-MUY-LARGO-'.str_repeat('X', 40)]));

        $sale = sellControlled(['controlled' => 1], ['prescription_number' => $long]);

        $lines = controlledTicketLines($sale, $width);
        foreach ($lines as $line) {
            expect(mb_strlen($line))->toBeLessThanOrEqual($cols);
        }
        $joined = str_replace("\n  ", '', implode("\n", $lines));
        expect($joined)->toContain('Fórmula:'.$long)->toContain('Lote:LOTE-MUY-LARGO-'.str_repeat('X', 40));
    })->with([[58, 32], [80, 48]]);

    it('wraps the detail of a lot too, when the quantity and the date do not fit the paper', function () {
        app(TenantManager::class)->runAs($this->world['tenant'], fn () => ProductBatch::query()->where('batch_number', 'L-1')->update(['batch_number' => 'LOTE-'.str_repeat('7', 24), 'quantity_received' => 100_000, 'quantity_remaining' => 100_000]));
        app(TenantManager::class)->runAs($this->world['tenant'], fn () => Product::query()->whereKey($this->world['controlled']->id)->update(['stock' => 100_017]));

        $sale = sellControlled(['controlled' => 99_999], ['prescription_number' => 'RX-1']);

        foreach (controlledTicketLines($sale, 58) as $line) {
            expect(mb_strlen($line))->toBeLessThanOrEqual(32);
        }
        expect(str_replace("\n  ", ' ', implode("\n", controlledTicketLines($sale, 58))))->toContain('x99.999 vence 28/01/27');
    });

    it('adds no data of the patient: the name stays where the ticket already put it and the document and the prescriber stay out', function () {
        $text = implode("\n", controlledTicketLines(sellControlled(['controlled' => 1]), 80));

        expect($text)->toContain('Fórmula: RX-2026-001')
            ->and(substr_count($text, 'Paciente Ficticio'))->toBe(1)
            ->and($text)->not->toContain('1020304050')->not->toContain('Dra. Ficticia');
    });

    it('leaves the ticket of an ordinary sale as it was', function () {
        $text = implode("\n", controlledTicketLines(sellControlled(['plain' => 1], []), 58));

        expect($text)->not->toContain('Fórmula')->not->toContain('Lote:');
    });

    it('prints the prescription but no lot line when the business does not keep lots', function () {
        $this->world = controlledTicketWorld(['controlled_drugs' => true]);
        $sale = sellControlled(['controlled' => 1]);

        $text = implode("\n", controlledTicketLines($sale, 58));

        expect($text)->toContain('Fórmula: RX-2026-001')->not->toContain('Lote:');
    });

    it('prints nothing of the register once the module is off', function () {
        $sale = sellControlled(['controlled' => 1]);
        $this->world['tenant']->forceFill(['features' => []])->save();

        $text = implode("\n", controlledTicketLines($sale, 58));

        expect(app(TenantManager::class)->runAs($this->world['tenant'], fn () => ControlledDispensing::count()))->toBe(1)
            ->and($text)->not->toContain('Fórmula')->not->toContain('Lote:');
    });

    it('does not take the entries of another sale', function () {
        $first = sellControlled(['controlled' => 1], ['prescription_number' => 'RX-PRIMERA']);
        $second = sellControlled(['controlled' => 1], ['prescription_number' => 'RX-SEGUNDA']);

        $text = implode("\n", controlledTicketLines($second, 58));

        expect($text)->toContain('RX-SEGUNDA')->not->toContain('RX-PRIMERA')
            ->and(implode("\n", controlledTicketLines($first, 58)))->toContain('RX-PRIMERA')->not->toContain('RX-SEGUNDA');
    });

    it('does not print an entry marked as annulled', function () {
        $sale = sellControlled(['controlled' => 1]);
        app(TenantManager::class)->runAs($this->world['tenant'], fn () => ControlledDispensing::query()->update(['annulled_at' => now()]));

        expect(implode("\n", controlledTicketLines($sale, 58)))->not->toContain('Fórmula');
    });
});

describe('after a return', function () {
    it('keeps the lots as dispensed and says how many units came back', function () {
        $sale = sellControlled(['controlled' => 5]);
        $this->actingAs($this->world['admin'])->post(route('sales.returns.store', $sale), ['products' => [['product_id' => $this->world['controlled']->id, 'quantity' => 2]], 'reason' => 'Error'])->assertSessionHasNoErrors();

        $block = controlledTicketBlock($sale, 58);

        expect($block)->toBe(['Fórmula: RX-2026-001', 'Lote: L-1 x3 vence 28/01/27', 'Lote: L-2 x2 vence 28/12/27', 'Devuelto: 2 de 5']);
    });
});

describe('the lines a sale page and a ticket share', function () {
    it('says the same on the thermal ticket and on the sale page, on both papers', function (int $width) {
        $sale = sellControlled(['controlled' => 5, 'plain' => 1]);

        $this->actingAs($this->world['admin'])->get(route('sales.show', $sale))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('sale.saleProducts.0.controlled_lines', ['Fórmula: RX-2026-001', 'Lote: L-1 x3 vence 28/01/27', 'Lote: L-2 x2 vence 28/12/27'])
            ->where('sale.saleProducts.1.controlled_lines', null));

        expect(controlledTicketBlock($sale, $width))->toBe(['Fórmula: RX-2026-001', 'Lote: L-1 x3 vence 28/01/27', 'Lote: L-2 x2 vence 28/12/27']);
    })->with([58, 80]);

    it('uses the latest entry that was not annulled when a line was registered twice', function () {
        $sale = sellControlled(['controlled' => 1]);
        app(TenantManager::class)->runAs($this->world['tenant'], function () {
            $first = ControlledDispensing::query()->firstOrFail();
            $copy = $first->replicate();
            $copy->prescription_number = 'RX-CORREGIDA';
            $copy->save();
            $annulled = $first->replicate();
            $annulled->prescription_number = 'RX-ANULADA';
            $annulled->annulled_at = now();
            $annulled->save();
        });

        $text = implode("\n", controlledTicketLines($sale, 58));

        expect($text)->toContain('RX-CORREGIDA')->not->toContain('RX-2026-001')->not->toContain('RX-ANULADA');
    });
});

describe('who receives the lines in the sale page', function () {
    it('gives them to whoever reads the register and to the seller of the sale', function (string $who) {
        $sale = sellControlled(['controlled' => 1]);
        $user = $who === 'register' ? controlledTicketUser(['sales.view', 'controlled_drugs.view_register']) : controlledTicketUser(['sales.view', 'sales.create']);
        if ($who === 'seller') {
            app(TenantManager::class)->runAs($this->world['tenant'], fn () => Sale::query()->whereKey($sale->id)->update(['seller_id' => $user->id]));
        }

        $this->actingAs($user)->get(route('sales.show', $sale))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('sale.saleProducts.0.controlled_lines.0', 'Fórmula: RX-2026-001'));
    })->with(['register', 'seller']);

    it('keeps them from someone who may only see sales', function () {
        $sale = sellControlled(['controlled' => 1]);
        $viewer = controlledTicketUser(['sales.view']);

        $response = $this->actingAs($viewer)->get(route('sales.show', $sale));

        $response->assertInertia(fn (AssertableInertia $page) => $page->where('sale.saleProducts.0.controlled_lines', null));
        expect($response->getContent())->not->toContain('RX-2026-001')->not->toContain('L-1');
    });

    it('prints the thermal receipt with them only for who reads the register or sold it, the rest of the ticket printed as usual', function (string $who, bool $sees) {
        $sale = sellControlled(['controlled' => 1, 'plain' => 1]);
        $user = match ($who) {
            'only POS' => controlledTicketUser(['pos.access', 'sales.create']),
            'only sales.view' => controlledTicketUser(['sales.view']),
            'register reader' => controlledTicketUser(['sales.view', 'controlled_drugs.view_register']),
            'encargado without the register' => controlledTicketUser(['pos.access', 'sales.view', 'sales.create'], 'encargado'),
            'encargado with the register' => controlledTicketUser(['pos.access', 'sales.view', 'controlled_drugs.view_register'], 'encargado'),
            'administrator with the register' => controlledTicketUser(['sales.view', 'controlled_drugs.view_register'], 'administrador'),
            'seller of the sale' => $this->world['admin'],
            'encargado who sold it' => controlledTicketUser(['pos.access', 'sales.view', 'sales.create'], 'encargado'),
        };
        if ($who === 'encargado who sold it') {
            app(TenantManager::class)->runAs($this->world['tenant'], fn () => Sale::query()->whereKey($sale->id)->update(['seller_id' => $user->id]));
        }

        $response = $this->actingAs($user)->getJson(route('print.receipt', [$sale, 'width' => 58]))->assertOk();
        $bytes = (string) base64_decode((string) $response->json('data'), true);

        expect(str_contains($bytes, 'RX-2026-001'))->toBe($sees)
            ->and(str_contains($bytes, 'L-1'))->toBe($sees)
            ->and($bytes)->toContain('Tramadol')->toContain('Crema dental')->toContain('TOTAL');
    })->with([
        'only POS' => ['only POS', false],
        'only sales.view' => ['only sales.view', false],
        'register reader' => ['register reader', true],
        'encargado without the register' => ['encargado without the register', false],
        'encargado with the register' => ['encargado with the register', true],
        'administrator with the register' => ['administrator with the register', true],
        'seller of the sale' => ['seller of the sale', true],
        'encargado who sold it' => ['encargado who sold it', true],
    ]);

    it('prints nothing of it once the module is off, not even for the seller', function () {
        $sale = sellControlled(['controlled' => 1]);
        $this->world['tenant']->forceFill(['features' => []])->save();

        $response = $this->actingAs($this->world['admin'])->getJson(route('print.receipt', [$sale, 'width' => 58]))->assertOk();

        expect((string) base64_decode((string) $response->json('data'), true))->not->toContain('RX-2026-001');
    });

    it('gives the thermal and web lines of a sale without controlled lines as nothing at all', function () {
        $sale = sellControlled(['plain' => 1], []);

        $this->actingAs($this->world['admin'])->get(route('sales.show', $sale))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('sale.saleProducts.0.controlled_lines', null));
    });
});

/**
 * @param  list<string>  $permissions
 */
function controlledTicketUser(array $permissions, string $label = 'vendedor'): User
{
    return app(TenantManager::class)->runAs(test()->world['tenant'], function () use ($permissions, $label) {
        $user = User::factory()->create(['role' => $label, 'status' => true, 'branch_id' => test()->world['admin']->branch_id]);
        $role = App\Models\Role::findOrCreate('Custom '.uniqid(), 'web');
        $role->forceFill(['data_scope' => 'branch', 'is_system' => false])->save();
        $user->syncRoles([$role->syncPermissions($permissions)]);

        return $user;
    });
}
