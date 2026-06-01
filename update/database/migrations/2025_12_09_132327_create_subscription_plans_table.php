<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::create("subscription_plans", function (Blueprint $table) {
            $table->id();

            // --- Basic Information ---
            $table->string("product_id", 100)->nullable();
            $table->string("price_id", 100)->nullable();
            
            $table->string("title", 100); 
            $table->boolean("is_trial")->default(false); 
            $table->decimal("price", 10, 2); 
            $table->decimal("price_crossed", 10, 2)->nullable(); 
            $table->unsignedSmallInteger("duration_days"); 
            $table->text("short_description")->nullable(); 

            // --- Limits ---
            $table->unsignedInteger("contacts_limit")->default(0); 
            $table->unsignedInteger("agents_limit")->default(1); 

            // --- Features ---
            $table->boolean("auto_chatbot_basic")->default(false);
            $table->boolean("auto_chatbot_enhanced")->default(false);
            $table->boolean("auto_chatbot_advanced")->default(false);

            $table->boolean("broadcast_scheduling_limit")->default(false);
            $table->boolean("broadcast_scheduling")->default(false); 
            $table->boolean("broadcast_scheduling_priority")->default(false); 

            $table->boolean("api_webhook_access")->default(false);
            $table->boolean("unlimited_agents")->default(false);
            
            $table->boolean("priority_support_email")->default(false);
            $table->boolean("priority_support_whatsapp")->default(false);
            $table->boolean("priority_support_dedicated")->default(false);
            $table->boolean("dedicated_account_management")->default(false);

            $table->boolean("integration_support")->default(false); 
            $table->boolean("integration_support_advanced")->default(false); 

            $table->boolean("analytics_basic")->default(false);
            $table->boolean("analytics_standard")->default(false);
            $table->boolean("analytics_advanced")->default(false);
            $table->boolean("analytics_enterprise")->default(false);

            // Legacy
            $table->boolean("allow_chat_tags")->default(false);
            $table->boolean("limited_starter_features")->default(false);
            $table->boolean("cloud_api_limited")->default(false);
            $table->boolean("chat_notes")->default(false);
            $table->boolean("allow_cloud_api")->default(false);
            $table->boolean("agent_login_1")->default(false);
            $table->boolean("all_starter_features")->default(false);
            $table->boolean("all_growth_features")->default(false);
            $table->boolean("priority_onboarding")->default(false);
            $table->boolean("basic_chatbot")->default(false);
            
            $table->unsignedSmallInteger("most_popular")->nullable();
            
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists("subscription_plans");
    }
};
