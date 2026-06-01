<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fix the unique key on phonebook_contacts to include user_id.
 *
 * The old key 'unique_mobile_per_phonebook' was on (mobile, phonebook) only.
 * This incorrectly prevents TWO DIFFERENT USERS from having the same mobile+phonebook.
 * The correct constraint is: one user cannot have the same mobile in the same phonebook.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('phonebook_contacts', function (Blueprint $table) {
            // Drop the old incorrect unique key
            $table->dropUnique('unique_mobile_per_phonebook');

            // Add the correct unique key that includes user_id
            $table->unique(['user_id', 'mobile', 'phonebook'], 'unique_user_mobile_phonebook');
        });
    }

    public function down(): void
    {
        Schema::table('phonebook_contacts', function (Blueprint $table) {
            $table->dropUnique('unique_user_mobile_phonebook');
            $table->unique(['mobile', 'phonebook'], 'unique_mobile_per_phonebook');
        });
    }
};