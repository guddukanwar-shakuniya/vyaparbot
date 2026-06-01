<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AgentTask extends Model
{
    use HasFactory;

    protected $fillable = [
        'agent_id',
        'created_by',
        'title',
        'description',
        'status'
    ];

    public function agent()
    {
        return $this->belongsTo(Agents::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function comments()
    {
        return $this->hasMany(AgentTaskComment::class, 'task_id');
    }
}
