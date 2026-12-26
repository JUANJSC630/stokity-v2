<?php

use App\Models\BusinessSetting;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * Railway's edge answers from an address that changes between requests and tells the client's in X-Real-IP, which it
 * always overwrites. Every limit by IP depends on reading that one.
 */
beforeEach(function () {
    BusinessSetting::factory()->create();
    Route::middleware('web')->get('/_ip', fn (Request $request) => ['ip' => $request->ip(), 'secure' => $request->isSecure(), 'host' => $request->getHost()]);
});

/** A request as it reaches the app in production, through one of the many addresses of the edge. */
function throughEdge(string $edge, array $headers = []): array
{
    return ['REMOTE_ADDR' => $edge, ...collect($headers)->mapWithKeys(fn ($value, $name) => ['HTTP_'.strtoupper(str_replace('-', '_', $name)) => $value])->all()];
}

describe('in production', function () {
    beforeEach(function () {
        app()->detectEnvironment(fn () => 'production');
        // Laravel only skips it by itself in the testing environment.
        $this->withoutMiddleware(ValidateCsrfToken::class);
    });

    it('reads the client from X-Real-IP, whatever the edge and the rest of the headers say', function (array $headers) {
        $this->withServerVariables(throughEdge('100.64.0.7', ['X-Real-IP' => '203.0.113.9', 'X-Forwarded-Proto' => 'https', ...$headers]))
            ->get('/_ip')->assertJson(['ip' => '203.0.113.9', 'secure' => true]);
    })->with([
        'nothing else' => [[]],
        'the edge added its own address' => [['X-Forwarded-For' => '203.0.113.9, 152.233.0.1']],
        'the client made one up' => [['X-Forwarded-For' => '198.51.100.88, 203.0.113.9']],
    ]);

    it('adds up the attempts of a client that comes through a different edge each time', function () {
        foreach (range(1, 5) as $edge) {
            $this->withServerVariables(throughEdge("100.64.0.{$edge}", ['X-Real-IP' => '203.0.113.9']))
                ->postJson('/forgot-password', ['email' => 'nadie@example.com'])->assertRedirect();
        }

        $this->withServerVariables(throughEdge('100.64.0.6', ['X-Real-IP' => '203.0.113.9', 'X-Forwarded-For' => '198.51.100.88']))
            ->postJson('/forgot-password', ['email' => 'nadie@example.com'])->assertStatus(429);
        $this->withServerVariables(throughEdge('100.64.0.6', ['X-Real-IP' => '203.0.113.10']))
            ->postJson('/forgot-password', ['email' => 'nadie@example.com'])->assertRedirect();
    });

    it('locks the login of an account after five wrong passwords, through any edge', function () {
        foreach (range(1, 6) as $edge) {
            $response = $this->withServerVariables(throughEdge("100.64.0.{$edge}", ['X-Real-IP' => '203.0.113.9']))
                ->postJson('/login', ['email' => 'alguien@example.com', 'password' => 'mala']);
        }

        expect($response->json('errors.email.0'))->toContain('segundos');
    });

    it('keeps the address of the connection when X-Real-IP is missing or is not one', function (array $headers) {
        $this->withServerVariables(throughEdge('100.64.0.7', $headers))->get('/_ip')->assertJson(['ip' => '100.64.0.7']);
    })->with([
        'missing, with a made up X-Forwarded-For' => [['X-Forwarded-For' => '198.51.100.88']],
        'not an address' => [['X-Real-IP' => 'cualquier cosa']],
    ]);

    it('never takes the host from a header', function () {
        $this->withServerVariables(throughEdge('100.64.0.7', ['X-Real-IP' => '203.0.113.9', 'X-Forwarded-Host' => 'evil.test']))
            ->get('/_ip')->assertJsonMissing(['host' => 'evil.test']);
    });
});

it('trusts no header outside production', function () {
    $this->withServerVariables(throughEdge('127.0.0.1', ['X-Real-IP' => '203.0.113.9', 'X-Forwarded-For' => '203.0.113.9', 'X-Forwarded-Proto' => 'https']))
        ->get('http://localhost/_ip')->assertJson(['ip' => '127.0.0.1', 'secure' => false]);
});
