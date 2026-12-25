<?php

use App\Models\Branch;
use App\Models\Client;
use App\Models\ElectronicDocument;
use App\Models\Sale;
use App\Tenancy\TenantManager;
use App\Tenancy\TenantProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia;
use Tests\Support\FactusSimulator;

/*
 * Who an electronic invoice is made out to: its address, its NIT, and that every screen and ticket names that buyer.
 * Against the simulated Factus: nothing here reaches the internet.
 */
beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    config(['feature_modules.released' => [...config('feature_modules.released'), 'einvoicing']]);
    Cache::flush();

    $this->simulator = (new FactusSimulator)->install();
    $this->world = buyerWorld();
});

afterEach(fn () => app(TenantManager::class)->forget());

/** A pharmacy with the module on, whose branch has an address and a municipality. */
function buyerWorld(bool $moduleOn = true): array
{
    $tenant = app(TenantProvisioner::class)->create(['business_name' => 'Farmacia '.uniqid(), 'admin_name' => 'Admin', 'admin_email' => uniqid().'@buyer.test', 'admin_password' => 'password123']);
    $tenant->forceFill(['features' => $moduleOn ? ['einvoicing' => true] : null])->save();

    return app(TenantManager::class)->runAs($tenant->fresh(), function () use ($tenant) {
        $admin = App\Models\User::query()->where('role', 'administrador')->firstOrFail();
        $branch = Branch::query()->findOrFail($admin->branch_id);
        $branch->forceFill(['einvoice_numbering_range_id' => 389, 'address' => 'Carrera 10 # 5-20', 'municipality_code' => '68679'])->save();
        App\Models\EinvoicingAccount::factory()->connected()->create()->forceFill(['credit_note_range_id' => 1776])->save();

        return ['tenant' => $tenant->fresh(), 'admin' => $admin, 'branch' => $branch];
    });
}

function buyerSale(array $client = [], int $quantity = 2): Sale
{
    $world = test()->world;

    return app(TenantManager::class)->runAs($world['tenant'], function () use ($world, $client, $quantity) {
        $buyer = $client === [] ? Client::where('document', '0000000000')->firstOrFail() : Client::factory()->create(['municipality_code' => null, 'address' => null, 'identification_type' => null, 'legal_organization' => null, 'tribute_code' => null, ...$client]);
        $sale = Sale::factory()->create(['branch_id' => $world['branch']->id, 'client_id' => $buyer->id, 'seller_id' => $world['admin']->id, 'code' => 'V-'.uniqid(), 'tax' => 0, 'net' => 1000 * $quantity, 'total' => 1000 * $quantity, 'payment_method' => 'cash', 'status' => 'completed', 'discount_type' => 'none', 'discount_amount' => 0]);
        $product = App\Models\Product::factory()->create(['branch_id' => $world['branch']->id, 'tax' => 0, 'sale_price' => 1000]);
        $sale->saleProducts()->create(['product_id' => $product->id, 'quantity' => $quantity, 'price' => 1000, 'subtotal' => 1000 * $quantity]);

        return $sale->fresh();
    });
}

function issueTo(Sale $sale, ?array $customer = null): Illuminate\Testing\TestResponse
{
    $body = $customer === null ? [] : ['customer' => ['identification_type' => '13', 'identification' => '', 'name' => '', 'email' => '', ...$customer]];

    return test()->actingAs(test()->world['admin'])->post(route('einvoicing.sales.store', $sale), $body);
}

function sentCustomer(int $index = 0): array
{
    return test()->simulator->accepted()[$index]['customer'];
}

const COMPANY = ['identification_type' => '31', 'identification' => '900123456-8', 'name' => 'Aliada SAS'];

describe('the address of the buyer', function () {
    it('is the one of the branch for a buyer written at the counter', function () {
        issueTo(buyerSale(), COMPANY)->assertSessionHas('success');

        expect(sentCustomer())->toMatchArray(['identification' => '900123456', 'address' => 'Carrera 10 # 5-20', 'municipality_code' => '68679', 'country_code' => 'CO']);
    });

    it('is the one of the client when it is complete, also when the client is written at the counter', function () {
        $client = ['name' => 'Aliada SAS', 'document' => '900123456-8', 'address' => 'Calle 1 # 2-3', 'municipality_code' => '11001'];

        issueTo(buyerSale($client));
        issueTo(buyerSale([...$client, 'document' => '900777666-4', 'email' => 'otra@aliada.test']), ['identification_type' => '31', 'identification' => '900777666-4', 'name' => 'Aliada SAS']);

        expect(sentCustomer(0))->toMatchArray(['address' => 'Calle 1 # 2-3', 'municipality_code' => '11001'])
            ->and(sentCustomer(1))->toMatchArray(['address' => 'Calle 1 # 2-3', 'municipality_code' => '11001']);
    });

    it('never mixes half an address of the client with the municipality of the branch', function () {
        issueTo(buyerSale(['name' => 'Ana', 'document' => '1020304050', 'address' => 'Calle 9 # 9-9']));

        expect(sentCustomer())->toMatchArray(['address' => 'Carrera 10 # 5-20', 'municipality_code' => '68679']);
    });

    it('is not sent for consumidor final, nor when the branch has none', function () {
        issueTo(buyerSale(), []);
        app(TenantManager::class)->runAs($this->world['tenant'], fn () => $this->world['branch']->forceFill(['municipality_code' => null])->save());
        issueTo(buyerSale(), COMPANY);

        expect(sentCustomer(0))->not->toHaveKeys(['address', 'municipality_code'])
            ->and(sentCustomer(1))->not->toHaveKeys(['address', 'municipality_code']);
    });

    it('goes on the credit note too', function () {
        $sale = buyerSale();
        issueTo($sale, COMPANY);

        $this->actingAs($this->world['admin'])->post(route('sales.returns.store', $sale), ['products' => [['product_id' => $sale->saleProducts->first()->product_id, 'quantity' => 1]]]);

        expect(array_values($this->simulator->notes)[0]['payload']['customer'])->toMatchArray(['identification' => '900123456', 'address' => 'Carrera 10 # 5-20', 'municipality_code' => '68679']);
    });
});

describe('a NIT written as a cédula', function () {
    it('is invoiced as a NIT with its check digit apart', function () {
        issueTo(buyerSale(), [...COMPANY, 'identification_type' => '13'])->assertSessionHas('success');

        expect(sentCustomer())->toMatchArray(['identification_document_code' => '31', 'identification' => '900123456', 'dv' => '8', 'company' => 'Aliada SAS']);
    });

    it('is refused with a wrong check digit, instead of going out glued to the number', function () {
        issueTo(buyerSale(), [...COMPANY, 'identification_type' => '13', 'identification' => '900123456-1'])
            ->assertSessionHasErrors(['customer.identification' => 'El dígito de verificación del NIT no es correcto.']);

        expect($this->simulator->bills)->toBeEmpty();
    });

    it('is corrected on the client form too, and for a client saved that way before', function () {
        $form = ['name' => 'Aliada SAS', 'document' => '900123456-8', 'identification_type' => '13'];
        $this->actingAs($this->world['admin'])->post(route('clients.store'), $form)->assertSessionHasNoErrors();

        $saved = app(TenantManager::class)->runAs($this->world['tenant'], fn () => Client::where('document', '900123456-8')->value('identification_type'));
        issueTo(buyerSale(['name' => 'Vieja SAS', 'document' => '900777666-4', 'identification_type' => '13']));

        expect($saved)->toBe('31')->and(sentCustomer()['identification_document_code'])->toBe('31');
    });

    it('leaves a cédula alone', function () {
        issueTo(buyerSale(), ['identification' => '1020304050', 'name' => 'Ana Pérez']);

        expect(sentCustomer())->toMatchArray(['identification_document_code' => '13', 'identification' => '1020304050', 'names' => 'Ana Pérez'])->not->toHaveKey('dv');
    });
});

describe('the buyer on screen and on paper', function () {
    it('is named on the list, on its credit note too, and can be searched', function () {
        $sale = buyerSale();
        issueTo($sale, [...COMPANY, 'name' => 'Droguería Aliada SAS']);
        $this->post(route('sales.returns.store', $sale), ['products' => [['product_id' => $sale->saleProducts->first()->product_id, 'quantity' => 1]]]);
        issueTo(buyerSale(), []);

        $list = fn (array $query = []) => $this->actingAs($this->world['admin'])->get(route('einvoicing.index', $query));
        $list()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('documents.data.0.buyer', 'Consumidor final')
            ->where('documents.data.1.buyer', 'Droguería Aliada SAS')
            ->where('documents.data.2.buyer', 'Droguería Aliada SAS'));
        $list(['search' => 'droguería ali'])->assertInertia(fn (AssertableInertia $page) => $page->where('documents.total', 2));
        $list(['search' => '900123456'])->assertInertia(fn (AssertableInertia $page) => $page->where('documents.total', 2));
    });

    it('is printed on the ticket with its document, instead of the client of the sale', function () {
        $sale = buyerSale();
        issueTo($sale, COMPANY);

        $bytes = (string) base64_decode((string) $this->actingAs($this->world['admin'])->getJson(route('print.receipt', [$sale, 'width' => 58]))->json('data'), true);

        expect(str_contains($bytes, 'Aliada SAS'))->toBeTrue()
            ->and(str_contains($bytes, '900123456-8'))->toBeTrue()
            ->and(str_contains($bytes, 'Consumidor Final'))->toBeFalse();
        $this->get(route('sales.show', $sale))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('electronicInvoice.buyer', ['name' => 'Aliada SAS', 'identification' => '900123456-8']));
    });
});

it('never offers the filler e-mail of the generic client', function () {
    $sale = buyerSale();
    app(TenantManager::class)->runAs($this->world['tenant'], fn () => $sale->client->forceFill(['email' => 'sincorreo@example.com'])->save());

    $this->actingAs($this->world['admin'])->get(route('sales.show', $sale))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('electronicInvoice.customer.email', '')->where('electronicInvoice.client_email', null));
});

describe('deleting an invoiced sale', function () {
    it('tells the page which invoice will be annulled', function () {
        $sale = buyerSale();
        $edit = fn () => $this->actingAs($this->world['admin'])->get(route('sales.edit', $sale))->assertOk();
        $edit()->assertInertia(fn (AssertableInertia $page) => $page->where('annuls_invoice', null));

        issueTo($sale, COMPANY);
        $number = app(TenantManager::class)->runAs($this->world['tenant'], fn () => ElectronicDocument::query()->value('number'));

        $edit()->assertInertia(fn (AssertableInertia $page) => $page->where('annuls_invoice', $number));
    });

    it('issues that credit note and says so, or keeps the sale when it is refused', function () {
        $sale = buyerSale();
        issueTo($sale, ['identification' => '1020304050', 'name' => 'Ana Pérez']);

        $this->simulator->noteRejection = ['message' => 'Rechazada', 'errors' => []];
        $this->delete(route('sales.destroy', $sale))->assertSessionHas('error');
        expect($sale->fresh()->trashed())->toBeFalse();

        $this->simulator->noteRejection = null;
        $this->delete(route('sales.destroy', $sale))->assertSessionHas('success');
        expect(Sale::withoutGlobalScopes()->find($sale->id)->deleted_at)->not->toBeNull()
            ->and(array_values($this->simulator->notes)[0]['payload'])->toMatchArray(['correction_concept_code' => '2'])
            ->and(array_values($this->simulator->notes)[0]['payload']['customer']['identification'])->toBe('1020304050');
    });
});

it('changes nothing for a business without the module', function () {
    $this->world = buyerWorld(moduleOn: false);
    $sale = buyerSale();

    $this->actingAs($this->world['admin'])->get(route('sales.edit', $sale))->assertInertia(fn (AssertableInertia $page) => $page->missing('annuls_invoice'));
    $this->post(route('clients.store'), ['name' => 'Aliada SAS', 'document' => '900123456-1'])->assertSessionHasNoErrors();
});
