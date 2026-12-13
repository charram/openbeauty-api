<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('finance_manual_clinic_payouts',function(Blueprint $t){
            $t->id();$t->foreignId('finance_order_id')->unique()->constrained('finance_orders')->restrictOnDelete();
            $t->foreignId('clinic_id')->constrained('clinics')->restrictOnDelete();
            $t->foreignId('account_id')->constrained('clinic_payout_accounts')->restrictOnDelete();
            $t->bigInteger('gross_satang');$t->bigInteger('amount_satang');$t->bigInteger('deduction_satang');
            $t->string('deduction_note',500);$t->longText('encrypted_destination');
            $t->longText('encrypted_image');$t->string('image_sha256',64)->unique();$t->string('mime',30);
            $t->string('bank_reference',100);$t->string('bank_reference_hash',64)->unique();
            $t->timestamp('transferred_at');$t->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $t->string('status',30)->default('transfer_recorded');$t->unsignedInteger('version')->default(0);
            $t->foreignId('confirmed_by')->nullable()->constrained('users')->restrictOnDelete();$t->timestamp('confirmed_at')->nullable();
            $t->timestamps();$t->index(['clinic_id','id']);
        });
    }
    public function down(): void {Schema::dropIfExists('finance_manual_clinic_payouts');}
};
