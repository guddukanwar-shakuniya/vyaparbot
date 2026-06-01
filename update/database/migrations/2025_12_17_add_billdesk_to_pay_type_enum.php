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
        // Modify the pay_type enum to include BILLDESK using raw SQL
        DB::statement("ALTER TABLE orders MODIFY pay_type enum('OFFLINE', 'STRIPE', 'BILLDESK') DEFAULT 'OFFLINE'");
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        // Revert to original enum
        DB::statement("ALTER TABLE orders MODIFY pay_type enum('OFFLINE', 'STRIPE') DEFAULT 'OFFLINE'");
    }
};
