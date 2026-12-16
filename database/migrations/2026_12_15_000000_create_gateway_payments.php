<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up():void {
  Schema::create('payment_gateway_sessions',function(Blueprint $t){
   $t->uuid('id')->primary();$t->foreignId('finance_order_id')->constrained('finance_orders')->restrictOnDelete();
   $t->foreignId('active_order_id')->nullable()->unique()->constrained('finance_orders')->restrictOnDelete();
   $t->foreignId('user_id')->constrained('users')->restrictOnDelete();$t->unsignedInteger('order_version');
   $t->string('mode',8);$t->string('provider',12);$t->string('language',8)->default('en');
   $t->bigInteger('amount_satang');$t->string('token_hash',64);$t->text('encrypted_token');
   $t->string('provider_id',100)->nullable();$t->string('capture_id',100)->nullable();
   $t->unique(['mode','provider','provider_id']);
   $t->text('qr_url')->nullable();$t->string('state',30)->default('created');
   $t->timestamp('expires_at');$t->timestamp('checked_at')->nullable();$t->timestamps();
  });
  Schema::create('finance_gateway_receipts',function(Blueprint $t){
   $t->id();$t->foreignId('finance_order_id')->unique()->constrained('finance_orders')->restrictOnDelete();
   $t->uuid('session_id')->unique();$t->foreign('session_id')->references('id')->on('payment_gateway_sessions')->restrictOnDelete();
   $t->string('provider',12);$t->string('capture_id',100);$t->unique(['provider','capture_id']);
   $t->bigInteger('amount_satang');$t->string('currency',3);$t->string('status',24);
   $t->timestamp('captured_at');$t->timestamp('settled_at')->nullable();
   $t->bigInteger('bank_credit_satang')->nullable();$t->bigInteger('platform_topup_satang')->nullable();
   $t->string('bank_reference',100)->nullable();$t->foreignId('settled_by')->nullable()->constrained('users')->restrictOnDelete();
   $t->text('settlement_note')->nullable();$t->timestamps();
  });
 }
 public function down():void {Schema::dropIfExists('finance_gateway_receipts');Schema::dropIfExists('payment_gateway_sessions');}
};
