<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        // Update enums using raw SQL for MySQL
        DB::statement("ALTER TABLE orders MODIFY COLUMN pay_type ENUM('OFFLINE', 'STRIPE', 'BILLDESK', 'TRIAL') DEFAULT 'OFFLINE'");
        DB::statement("ALTER TABLE orders MODIFY COLUMN status ENUM('pending', 'success', 'failed', 'completed') DEFAULT 'pending'");
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        // Revert back to original enums (be careful as data might be lost or valid data becomes invalid if we strictly revert)
        // For safety, we keep the new values in down() or just leave them. 
        // But strictly speaking to reverse:
        // DB::statement("ALTER TABLE orders MODIFY COLUMN pay_type ENUM('OFFLINE', 'STRIPE', 'BILLDESK') DEFAULT 'OFFLINE'");
        // DB::statement("ALTER TABLE orders MODIFY COLUMN status ENUM('pending', 'success', 'failed') DEFAULT 'pending'");
    }
};
