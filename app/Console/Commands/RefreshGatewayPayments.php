<?php
namespace App\Console\Commands;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{DB,Schema};
use App\Support\GatewayPayments;
use App\Http\Controllers\Api\V1\GatewayPaymentController;
final class RefreshGatewayPayments extends Command {
 protected $signature='payments:reconcile {--limit=50}';
 protected $description='Re-fetch pending provider payments; never creates a new checkout';
 public function handle():int {
  if(!GatewayPayments::enabled()||!Schema::hasTable('payment_gateway_sessions')){$this->line('Gateway disabled or schema missing');return 1;}
  $limit=min(200,max(1,(int)$this->option('limit')));$failures=0;
  $rows=DB::table('payment_gateway_sessions')->where('mode',GatewayPayments::mode())->whereNotNull('provider_id')
   ->whereIn('state',['pending','needs_review','checking'])->orderByRaw('COALESCE(checked_at, created_at) ASC')->limit($limit)->get();
  foreach($rows as $s){
   try{$state=app(GatewayPaymentController::class)->reconcile($s);$this->line($s->id.' '.$state);}
   catch(\Throwable $e){$failures++;$this->warn($s->id.' requires review');}
  }
  return $failures?1:0;
 }
}
