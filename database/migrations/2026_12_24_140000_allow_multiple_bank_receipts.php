<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
 public function up(): void { Schema::table('finance_bank_receipts',function(Blueprint $t){$t->index('finance_order_id','finance_bank_receipts_order_idx');$t->dropUnique(['finance_order_id']);}); }
 public function down(): void { if(DB::table('finance_bank_receipts')->select('finance_order_id')->groupBy('finance_order_id')->havingRaw('COUNT(*) > 1')->exists()) throw new RuntimeException('Multiple receipts exist; rollback requires reconciliation'); Schema::table('finance_bank_receipts',function(Blueprint $t){$t->unique('finance_order_id');$t->dropIndex('finance_bank_receipts_order_idx');}); }
};
