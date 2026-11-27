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

    'tax_ids' => [
        // ZIMRA numbers are digits only. These lengths are confirmed by the
        // product owner but not yet by the official FDMS document (ADR 0011).
        'tin_digits' => (int) env('POS_TIN_DIGITS', 10),
        'vat_number_digits' => (int) env('POS_VAT_NUMBER_DIGITS', 9),
    ],

    'pins' => [
        'iterations' => (int) env('POS_PIN_ITERATIONS', 60000),
        'pepper' => env('POS_PIN_PEPPER'),
    ],

];
