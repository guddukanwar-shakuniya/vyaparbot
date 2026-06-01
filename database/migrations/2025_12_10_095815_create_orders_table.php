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
        Schema::create('orders', function (Blueprint $table) {
            $table->id();

            // Foreign keys
            $table->unsignedBigInteger('user_id');
            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            $table->unsignedBigInteger('subscription_plan_id');
            $table->foreign('subscription_plan_id')->references('id')->on('subscription_plans')->onDelete('cascade');

            // Order fields
            $table->string('price_id')->nullable();
            $table->enum('pay_type', ['OFFLINE', 'STRIPE', 'BILLDESK'])->default('OFFLINE');
            $table->decimal('amount', 10, 2)->default(0);

            $table->enum('status', ['pending', 'success', 'failed'])->default('pending');

            $table->string('transaction_id')->nullable()->index();
            $table->string('bd_order_id')->nullable()->index();
            $table->string('bd_transaction_id')->nullable()->index();
            $table->json('gateway_payload')->nullable();
            $table->text('remark')->nullable();

            // Timestamps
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
        Schema::dropIfExists('orders');
    }
};
