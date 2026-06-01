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
        Schema::create('campaign_statistics', function (Blueprint $table) {
            $table->id();

            // Basic campaign info
            $table->string('campaign_title');
            $table->string('template_name')->nullable();
            $table->string('phonebook')->nullable();

            // Counts and message tracking
            $table->unsignedInteger('total_messages')->default(0);
            $table->unsignedInteger('messages_sent')->default(0);
            $table->unsignedInteger('messages_delivered')->default(0);
            $table->unsignedInteger('messages_failed')->default(0);

            // Status tracking: Pending, In Progress, Completed, Failed, etc.
            $table->enum('status', ['Pending', 'In Progress', 'Completed', 'Failed'])->default('Pending');

            // Optional scheduling fields
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('completed_at')->nullable();

            // Performance metrics (optional for analytics)
            $table->decimal('delivery_rate', 5, 2)->nullable()->comment('Percentage of delivered messages');
            $table->decimal('failure_rate', 5, 2)->nullable()->comment('Percentage of failed messages');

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
        Schema::dropIfExists('campaign_statistics');
    }
};
