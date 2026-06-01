<?php

return [
    'billdesk' => [
        'client_id' => env('BILLDESK_CLIENT_ID'),
        'key_id' => env('BILLDESK_KEY_ID'),
        'shared_key' => env('BILLDESK_SHARED_KEY'),
        'signing_key' => env('BILLDESK_SIGNING_KEY'),
        'merchant_id' => env('BILLDESK_MERCHANT_ID'),
        'environment' => env('BILLDESK_ENV', 'sandbox'),
    ],
];
