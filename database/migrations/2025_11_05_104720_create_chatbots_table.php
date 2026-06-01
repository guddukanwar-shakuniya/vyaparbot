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
        Schema::create('chatbots', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('origin'); // Meta, Google, etc.
            $table->unsignedBigInteger('flow_id'); // linked flow
            $table->unsignedBigInteger('user_id'); // Add this line
            $table->boolean('status')->default(true);
            $table->timestamps();

            $table->foreign('flow_id')->references('id')->on('flows')->onDelete('cascade');
            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade'); // Add this line
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('chatbots');
    }
};