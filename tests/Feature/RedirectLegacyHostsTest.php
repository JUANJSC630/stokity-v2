<?php

use App\Models\BusinessSetting;

const REDIRECT_CANONICAL_HOST = 'stokity.app';
const REDIRECT_LEGACY_HOST = 'stokity-v2-production.up.railway.app';

beforeEach(fn () => BusinessSetting::factory()->create());

function enableLegacyRedirect(): void
{
    config()->set('app.canonical_host', REDIRECT_CANONICAL_HOST);
    config()->set('app.legacy_hosts', [REDIRECT_LEGACY_HOST, 'www.stokity.app']);
}

it('does nothing while no canonical host is configured', function () {
    config()->set('app.legacy_hosts', [REDIRECT_LEGACY_HOST]);

    $this->get('https://'.REDIRECT_LEGACY_HOST.'/login')->assertOk();
});

it('redirects a page load on a legacy host to the canonical host keeping path and query', function () {
    enableLegacyRedirect();

    $this->get('https://'.REDIRECT_LEGACY_HOST.'/login?next=%2Fdashboard')
        ->assertStatus(307)
        ->assertRedirect('https://'.REDIRECT_CANONICAL_HOST.'/login?next=%2Fdashboard');
});

it('redirects www to the canonical host too', function () {
    enableLegacyRedirect();

    $this->get('https://www.stokity.app/login')->assertStatus(307)->assertRedirect('https://'.REDIRECT_CANONICAL_HOST.'/login');
});

it('redirects HEAD requests', function () {
    enableLegacyRedirect();

    $this->call('HEAD', 'https://'.REDIRECT_LEGACY_HOST.'/login')->assertStatus(307);
});

it('matches the legacy host regardless of case', function () {
    enableLegacyRedirect();

    $this->get('https://'.strtoupper(REDIRECT_LEGACY_HOST).'/login')->assertStatus(307);
});

it('leaves the canonical host alone', function () {
    enableLegacyRedirect();

    $this->get('https://'.REDIRECT_CANONICAL_HOST.'/login')->assertOk();
});

it('leaves any other host alone, such as the platform health checker', function () {
    enableLegacyRedirect();

    $this->get('https://healthcheck.railway.app/login')->assertOk();
});

it('never redirects the health check, even on a legacy host', function () {
    enableLegacyRedirect();

    $this->get('https://'.REDIRECT_LEGACY_HOST.'/up')->assertOk();
});

it('never redirects the storefront API, which a cross-host redirect would break', function (string $path) {
    enableLegacyRedirect();

    $response = $this->get('https://'.REDIRECT_LEGACY_HOST.$path);

    expect($response->getStatusCode())->not->toBe(307)
        ->and((string) $response->headers->get('Location'))->not->toContain(REDIRECT_CANONICAL_HOST);
})->with([
    'info' => '/api/v1/store/info',
    'products' => '/api/v1/store/products',
]);

it('does not touch writes, so a sale in progress on an old tab is not lost', function (string $method) {
    enableLegacyRedirect();

    $response = $this->call($method, 'https://'.REDIRECT_LEGACY_HOST.'/login');

    expect((string) $response->headers->get('Location'))->not->toContain(REDIRECT_CANONICAL_HOST);
})->with(['POST', 'PUT', 'PATCH', 'DELETE']);

it('sends an Inertia visit to the canonical host with a full page load', function () {
    enableLegacyRedirect();

    $this->get('https://'.REDIRECT_LEGACY_HOST.'/login', ['X-Inertia' => 'true'])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', 'https://'.REDIRECT_CANONICAL_HOST.'/login');
});

it('cannot be used as an open redirect', function () {
    enableLegacyRedirect();

    $location = (string) $this->get('https://'.REDIRECT_LEGACY_HOST.'//evil.example/login')->headers->get('Location');

    expect(parse_url($location, PHP_URL_HOST))->toBe(REDIRECT_CANONICAL_HOST);
});

it('parses the comma separated legacy host list from the environment', function () {
    $repository = Illuminate\Support\Env::getRepository();
    $repository->set('APP_LEGACY_HOSTS', ' Foo.test , ,bar.test');

    try {
        $config = require config_path('app.php');
    } finally {
        $repository->clear('APP_LEGACY_HOSTS');
    }

    expect($config['legacy_hosts'])->toBe(['foo.test', 'bar.test']);
});

it('has no legacy hosts when the variable is empty', function () {
    expect((require config_path('app.php'))['legacy_hosts'])->toBe([]);
});
