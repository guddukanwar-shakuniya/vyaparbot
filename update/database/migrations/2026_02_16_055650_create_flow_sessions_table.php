<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::create('flow_sessions', function (Blueprint $table) {
            $table->id();
            $table->string('uid')->index();                    // User ID
            $table->string('origin')->nullable();              // 'qr' or 'META'
            $table->string('origin_id')->nullable();           // Session ID
            $table->unsignedBigInteger('flow_id')->index();    // Current flow
            $table->string('sender_mobile')->index();          // Customer phone
            $table->json('data')->nullable();                  // {variables: {}, node: {}, disableChat: {}}
            $table->timestamps();
            
            // Add foreign key constraint
            $table->foreign('flow_id')
                  ->references('id')
                  ->on('flows')
                  ->onDelete('cascade');
                  
            // Ensure one session per user/flow/contact
            $table->unique(['uid', 'flow_id', 'sender_mobile'], 'unique_flow_session');
        });
    }

    public function down()
    {
        Schema::dropIfExists('flow_sessions');
    }
};