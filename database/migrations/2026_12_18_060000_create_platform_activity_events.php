<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('platform_activity_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('actor_id');
            $table->unsignedBigInteger('record_id');
            $table->string('action', 100);
            $table->timestamp('created_at');
        });
        Schema::create('platform_booking_control', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->boolean('paused')->default(false);
            $table->unsignedInteger('version')->default(0);
        });
        DB::table('platform_booking_control')->insert(['id' => 1, 'paused' => false, 'version' => 0]);
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_booking_control');
        Schema::dropIfExists('platform_activity_events');
    }
};
