<?php

return [

    /*
    |--------------------------------------------------------------------------
    | App versions (ADR 0007)
    |--------------------------------------------------------------------------
    |
    | Clients send X-App-Platform and X-App-Version. We support the current
    | release and the two before it; raise a platform's minimum only when it
    | really matters (for example a fiscal rule change). Requests below the
    | minimum receive 426 Upgrade Required.
    |
    */

    'app_versions' => [
        'platforms' => ['android', 'ios', 'web'],

        'minimum' => [
            'android' => env('POS_MIN_VERSION_ANDROID', '0.0.0'),
            'ios' => env('POS_MIN_VERSION_IOS', '0.0.0'),
            'web' => env('POS_MIN_VERSION_WEB', '0.0.0'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | PINs (ADR 0005, ADR 0010)
    |--------------------------------------------------------------------------
    |
    | iterations: PBKDF2-SHA256 work factor for the hash synced to devices.
    | Tuned in the Stage 2.5 spike so a 2 GB Android phone checks a PIN in
    | under 300 ms.
    |
    | pepper: secret for the server-only PIN lookup that keeps PINs unique per
    | business. Set POS_PIN_PEPPER in production and never change it without
    | re-keying every PIN; changing APP_KEY must not change it.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Sync (ADR 0006, ADR 0012)
    |--------------------------------------------------------------------------
    |
    | Devices download through PowerSync with a short-lived RS256 token from
    | POST /api/v1/sync/token. private_key is a PEM key, or the PEM base64
    | encoded so it fits on one .env line. PowerSync checks tokens against
    | /api/v1/sync/jwks; audience must match its client_auth.audience.
    |
    */

    'sync' => [
        'powersync_url' => env('POWERSYNC_URL', 'http://localhost:8080'),
        'audience' => env('POWERSYNC_AUDIENCE', 'techpos-powersync'),
        'private_key' => env('POS_SYNC_PRIVATE_KEY'),
        'key_id' => env('POS_SYNC_KEY_ID', 'techpos-sync-1'),
        'token_ttl_seconds' => (int) env('POS_SYNC_TOKEN_TTL', 600),
    ],

    'tax_ids' => [
        // ZIMRA numbers are digits only. These lengths are confirmed by the
        // product owner but not yet by the official FDMS document (ADR 0011).
        'tin_digits' => (int) env('POS_TIN_DIGITS', 10),
        'vat_number_digits' => (int) env('POS_VAT_NUMBER_DIGITS', 9),
    ],

    // ADR 0015: clients are added from the operator console after a demo.
    'sign_up' => [
        'open' => (bool) env('POS_SIGN_UP_OPEN', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Licences (ADR 0016)
    |--------------------------------------------------------------------------
    |
    | Every business has a licence: a plan, add-ons, dates and grace days.
    | Dates are days in Harare. The operator fills these in as defaults when
    | adding or renewing a client; ending_soon_days drives the console filter.
    |
    */

    'licences' => [
        'timezone' => 'Africa/Harare',
        'default_plan' => env('POS_DEFAULT_PLAN', 'shop'),
        'trial_days' => (int) env('POS_TRIAL_DAYS', 30),
        'grace_days' => (int) env('POS_GRACE_DAYS', 7),
        'ending_soon_days' => 14,
    ],

    // Product images (ADR 0020): a private disk; S3 later is a change here.
    'images' => [
        'disk' => env('POS_IMAGES_DISK', 'local'),
    ],

    // Photos of expense receipts (ADR 0035): must be a private disk, kept
    // apart from product images so moving those never exposes these.
    'receipts' => [
        'disk' => env('POS_RECEIPTS_DISK', 'local'),
    ],

    // Product imports (ADR 0022): the uploaded CSV files, kept until imported or a week old.
    'imports' => [
        'disk' => env('POS_IMPORTS_DISK', 'local'),
        'keep_days' => 7,
    ],

    // The shared barcode catalogue (ADR 0023): businesses that must agree on a
    // name before it is published, and the largest operators' CSV upload.
    'shared_catalogue' => [
        'agreement' => 3,
        'import_max_rows' => 5000,
    ],

    'first_password' => [
        'prefix' => '@ZimOrbit#',
        'valid_days' => (int) env('POS_FIRST_PASSWORD_DAYS', 7),
    ],

    'pins' => [
        'iterations' => (int) env('POS_PIN_ITERATIONS', 60000),
        'pepper' => env('POS_PIN_PEPPER'),
    ],

];
