<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('clinic_chat_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clinic_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('users')->cascadeOnDelete();
            $table->string('sender', 12);
            $table->string('request_key', 100);
            $table->text('message');
            $table->timestamp('created_at');
            $table->unique(['clinic_id', 'customer_id', 'sender', 'request_key'], 'clinic_chat_unique_request');
            $table->index(['clinic_id', 'customer_id', 'id'], 'clinic_chat_thread');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_chat_messages');
    }
};
