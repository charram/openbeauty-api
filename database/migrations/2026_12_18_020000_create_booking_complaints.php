<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('booking_complaints', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_id')->unique()->constrained('clinic_booking_requests')->cascadeOnDelete();
            $table->text('message');
            $table->string('status', 24)->default('open');
            $table->text('response')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('version')->default(0);
            $table->timestamps();
            $table->index(['status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_complaints');
    }
};
