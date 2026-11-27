<?php

/*
| Strings for the Techpos operator console (ADR 0015), read by React with
| t('admin.<key>').
*/

return [
    'nav' => [
        'console' => 'Techpos console',
        'clients' => 'Clients',
    ],

    'clients' => [
        'title' => 'Clients',
        'description' => '{0} No clients yet.|{1} 1 client.|[2,*] :count clients.',
        'add' => 'Add a client',
        'none' => 'Clients you add after a demo appear here.',
        'no_owner' => 'No active owner',
        'shops' => '{1} 1 shop|[0,*] :count shops',
        'devices' => '{1} 1 device|[0,*] :count devices',
        'waiting_first_sign_in' => 'Waiting for first sign-in',
        'active' => 'Active',
        'no_two_factor' => '2FA not set up',
    ],

    'create' => [
        'title' => 'Add a client',
        'description' => 'After a demo: the business, its first shop and its owner. The owner adds VAT details and the rest in Business settings.',
        'business' => 'Business',
        'business_name' => 'Registered name',
        'trading_name' => 'Trading name (optional)',
        'business_type' => 'Type of shop',
        'owner' => 'Owner',
        'owner_hint' => 'The owner signs in with this phone number and a first password you will be shown next.',
        'owner_name' => 'Owner\'s name',
        'owner_phone' => 'Owner\'s phone number',
        'shop' => 'First shop',
        'shop_name' => 'Shop name',
        'shop_code' => 'Short code (starts every receipt number)',
        'submit' => 'Add client',
    ],

    'show' => [
        'owner' => 'Owner',
        'business' => 'Business',
        'shops' => 'Shops',
        'devices' => 'Active devices',
        'vat' => 'VAT',
        'vat_registered' => 'Registered',
        'not_vat_registered' => 'Not registered',
        'first_password_title' => 'First password: shown only now',
        'first_password_hint' => 'Give it to :name. They sign in with :phone and this password, then choose their own.',
        'first_password_expires' => 'It stops working on :when if it has not been used.',
        'copy' => 'Copy',
        'copied' => 'Copied',
        'issue_first_password' => 'Issue a new first password',
    ],
];
