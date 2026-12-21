<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('finance_refund_cases', function (Blueprint $table) {
            $table->uuid('provider_operation_id')->nullable()->unique();
            $table->string('provider_refund_id', 100)->nullable();
            $table->unique(['channel', 'provider_refund_id'], 'refund_cases_provider_id_unique');
        });
    }

    public function down(): void
    {
        throw new LogicException('Provider refund tracking cannot be removed safely.');
    }
};
