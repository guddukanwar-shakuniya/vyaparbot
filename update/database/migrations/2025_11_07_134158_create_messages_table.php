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
        Schema::create('messages', function (Blueprint $table) {
            $table->id();

            // Match foreign keys exactly
            $table->unsignedBigInteger('contact_id');
            $table->foreign('contact_id')
                ->references('id')
                ->on('contacts')
                ->onDelete('cascade');

            $table->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $table->string('message_id')->nullable();
            $table->string('mime_type')->nullable();
            $table->longText('media_url')->nullable();
            $table->text('body')->nullable();
            $table->enum('type', ['text', 'image', 'video', 'document', 'audio', 'sticker', 'location'])->default('text');
            $table->enum('direction', ['incoming', 'outgoing'])->default('incoming');
            $table->enum('status', ['sent', 'delivered', 'read', 'expired'])->nullable();
            $table->timestamp('timestamp')->nullable();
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
        Schema::dropIfExists('messages');
    }
};
