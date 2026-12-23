<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        foreach (['reviews','clinic_booking_requests','booking_flow_events','booking_flow_reads'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException('Review Studio prerequisite table missing: '.$table);
        }
        foreach (['booking_id','media','moderation_hidden_at'] as $column) {
            if (!Schema::hasColumn('reviews',$column)) throw new RuntimeException('Run the existing review migration for reviews.'.$column.' before Review Studio.');
        }
        Schema::create('clinic_showcases', function (Blueprint $t) {
            $t->id(); $t->foreignId('clinic_id')->constrained()->cascadeOnDelete();
            $t->uuid('request_key'); $t->string('request_hash',64); $t->unique(['clinic_id','request_key']);
            $t->string('service_id',100); $t->string('title',180); $t->text('description');
            $t->string('category',100); $t->string('kind',30); $t->json('tags'); $t->json('media');
            $t->unsignedInteger('cover_index')->default(0); $t->boolean('consent')->default(false);
            $t->string('state',20)->default('draft'); $t->text('moderation_reason')->nullable();
            $t->unsignedInteger('version')->default(1); $t->foreignId('moderated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('published_at')->nullable(); $t->timestamps();
            $t->index(['state','id']); $t->index(['clinic_id','state']);
        });
        Schema::create('clinic_review_replies', function (Blueprint $t) {
            $t->id(); $t->foreignId('review_id')->unique()->constrained('reviews')->cascadeOnDelete();
            $t->foreignId('clinic_id')->constrained()->cascadeOnDelete();
            $t->foreignId('actor_id')->constrained('users'); $t->text('body');
            $t->unsignedInteger('version')->default(1); $t->timestamps();
        });
    }
    public function down(): void {
        Schema::dropIfExists('clinic_review_replies'); Schema::dropIfExists('clinic_showcases');
    }
};
