<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SocialLoginProvider extends Model
{
    use HasFactory;

    protected $fillable = [
        'provider_name',
        'values',
        'status',
    ];

    protected $casts = [
        'values' => 'array',
        'status' => 'integer',
    ];
}
