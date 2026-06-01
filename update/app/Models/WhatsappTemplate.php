<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class WhatsappTemplate extends Model
{
    use HasFactory;

    protected $fillable = [
        'name', 'language', 'category', 'header', 'body', 'footer'
    ];

    public function buttons()
    {
        return $this->hasMany(WhatsappTemplateButton::class, 'template_id');
    }

    public function variables()
    {
        return $this->hasMany(WhatsappTemplateVariable::class, 'template_id');
    }
}
