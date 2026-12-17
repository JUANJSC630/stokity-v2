<?php

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

uses(Illuminate\Foundation\Testing\RefreshDatabase::class);

it('offers the forgot password link on the login page', function () {
    $this->get('/login')->assertInertia(fn (Assert $page) => $page
        ->component('auth/login')
        ->where('canResetPassword', true));
});

it('lets a visitor open the forgot password screen from that link', function () {
    $this->get(route('password.request'))->assertOk();
});

it('limits how many reset emails one address can request per minute', function () {
    Notification::fake();
    $user = User::factory()->create();

    $statuses = collect(range(1, 7))->map(fn () => $this->post('/forgot-password', ['email' => $user->email])->status());

    expect($statuses->take(5)->contains(429))->toBeFalse()
        ->and($statuses->slice(5)->every(fn (int $status) => $status === 429))->toBeTrue();
});

it('still sends the reset email while under the limit', function () {
    Notification::fake();
    $user = User::factory()->create();

    $this->post('/forgot-password', ['email' => $user->email])->assertSessionHasNoErrors();

    Notification::assertSentTo($user, ResetPassword::class);
});
