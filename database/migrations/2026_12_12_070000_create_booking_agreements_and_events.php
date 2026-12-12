<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        if (!Schema::hasTable('clinic_booking_requests') || !Schema::hasTable('finance_orders')) {
            throw new RuntimeException('Booking and finance foundation migrations are required first.');
        }
        Schema::create('booking_flow_requests', function (Blueprint $t) {
            $t->foreignId('booking_id')->primary()->constrained('clinic_booking_requests');
            $t->text('request_snapshot'); $t->timestamp('created_at');
        });
        Schema::create('booking_agreements', function (Blueprint $t) {
            $t->id(); $t->foreignId('booking_id')->constrained('clinic_booking_requests');
            $t->unsignedInteger('revision'); $t->text('terms'); $t->string('terms_hash',64);
            $t->foreignId('offered_by')->constrained('users'); $t->timestamp('offered_at');
            $t->timestamp('expires_at'); $t->timestamp('superseded_at')->nullable();
            $t->foreignId('accepted_by')->nullable()->constrained('users'); $t->timestamp('accepted_at')->nullable();
            $t->foreignId('declined_by')->nullable()->constrained('users'); $t->timestamp('declined_at')->nullable();
            $t->foreignId('finance_order_id')->nullable()->constrained('finance_orders');
            $t->unique(['booking_id','revision']);
        });
        Schema::create('booking_flow_events', function (Blueprint $t) {
            $t->id(); $t->foreignId('booking_id')->constrained('clinic_booking_requests');
            $t->string('event_key',120)->unique(); $t->string('kind',50);
            $t->foreignId('actor_id')->constrained('users'); $t->text('details'); $t->timestamp('created_at');
            $t->index(['booking_id','id']);
        });
        Schema::create('booking_flow_reads', function (Blueprint $t) {
            $t->id(); $t->string('event_key',140); $t->foreignId('user_id')->constrained('users');
            $t->timestamp('read_at'); $t->unique(['event_key','user_id']);
        });
        Schema::create('finance_receipt_issuers', function (Blueprint $t) {
            $t->id(); $t->unsignedInteger('version')->unique(); $t->text('profile');
            $t->foreignId('actor_id')->constrained('users'); $t->timestamp('created_at');
        });
        Schema::create('finance_payment_receipts', function (Blueprint $t) {
            $t->id(); $t->foreignId('finance_order_id')->unique()->constrained('finance_orders');
            $t->foreignId('issuer_id')->constrained('finance_receipt_issuers');
            $t->string('number',80)->unique(); $t->unsignedBigInteger('amount_satang');
            $t->text('snapshot'); $t->timestamp('created_at');
        });
    }
    public function down(): void {
        Schema::dropIfExists('finance_payment_receipts'); Schema::dropIfExists('finance_receipt_issuers');
        Schema::dropIfExists('booking_flow_reads'); Schema::dropIfExists('booking_flow_events');
        Schema::dropIfExists('booking_agreements'); Schema::dropIfExists('booking_flow_requests');
    }
};
