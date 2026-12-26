<?php

it('has no statistics page: the address answers 404, not a server error', function () {
    $this->actingAs(adminUser())->get('/stock-movements/statistics')->assertNotFound();
});
