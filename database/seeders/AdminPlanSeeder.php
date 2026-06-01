<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\Order;
use Carbon\Carbon;

/**
 * AdminPlanSeeder
 *
 * 1. Ensures subscription_plans table has at least the four standard plans
 *    (Trial, Basic, Pro, Unlimited) using INSERT IGNORE so existing rows are
 *    never overwritten.
 *
 * 2. Creates an "Admin Unlimited" plan with every feature flag enabled and
 *    contacts_limit = -1 (unlimited). Uses price_id 'price_admin_unlimited'
 *    so it can be identified uniquely.
 *
 * 3. Assigns the "Admin Unlimited" plan to user ID = 1 with a validity of
 *    10 years and records a corresponding Order row for audit purposes.
 *
 * Safe to run multiple times — idempotent.
 */
class AdminPlanSeeder extends Seeder
{
    public function run(): void
    {
        // ------------------------------------------------------------------
        // STEP 1 — Seed standard plans (skip if already present)
        // ------------------------------------------------------------------
        $standardPlans = [
            [
                'price_id'                  => 'price_trial_monthly',
                'product_id'               => 'prod_trial',
                'title'                    => 'VyaparBot Trial',
                'price'                    => 0.00,
                'price_crossed'            => 499.00,
                'duration_days'            => 30,
                'short_description'        => 'Best for testing functionality',
                'is_trial'                 => 1,
                'contacts_limit'           => 500,
                'agents_limit'             => 2,
                'auto_chatbot_basic'       => 1,
                'broadcast_scheduling_limit' => 1,
                'analytics_basic'          => 1,
                'allow_cloud_api'          => 1,
                'created_at'               => now(),
                'updated_at'               => now(),
            ],
            [
                'price_id'                  => 'price_basic_monthly',
                'product_id'               => 'prod_basic',
                'title'                    => 'Basic',
                'price'                    => 999.00,
                'price_crossed'            => 1499.00,
                'duration_days'            => 30,
                'short_description'        => 'For individuals and small teams',
                'is_trial'                 => 0,
                'contacts_limit'           => 1000,
                'agents_limit'             => 3,
                'auto_chatbot_basic'       => 1,
                'broadcast_scheduling'     => 1,
                'analytics_basic'          => 1,
                'allow_cloud_api'          => 1,
                'allow_chat_tags'          => 1,
                'chat_notes'               => 1,
                'created_at'               => now(),
                'updated_at'               => now(),
            ],
            [
                'price_id'                  => 'price_pro_monthly',
                'product_id'               => 'prod_pro',
                'title'                    => 'Pro',
                'price'                    => 2999.00,
                'price_crossed'            => 4999.00,
                'duration_days'            => 30,
                'short_description'        => 'For growing businesses',
                'is_trial'                 => 0,
                'contacts_limit'           => 10000,
                'agents_limit'             => 10,
                'most_popular'             => 1,
                'auto_chatbot_basic'       => 1,
                'auto_chatbot_enhanced'    => 1,
                'broadcast_scheduling'     => 1,
                'broadcast_scheduling_priority' => 1,
                'analytics_basic'          => 1,
                'analytics_standard'       => 1,
                'analytics_advanced'       => 1,
                'api_webhook_access'       => 1,
                'allow_cloud_api'          => 1,
                'allow_chat_tags'          => 1,
                'chat_notes'               => 1,
                'priority_support_email'   => 1,
                'priority_support_whatsapp'=> 1,
                'integration_support'      => 1,
                'created_at'               => now(),
                'updated_at'               => now(),
            ],
            [
                'price_id'                       => 'price_unlimited_monthly',
                'product_id'                    => 'prod_unlimited',
                'title'                         => 'Unlimited',
                'price'                         => 9999.00,
                'price_crossed'                 => 14999.00,
                'duration_days'                 => 30,
                'short_description'             => 'For large-scale operations — everything unlimited',
                'is_trial'                      => 0,
                'contacts_limit'                => 4294967295, // max uint treated as unlimited
                'agents_limit'                  => 1000,
                'auto_chatbot_basic'            => 1,
                'auto_chatbot_enhanced'         => 1,
                'auto_chatbot_advanced'         => 1,
                'broadcast_scheduling_limit'    => 1,
                'broadcast_scheduling'          => 1,
                'broadcast_scheduling_priority' => 1,
                'api_webhook_access'             => 1,
                'unlimited_agents'              => 1,
                'priority_support_email'        => 1,
                'priority_support_whatsapp'     => 1,
                'priority_support_dedicated'    => 1,
                'dedicated_account_management'  => 1,
                'integration_support'           => 1,
                'integration_support_advanced'  => 1,
                'analytics_basic'               => 1,
                'analytics_standard'            => 1,
                'analytics_advanced'            => 1,
                'analytics_enterprise'          => 1,
                'allow_chat_tags'               => 1,
                'limited_starter_features'      => 1,
                'cloud_api_limited'             => 1,
                'chat_notes'                    => 1,
                'allow_cloud_api'               => 1,
                'agent_login_1'                 => 1,
                'all_starter_features'          => 1,
                'all_growth_features'           => 1,
                'priority_onboarding'           => 1,
                'basic_chatbot'                 => 1,
                'created_at'                    => now(),
                'updated_at'                    => now(),
            ],
        ];

        foreach ($standardPlans as $planData) {
            $existing = SubscriptionPlan::where('price_id', $planData['price_id'])->first();
            if (!$existing) {
                SubscriptionPlan::create($planData);
                $this->command->info("Created plan: {$planData['title']}");
            } else {
                $this->command->line("Plan already exists, skipping: {$planData['title']}");
            }
        }

        // ------------------------------------------------------------------
        // STEP 2 — Ensure the "Admin Unlimited" plan exists
        // ------------------------------------------------------------------
        $adminPlan = SubscriptionPlan::where('price_id', 'price_admin_unlimited')->first();

        if (!$adminPlan) {
            $adminPlan = SubscriptionPlan::create([
                'price_id'                       => 'price_admin_unlimited',
                'product_id'                    => 'prod_admin',
                'title'                         => 'Admin Unlimited',
                'price'                         => 0.00,
                'price_crossed'                 => 0.00,
                'duration_days'                 => 36500, // 100 years
                'short_description'             => 'Internal admin plan — unlimited access to all features',
                'is_trial'                      => 0,
                'contacts_limit'                => 4294967295,
                'agents_limit'                  => 1000,
                'auto_chatbot_basic'            => 1,
                'auto_chatbot_enhanced'         => 1,
                'auto_chatbot_advanced'         => 1,
                'broadcast_scheduling_limit'    => 1,
                'broadcast_scheduling'          => 1,
                'broadcast_scheduling_priority' => 1,
                'api_webhook_access'             => 1,
                'unlimited_agents'              => 1,
                'priority_support_email'        => 1,
                'priority_support_whatsapp'     => 1,
                'priority_support_dedicated'    => 1,
                'dedicated_account_management'  => 1,
                'integration_support'           => 1,
                'integration_support_advanced'  => 1,
                'analytics_basic'               => 1,
                'analytics_standard'            => 1,
                'analytics_advanced'            => 1,
                'analytics_enterprise'          => 1,
                'allow_chat_tags'               => 1,
                'limited_starter_features'      => 1,
                'cloud_api_limited'             => 1,
                'chat_notes'                    => 1,
                'allow_cloud_api'               => 1,
                'agent_login_1'                 => 1,
                'all_starter_features'          => 1,
                'all_growth_features'           => 1,
                'priority_onboarding'           => 1,
                'basic_chatbot'                 => 1,
                'most_popular'                  => null,
            ]);
            $this->command->info('Created Admin Unlimited plan (ID: ' . $adminPlan->id . ')');
        } else {
            $this->command->line('Admin Unlimited plan already exists (ID: ' . $adminPlan->id . ')');
        }

        // ------------------------------------------------------------------
        // STEP 3 — Assign Admin Unlimited plan to user ID = 1
        // ------------------------------------------------------------------
        $user = User::find(1);

        if (!$user) {
            $this->command->error('User ID 1 not found. Please run AdminUserSeeder first.');
            return;
        }

        $validity = Carbon::now()->addYears(10);

        $user->update([
            'subscription_plan_id' => $adminPlan->id,
            'plan_validity'        => $validity,
        ]);

        $this->command->info("User ID 1 ({$user->email}) upgraded to Admin Unlimited plan.");
        $this->command->info("Plan validity set to: {$validity->toDateTimeString()}");

        // ------------------------------------------------------------------
        // STEP 4 — Create order record for audit trail
        // ------------------------------------------------------------------
        $alreadyHasOrder = Order::where('user_id', 1)
            ->where('subscription_plan_id', $adminPlan->id)
            ->where('status', 'success')
            ->exists();

        if (!$alreadyHasOrder) {
            Order::create([
                'user_id'              => 1,
                'subscription_plan_id' => $adminPlan->id,
                'price_id'             => 'price_admin_unlimited',
                'pay_type'             => 'OFFLINE',
                'amount'               => 0,
                'status'               => 'success',
                'transaction_id'       => 'ADMIN_GRANT_' . now()->format('YmdHis'),
                'remark'               => 'Admin unlimited plan granted by AdminPlanSeeder',
            ]);
            $this->command->info('Order record created for user ID 1.');
        } else {
            $this->command->line('Order record already exists for user ID 1 — skipping.');
        }

        $this->command->info('');
        $this->command->info('=== AdminPlanSeeder completed successfully ===');
        $this->command->info("User: {$user->email}");
        $this->command->info("Plan: {$adminPlan->title} (ID: {$adminPlan->id})");
        $this->command->info("Valid until: {$validity->format('d M Y')}");
        $this->command->info('All campaign, template, and WhatsApp features are now enabled.');
    }
}
