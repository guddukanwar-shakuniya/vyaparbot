<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds session-lifecycle columns to flow_sessions:
 *
 *   status       – current lifecycle state of the session
 *   completed_at – timestamp when the flow reached its terminal node
 *
 * States
 * ------
 *   active    → flow is in progress
 *   completed → flow finished; messages ignored for EXPIRY_MINUTES (5 min)
 *   expired   → lock window elapsed; next message creates a new session
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('flow_sessions', function (Blueprint $table) {
            // Add after 'sender_mobile' so the column order stays logical.
            $table->enum('status', ['active', 'completed', 'expired'])
                  ->default('active')
                  ->after('sender_mobile')
                  ->comment('Session lifecycle state: active | completed | expired');

            $table->timestamp('completed_at')
                  ->nullable()
                  ->after('status')
                  ->comment('When the flow reached its terminal node (null while active)');
        });

        // Index for the common lookup pattern used by getFlowSession():
        // WHERE uid = ? AND flow_id = ? AND sender_mobile = ? AND status IN (...)
        Schema::table('flow_sessions', function (Blueprint $table) {
            $table->index(
                ['uid', 'flow_id', 'sender_mobile', 'status'],
                'idx_flow_sessions_lookup'
            );
        });
    }

    public function down(): void
    {
        Schema::table('flow_sessions', function (Blueprint $table) {
            $table->dropIndex('idx_flow_sessions_lookup');
            $table->dropColumn(['status', 'completed_at']);
        });
    }
};