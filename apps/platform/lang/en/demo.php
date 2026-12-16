<?php

return [
    'filled' => 'Filled with fourteen days of demo data, up to yesterday. Every price, rate, name and phone number in it is made up.',
    'already' => 'This business already has the demo data. Nothing was added.',
    'refused' => [
        'environment' => 'Demo data only goes into a local or testing environment. Nothing was added.',
        'messages' => 'Messages to customers could really be sent from here. Turn that off first. Nothing was added.',
        'unknown_business' => 'No business has that id.',
        'other_sales' => 'This business has sales this command did not make. Nothing was added.',
        'has_products' => 'This business already has products. Use an empty one. Nothing was added.',
        'settings' => 'The demo data needs a business that is not registered for VAT, with USD as its base currency and ZWG and ZAR turned on. Nothing was added.',
        'no_till' => 'This business has no active till called :till. Nothing was added.',
        'no_person' => 'This business has no active person with the :role role. Nothing was added.',
    ],
];
