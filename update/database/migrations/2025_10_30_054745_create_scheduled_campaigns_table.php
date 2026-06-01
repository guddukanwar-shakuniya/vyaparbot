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
        Schema::create('scheduled_campaigns', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('template_name');
            $table->unsignedBigInteger('phonebook_id');
            $table->json('parameters')->nullable();
            $table->dateTime('schedule_time');
            $table->enum('status', ['scheduled', 'sent'])->default('scheduled');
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
        Schema::dropIfExists('scheduled_campaigns');
    }
};
