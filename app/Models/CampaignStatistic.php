<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CampaignStatistic extends Model
{
    use HasFactory;

    protected $fillable = [
        // ✅ FIX: Added user_id and chatbot_id so campaigns can be
        //         linked to specific users and chatbots for reply tracking.
        'user_id',
        'chatbot_id',

        'campaign_title',
        'template_name',
        'phonebook',
        'total_messages',
        'messages_sent',
        'messages_delivered',
        'messages_read',       // ← keep for dashboard compatibility
        'messages_failed',
        'status',
        'scheduled_at',
        'completed_at',
        'delivery_rate',
        'failure_rate',
    ];

    // Accessor: calculate delivery/failure rates dynamically if missing
    protected $appends = ['delivery_rate_auto', 'failure_rate_auto'];

    public function getDeliveryRateAutoAttribute()
    {
        return $this->total_messages > 0
            ? round(($this->messages_delivered / $this->total_messages) * 100, 2)
            : 0;
    }

    public function getFailureRateAutoAttribute()
    {
        return $this->total_messages > 0
            ? round(($this->messages_failed / $this->total_messages) * 100, 2)
            : 0;
    }

    /**
     * Relationship: Campaign belongs to a User
     */
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Relationship: Campaign is linked to a Chatbot (optional)
     */
    public function chatbot()
    {
        return $this->belongsTo(Chatbot::class);
    }
}