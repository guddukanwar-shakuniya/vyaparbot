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
        Schema::create('contacts', function (Blueprint $table) {
            $table->id();

            // WhatsApp ID (usually the phone number)
            $table->string('wa_id', 20)->index();

            // Link to the owning user
            $table->foreignId('user_id')->constrained()->onDelete('cascade');

            // Link to phonebook contact
            $table->foreignId('phonebook_contact_id')
                ->nullable()
                ->constrained('phonebook_contacts')
                ->onDelete('set null');

            // Optional display name and phone number fields
            $table->string('name')->nullable();
            $table->string('phone_number', 20)->nullable();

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
        Schema::dropIfExists('contacts');
    }
};
