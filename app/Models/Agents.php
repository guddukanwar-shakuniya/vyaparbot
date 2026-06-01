<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Agents extends Model
{
    use HasFactory;

    protected $table = 'agents';

    protected $fillable = [
        'user_id',
        'email',
        'password',
        'name',
        'mobile',
        'comments',
        'permission',
        'is_active'
    ];

    protected $casts = [
        'permission' => 'array',
        'is_active'  => 'string',
    ];

    // Auto hash password if needed
    public function setPasswordAttribute($value)
    {
        if (!empty($value)) {
            $this->attributes['password'] = bcrypt($value);
        }
    }

    // Agent belongs to the owner user
    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
