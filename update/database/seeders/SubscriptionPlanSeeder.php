<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class SubscriptionPlanSeeder extends Seeder
{
    /**
     * Run the database seeds.
     *
     * @return void
     */
    public function run()
    {
        \Illuminate\Support\Facades\Schema::disableForeignKeyConstraints();
        \Illuminate\Support\Facades\DB::table('subscription_plans')->truncate();
        \Illuminate\Support\Facades\Schema::enableForeignKeyConstraints();

        // 1. VyaparBot Trial
        \Illuminate\Support\Facades\DB::table('subscription_plans')->insert([
            'price_id' => 'price_trial_monthly',
            'product_id' => 'prod_trial',
            'title' => 'VyaparBot Trial',
            'price' => 0.00,
            'price_crossed' => 499.00,
            'duration_days' => 30,
            'short_description' => 'Best for testing functionality',
            'is_trial' => 1,
            'contacts_limit' => 50,
            'agents_limit' => 1,
            // Features
            'auto_chatbot_basic' => 1,
            'broadcast_scheduling_limit' => 1,
            'analytics_basic' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 2. Starter
        \Illuminate\Support\Facades\DB::table('subscription_plans')->insert([
            'price_id' => 'price_starter_monthly',
            'product_id' => 'prod_starter',
            'title' => 'Starter',
            'price' => 1499.00,
            'duration_days' => 30,
            'short_description' => 'For individual entrepreneurs',
            'is_trial' => 0,
            'contacts_limit' => 1000,
            'agents_limit' => 5,
            // Features
            'auto_chatbot_enhanced' => 1,
            'broadcast_scheduling' => 1, // Full
            'api_webhook_access' => 1,
            'priority_support_email' => 1,
            'analytics_standard' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 3. Growth
        \Illuminate\Support\Facades\DB::table('subscription_plans')->insert([
            'price_id' => 'price_growth_monthly',
            'product_id' => 'prod_growth',
            'title' => 'Growth',
            'price' => 3999.00,
            'duration_days' => 30,
            'short_description' => 'For growing businesses',
            'is_trial' => 0,
            'contacts_limit' => 5000,
            'agents_limit' => 10,
            'most_popular' => 1,
            // Features
            'auto_chatbot_advanced' => 1,
            'broadcast_scheduling' => 1, // Full
            'api_webhook_access' => 1,
            'priority_support_email' => 1,
            'priority_support_whatsapp' => 1,
            'integration_support' => 1, // Standard
            'analytics_advanced' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 4. Enterprise
        \Illuminate\Support\Facades\DB::table('subscription_plans')->insert([
            'price_id' => 'price_enterprise_monthly',
            'product_id' => 'prod_enterprise',
            'title' => 'Enterprise',
            'price' => 9999.00,
            'duration_days' => 30,
            'short_description' => 'For large scale operations',
            'is_trial' => 0,
            'contacts_limit' => 1000000, // Unlimited
            'agents_limit' => 1000, // Unlimited
            // Features
            'unlimited_agents' => 1,
            'auto_chatbot_advanced' => 1,
            'broadcast_scheduling_priority' => 1, // Full + Priority
            'api_webhook_access' => 1,
            'priority_support_dedicated' => 1,
            'dedicated_account_management' => 1,
            'integration_support_advanced' => 1, // Advanced
            'analytics_enterprise' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        
        $this->command->info('Subscription plans seeded successfully.');
    }
}
