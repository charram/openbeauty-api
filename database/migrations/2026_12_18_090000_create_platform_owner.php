<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('platform_owner', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('email');
            $table->unsignedInteger('version')->default(0);
        });
        // Preserve the previously configured owner wherever the existing account is present.
        $owner = DB::table('users')->where('id', \App\Support\SuperAdminAccess::USER_ID)
            ->whereRaw('lower(email) = ?', [\App\Support\SuperAdminAccess::EMAIL])
            ->where('role', 'super_admin')->first(['id', 'email']);
        if ($owner) {
            DB::table('platform_owner')->insert(['id' => 1, 'user_id' => $owner->id,
                'email' => strtolower($owner->email), 'version' => 0]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_owner');
    }
};
