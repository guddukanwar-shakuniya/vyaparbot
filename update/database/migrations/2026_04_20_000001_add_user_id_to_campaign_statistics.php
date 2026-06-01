<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MIGRATION: Add user_id + chatbot_id to campaign_statistics
 *
 * WHY: Without user_id, we cannot identify which user's chatbot
 *      should be triggered when a campaign recipient replies.
 *
 * RUN: php artisan migrate
 */
return new class extends Migration
{
    public function up()
    {
        Schema::table('campaign_statistics', function (Blueprint $table) {
            // Add user_id to track which user owns this campaign
            $table->unsignedBigInteger('user_id')->nullable()->after('id');

            // Add chatbot_id to optionally pin a specific chatbot to this campaign
            $table->unsignedBigInteger('chatbot_id')->nullable()->after('user_id');

            // Foreign key — if user deleted, set null (keep stats for audit)
            $table->foreign('user_id')
                  ->references('id')
                  ->on('users')
                  ->onDelete('set null');
        });
    }

    public function down()
    {
        Schema::table('campaign_statistics', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->dropColumn(['user_id', 'chatbot_id']);
        });
    }
};