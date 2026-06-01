<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SubscriptionPlan extends Model
{
    use HasFactory;
    
    protected $table = 'subscription_plans';

    protected $appends = ['features'];

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'price_id',
        'product_id',
        'product_link',
        'title',
        'is_trial',
        'price',
        'price_crossed',
        'duration_days',
        'short_description',
        'contacts_limit',
        'agents_limit',
        'allow_chat_tags',
        'limited_starter_features',
        'cloud_api_limited',
        'chat_notes',
        'auto_chatbot_basic',
        'auto_chatbot_enhanced',
        'auto_chatbot_advanced',
        'allow_cloud_api',
        'agent_login_1',
        'all_starter_features',
        'api_webhook_access',
        'broadcast_scheduling',
        'broadcast_scheduling_limit',
        'broadcast_scheduling_priority',
        'all_growth_features',
        'unlimited_agents',
        'priority_onboarding',
        'priority_support_email',
        'priority_support_whatsapp',
        'priority_support_dedicated',
        'dedicated_account_management',
        'integration_support',
        'integration_support_advanced',
        'basic_chatbot',
        'analytics_basic',
        'analytics_standard',
        'analytics_advanced',
        'analytics_enterprise',
        'most_popular',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        // Monetary/Numeric Fields
        'is_trial' => 'boolean',
        'price' => 'decimal:2',
        'price_crossed' => 'decimal:2',
        'duration_days' => 'integer',
        'contacts_limit' => 'integer',
        
        // Feature Booleans (Casts all boolean fields to actual booleans)
        'allow_chat_tags' => 'boolean',
        'limited_starter_features' => 'boolean',
        'cloud_api_limited' => 'boolean',
        'chat_notes' => 'boolean',
        'auto_chatbot_basic' => 'boolean',
        'allow_cloud_api' => 'boolean',
        'agent_login_1' => 'boolean',
        'all_starter_features' => 'boolean',
        'api_webhook_access' => 'boolean',
        'broadcast_scheduling' => 'boolean',
        'all_growth_features' => 'boolean',
        'unlimited_agents' => 'boolean',
        'priority_onboarding' => 'boolean',
        'dedicated_account_management' => 'boolean',
        'integration_support' => 'boolean',
        'basic_chatbot' => 'boolean',
    ];

    public function orders()
    {
        return $this->hasMany(Order::class);
    }

    public function getFeaturesAttribute()
    {
        $features = [];

        // Limits
        if ($this->contacts_limit > 100000) { // Large number treated as unlimited
            $features[] = "Unlimited Contacts";
        } elseif ($this->contacts_limit > 0) {
            $features[] = "{$this->contacts_limit} Contacts Limit";
        } elseif ($this->contacts_limit == -1) { 
            $features[] = "Unlimited Contacts";
        }

        if ($this->agents_limit > 100) { // Large number treated as unlimited
             $features[] = "Unlimited Agents";
        } elseif ($this->agents_limit > 0) {
            $features[] = "{$this->agents_limit} Agents Limit";
        } elseif ($this->unlimited_agents) {
            $features[] = "Unlimited Agents";
        }

        // Chatbot
        if ($this->auto_chatbot_basic) $features[] = "Auto Chatbot (Basic)";
        if ($this->auto_chatbot_enhanced) $features[] = "Auto Chatbot (Enhanced)";
        if ($this->auto_chatbot_advanced) $features[] = "Auto Chatbot (Advanced)";
        if ($this->basic_chatbot) $features[] = "Basic Chatbot Builder";

        // Features
        if ($this->allow_chat_tags) $features[] = "Chat Tags";
        if ($this->chat_notes) $features[] = "Chat Notes";
        if ($this->broadcast_scheduling) $features[] = "Broadcast Scheduling";
        if ($this->broadcast_scheduling_limit) $features[] = "Limited Broadcast Scheduling";
        if ($this->broadcast_scheduling_priority) $features[] = "Priority Broadcast Scheduling";
        
        // API
        if ($this->api_webhook_access) $features[] = "API & Webhook Access";
        if ($this->allow_cloud_api) $features[] = "Cloud API Access";
        
        // Support
        if ($this->priority_support_email) $features[] = "Priority Support (Email)";
        if ($this->priority_support_whatsapp) $features[] = "Priority Support (WhatsApp)";
        if ($this->priority_support_dedicated) $features[] = "Dedicated Priority Support";
        if ($this->dedicated_account_management) $features[] = "Dedicated Account Manager";
        if ($this->priority_onboarding) $features[] = "Priority Onboarding";
        
        if ($this->integration_support) $features[] = "Integration Support";
        if ($this->integration_support_advanced) $features[] = "Advanced Integration Support";

        // Analytics
        if ($this->analytics_basic) $features[] = "Basic Analytics";
        if ($this->analytics_standard) $features[] = "Standard Analytics";
        if ($this->analytics_advanced) $features[] = "Advanced Analytics";
        if ($this->analytics_enterprise) $features[] = "Enterprise Analytics";

        return $features;
    }
}

