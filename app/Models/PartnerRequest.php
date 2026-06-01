<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PartnerRequest extends Model
{
    protected $fillable = [
        'name',
        'phone',
        'email',
        'address',
        'company_name',
        'partnership_type',
        'message',
        'status',
    ];
}
