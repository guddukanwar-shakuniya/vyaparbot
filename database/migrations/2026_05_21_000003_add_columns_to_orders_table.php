<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (!Schema::hasColumn('orders', 'crm_invoice_id')) {
                $table->string('crm_invoice_id')->nullable()->after('remark');
            }
            if (!Schema::hasColumn('orders', 'crm_invoice_number')) {
                $table->string('crm_invoice_number')->nullable()->after('crm_invoice_id');
            }
            if (!Schema::hasColumn('orders', 'paid_at')) {
                $table->timestamp('paid_at')->nullable()->after('crm_invoice_number');
            }
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            foreach (['crm_invoice_id', 'crm_invoice_number', 'paid_at'] as $col) {
                if (Schema::hasColumn('orders', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
