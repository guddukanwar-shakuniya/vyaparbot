<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::create('billdesk_tokens', function (Blueprint $table) {
            $table->id();
            $table->string('token')->unique();
            $table->string('customer_id')->nullable()->index();
            $table->string('state')->default('active');
            $table->json('last_payload')->nullable();
            $table->timestamps();
        });
    }

    public function down()
    {
        Schema::dropIfExists('billdesk_tokens');
    }
};
