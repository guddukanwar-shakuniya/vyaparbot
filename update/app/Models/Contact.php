<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Contact extends Model
{
    use HasFactory;

    // Use guarded to rely on database validation since schema is minimal
    protected $guarded = [];

    protected $fillable = [
        'wa_id',
        'user_id',
        'name',
        'phone_number',
        'phonebook_contact_id',
    ];

    // --- Relations (Based on your schemas) ---

    // Gets the single latest message for sorting and last activity time
    public function latestMessage(): HasOne
    {
        return $this->hasOne(Message::class)->latest();
    }
    
    // Get the contact's current assignment via the chat_assignments table
    public function latestAssignment(): HasOne
    {
        // Assumes you want the last assignment record created
        return $this->hasOne(ChatAssignments::class)->latestOfMany();
    }

    // Get the assigned agent (User) through the latest assignment record
    /* public function assignedAgent(): HasOneThrough
    {
        return $this->hasOneThrough(User::class, ChatAssignments::class, 
            'contact_id', // Foreign key on ChatAssignments table
            'id',         // Local key on User table
            'id',         // Local key on Contact table
            'assigned_to' // Foreign key on ChatAssignments linking to User [cite: 79]
        )->latestOfMany('chat_assignments.created_at'); 
    } */
    
    public function messages() {
        return $this->hasMany(Message::class);
    }
    public function notes() {
        return $this->hasMany(ChatNote::class);
    }
    public function labels() {
        return $this->belongsToMany(ChatLabel::class, 'contact_label');
    }

    public function phonebookContact(): BelongsTo
    {
        return $this->belongsTo(PhonebookContact::class);
    }

    // --- Model Accessor for Status ---

    /**
     * Get the response window status based on the latest incoming message timestamp.
     */
    public function getResponseWindowStatusAttribute(): string
    {
        $latestMessageTimestamp = $this->latestMessage->timestamp ?? null;

        if (!$latestMessageTimestamp) {
            return 'pending'; // No messages yet
        }

        // ✅ Ensure it's a Carbon instance before using isAfter()
        $timestamp = $latestMessageTimestamp instanceof \Carbon\Carbon
            ? $latestMessageTimestamp
            : \Carbon\Carbon::parse($latestMessageTimestamp);

        return $timestamp->isAfter(now()->subHours(24))
            ? 'active'
            : 'expired';
    }


}
