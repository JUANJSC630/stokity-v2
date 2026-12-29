<?php

use Illuminate\Database\QueryException;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    $this->seller = vendedorUser();
});

describe('403', function () {
    it('answers in Spanish, with no external styles', function () {
        $this->actingAs($this->seller)->get(route('suppliers.index'))
            ->assertForbidden()
            ->assertSee('No tienes permiso para entrar aquí')
            ->assertDontSee('This action is unauthorized')
            ->assertDontSee('cdn.tailwindcss.com')
            ->assertDontSee('Dashboard');
    });

    it('keeps the message a controller gave', function () {
        Route::middleware('web')->get('/_forbidden', fn () => abort(403, 'No tienes acceso a esta sesión'));

        $this->actingAs($this->seller)->get('/_forbidden')->assertForbidden()->assertSee('No tienes acceso a esta sesión');
    });

    it('answers in Spanish to a JSON request too', function () {
        $this->actingAs($this->seller)->getJson(route('suppliers.index'))
            ->assertForbidden()
            ->assertJsonPath('message', 'No tienes permiso para hacer esto.');
    });

    it('follows the appearance the user chose', function (string $appearance, bool $dark) {
        $html = $this->actingAs($this->seller)->withUnencryptedCookie('appearance', $appearance)
            ->get(route('suppliers.index'))->assertForbidden()->getContent();

        expect(str_contains($html, 'class="dark"'))->toBe($dark);
    })->with([['dark', true], ['light', false], ['system', false]]);
});

describe('404', function () {
    it('answers in Spanish, with no external styles', function () {
        $this->actingAs($this->seller)->get('/stock-movements/999999')
            ->assertNotFound()
            ->assertSee('No encontramos lo que buscas')
            ->assertDontSee('Not Found')
            ->assertDontSee('cdn.tailwindcss.com');
    });

    it('answers a JSON request with JSON', function () {
        $this->actingAs($this->seller)->getJson('/stock-movements/999999')->assertNotFound()->assertJsonStructure(['message']);
    });
});

describe('419', function () {
    beforeEach(function () {
        Route::middleware('web')->post('/_expired', fn () => throw new TokenMismatchException('CSRF token mismatch.'));
    });

    it('explains in Spanish what to do', function () {
        $this->actingAs($this->seller)->post('/_expired')
            ->assertStatus(419)
            ->assertSee('Tu sesión venció')
            ->assertDontSee('Page Expired')
            ->assertDontSee('cdn.tailwindcss.com');
    });

    it('takes an Inertia visit back to its page with a warning instead of a raw window', function () {
        $this->actingAs($this->seller)->from('/pos')->post('/_expired', [], ['X-Inertia' => 'true'])
            ->assertStatus(303)
            ->assertRedirect('/pos')
            ->assertSessionHas('warning');
    });

    it('sends whoever lost the session to log in, and back to the same page afterwards', function () {
        $this->from('/pos')->post('/_expired', [], ['X-Inertia' => 'true'])
            ->assertStatus(303)
            ->assertRedirect(route('login'))
            ->assertSessionHas('status')
            ->assertSessionHas('url.intended', url('/pos'));
    });
});

it('never shows the SQL of a deadlock that reaches the user', function () {
    Route::middleware('web')->post('/_deadlock', fn () => throw new QueryException(
        'mysql', 'select * from `products` for update', [], new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock'),
    ));

    $this->actingAs($this->seller)->from('/pos')->post('/_deadlock')
        ->assertRedirect('/pos')
        ->assertSessionHas('error', fn (string $message) => ! str_contains($message, 'SQLSTATE') && str_contains($message, 'al mismo tiempo'));
});
