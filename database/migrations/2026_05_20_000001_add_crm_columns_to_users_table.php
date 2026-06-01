<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'crm_customer_id')) {
                $table->string('crm_customer_id', 255)->nullable()->after('updated_at');
            }

            if (!Schema::hasColumn('users', 'crm_sync_status')) {
                // pending = not yet attempted, success = synced, failed = sync error
                $table->string('crm_sync_status', 50)->nullable()->default('pending')->after('crm_customer_id');
            }

            if (!Schema::hasColumn('users', 'crm_synced_at')) {
                $table->timestamp('crm_synced_at')->nullable()->after('crm_sync_status');
            }

            if (!Schema::hasColumn('users', 'crm_sync_message')) {
                $table->text('crm_sync_message')->nullable()->after('crm_synced_at');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $columns = ['crm_customer_id', 'crm_sync_status', 'crm_synced_at', 'crm_sync_message'];

            foreach ($columns as $column) {
                if (Schema::hasColumn('users', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
