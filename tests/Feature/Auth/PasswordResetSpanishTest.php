<?php

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Notification;

uses(Illuminate\Foundation\Testing\RefreshDatabase::class);

beforeEach(fn () => app()->setLocale('es'));

it('sends the password reset email in Spanish', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post('/forgot-password', ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user) {
        $mail = $notification->toMail($user);
        $html = (string) $mail->render();

        expect($mail->subject)->toBe('Notificación de restablecimiento de contraseña')
            ->and($html)->toContain('¡Hola!', 'Restablecer contraseña', 'vence en 60 minutos', 'Saludos,', 'Todos los derechos reservados')
            ->and($html)->not->toContain('Hello!', 'Reset Password', 'Regards,', 'All rights reserved', 'expire in');

        return true;
    });
});

it('translates every string Laravel puts in the reset email', function (string $english) {
    expect(__($english))->not->toBe($english);
})->with([
    'subject' => 'Reset Password Notification',
    'intro' => 'You are receiving this email because we received a password reset request for your account.',
    'button' => 'Reset Password',
    'expiry' => 'This password reset link will expire in :count minutes.',
    'ignore' => 'If you did not request a password reset, no further action is required.',
    'greeting' => 'Hello!',
    'error greeting' => 'Whoops!',
    'sign-off' => 'Regards,',
    'footer' => 'All rights reserved.',
    'button trouble' => "If you're having trouble clicking the \":actionText\" button, copy and paste the URL below\ninto your web browser:",
]);

it('answers a reset request in Spanish, whether or not the account exists', function () {
    Notification::fake();

    $this->post('/forgot-password', ['email' => 'nobody@example.test'])
        ->assertSessionHas('status', 'Si la cuenta existe, se enviará un enlace para restablecer la contraseña.');
});

it('leaves English untouched for anyone who still uses it', function () {
    app()->setLocale('en');

    expect(__('Hello!'))->toBe('Hello!')
        ->and(__('A reset link will be sent if the account exists.'))->toBe('A reset link will be sent if the account exists.');
});
