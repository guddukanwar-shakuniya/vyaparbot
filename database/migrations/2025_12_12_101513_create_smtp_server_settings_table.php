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
        Schema::create('smtp_server_settings', function (Blueprint $table) {
            // A simple ID, though a single-row table might not strictly need an auto-incrementing ID.
            $table->id();

            // SMTP Email (e.g., hr@shakuniya.in)
            // This is the "MAIL_FROM_ADDRESS" and often the "MAIL_USERNAME" as well.
            $table->string('smtp_email')->unique()->comment('The email address used for sending.');

            // Username (e.g., hr@shakuniya.in)
            // Corresponds to MAIL_USERNAME. Could be the same as 'smtp_email'.
            $table->string('username')->comment('The username for SMTP authentication.');

            // SMTP Host (e.g., smtp.gmail.com)
            // Corresponds to MAIL_HOST.
            $table->string('smtp_host')->comment('The SMTP server address.');

            // SMTP Port (e.g., 587)
            // Corresponds to MAIL_PORT. Common ports are 587 (TLS) or 465 (SSL).
            $table->unsignedSmallInteger('smtp_port')->default(587)->comment('The port for the SMTP server.');

            // SMTP Password
            // Corresponds to MAIL_PASSWORD. Should be securely stored.
            $table->string('smtp_password')->comment('The password for SMTP authentication (App Password for Gmail).');

            // You might want to add connection security settings based on the port,
            // though for port 587, 'tls' is the default and often assumed.
            // Corresponds to MAIL_ENCRYPTION (e.g., 'tls' or 'ssl').
            $table->string('smtp_encryption')->default('tls')->comment('The encryption protocol (e.g., tls, ssl).');

            // Timestamps for tracking creation and updates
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
        Schema::dropIfExists('smtp_server_settings');
    }
};
