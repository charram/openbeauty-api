<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('clinic_payout_accounts',function(Blueprint $t){
            $t->id();$t->foreignId('clinic_id')->constrained('clinics')->restrictOnDelete();
            $t->unsignedInteger('version');$t->longText('encrypted_profile');$t->string('account_last4',4);
            $t->foreignId('updated_by')->constrained('users')->restrictOnDelete();$t->timestamp('created_at');
            $t->unique(['clinic_id','version']);
        });
    }
    public function down(): void {Schema::dropIfExists('clinic_payout_accounts');}
};
