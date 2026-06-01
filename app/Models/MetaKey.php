<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class MetaKey extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'whatsapp_business_account_id',
        'business_account_id',
        'meta_access_token',
        'whatsapp_phone_id',
        'app_id',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
