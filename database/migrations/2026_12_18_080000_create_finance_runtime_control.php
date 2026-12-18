<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('finance_runtime_control', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->boolean('gateway_checkout_paused')->default(false);
            $table->boolean('booking_fee_enabled')->nullable();
            $table->unsignedInteger('version')->default(0);
        });
        DB::table('finance_runtime_control')->insert(['id' => 1]);
    }

    public function down(): void
    {
        Schema::dropIfExists('finance_runtime_control');
    }
};
