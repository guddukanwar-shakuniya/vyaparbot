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
        // Main Flow table
        Schema::create('flows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->string('name')->default('Untitled Flow');
            $table->text('description')->nullable();
            $table->json('data')->nullable();
            $table->timestamps();
        });

        // Nodes table
        Schema::create('flow_nodes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('flow_id')->constrained()->onDelete('cascade');
            $table->string('reactflow_id'); // e.g. dndnode_1
            $table->string('type'); // condition, send_message, delay, etc.
            $table->string('label')->nullable();
            $table->json('data')->nullable(); // store settings/config JSON
            $table->json('position')->nullable(); // {x: 100, y: 120}
            $table->timestamps();
        });

        // Edges table
        Schema::create('flow_edges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('flow_id')->constrained()->onDelete('cascade');
            $table->string('source'); // source node id
            $table->string('target'); // target node id
            $table->string('source_handle')->nullable();
            $table->string('target_handle')->nullable();
            $table->json('data')->nullable(); // optional edge data (style, label, etc.)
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
        Schema::dropIfExists('flow_edges');
        Schema::dropIfExists('flow_nodes');
        Schema::dropIfExists('flows');
    }
};
