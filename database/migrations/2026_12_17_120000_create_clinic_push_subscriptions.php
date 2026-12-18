<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('clinic_push_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('clinic_id')->constrained('clinics')->cascadeOnDelete();
            $table->foreignId('session_id')->constrained('personal_access_tokens')->cascadeOnDelete();
            $table->uuid('device_id');
            $table->string('token_hash', 64)->unique();
            $table->text('encrypted_token');
            $table->unsignedBigInteger('booking_cursor')->default(0);
            $table->unsignedBigInteger('finance_cursor')->default(0);
            $table->timestamp('last_checked_at')->nullable();
            $table->unsignedTinyInteger('failures')->default(0);
            $table->timestamps();
            $table->unique(['session_id', 'device_id']);
            $table->index(['last_checked_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_push_subscriptions');
    }
};
