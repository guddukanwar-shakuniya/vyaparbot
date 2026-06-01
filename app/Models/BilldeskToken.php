<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BilldeskToken extends Model
{
    use HasFactory;

    protected $fillable = [
        'token', 'customer_id', 'state', 'last_payload',
    ];

    protected $casts = [
        'last_payload' => 'array',
        'token' => 'encrypted',
    ];
}
