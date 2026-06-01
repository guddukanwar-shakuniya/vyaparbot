<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsappMedia extends Model
{
    use HasFactory;

    protected $table = 'whatsapp_media';

    protected $fillable = [
        'template_id',
        'url',
        'mime_type',
        'sha256',
        'file_size',
        'media_id', // Renamed from whatsapp_id in the migration example for clarity
    ];

    /**
     * Get the template that owns the media.
     */
    public function template(): BelongsTo
    {
        // Assumes your template model is named WhatsappTemplate
        return $this->belongsTo(WhatsappTemplate::class, 'template_id');
    }
}
