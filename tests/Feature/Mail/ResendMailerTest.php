<?php

use Illuminate\Mail\Transport\ResendTransport;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Mail;

function resendKeyFromEnvironment(array $variables): ?string
{
    $repository = Env::getRepository();

    foreach ($variables as $name => $value) {
        $repository->set($name, $value);
    }

    try {
        return (require config_path('services.php'))['resend']['key'];
    } finally {
        foreach (array_keys($variables) as $name) {
            $repository->clear($name);
        }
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
