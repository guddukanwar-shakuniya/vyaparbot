<?php

// Create test data in database
DB::table('users')->updateOrCreate(
    ['email' => 'billdesk-test@example.com'],
    [
        'name' => 'Test User BillDesk',
        'email' => 'billdesk-test@example.com',
        'password' => Hash::make('password123'),
        'created_at' => now(),
        'updated_at' => now(),
    ]
);

echo "Test user created/updated\n";

DB::table('subscription_plans')->updateOrCreate(
    ['price_id' => 'TEST_PRICE_ID'],
    [
        'name' => 'Test Plan',
        'price_id' => 'TEST_PRICE_ID',
        'amount' => 99,
        'currency' => 'INR',
        'interval' => 'month',
        'interval_count' => 1,
        'status' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]
);

echo "Test subscription plan created/updated\n";
