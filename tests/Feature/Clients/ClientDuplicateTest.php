<?php

use App\Models\Branch;
use App\Models\Client;
use App\Models\Tenant;
use App\Tenancy\TenantManager;
use App\Tenancy\TenantProvisioner;

beforeEach(function () {
    $this->admin = adminUser(Branch::factory()->create(['status' => true]));
});

it('says that the document already belongs to a client when creating', function () {
    Client::factory()->create(['document' => '1020304050']);

    $this->actingAs($this->admin)->post(route('clients.store'), ['name' => 'Otro', 'document' => '1020304050'])
        ->assertSessionHasErrors(['document' => 'Ya existe un cliente con ese documento.']);
});

it('says that the email already belongs to a client when creating', function () {
    Client::factory()->create(['email' => 'repetido@cliente.test']);

    $this->actingAs($this->admin)->post(route('clients.store'), ['name' => 'Otro', 'document' => '999', 'email' => 'repetido@cliente.test'])
        ->assertSessionHasErrors(['email' => 'Ya existe un cliente con ese correo.']);
});

it('says the same when editing a client into the document of another', function () {
    Client::factory()->create(['document' => '1020304050']);
    $client = Client::factory()->create(['document' => '777']);

    $this->actingAs($this->admin)->put(route('clients.update', $client), ['name' => $client->name, 'document' => '1020304050'])
        ->assertSessionHasErrors(['document' => 'Ya existe un cliente con ese documento.']);
});

it('lets a client keep its own document when editing', function () {
    $client = Client::factory()->create(['document' => '777']);

    $this->actingAs($this->admin)->put(route('clients.update', $client), ['name' => 'Nuevo nombre', 'document' => '777'])
        ->assertSessionHasNoErrors();
});

it('does not mind the document of a client of another business', function () {
    $other = Tenant::create(['name' => 'Otro', 'slug' => 'otro', 'status' => 'active']);
    app(TenantManager::class)->runAs($other, fn () => Client::factory()->create(['document' => '555']));

    $this->actingAs($this->admin)->post(route('clients.store'), ['name' => 'Nuevo', 'document' => '555'])
        ->assertSessionHasNoErrors();
});

it('creates the default client of a new business with the address spelled with its accent', function () {
    $tenant = app(TenantProvisioner::class)->create([
        'business_name' => 'Negocio Nuevo', 'admin_name' => 'Admin Nuevo', 'admin_email' => 'nuevo@example.test', 'admin_password' => 'password123',
    ]);

    $address = app(TenantManager::class)->runAs($tenant, fn () => Client::where('name', 'Consumidor Final')->value('address'));

    expect($address)->toBe('Sin dirección');
});
