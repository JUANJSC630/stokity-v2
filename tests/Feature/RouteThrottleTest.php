<?php

use App\Models\Branch;
use App\Models\BusinessSetting;

beforeEach(function () {
    BusinessSetting::factory()->create();
    $this->admin = adminUser(Branch::factory()->create());
});

it('lets a barcode scanner search the catalog far above one request a second', function () {
    $this->actingAs($this->admin);

    foreach (range(1, 150) as $attempt) {
        $this->getJson(route('api.products.search', ['q' => 'x']))->assertOk();
    }
});

it('still throttles the product search eventually', function () {
    $this->actingAs($this->admin);

    $statuses = collect(range(1, 260))->map(fn () => $this->getJson(route('api.products.search', ['q' => 'x']))->status());

    expect($statuses->contains(429))->toBeTrue();
});

it('rate limits the QZ signing endpoint', function () {
    config(['services.qz_tray.private_key_b64' => '']);
    $this->actingAs($this->admin);

    $statuses = collect(range(1, 140))->map(fn () => $this->get(route('qz.sign', ['request' => 'x']))->status());

    expect($statuses->contains(429))->toBeTrue();
    expect($statuses->take(100)->contains(429))->toBeFalse();
});

it('answers 429 on every limited route', function (string $url, string $method, int $limit, bool $guest) {
    config(['services.qz_tray.private_key_b64' => '']);
    $guest ? null : $this->actingAs($this->admin);

    $statuses = collect(range(1, $limit + 1))->map(fn () => $this->call($method, $url, [], [], [], ['HTTP_ACCEPT' => 'application/json'])->status());

    expect($statuses->take($limit)->contains(429))->toBeFalse()
        ->and($statuses->last())->toBe(429);
})->with([
    'password reset link' => ['/forgot-password', 'POST', 5, true],
    'verification e-mail' => ['/email/verification-notification', 'POST', 6, false],
    'store health' => ['/api/v1/store/health', 'GET', 120, true],
]);

it('counts in the shared cache store, so every server process sees the same count', function () {
    config(['cache.default' => 'database']);
    app()->forgetInstance('cache');
    app()->forgetInstance('cache.store');
    app()->forgetInstance(\Illuminate\Cache\RateLimiter::class);

    foreach (range(1, 5) as $attempt) {
        $this->postJson('/forgot-password', ['email' => 'nadie@example.com']);
    }

    expect(\Illuminate\Support\Facades\DB::table('cache')->count())->toBeGreaterThan(0);
    $this->postJson('/forgot-password', ['email' => 'nadie@example.com'])->assertStatus(429);
});
