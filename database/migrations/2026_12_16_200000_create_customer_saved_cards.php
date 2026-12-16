<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up():void {
  Schema::create('customer_saved_cards',function(Blueprint $t){
   $t->uuid('id')->primary();$t->foreignId('user_id')->constrained('users')->restrictOnDelete();
   $t->string('mode',8);$t->string('status',24)->default('created');
   $t->string('token_hash',64);$t->text('encrypted_access');$t->timestamp('expires_at');
   $t->string('consumed_token_hash',64)->nullable();$t->unique(['mode','consumed_token_hash']);
   $t->string('provider_customer_id',100)->nullable();$t->string('provider_card_id',100)->nullable();
   $t->unique(['mode','provider_customer_id']);$t->unique(['mode','provider_card_id']);
   $t->string('brand',40)->nullable();$t->string('last_digits',4)->nullable();
   $t->unsignedSmallInteger('expiration_year')->nullable();$t->unsignedTinyInteger('expiration_month')->nullable();
   $t->timestamp('consented_at')->nullable();$t->timestamp('removed_at')->nullable();$t->timestamps();
  });
  Schema::table('payment_gateway_sessions',function(Blueprint $t){
   $t->uuid('saved_card_id')->nullable();$t->foreign('saved_card_id')->references('id')->on('customer_saved_cards')->restrictOnDelete();
  });
 }
 public function down():void {
  Schema::table('payment_gateway_sessions',function(Blueprint $t){$t->dropForeign(['saved_card_id']);$t->dropColumn('saved_card_id');});
  Schema::dropIfExists('customer_saved_cards');
 }
};
