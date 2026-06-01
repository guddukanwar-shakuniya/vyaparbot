<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Prefill product_id and product_link for the four known plans.
     * Matching is done by title (case-insensitive) to avoid relying on fragile IDs.
     */
    public function up()
    {
        $plans = [
            [
                'title'        => 'VyaparBot Trial',
                'product_id'   => '6',
                'product_link' => 'https://shakuniyacrm.com/services/details/inv/6/vyaparbot-trial',
            ],
            [
                'title'        => 'Starter',
                'product_id'   => '7',
                'product_link' => 'https://shakuniyacrm.com/services/details/inv/7/starter',
            ],
            [
                'title'        => 'Growth',
                'product_id'   => '8',
                'product_link' => 'https://shakuniyacrm.com/services/details/inv/8/growth',
            ],
            [
                'title'        => 'Enterprise',
                'product_id'   => '9',
                'product_link' => 'https://shakuniyacrm.com/services/details/inv/9/enterprise',
            ],
        ];

        foreach ($plans as $plan) {
            DB::table('subscription_plans')
                ->whereRaw('LOWER(title) = ?', [strtolower($plan['title'])])
                ->update([
                    'product_id'   => $plan['product_id'],
                    'product_link' => $plan['product_link'],
                    'updated_at'   => now(),
                ]);
        }
    }

    public function down()
    {
        $titles = ['VyaparBot Trial', 'Starter', 'Growth', 'Enterprise'];

        DB::table('subscription_plans')
            ->whereIn('title', $titles)
            ->update([
                'product_id'   => null,
                'product_link' => null,
                'updated_at'   => now(),
            ]);
    }
};
