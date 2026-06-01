<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'webhookurl',

        'mobile',

        'timezone',

        'type',
        'crm_customer_id',
        'crm_sync_status',
        'crm_synced_at',
        'crm_sync_message',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'crm_synced_at'     => 'datetime',
    ];

    public function contacts() {
        return $this->hasMany(Contact::class);
    }

    public function plan() {
        return $this->belongsTo(SubscriptionPlan::class, 'subscription_plan_id');
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }

    public function agents()
    {
        return $this->hasMany(Agents::class);
    }

    public function phonebookContacts()
    {
        return $this->hasMany(PhonebookContact::class);
    }

    public function canAddContact()
    {
        if (!$this->plan) return false;

        // -1 or very large number for unlimited
        if ($this->plan->contacts_limit == -1 || $this->plan->contacts_limit > 1000000) {
            return true;
        }

        return $this->phonebookContacts()->count() < $this->plan->contacts_limit;
    }

    public function canAddAgent()
    {
        if (!$this->plan) return false;

        if ($this->plan->unlimited_agents || $this->plan->agents_limit > 1000) {
            return true;
        }

        return $this->agents()->count() < $this->plan->agents_limit;
    }

    public function hasFeature($feature)
    {
        if (!$this->plan) return false;
        
        return (bool) $this->plan->{$feature};
    }



}