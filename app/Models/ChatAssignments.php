<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChatAssignments extends Model
{
    use HasFactory;
    protected $table = 'chat_assignments';

    protected $fillable = ['contact_id', 'user_id', 'assigned_to']; 

    public function assignedToUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to'); // The agent assigned [cite: 79]
    }
}
