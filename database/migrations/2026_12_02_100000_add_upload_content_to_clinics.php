<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void { Schema::table('clinics', function (Blueprint $table) {
  $table->jsonb('upload_content')->nullable();
  $table->unsignedInteger('content_version')->default(0);
 }); }
 public function down(): void { Schema::table('clinics', function (Blueprint $table) {
  $table->dropColumn(['upload_content', 'content_version']);
 }); }
};
