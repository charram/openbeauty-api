<?php
namespace App\Support;
use Illuminate\Support\Facades\{DB,Schema};
use Carbon\CarbonImmutable;

/** Captured provider funds and actual bank settlement are distinct records. */
final class GatewayLedger {
 public static function receipt(int $order):?object {
  return Schema::hasTable('finance_gateway_receipts')?DB::table('finance_gateway_receipts')->where('finance_order_id',$order)->first():null;
 }
 public static function captured(object $session,?string $capture=null):void {
  if($session->mode!=='live')return;
  DB::transaction(function()use($session,$capture){
   $hint=DB::table('finance_orders')->find($session->finance_order_id);abort_unless($hint,404);
   DB::table('clinics')->where('id',$hint->clinic_id)->lockForUpdate()->first();
   $b=DB::table('clinic_booking_requests')->where('id',$hint->booking_id)->lockForUpdate()->first();
   $o=DB::table('finance_orders')->where('id',$hint->id)->lockForUpdate()->first();
   $old=self::receipt((int)$o->id);$capture??=$session->provider_id;
   if($old){abort_unless($old->session_id===$session->id&&$old->capture_id===$capture,409,'duplicate_payment_requires_review');return;}
   abort_unless($b&&$b->status==='confirmed'&&(int)$o->user_id===(int)$session->user_id
    &&$o->payment_status==='pending'&&(int)$o->version===(int)$session->order_version
    &&(int)$o->amount_satang===(int)$session->amount_satang&&BookingFlow::acceptedForOrder((int)$b->id,(int)$o->id,json_decode($o->pricing_snapshot,true)),409,'captured_order_requires_review');
   abort_if(DB::table('finance_bank_receipts')->where('finance_order_id',$o->id)->exists(),409,'duplicate_receipt_requires_review');
   DB::table('finance_gateway_receipts')->insert(['finance_order_id'=>$o->id,'session_id'=>$session->id,'provider'=>$session->provider,
    'capture_id'=>$capture,'amount_satang'=>$o->amount_satang,'currency'=>'THB','status'=>'captured','captured_at'=>now()->utc(),'created_at'=>now()->utc(),'updated_at'=>now()->utc()]);
   DB::table('finance_orders')->where('id',$o->id)->update(['payment_status'=>'paid','version'=>(int)$o->version+1,'updated_at'=>now()->utc()]);
   BookingFlow::event($b,(int)$session->user_id,'gateway_payment_captured','gateway_paid_'.$session->id,['amount_satang'=>(int)$o->amount_satang,'provider'=>$session->provider]);
   BookingDocuments::prepare($b,'customer');
  },3);
 }
 public static function block(object $s,string $reason):void {
  if($s->mode!=='live')return;
  $r=self::receipt((int)$s->finance_order_id);if(!$r)return;
  DB::transaction(function()use($s,$reason){
   $o=DB::table('finance_orders')->where('id',$s->finance_order_id)->lockForUpdate()->first();
   if(!$o || $o->payment_status==='refunded')return;
   DB::table('finance_gateway_receipts')->where('finance_order_id',$o->id)->update(['status'=>'needs_review','updated_at'=>now()->utc()]);
   $b=DB::table('clinic_booking_requests')->find($o->booking_id);
   BookingFlow::event($b,(int)$s->user_id,'gateway_payment_review','gateway_review_'.$s->id,['reason'=>$reason]);
  });
 }
 public static function releaseFailed(object $s):void {
  DB::transaction(function()use($s){
   $hint=DB::table('finance_orders')->find($s->finance_order_id);
   DB::table('clinics')->where('id',$hint->clinic_id)->lockForUpdate()->first();
   DB::table('clinic_booking_requests')->where('id',$hint->booking_id)->lockForUpdate()->first();
   $o=DB::table('finance_orders')->where('id',$hint->id)->lockForUpdate()->first();
   abort_if(self::receipt((int)$o->id)!==null,409,'receipt_requires_review');
   if($s->mode==='sandbox'){DB::table('payment_gateway_sessions')->where('id',$s->id)->update(['active_order_id'=>null]);return;}
   if($o->payment_status==='pending'&&(int)$o->version===(int)$s->order_version){
    DB::table('finance_orders')->where('id',$o->id)->update(['payment_status'=>'unpaid','version'=>(int)$o->version+1,'updated_at'=>now()->utc()]);
    DB::table('payment_gateway_sessions')->where('id',$s->id)->update(['active_order_id'=>null]);
   }
  });
 }
}
