<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds 'source' column to messages table.
 *
 * Values:
 *   'agent' → human agent sent this (default for existing rows)
 *   'bot'   → chatbot / flow automation sent this
 *
 * The frontend uses this to:
 *   1. Hide bot messages from the inbox chat window
 *      (they appear on WhatsApp but clutter the inbox view)
 *   2. Show only real user ↔ agent exchanges to the support team
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->string('source', 20)
                  ->default('agent')
                  ->after('direction')
                  ->comment('Who sent this: agent (human) or bot (flow automation)');
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('source');
        });
    }
};