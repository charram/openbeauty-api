<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finance_refund_cases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('finance_order_id')->unique()->constrained('finance_orders');
            $table->unsignedBigInteger('amount_satang');
            $table->string('channel', 20);
            $table->string('status', 20)->index();
            $table->string('reason', 500);
            $table->string('decision_note', 500)->nullable();
            $table->string('refund_reference', 100)->nullable();
            $table->unique(['channel', 'refund_reference']);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('finance_refund_cases');
    }
};
