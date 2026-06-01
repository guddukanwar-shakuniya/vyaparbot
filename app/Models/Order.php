<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'subscription_plan_id',
        'price_id',
        'pay_type',
        'amount',
        'status',
        'transaction_id',
        'bd_order_id',
        'bd_transaction_id',
        'gateway_payload',
        'remark',
        'crm_invoice_id',
        'crm_invoice_number',
        'paid_at',
    ];

    protected $casts = [
        'gateway_payload' => 'array',
    ];

    // Relationships
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function subscriptionPlan()
    {
        return $this->belongsTo(SubscriptionPlan::class);
    }
}
