<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Make user_id nullable to support admin/global flows (no owning user)
        // Uses raw SQL to avoid requiring doctrine/dbal
        DB::statement('ALTER TABLE flows MODIFY user_id BIGINT UNSIGNED NULL');

        Schema::table('flows', function (Blueprint $table) {
            // Flag to mark flows created by admin (visible globally to all users)
            $table->boolean('is_admin_flow')->default(false)->after('user_id');
            // Admin flow status: 'active' = exposed to all users, 'inactive' = hidden
            $table->string('status', 20)->default('inactive')->after('is_admin_flow');
        });
    }

    public function down(): void
    {
        Schema::table('flows', function (Blueprint $table) {
            $table->dropColumn(['is_admin_flow', 'status']);
        });

        // Restore NOT NULL (safe only if all rows have a user_id set)
        DB::statement('ALTER TABLE flows MODIFY user_id BIGINT UNSIGNED NOT NULL');
    }
};
