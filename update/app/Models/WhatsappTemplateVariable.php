<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class WhatsappTemplateVariable extends Model
{
    use HasFactory;

    protected $fillable = ['template_id', 'key', 'example'];

    public function template()
    {
        return $this->belongsTo(WhatsappTemplate::class, 'template_id');
    }
}
