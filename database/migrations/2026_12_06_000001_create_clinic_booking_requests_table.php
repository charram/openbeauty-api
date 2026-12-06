<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::create('clinic_booking_requests',function(Blueprint $t){
   $t->id();$t->foreignId('user_id')->constrained('users');$t->foreignId('clinic_id')->constrained('clinics');
   $t->string('request_key',100);$t->string('offer_kind',20);$t->string('offer_id',100);$t->string('offer_name');
   $t->decimal('quoted_price',12,2);$t->unsignedInteger('duration_minutes')->nullable();
   $t->date('appointment_date');$t->time('appointment_time');$t->string('status',20)->default('pending');
   $t->unsignedInteger('version')->default(0);$t->text('note')->nullable();$t->text('decision_note')->nullable();
   $t->foreignId('decided_by')->nullable()->constrained('users');$t->timestamp('decided_at')->nullable();$t->timestamps();
   $t->unique(['user_id','request_key']);
   $t->unique(['user_id','clinic_id','offer_kind','offer_id','appointment_date','appointment_time'],'clinic_booking_same_visit');
   $t->index(['clinic_id','appointment_date','status']);
  });
 }
 public function down(): void {Schema::dropIfExists('clinic_booking_requests');}
};
