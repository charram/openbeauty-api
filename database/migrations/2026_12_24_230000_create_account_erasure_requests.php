<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void { Schema::create('account_erasure_requests', function(Blueprint $t) {
 $t->id(); $t->foreignId('user_id')->nullable()->unique()->constrained('users')->nullOnDelete();
 $t->string('contact',255)->nullable(); $t->string('status',32); $t->timestamps();
 }); }
 public function down(): void { Schema::dropIfExists('account_erasure_requests'); }
};
