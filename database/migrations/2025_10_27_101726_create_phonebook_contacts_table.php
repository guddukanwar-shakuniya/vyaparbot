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
        Schema::create('phonebook_contacts', function (Blueprint $table) {
            $table->id();

            // Basic details
            $table->string('name');
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->string('mobile', 20)->index();
            $table->string('phonebook')->index();
            $table->string('customPhonebookName')->nullable();

            // Dynamic variables (you can expand this later if needed)
            $table->string('var1')->nullable();
            $table->string('var2')->nullable();
            $table->string('var3')->nullable();
            $table->string('var4')->nullable();
            $table->string('var5')->nullable();
            $table->string('var6')->nullable();
            $table->string('var7')->nullable();
            $table->string('var8')->nullable();

            // Common fields
            $table->timestamps();

            // Optional unique constraint: unique per phonebook
            $table->unique(['mobile', 'phonebook'], 'unique_mobile_per_phonebook');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('phonebook_contacts');
    }
};
