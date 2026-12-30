<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_accounts', function (Blueprint $table): void {
            // Historical phone links may have been created by phone-number
            // matching alone. Never manufacture proof while backfilling.
            $table->timestamp('identity_verified_at')->nullable();
            $table->string('identity_verification_method', 32)->nullable();
        });
        Schema::table('account_erasure_requests', function (Blueprint $table): void {
            $table->string('channel', 16)->default('app');
            $table->timestamp('identity_verified_at')->nullable();
            $table->string('identity_method', 32)->nullable();
            $table->string('identity_fingerprint', 64)->nullable();
            // Review evidence survives removal of a target customer; it is not
            // a cascading dependency on either the target or the reviewer.
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('approved_at')->nullable();
        });

        Schema::create('account_erasure_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('request_id')->constrained('account_erasure_requests')->restrictOnDelete();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('action', 48);
            $table->json('details')->nullable();
            $table->timestamp('created_at');
            $table->index(['request_id', 'id']);
        });

        Schema::create('account_erasure_jobs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('request_id')->unique()->constrained('account_erasure_requests')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 32);
            $table->string('execution_token', 64)->nullable();
            // Provider identifiers and owned media paths must be encrypted by
            // the service before they enter payload. Receipts contain hashes.
            $table->json('payload')->nullable();
            $table->json('receipts')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        // A schema rollback must never silently erase consent, review, or
        // external-effect evidence from a partially completed erasure.
        if (\Illuminate\Support\Facades\DB::table('social_accounts')->whereNotNull('identity_verified_at')->exists()
            || \Illuminate\Support\Facades\DB::table('account_erasure_jobs')->exists()
            || \Illuminate\Support\Facades\DB::table('account_erasure_events')->exists()) {
            throw new RuntimeException('Account erasure evidence exists. Keep the additive schema and roll back application code only.');
        }
        Schema::dropIfExists('account_erasure_jobs');
        Schema::dropIfExists('account_erasure_events');
        Schema::table('account_erasure_requests', function (Blueprint $table): void {
            $table->dropColumn(['channel', 'identity_verified_at', 'identity_method', 'identity_fingerprint',
                'reviewed_by', 'reviewed_at', 'approved_at']);
        });
        Schema::table('social_accounts', function (Blueprint $table): void {
            $table->dropColumn(['identity_verified_at', 'identity_verification_method']);
        });
    }
};
