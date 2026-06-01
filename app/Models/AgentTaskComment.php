<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AgentTaskComment extends Model
{
    use HasFactory;

    protected $fillable = [
        'task_id',
        'agent_id',
        'comment'
    ];

    public function task()
    {
        return $this->belongsTo(AgentTask::class);
    }

    public function agent()
    {
        return $this->belongsTo(Agents::class);
    }
}
