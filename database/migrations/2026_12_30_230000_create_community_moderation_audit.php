<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('community_account_restrictions', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained('users')->restrictOnDelete();
            $table->boolean('suspended')->default(false);
            $table->unsignedInteger('version')->default(0);
            $table->foreignId('moderator_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason');
            $table->timestamps();
        });
        Schema::create('community_moderation_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('report_id')->nullable()->constrained('community_reports')->nullOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('subject_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('target_type', 30);
            $table->unsignedBigInteger('target_id');
            $table->string('action', 40);
            $table->text('reason');
            $table->json('details')->nullable();
            $table->timestamp('created_at');
            $table->index(['target_type', 'target_id', 'id'], 'community_moderation_target');
        });
    }

    public function down(): void
    {
        // Review history is retained. Code rollback must not erase moderation records.
        throw new RuntimeException('Moderation data rollback requires an approved retention/export procedure.');
    }
};
