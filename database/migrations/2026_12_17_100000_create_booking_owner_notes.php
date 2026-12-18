<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('booking_owner_notes', function (Blueprint $table) {
            $table->foreignId('booking_id')->primary()->constrained('clinic_booking_requests')->cascadeOnDelete();
            $table->foreignId('owner_id')->constrained('users');
            $table->unsignedInteger('version');
            $table->text('note');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_owner_notes');
    }
};
