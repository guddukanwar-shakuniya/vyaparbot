<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        // Creates the 'whatsapp_media' table.
        Schema::create('whatsapp_media', function (Blueprint $table) {
            // Primary key ID
            $table->id();

            // Foreign key to 'whatsapp_templates' table
            // This assumes your whatsapp_templates table uses a standard 'id' column.
            $table->foreignId('template_id')
                  ->constrained('whatsapp_templates')
                  ->onDelete('cascade');

            // Media URL (can be long, so using text or a large string)
            $table->longText('url')->nullable();

            // MIME Type (e.g., 'image/jpeg')
            $table->string('mime_type', 100)->nullable();

            // SHA256 hash
            $table->string('sha256', 64)->nullable(); // SHA256 is 64 hex characters

            // File Size in bytes
            $table->unsignedBigInteger('file_size')->nullable();

            // WhatsApp Media ID (used by the WhatsApp API)
            // Using a string as these IDs can be quite large
            $table->string('media_id')->unique()->nullable();
            $table->string('media_handle')->nullable();

            // Timestamps for created_at and updated_at
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('whatsapp_media');
    }
};
