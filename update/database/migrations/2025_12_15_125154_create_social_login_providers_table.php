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
        // This table stores configurations for various social login providers.
        Schema::create('social_login_providers', function (Blueprint $table) {
            $table->id();

            // Store the unique name of the provider (e.g., 'google', 'facebook', 'github').
            $table->string('provider_name')->unique()->comment('Unique name of the social provider (e.g., google).');

            // This column stores the configuration details (like client_id, client_secret)
            // as a JSON string or serialized data.
            $table->longText('values')->nullable()->comment('JSON object containing client_id, client_secret, etc.');

            // A status flag to easily enable or disable a login provider without deleting the config.
            $table->tinyInteger('status')->default(1)->comment('1=enabled, 0=disabled');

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
        Schema::dropIfExists('social_login_providers');
    }
};
