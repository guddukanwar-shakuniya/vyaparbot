<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * FlowSession — Session lifecycle states:
 *
 *   active    → Flow is currently running (user in the middle of the flow)
 *   completed → Flow reached its end node; locked for EXPIRY_MINUTES minutes
 *   expired   → Lock window has passed; next message will create a fresh session
 *
 * DB columns added (see migration):
 *   status       ENUM('active','completed','expired')  DEFAULT 'active'
 *   completed_at TIMESTAMP NULL
 */
class FlowSession extends Model
{
    use HasFactory;

    // -----------------------------------------------------------------------
    // How long (in minutes) a completed session is locked before expiring.
    // -----------------------------------------------------------------------
    const EXPIRY_MINUTES = 5;

    protected $table = 'flow_sessions';

    protected $fillable = [
        'uid',
        'origin',
        'origin_id',
        'flow_id',
        'sender_mobile',
        'status',        // NEW
        'completed_at',  // NEW
        'data'
    ];

    protected $casts = [
        'data'         => 'array',
        'completed_at' => 'datetime',
    ];

    // -----------------------------------------------------------------------
    // Relationships
    // -----------------------------------------------------------------------

    public function flow()
    {
        return $this->belongsTo(Flow::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'uid', 'uid');
    }

    // -----------------------------------------------------------------------
    // Session lifecycle helpers
    // -----------------------------------------------------------------------

    /**
     * Mark the session as completed and record the completion timestamp.
     * Once completed the session is locked for EXPIRY_MINUTES minutes.
     */
    public function markCompleted(): self
    {
        $this->status       = 'completed';
        $this->completed_at = now();
        $this->save();

        return $this;
    }

    /**
     * Mark the session as expired (usually called lazily on the next message).
     */
    public function markExpired(): self
    {
        $this->status = 'expired';
        $this->save();

        return $this;
    }

    /**
     * Is this session still in the "active" state?
     */
    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /**
     * Is this session completed AND still within the lock window?
     *
     * While this returns true the executor should silently drop incoming messages.
     */
    public function isCompletedAndLocked(): bool
    {
        if ($this->status !== 'completed') {
            return false;
        }

        if (!$this->completed_at) {
            return false;
        }

        // Still within the expiry window → locked.
        return $this->completed_at->diffInMinutes(now()) < self::EXPIRY_MINUTES;
    }

    /**
     * Has the lock window elapsed for a completed session?
     *
     * When this is true the executor should expire this record and start fresh.
     */
    public function isExpiredOrReadyToExpire(): bool
    {
        if ($this->status === 'expired') {
            return true;
        }

        if ($this->status === 'completed' && $this->completed_at) {
            return $this->completed_at->diffInMinutes(now()) >= self::EXPIRY_MINUTES;
        }

        return false;
    }

    // -----------------------------------------------------------------------
    // Existing helpers (unchanged)
    // -----------------------------------------------------------------------

    /**
     * Check if chat is disabled for this session.
     */
    public function isChatDisabled(): bool
    {
        if (!isset($this->data['disableChat']['timestamp'])) {
            return false;
        }

        $disableUntil = $this->data['disableChat']['timestamp'];
        return $disableUntil > now()->timestamp;
    }

    /**
     * Check if session is assigned to AI.
     */
    public function isAssignedToAi(): bool
    {
        return isset($this->data['aiTransfer']['active']) &&
               $this->data['aiTransfer']['active'] === true;
    }

    /**
     * Get current node from session.
     */
    public function getCurrentNode(): ?array
    {
        return $this->data['node'] ?? null;
    }

    /**
     * Get variables from session.
     */
    public function getVariables(): array
    {
        return $this->data['variables'] ?? [];
    }

    /**
     * Update session data (shallow merge at the top level).
     */
    public function updateData(array $newData): self
    {
        $currentData  = $this->data ?? [];
        $this->data   = array_merge_recursive($currentData, $newData);
        $this->save();

        return $this;
    }

    /**
     * Push data to a specific key in session.
     */
    public function pushToKey(string $key, $value): self
    {
        $data = $this->data ?? [];

        if (!isset($data[$key])) {
            $data[$key] = [];
        }

        if (is_array($data[$key])) {
            $data[$key] = array_merge($data[$key], is_array($value) ? $value : [$value]);
        } else {
            $data[$key] = $value;
        }

        $this->data = $data;
        $this->save();

        return $this;
    }

    /**
     * Set current node — fully REPLACES the current node (not merges).
     */
    public function setCurrentNode(array $node): self
    {
        $data         = $this->data ?? [];
        $data['node'] = $node;
        $this->data   = $data;
        $this->save();

        return $this;
    }

    /**
     * Add variables to session — merges new vars over existing ones.
     */
    public function addVariables(array $variables): self
    {
        $data               = $this->data ?? [];
        $currentVars        = $data['variables'] ?? [];
        $data['variables']  = array_merge($currentVars, $variables);
        $this->data         = $data;
        $this->save();

        return $this;
    }

    /**
     * Mark that a message has been processed.
     */
    public function markMessageProcessed($messageId): self
    {
        $data              = $this->data ?? [];
        $processedMessages = $data['processed_messages'] ?? [];

        if (!in_array($messageId, $processedMessages)) {
            $processedMessages[]        = $messageId;
            $data['processed_messages'] = $processedMessages;
            $this->data                 = $data;
            $this->save();
        }

        return $this;
    }

    /**
     * Check if a message has been processed.
     */
    public function isMessageProcessed($messageId): bool
    {
        $processedMessages = $this->data['processed_messages'] ?? [];
        return in_array($messageId, $processedMessages);
    }

    /**
     * Reset session for new message (clear processed flags but keep variables).
     */
    public function resetForNewMessage(): self
    {
        $data                       = $this->data ?? [];
        $data['processed_messages'] = [];
        $this->data                 = $data;
        $this->save();

        return $this;
    }

    /**
     * Check if session is waiting for response (at a condition node).
     */
    public function isWaitingForResponse(): bool
    {
        $currentNode = $this->getCurrentNode();
        if (!$currentNode) {
            return false;
        }

        $nodeType = $currentNode['type'] ?? $currentNode['data']['type'] ?? null;
        return $nodeType === 'condition';
    }
}