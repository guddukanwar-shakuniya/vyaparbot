<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BilldeskOrder extends Model
{
    use HasFactory;

    protected $fillable = [
        'bd_order_id', 'transaction_id', 'status', 'payload',
    ];

    protected $casts = [
        'payload' => 'array',
    ];
}
