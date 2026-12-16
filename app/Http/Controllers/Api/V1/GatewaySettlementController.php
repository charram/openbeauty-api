<?php
namespace App\Http\Controllers\Api\V1;
use App\Http\Controllers\Controller;
use App\Support\{BookingFlow,GatewayLedger,FixedBookingFee};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Schema};
use Carbon\CarbonImmutable;

final class GatewaySettlementController extends Controller {
 private function json(array $d){return response()->json(['success'=>true,'data'=>$d])->header('Cache-Control','no-store, private');}
 public function show(Request $r,int $order){
  BookingFlow::user($r,'owner');
  $receipt=GatewayLedger::receipt($order);
  $s=Schema::hasTable('payment_gateway_sessions')?DB::table('payment_gateway_sessions')->where('finance_order_id',$order)->orderByDesc('created_at')->first():null;
  return $this->json(['receipt'=>$receipt?(array)$receipt:null,'session'=>$s?['id'=>$s->id,'mode'=>$s->mode,'provider'=>$s->provider,'state'=>$s->state]:null]);
 }
 public function refresh(Request $r,int $order){
  abort_unless(Schema::hasTable('payment_gateway_sessions'),503,'gateway_schema_required');
  BookingFlow::user($r,'owner');abort_unless($r->all()===[],422);
  $s=DB::table('payment_gateway_sessions')->where('active_order_id',$order)->first();abort_unless($s,404);
  app(GatewayPaymentController::class)->reconcile($s);return $this->show($r,$order);
 }
 public function settle(Request $r,int $order){
  abort_unless(Schema::hasTable('finance_gateway_receipts'),503,'gateway_schema_required');
  $u=BookingFlow::user($r,'owner');
  abort_unless(array_diff(array_keys($r->all()),['bank_credit','platform_topup','bank_reference','credited_at','note','confirmed_available_funds'])===[],422);
  $d=$r->validate(['bank_credit'=>['required','string'],'platform_topup'=>['required','string'],
   'bank_reference'=>['required','string','min:5','max:100'],'credited_at'=>['required','date'],
   'note'=>['required','string','min:5','max:2000'],'confirmed_available_funds'=>['required','accepted']]);
  $credit=BookingFlow::satang($d['bank_credit'],'bank_credit');$topup=BookingFlow::satang($d['platform_topup'],'platform_topup');
  abort_unless(preg_match('/(?:Z|[+\\-][0-9]{2}:[0-9]{2})\\z/',$d['credited_at']),422,'timezone_required');
  $at=CarbonImmutable::parse($d['credited_at']);abort_if($at->isFuture(),422,'future_bank_credit');
  $s=DB::table('payment_gateway_sessions')->where('active_order_id',$order)->first();abort_unless($s&&$s->mode==='live',409,'live_receipt_required');
  app(GatewayPaymentController::class)->reconcile($s);
  DB::transaction(function()use($r,$u,$order,$credit,$topup,$at,$d){
   $hint=DB::table('finance_orders')->find($order);abort_unless($hint,404);
   DB::table('clinics')->where('id',$hint->clinic_id)->lockForUpdate()->first();
   $b=DB::table('clinic_booking_requests')->where('id',$hint->booking_id)->lockForUpdate()->first();
   $o=DB::table('finance_orders')->where('id',$order)->lockForUpdate()->first();BookingFlow::user($r,'owner');
   $rec=DB::table('finance_gateway_receipts')->where('finance_order_id',$order)->lockForUpdate()->first();
   abort_unless($rec&&$rec->status==='captured'&&$o->payment_status==='paid',409,'verified_capture_required');
   abort_if($rec->settled_at!==null,409,'settlement_already_recorded');
   abort_unless($credit>0&&$credit<=(int)$rec->amount_satang&&$at->gte(CarbonImmutable::parse($rec->captured_at,'UTC')),422,'invalid_bank_credit');
   $fee=FixedBookingFee::fromSnapshot(json_decode($o->pricing_snapshot,true));
   $payable=$fee['net_satang']??$o->clinic_payable_satang;
   abort_unless(is_int($payable)||ctype_digit((string)$payable),409,'clinic_payable_not_configured');
   abort_unless($credit+$topup>=(int)$payable,422,'insufficient_funds_for_clinic');
   DB::table('finance_gateway_receipts')->where('id',$rec->id)->update(['settled_at'=>$at->utc(),'bank_credit_satang'=>$credit,
    'platform_topup_satang'=>$topup,'bank_reference'=>$d['bank_reference'],'settled_by'=>$u->id,'settlement_note'=>$d['note'],'updated_at'=>now()->utc()]);
   BookingFlow::event($b,(int)$u->id,'gateway_funds_available','gateway_settled_'.$rec->id,
    ['amount_satang'=>(int)$rec->amount_satang,'bank_credit_satang'=>$credit,'platform_topup_satang'=>$topup]);
  },3);
  return $this->show($r,$order);
 }
 public function recover(Request $r,int $order){
  BookingFlow::user($r,'owner');abort_unless(Schema::hasTable('payment_gateway_sessions'),503,'gateway_schema_required');
  abort_unless(array_diff(array_keys($r->all()),['provider_id'])===[],422);
  $d=$r->validate(['provider_id'=>['required','string','regex:/\A[A-Za-z0-9_-]{5,100}\z/D']]);
  $s=DB::table('payment_gateway_sessions')->where('active_order_id',$order)->first();
  abort_unless($s&&$s->mode===\App\Support\GatewayPayments::mode()&&$s->provider_id===null&&$s->state==='processing',409,'recovery_not_needed');
  $candidate=clone $s;$candidate->provider_id=$d['provider_id'];
  if($s->provider==='omise'){
   abort_unless(str_starts_with($candidate->provider_id,'chrg_'),422);
   $data=\App\Support\GatewayPayments::omise('charges/'.rawurlencode($candidate->provider_id));
   \App\Support\GatewayPayments::validateOmise($data,$candidate);
  }else{
   $data=\App\Support\GatewayPayments::paypal('v2/checkout/orders/'.rawurlencode($candidate->provider_id));
   \App\Support\GatewayPayments::validatePaypal($data,$candidate);
  }
  abort_unless(DB::table('payment_gateway_sessions')->where('id',$s->id)->whereNull('provider_id')
    ->update(['provider_id'=>$candidate->provider_id,'state'=>'pending'])===1,409,'session_changed');
  app(GatewayPaymentController::class)->reconcile($candidate);
  return $this->show($r,$order);
 }

}
