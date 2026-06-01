<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Message extends Model
{
    use HasFactory;

    protected $fillable = [
        'contact_id',
        'user_id',
        'message_id',
        'body',
        'type',
        'direction',
        'status',
        'timestamp',
        'mime_type',
        'media_url'
    ];
}
