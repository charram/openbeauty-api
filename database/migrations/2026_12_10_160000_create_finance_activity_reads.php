<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('finance_activity_reads',function(Blueprint $t){
            $t->id();
            $t->foreignId('event_id')->constrained('finance_order_events')->restrictOnDelete();
            $t->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $t->timestamp('read_at');
            $t->unique(['event_id','user_id']);
        });
    }
    public function down(): void {Schema::dropIfExists('finance_activity_reads');}
};
