<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('community_terms_acceptances', function (Blueprint $t) {
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('version', 40); $t->timestamp('accepted_at');
            $t->primary(['user_id','version']);
        });
        Schema::create('community_review_blocks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('blocked_user_id')->constrained('users')->cascadeOnDelete();
            $t->foreignId('source_review_id')->nullable()->constrained('reviews')->nullOnDelete();
            $t->timestamp('created_at');
            $t->unique(['user_id','blocked_user_id']);
        });
        Schema::create('community_chat_blocks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('clinic_id')->constrained()->cascadeOnDelete();
            $t->foreignId('customer_id')->constrained('users')->cascadeOnDelete();
            $t->string('blocked_by', 12);
            $t->timestamp('created_at');
            $t->unique(['clinic_id','customer_id','blocked_by'], 'community_chat_block_unique');
        });
        Schema::create('community_reports', function (Blueprint $t) {
            $t->id();
            $t->foreignId('reporter_id')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('clinic_id')->nullable()->constrained()->nullOnDelete();
            $t->string('target_type', 20); $t->unsignedBigInteger('target_id');
            $t->unsignedInteger('target_version')->nullable();
            $t->string('reason', 40); $t->text('details')->nullable();
            $t->string('status', 20)->default('pending');
            $t->foreignId('moderator_id')->nullable()->constrained('users')->nullOnDelete();
            $t->text('resolution')->nullable(); $t->timestamp('resolved_at')->nullable();
            $t->timestamps();
            $t->unique(['reporter_id','target_type','target_id'], 'community_report_once');
            $t->index(['status','id']);
        });
        Schema::table('reviews', function (Blueprint $t) {
            $t->timestamp('community_media_consent_at')->nullable();
        });
        Schema::table('clinic_showcases', function (Blueprint $t) {
            $t->timestamp('community_consent_at')->nullable();
            $t->foreignId('community_consent_by')->nullable()->constrained('users')->nullOnDelete();
        });
        Schema::table('clinic_chat_messages', function (Blueprint $t) {
            $t->timestamp('moderation_hidden_at')->nullable();
        });
        Schema::table('clinic_review_replies', function (Blueprint $t) {
            $t->timestamp('moderation_hidden_at')->nullable();
        });
    }
    public function down(): void
    {
        Schema::table('clinic_review_replies', fn(Blueprint $t) => $t->dropColumn('moderation_hidden_at'));
        Schema::table('clinic_chat_messages', fn(Blueprint $t) => $t->dropColumn('moderation_hidden_at'));
        Schema::table('clinic_showcases', function (Blueprint $t) {
            $t->dropConstrainedForeignId('community_consent_by'); $t->dropColumn('community_consent_at');
        });
        Schema::table('reviews', fn(Blueprint $t) => $t->dropColumn('community_media_consent_at'));
        Schema::dropIfExists('community_reports');
        Schema::dropIfExists('community_chat_blocks');
        Schema::dropIfExists('community_review_blocks');
        Schema::dropIfExists('community_terms_acceptances');
    }
};
