<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('clinic_booking_requests', function (Blueprint $table) {
            $table->timestamp('customer_archived_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('clinic_booking_requests', function (Blueprint $table) {
            $table->dropColumn('customer_archived_at');
        });
    }
};
