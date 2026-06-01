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
        Schema::create('whatsapp_template_buttons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('template_id')->constrained('whatsapp_templates')->onDelete('cascade');
            $table->string('type'); // 'url' or 'phone'
            $table->string('label'); // e.g. "Visit Website", "Call Us"
            $table->string('value'); // URL or phone number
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
        Schema::dropIfExists('whatsapp_template_buttons');
    }
};
