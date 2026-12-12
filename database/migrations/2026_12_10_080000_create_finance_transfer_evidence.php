<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('finance_transfer_evidence', function (Blueprint $t) {
            $t->id();
            $t->foreignId('finance_order_id')->constrained('finance_orders')->restrictOnDelete();
            $t->foreignId('submitted_by')->constrained('users')->restrictOnDelete();
            $t->string('sha256', 64)->unique();
            $t->string('mime', 30);
            $t->string('recipient_fingerprint', 64);
            $t->string('recipient_last4', 4);
            $t->string('recipient_name');
            $t->longText('encrypted_image');
            $t->string('status', 20)->default('submitted');
            $t->unsignedInteger('version')->default(0);
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('reviewed_at')->nullable();
            $t->string('review_note', 500)->nullable();
            $t->timestamps();
            $t->index(['status', 'id']);
            $t->index(['finance_order_id', 'status']);
        });
        Schema::create('finance_bank_receipts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('finance_order_id')->unique()->constrained('finance_orders')->restrictOnDelete();
            $t->foreignId('evidence_id')->unique()->constrained('finance_transfer_evidence')->restrictOnDelete();
            $t->string('bank', 20);
            $t->string('bank_reference', 100);
            $t->unique(['bank', 'bank_reference']);
            $t->string('account_fingerprint', 64);
            $t->string('account_last4', 4);
            $t->bigInteger('amount_satang');
            $t->timestamp('credited_at');
            $t->foreignId('verified_by')->constrained('users')->restrictOnDelete();
            $t->timestamp('verified_at');
        });
    }
    public function down(): void {
        Schema::dropIfExists('finance_bank_receipts');
        Schema::dropIfExists('finance_transfer_evidence');
    }
};
