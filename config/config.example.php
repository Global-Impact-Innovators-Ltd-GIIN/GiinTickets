<?php
// GIIN Ticketing System - configuration example.
// Copy this file to config.php (same folder) and fill in the real values.
// config.php lives OUTSIDE the web root on the server and is never committed.
// See DEPLOY.md. No em dashes or en dashes in this file's comments.

return [
    // Database. Driver is mysql on ServerByt, sqlite only for local tests.
    'db' => [
        'driver'   => 'mysql',
        'host'     => 'sdb-i.hosting.stackcp.net',
        'dbname'   => 'giin_gts-313839fa63',
        'user'     => 'CHANGE_ME', // the matching owner user created in the panel (DEPLOY.md Step 2)
        'pass'     => 'CHANGE_ME',
        'charset'  => 'utf8mb4',
        // SQLite only (tests/smoke.php): 'path' => __DIR__ . '/../storage/test.sqlite',
    ],

    // Base URL of the installed system, no trailing slash.
    // Example: https://tickets.giin.co.rw
    'base_url' => 'http://localhost:8000',

    // Currency for all prices.
    'currency' => 'LD',
    'currency_label' => 'L$',

    // Secret used to sign QR codes and tokens. Generate a long random string.
    // Change this once at install; changing it later invalidates issued tickets.
    'app_secret' => 'CHANGE_ME_TO_A_LONG_RANDOM_STRING',

    // Ed25519 keypair for the signed offline manifest. The private key
    // signs the manifest on the server and never leaves it; the public
    // key verifies the manifest. tools/install.php generates this pair
    // when it is empty. Changing it later invalidates downloaded
    // manifests, so do not change it after a match day.
    'manifest_private_key' => '',
    'manifest_public_key' => '',

    // Seat hold in minutes.
    'hold_minutes' => 10,

    // Refund window: refunds are allowed until this many hours before kickoff.
    'refund_hours_before_kickoff' => 24,

    // Email. Leave mode as test until real SMTP details are supplied.
    // mode: test (writes to storage/outbox and the outbox table) or smtp.
    'mail' => [
        'mode'     => 'test',
        'from'     => 'tickets@giin.co.rw',
        'from_name'=> 'GIIN Tickets',
        'host'     => '',
        'port'     => 587,
        'username' => '',
        'password' => '',
        'encryption' => 'tls',
    ],

    // SMS. Mode test logs messages; live needs a provider.
    'sms' => [
        'mode'     => 'test',
        'provider' => '',
        'endpoint' => '',
        'api_key'  => '',
        'sender'   => 'GIIN Tickets',
    ],

    // WhatsApp. Mode test logs codes; live sends an Authentication
    // template through the Meta WhatsApp Cloud API. Authentication
    // messages are charged per delivered message on Meta's rate card.
    'whatsapp' => [
        'mode'            => 'test',
        'phone_number_id' => '',
        'access_token'    => '',
        'template'        => 'gts_otp',
        'language'        => 'en_US',
    ],

    // Payments. Mode test simulates a successful payment and records it as
    // a test payment. Live modes need real credentials from the Ministry
    // accounts; the system never claims a live payment works without them.
    // providers: mtn, orange, card, ussd.
    'payments' => [
        'mode' => 'test',
        'mtn' => [
            'environment' => 'sandbox',
            'subscription_key' => '',
            'api_user' => '',
            'api_key' => '',
            'party_id_type' => 'MSISDN',
        ],
        'orange' => [
            'environment' => 'sandbox',
            'merchant_key' => '',
            'api_user' => '',
            'api_key' => '',
        ],
        'card' => [
            'provider' => '',
            'public_key' => '',
            'secret_key' => '',
        ],
        'ussd' => [
            'code' => '*156*00#',
            'note' => 'Buyer dials the code on their phone and pays; the provider notifies the system.',
        ],
    ],

    // Uploads. Fixture files are stored outside the web root.
    'upload_dir' => __DIR__ . '/../storage/uploads',
    'max_upload_mb' => 10,

    // Session cookie name.
    'session_name' => 'GTSSESSID',
];
