<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY') ?: env('RESEND_KEY') ?: null,
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'vercel_blob' => [
        'token' => env('BLOB_READ_WRITE_TOKEN'),
    ],

    'qz_tray' => [
        'private_key_b64' => env('PRINTER_PRIVATE_KEY_B64'),
        'certificate_b64' => env('PRINTER_CERTIFICATE_B64'),
    ],

    // Factus (DIAN electronic invoicing). Credentials are per tenant, in einvoicing_accounts.
    'factus' => [
        'urls' => [
            'sandbox' => 'https://api-sandbox.factus.com.co',
            'production' => 'https://api.factus.com.co',
        ],
        'timeout' => 45,
    ],

];
