<?php

it('sends the app name from config so the browser title never says Laravel', function () {
    config(['app.name' => 'Mi Tienda']);

    $this->get(route('login'))
        ->assertOk()
        ->assertSee('<meta name="application-name" content="Mi Tienda">', false)
        ->assertDontSee('- Laravel', false);
});

it('escapes the app name it puts in the page', function () {
    config(['app.name' => 'Tienda "<b>"']);

    $this->get(route('login'))->assertDontSee('content="Tienda "<b>""', false);
});

it('shares the app name as an Inertia prop for the server render', function () {
    config(['app.name' => 'Mi Tienda']);

    expect($this->get(route('login'))->viewData('page')['props']['name'])->toBe('Mi Tienda');
});
