<?php

use App\Models\BusinessSetting;
use App\Models\Client;
use App\Models\PaymentMethod;

beforeEach(function () {
    BusinessSetting::factory()->create();
    $this->actingAs(adminUser());
});

it('names the client that owns a duplicated document in Spanish', function () {
    $client = Client::factory()->create(['document' => '900111222']);

    $this->post(route('clients.store'), ['name' => 'Otro', 'document' => $client->document])
        ->assertSessionHasErrors(['document' => 'Ya existe un cliente con ese documento.']);
});

it('names the code of a duplicated payment method in Spanish', function () {
    PaymentMethod::factory()->create(['code' => 'nequi']);

    $this->post(route('payment-methods.store'), ['name' => 'Nequi 2', 'code' => 'nequi'])
        ->assertSessionHasErrors(['code' => 'El valor del campo código ya está en uso.']);
});

it('names the fields inside a list in Spanish', function () {
    $errors = validator(['products' => [['id' => 1, 'quantity' => 0]]], ['products.*.quantity' => 'integer|min:1'])->errors();

    expect($errors->first())->toContain('cantidad')->not->toContain('products.0');
});
