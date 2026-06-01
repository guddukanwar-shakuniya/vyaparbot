<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SmtpServerSetting extends Model
{
    use HasFactory;

    protected $fillable = [
        'smtp_email',
        'username',
        'smtp_host',
        'smtp_port',
        'smtp_password',
        'smtp_encryption',
    ];

    protected $hidden = [
        'created_at',
        'updated_at',
    ];
}
