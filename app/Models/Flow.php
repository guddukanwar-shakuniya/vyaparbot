<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Flow extends Model
{
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'user_id',
        'data',
        'description',
        'is_admin_flow',
        'status',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'data' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /**
     * Get the nodes for the flow.
     */
    public function nodes(): HasMany
    {
        return $this->hasMany(FlowNode::class);
    }

    /**
     * Get the edges for the flow.
     */
    public function edges(): HasMany
    {
        return $this->hasMany(FlowEdge::class);
    }

    /**
     * Get the user that owns the flow.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the chatbots for this flow.
     */
    public function chatbots(): HasMany
    {
        return $this->hasMany(Chatbot::class);
    }
}