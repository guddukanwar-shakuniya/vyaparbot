<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Chatbot extends Model
{
    use HasFactory;
    
    protected $fillable = [
        'title',
        'origin',
        'flow_id',
        'status',
        'user_id',
        'name', 
        'trigger_keywords',// Add this line
    ];

    public function flow()
    {
        return $this->belongsTo(Flow::class);
    }
    
    public function user()
    {
        return $this->belongsTo(User::class);
    }
}