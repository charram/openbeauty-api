<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('finance_orders', function (Blueprint $table) {
            $table->id();
            $table->uuid('reference')->unique();
            $table->foreignId('booking_id')->unique()->constrained('clinic_booking_requests')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('clinic_id')->constrained('clinics')->restrictOnDelete();
            $table->string('currency', 3)->default('THB');
            $table->bigInteger('amount_satang');
            $table->text('pricing_snapshot');
            $table->string('payment_status', 20)->default('unpaid');
            $table->unsignedInteger('commission_basis_points')->nullable();
            $table->bigInteger('commission_satang')->nullable();
            $table->string('gateway_fee_payer', 20)->nullable();
            $table->bigInteger('gateway_fee_satang')->nullable();
            $table->bigInteger('clinic_payable_satang')->nullable();
            $table->unsignedInteger('version')->default(0);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['clinic_id', 'payment_status']);
        });
        Schema::create('finance_order_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('finance_order_id')->constrained('finance_orders')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 40);
            $table->text('before_values')->nullable();
            $table->text('after_values');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('finance_order_events');
        Schema::dropIfExists('finance_orders');
    }
};
