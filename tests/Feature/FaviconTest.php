<?php

use App\Models\BusinessSetting;
use App\Models\Tenant;
use App\Tenancy\TenantManager;

uses(\Illuminate\Foundation\Testing\RefreshDatabase::class);

it('serves the Stokity favicons when there is no business logo', function () {
    $response = $this->get('/');

    $response->assertOk()
        ->assertSee('href="/favicon.svg"', false)
        ->assertSee('href="/favicon.ico"', false)
        ->assertSee('href="/apple-touch-icon.png"', false);
});

it('serves the business logo as favicon when the business has one', function () {
    $logo = 'https://abc123.public.blob.vercel-storage.com/stokity/t1/settings/logo.webp';
    $tenant = Tenant::create(['name' => 'Acme', 'slug' => 'acme', 'status' => 'active']);
    app(TenantManager::class)->runAs($tenant, fn () => BusinessSetting::create([
        'name' => 'Acme Accesorios', 'currency_symbol' => '$', 'logo' => $logo,
    ]));
    app(TenantManager::class)->forget();

    $response = $this->withCookie('last_tenant', 'acme')->get('/');

    $response->assertOk()
        ->assertSee('<link rel="icon" href="'.$logo.'"', false)
        ->assertSee('<link rel="apple-touch-icon" href="'.$logo.'"', false)
        ->assertDontSee('href="/favicon.svg"', false);
});
