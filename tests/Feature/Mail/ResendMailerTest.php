<?php

use Illuminate\Mail\Transport\ResendTransport;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Mail;

/**
 * Evaluates config/services.php with exactly these Resend variables defined, whatever the surrounding
 * environment (CI copies .env.example, which defines RESEND_API_KEY empty), and restores it afterwards.
 *
 * @param  array<string, string>  $variables
 */
function resendKeyFromEnvironment(array $variables): ?string
{
    $names = ['RESEND_API_KEY', 'RESEND_KEY'];
    $saved = [];

    $forget = function (string $name): void {
        unset($_ENV[$name], $_SERVER[$name]);
        putenv($name);
    };

    foreach ($names as $name) {
        $saved[$name] = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)];
        $forget($name);
    }

    foreach ($variables as $name => $value) {
        $_ENV[$name] = $_SERVER[$name] = $value;
        putenv("{$name}={$value}");
    }

    Env::enablePutenv();

    try {
        return (require config_path('services.php'))['resend']['key'];
    } finally {
        foreach ($names as $name) {
            $forget($name);
            [$env, $server, $process] = $saved[$name];

            if ($env !== null) {
                $_ENV[$name] = $env;
            }
            if ($server !== null) {
                $_SERVER[$name] = $server;
            }
            if ($process !== false) {
                putenv("{$name}={$process}");
            }
        }

        Env::enablePutenv();
    }
}

it('builds the Resend transport when the mailer is resend and a key is set', function () {
    config()->set('services.resend.key', 're_test_key');
    Mail::purge('resend');

    expect(Mail::mailer('resend')->getSymfonyTransport())->toBeInstanceOf(ResendTransport::class);
});

it('reads the key from RESEND_API_KEY', function () {
    expect(resendKeyFromEnvironment(['RESEND_API_KEY' => 're_from_api_key']))->toBe('re_from_api_key');
});

it('still accepts the older RESEND_KEY name', function () {
    expect(resendKeyFromEnvironment(['RESEND_KEY' => 're_from_old_name']))->toBe('re_from_old_name');
});

it('prefers RESEND_API_KEY when both are set', function () {
    expect(resendKeyFromEnvironment(['RESEND_API_KEY' => 're_new', 'RESEND_KEY' => 're_old']))->toBe('re_new');
});

it('has no key when neither variable is set, so the mailer cannot be built by accident', function () {
    expect(resendKeyFromEnvironment([]))->toBeNull();
});

it('ignores an empty RESEND_API_KEY and falls back to RESEND_KEY', function () {
    expect(resendKeyFromEnvironment(['RESEND_API_KEY' => '', 'RESEND_KEY' => 're_from_old_name']))->toBe('re_from_old_name');
});

it('treats an empty RESEND_API_KEY on its own as no key', function () {
    expect(resendKeyFromEnvironment(['RESEND_API_KEY' => '']))->toBeNull();
});
