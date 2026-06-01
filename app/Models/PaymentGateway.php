<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PaymentGateway extends Model
{
    use HasFactory;

    protected $fillable = [
        'gateway_name',
        'values',
        'status',
    ];

    protected $casts = [
        'values' => 'array',
        'status' => 'integer',
    ];
}
