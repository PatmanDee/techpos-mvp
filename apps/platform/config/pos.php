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

];
