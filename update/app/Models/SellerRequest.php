<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SellerRequest extends Model
{
    protected $fillable = [
        'name',
        'phone',
        'email',
        'address',
        'business_name',
        'business_type',
        'business_details',
        'message',
        'status',
    ];
}
