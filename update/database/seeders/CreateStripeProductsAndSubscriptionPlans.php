<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\SubscriptionPlan;
use App\Models\PaymentGateway;

class CreateStripeProductsAndSubscriptionPlans extends Seeder
{
    /**
     * Run the database seeds.
     *
     * @return void
     */
    public function run()
    {
        // Fetch stripe gateway to get secret key
        $stripeGateway = PaymentGateway::where('gateway_name', 'stripe')->first();
        
        if (!$stripeGateway || !isset($stripeGateway->values['secret'])) {
            $this->command->error('Stripe gateway not configured. Please configure Stripe gateway first.');
            return;
        }

        // Initialize Stripe client
        \Stripe\Stripe::setApiKey($stripeGateway->values['secret']);

        // Define subscription plans
        $plans = [
            [
                'id' => 1,
                'title' => 'Basic Plan',
                'price' => 25.00,
                'price_crossed' => 40.00,
                'duration_days' => 50,
                'short_description' => 'this is an basic plan',
                'contacts_limit' => 100,
                'is_trial' => 0,
                'allow_chat_tags' => 1,
                'limited_starter_features' => 1,
                'cloud_api_limited' => 1,
                'chat_notes' => 1,
                'auto_chatbot_basic' => 1,
                'allow_cloud_api' => 1,
                'agent_login_1' => 1,
                'all_starter_features' => 1,
                'api_webhook_access' => 1,
                'broadcast_scheduling' => 1,
                'all_growth_features' => 0,
                'unlimited_agents' => 0,
                'priority_onboarding' => 0,
                'dedicated_account_management' => 0,
                'integration_support' => 0,
                'basic_chatbot' => 0,
                'most_popular' => null,
            ],
            [
                'id' => 2,
                'title' => 'Premium Plan',
                'price' => 50.00,
                'price_crossed' => 60.00,
                'duration_days' => 40,
                'short_description' => 'this is an premium plan',
                'contacts_limit' => 110,
                'is_trial' => 0,
                'allow_chat_tags' => 1,
                'limited_starter_features' => 1,
                'cloud_api_limited' => 1,
                'chat_notes' => 1,
                'auto_chatbot_basic' => 1,
                'allow_cloud_api' => 1,
                'agent_login_1' => 0,
                'all_starter_features' => 1,
                'api_webhook_access' => 1,
                'broadcast_scheduling' => 0,
                'all_growth_features' => 1,
                'unlimited_agents' => 1,
                'priority_onboarding' => 0,
                'dedicated_account_management' => 0,
                'integration_support' => 0,
                'basic_chatbot' => 0,
                'most_popular' => null,
            ],
            [
                'id' => 3,
                'title' => 'Starter Plan',
                'price' => 499.00,
                'price_crossed' => 599.00,
                'duration_days' => 365,
                'short_description' => 'Perfect for freelancers',
                'contacts_limit' => 5000,
                'is_trial' => 0,
                'allow_chat_tags' => 1,
                'limited_starter_features' => 0,
                'cloud_api_limited' => 1,
                'chat_notes' => 1,
                'auto_chatbot_basic' => 1,
                'allow_cloud_api' => 0,
                'agent_login_1' => 1,
                'all_starter_features' => 0,
                'api_webhook_access' => 0,
                'broadcast_scheduling' => 0,
                'all_growth_features' => 0,
                'unlimited_agents' => 0,
                'priority_onboarding' => 0,
                'dedicated_account_management' => 0,
                'integration_support' => 0,
                'basic_chatbot' => 0,
                'most_popular' => null,
            ],
            [
                'id' => 4,
                'title' => 'Enterprise',
                'price' => 5999.00,
                'price_crossed' => 6599.00,
                'duration_days' => 365,
                'short_description' => 'For Agencies and large teams',
                'contacts_limit' => 100000,
                'is_trial' => 0,
                'allow_chat_tags' => 1,
                'limited_starter_features' => 0,
                'cloud_api_limited' => 1,
                'chat_notes' => 1,
                'auto_chatbot_basic' => 1,
                'allow_cloud_api' => 0,
                'agent_login_1' => 1,
                'all_starter_features' => 0,
                'api_webhook_access' => 1,
                'broadcast_scheduling' => 1,
                'all_growth_features' => 1,
                'unlimited_agents' => 1,
                'priority_onboarding' => 1,
                'dedicated_account_management' => 1,
                'integration_support' => 1,
                'basic_chatbot' => 0,
                'most_popular' => 1,
            ],
        ];

        // Create Stripe products and update subscription plans
        foreach ($plans as $planData) {
            try {
                // Calculate discount percentage
                $discountPercentage = null;
                if ($planData['price_crossed'] > 0) {
                    $discountPercentage = round((($planData['price_crossed'] - $planData['price']) / $planData['price_crossed']) * 100, 2);
                }

                // Create product in Stripe
                $stripeProduct = \Stripe\Product::create([
                    'name' => $planData['title'],
                    'description' => $planData['short_description'],
                    'metadata' => [
                        'duration_days' => $planData['duration_days'],
                        'contacts_limit' => $planData['contacts_limit'],
                        'discount_percentage' => $discountPercentage ?? 'N/A',
                    ],
                ]);

                // Create price in Stripe
                $stripePrice = \Stripe\Price::create([
                    'product' => $stripeProduct->id,
                    'unit_amount' => (int)($planData['price'] * 100), // Convert to cents
                    'currency' => 'inr',
                    'recurring' => [
                        'interval' => 'month',
                        'interval_count' => $planData['duration_days'] > 30 ? ceil($planData['duration_days'] / 30) : 1,
                    ],
                ]);

                // Create coupon if discount percentage exists
                $stripeCouponId = null;
                if ($discountPercentage && $discountPercentage > 0) {
                    $stripeCoupon = \Stripe\Coupon::create([
                        'percent_off' => $discountPercentage,
                        'duration' => 'repeating',
                        'duration_in_months' => 12,
                    ]);
                    $stripeCouponId = $stripeCoupon->id;
                }

                // Update product_id in plan data
                $planData['product_id'] = $stripeProduct->id;

                // Update or create subscription plan
                SubscriptionPlan::updateOrCreate(
                    ['id' => $planData['id']],
                    $planData
                );

                $this->command->info("Created Stripe product and subscription plan: {$planData['title']}");
                $this->command->info("  - Product ID: {$stripeProduct->id}");
                $this->command->info("  - Price ID: {$stripePrice->id}");
                if ($stripeCouponId) {
                    $this->command->info("  - Coupon ID: {$stripeCouponId} (Discount: {$discountPercentage}%)");
                }
            } catch (\Stripe\Exception\ApiErrorException $e) {
                $this->command->error("Stripe API error for {$planData['title']}: " . $e->getMessage());
            } catch (\Exception $e) {
                $this->command->error("Error creating plan {$planData['title']}: " . $e->getMessage());
            }
        }

        $this->command->info('Subscription plans with Stripe products created successfully!');
    }
}
