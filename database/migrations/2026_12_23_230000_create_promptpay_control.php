<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up(): void {
        Schema::create('promptpay_control',function(Blueprint $t){$t->unsignedInteger('id')->primary();$t->boolean('enabled')->default(false);$t->unsignedInteger('version')->default(0);});
        DB::table('promptpay_control')->insert(['id'=>1,'enabled'=>false,'version'=>0]);
    }
    public function down(): void { Schema::dropIfExists('promptpay_control'); }
};
