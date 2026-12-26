<?php

use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\Category;
use App\Models\Client;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;

beforeEach(function () {
    $this->branch = Branch::factory()->create();
    $this->category = Category::factory()->create();
    $this->seller = vendedorUser($this->branch);

    BusinessSetting::factory()->create(['require_cash_session' => false]);
    PaymentMethod::factory()->create(['code' => 'cash']);
    Client::factory()->create();

    $this->product = Product::factory()->create([
        'branch_id' => $this->branch->id,
        'category_id' => $this->category->id,
        'name' => 'Café Test',
        'code' => 'CAFE001',
        'stock' => 50,
        'tax' => 0,
        'status' => true,
    ]);
});

describe('POS Flow', function () {
    it('GET /pos returns 200 with expected props', function () {
        $response = $this->actingAs($this->seller)
            ->get(route('pos.index'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('pos/index')
            ->has('branches')
            ->has('clients')
            ->has('categories')
            ->has('currentSession')
            ->has('requireCashSession')
        );
    });

    it('product search returns products from user branch', function () {
        $response = $this->actingAs($this->seller)
            ->getJson(route('api.products.search', ['q' => 'Café']));

        $response->assertOk();
        $response->assertJsonFragment(['name' => 'Café Test']);
    });

    it('product search does not return products from other branches', function () {
        $otherBranch = Branch::factory()->create();
        Product::factory()->create([
            'branch_id' => $otherBranch->id,
            'category_id' => $this->category->id,
            'name' => 'Café Otro',
            'code' => 'CAFE002',
            'status' => true,
        ]);

        $response = $this->actingAs($this->seller)
            ->getJson(route('api.products.search', ['q' => 'Café']));

        $response->assertOk();
        $response->assertJsonMissing(['name' => 'Café Otro']);
    });

    it('product search includes rate limit header', function () {
        $response = $this->actingAs($this->seller)
            ->getJson(route('api.products.search', ['q' => 'test']));

        $response->assertOk();
        $response->assertHeader('X-RateLimit-Limit');
    });

    it('sends the phone of the clients, so the POS can search by it', function () {
        // The list goes by name, and the other client has a random one.
        Client::factory()->create(['name' => '000 Ana', 'phone' => '3001234567']);

        $this->actingAs($this->seller)->get(route('pos.index'))
            ->assertInertia(fn ($page) => $page->where('clients.0.phone', '3001234567'));
    });

    it('saves the notes of a sale, a quote, its update and its charge', function () {
        $client = Client::firstOrFail();
        $lines = ['net' => 1000, 'total' => 1000, 'products' => [['id' => $this->product->id, 'quantity' => 1, 'price' => $this->product->sale_price, 'subtotal' => $this->product->sale_price]]];
        $sale = [...$lines, 'source' => 'pos', 'branch_id' => $this->branch->id, 'client_id' => $client->id, 'seller_id' => $this->seller->id,
            'date' => now('America/Bogota')->format('Y-m-d H:i'), 'discount_type' => 'none', 'discount_value' => 0];
        $payment = ['payment_method' => 'cash', 'amount_paid' => 10_000_000, 'change_amount' => 0];
        $this->actingAs($this->seller);

        $this->post(route('sales.store'), [...$sale, ...$payment, 'status' => 'completed', 'notes' => 'Entregar a domicilio'])->assertSessionHasNoErrors();
        expect(Sale::latest('id')->first()->notes)->toBe('Entregar a domicilio');

        $this->post(route('sales.store'), [...$sale, 'status' => 'pending', 'notes' => 'Reservar hasta el lunes'])->assertSessionHasNoErrors();
        $quote = Sale::latest('id')->first();
        expect($quote->notes)->toBe('Reservar hasta el lunes');

        $this->patch(route('sales.pending.update', $quote), [...$lines, 'notes' => 'Reservar hasta el martes'])->assertSessionHasNoErrors();
        expect($quote->fresh()->notes)->toBe('Reservar hasta el martes');

        $this->patch(route('sales.pending.update', $quote), $lines)->assertSessionHasNoErrors();
        expect($quote->fresh()->notes)->toBe('Reservar hasta el martes');

        $this->post(route('sales.complete', $quote), [...$lines, ...$payment, 'notes' => 'Pagó completo'])->assertSessionHasNoErrors();
        expect($quote->fresh())->status->toBe('completed')->notes->toBe('Pagó completo');
    });

    it('POS shows require_cash_session info when enabled', function () {
        // Realistic tenant context: a real seller belongs to a tenant, and its
        // business settings are read scoped to that tenant.
        $tenant = \App\Models\Tenant::create(['name' => 'pos-tenant', 'slug' => 'pos-tenant', 'status' => 'active']);

        $settings = BusinessSetting::first();
        $settings->tenant_id = $tenant->id;
        $settings->require_cash_session = true;
        $settings->save();

        $this->seller->tenant_id = $tenant->id;
        $this->seller->save();

        $response = $this->actingAs($this->seller)
            ->get(route('pos.index'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('requireCashSession', true)
            ->where('currentSession', null)
        );
    });
});
