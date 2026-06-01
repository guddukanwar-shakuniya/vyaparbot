<?php

return [
    'base_url' => env('WHATSAPP_API_URL', 'https://graph.facebook.com/v21.0/'),
    'token' => env('WHATSAPP_TOKEN'),
    'business_account_id' => env('BUSINESS_ACCOUNT_ID'),
    'whatsapp_business_AccountId' => env('WHATSAPP_BUSINESS_ACCOUNT_ID'),
    'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
    'app_id' => env('WHATSAPP_APP_ID'),
];
