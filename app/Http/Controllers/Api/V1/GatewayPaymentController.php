<?php
namespace App\Http\Controllers\Api\V1;
use App\Http\Controllers\Controller;
use App\Support\{BookingFlow,FinanceWorkspace,GatewayPayments,GatewayLedger};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Schema,Crypt};
use Illuminate\Support\Str;
use Carbon\CarbonImmutable;

final class GatewayPaymentController extends Controller {
 private function ready():void {
  abort_unless(GatewayPayments::enabled()&&Schema::hasTable('payment_gateway_sessions'),503,'payment_gateway_not_enabled');
 }
 private function json(array $data){return response()->json(['success'=>true,'data'=>$data])->header('Cache-Control','no-store, private');}
 private function publicUrl(object $s,string $token,string $action=''):string {
  $base=rtrim((string)config('payment_gateway.public_url'),'/');
  abort_unless(parse_url($base,PHP_URL_SCHEME)==='https',503,'https_gateway_base_url_required');
  return $base.'/api/v1/gateway-checkout/'.$s->id.$action.'?access='.rawurlencode($token);
 }
 private function session(Request $r,string $id,bool $public=false):object {
  $this->ready();$s=DB::table('payment_gateway_sessions')->find($id);abort_unless($s,404);abort_unless($s->mode===GatewayPayments::mode(),409,'gateway_mode_changed');
  if($public){
   abort_unless(is_string($r->input('access'))&&hash_equals($s->token_hash,hash('sha256',$r->input('access'))),404);
   abort_if(CarbonImmutable::parse($s->expires_at,'UTC')->isPast(),410,'checkout_link_expired');
  }else{
   $u=BookingFlow::user($r,'customer');abort_unless((int)$s->user_id===(int)$u->id,404);
  }
  return $s;
 }
 private function orderReady(int $id,int $user):object {
  $hint=DB::table('finance_orders')->find($id);abort_unless($hint,404);
  DB::table('clinics')->where('id',$hint->clinic_id)->lockForUpdate()->first();
  $b=DB::table('clinic_booking_requests')->where('id',$hint->booking_id)->lockForUpdate()->first();
  $o=DB::table('finance_orders')->where('id',$id)->lockForUpdate()->first();
  abort_unless($o&&$b&&(int)$o->user_id===$user&&(int)$b->user_id===$user&&(int)$b->clinic_id===(int)$o->clinic_id,404);
  abort_unless($b->status==='confirmed'&&in_array($o->payment_status,['unpaid','pending'],true)
   &&BookingFlow::acceptedForOrder((int)$b->id,(int)$o->id,json_decode($o->pricing_snapshot,true)),409,'booking_not_payable');
  abort_if(Schema::hasTable('finance_transfer_evidence')&&DB::table('finance_transfer_evidence')->where('finance_order_id',$id)->exists(),409,'manual_payment_evidence_exists');
  abort_unless((int)$o->amount_satang>0&&$o->currency==='THB',409,'invalid_order_amount');
  return $o;
 }
 public function options(Request $r){
  BookingFlow::user($r,'customer');
  $active=null;
  if(Schema::hasTable('payment_gateway_sessions')&&$r->query('booking')){
   $u=BookingFlow::user($r,'customer');
   $active=DB::table('payment_gateway_sessions as s')->join('finance_orders as f','f.id','=','s.finance_order_id')
     ->where('s.user_id',$u->id)->where('f.booking_id',$r->query('booking'))->whereNotNull('s.active_order_id')
     ->where('s.mode',GatewayPayments::mode())->select('s.id','s.state','s.provider')->first();
  }
  $mayStart = !\App\Support\FinanceRuntimeControl::checkoutPaused();
  return $this->json(['current_session'=>$active,'mode'=>GatewayPayments::mode(),'enabled'=>GatewayPayments::enabled()&&Schema::hasTable('payment_gateway_sessions'),
    'omise'=>$mayStart&&GatewayPayments::ready('omise'),
    'paypal'=>$mayStart&&GatewayPayments::ready('paypal'),
    'real_payment_enabled'=>$mayStart&&GatewayPayments::enabled()&&Schema::hasTable('payment_gateway_sessions')&&GatewayPayments::mode()==='live'&&(GatewayPayments::ready('omise')||GatewayPayments::ready('paypal')),'real_payout_enabled'=>false]);
 }
 public function create(Request $r,int $booking){
  $this->ready();$u=BookingFlow::user($r,'customer');
  abort_unless(array_diff(array_keys($r->all()),['provider','language','saved_card_id'])===[],422,'unsupported_fields');
  $d=$r->validate(['provider'=>['required','in:omise,paypal'],'language'=>['nullable','in:th,en,ja,zh,ar,fr,zh_TW'],'saved_card_id'=>['nullable','uuid']]);
  abort_unless(GatewayPayments::ready($d['provider']),503,'provider_credentials_required');
  if(GatewayPayments::mode()==='live')abort_unless(\App\Support\BookingDocuments::issuer()!==null,409,'company_receipt_profile_required');
  $s=DB::transaction(function()use($booking,$u,$d){
   $id=DB::table('finance_orders')->where('booking_id',$booking)->value('id');abort_unless($id,404);
   $o=$this->orderReady((int)$id,(int)$u->id);
   $saved=$d['saved_card_id']??null;
   if($saved!==null){
    abort_unless($d['provider']==='omise'&&Schema::hasColumn('payment_gateway_sessions','saved_card_id'),422,'saved_card_not_supported');
    $card=\App\Support\CustomerSavedCards::owned($saved,(int)$u->id);
    $card=DB::table('customer_saved_cards')->where('id',$card->id)->lockForUpdate()->first();
    \App\Support\CustomerSavedCards::usable($card);
   }
   $s=DB::table('payment_gateway_sessions')->where('active_order_id',$id)->first();
   if($s){
    abort_unless($s->mode===GatewayPayments::mode()&&$s->provider===$d['provider']&&($s->saved_card_id??null)===$saved&&(int)$s->order_version===(int)$o->version
       &&!CarbonImmutable::parse($s->expires_at,'UTC')->isPast(),409,'existing_checkout_session_requires_review');
    return $s;
   }
   abort_if(\App\Support\FinanceRuntimeControl::checkoutPaused(),503,'gateway_checkout_paused');
   abort_unless($o->payment_status==='unpaid',409,'payment_already_in_progress');
   if(GatewayPayments::mode()==='live'){
    DB::table('finance_orders')->where('id',$o->id)->update(['payment_status'=>'pending','version'=>(int)$o->version+1,'updated_at'=>now()->utc()]);
    $o=DB::table('finance_orders')->find($o->id);
   }
   $id=(string)Str::uuid();$token=bin2hex(random_bytes(32));
   DB::table('payment_gateway_sessions')->insert(['id'=>$id,'finance_order_id'=>$o->id,'active_order_id'=>$o->id,'mode'=>GatewayPayments::mode(),'user_id'=>$u->id,'order_version'=>$o->version,
    'provider'=>$d['provider'],'language'=>$d['language']??'en','amount_satang'=>$o->amount_satang,'token_hash'=>hash('sha256',$token),'encrypted_token'=>Crypt::encryptString($token),
    'state'=>'created','expires_at'=>now()->utc()->addMinutes(15),'created_at'=>now()->utc(),'updated_at'=>now()->utc()]);
   if($saved!==null)DB::table('payment_gateway_sessions')->where('id',$id)->update(['saved_card_id'=>$saved]);
   return DB::table('payment_gateway_sessions')->find($id);
  });
  return $this->json(['mode'=>GatewayPayments::mode(),'session_id'=>$s->id,'checkout_url'=>$this->publicUrl($s,Crypt::decryptString($s->encrypted_token)),
   'amount_satang'=>(int)$s->amount_satang,'order_changed'=>GatewayPayments::mode()==='live']);
 }
 public function page(Request $r,string $id){
  $s=$this->session($r,$id,true);
  $selected=$r->query('method','credit_card');
  abort_unless(is_string($selected)&&in_array($selected,['credit_card','promptpay','mobile_banking_kbank','mobile_banking_bbl','mobile_banking_scb','mobile_banking_ktb','mobile_banking_bay','paypal'],true),422,'unsupported_payment_method');
  $view=['selectedMethod'=>$selected,'s'=>$s,'action'=>$this->publicUrl($s,$r->input('access'),'/start'),
    'publicKey'=>$s->provider==='omise'?config('payment_gateway.omise_public'):'',
    'savedCard'=>($s->saved_card_id??null)!==null?\App\Support\CustomerSavedCards::publicCard(\App\Support\CustomerSavedCards::owned($s->saved_card_id,(int)$s->user_id)):null,
    'amount'=>BookingFlow::baht((int)$s->amount_satang)];
  return response()->view('gateway-checkout',$view)->header('Cache-Control','no-store, private')
   ->header('Referrer-Policy','no-referrer')->header('X-Frame-Options','DENY')->header('X-Robots-Tag','noindex, nofollow');
 }
 public function start(Request $r,string $id){
  $s=$this->session($r,$id,true);abort_unless(GatewayPayments::ready($s->provider),503,'provider_not_configured');
  abort_unless(array_diff(array_keys($r->all()),['access','omiseToken','omiseSource','confirmed_saved_card'])===[],422,'unsupported_fields');
  $return=$this->publicUrl($s,$r->input('access'));
  $nonce=$r->input('omiseToken')?:$r->input('omiseSource');
  $savedCard=null;
  if(($s->saved_card_id??null)!==null){
   abort_unless($s->provider==='omise'&&in_array($r->input('confirmed_saved_card'),['yes','1',1,true],true),422,'confirm_saved_card_required');
   abort_unless($nonce===null||$nonce==='',422,'saved_card_token_override_forbidden');
   $savedCard=\App\Support\CustomerSavedCards::owned($s->saved_card_id,(int)$s->user_id);
   \App\Support\CustomerSavedCards::verifyForPayment($savedCard);
  }
  if($s->provider==='omise'&&$savedCard===null)abort_unless(is_string($nonce)&&strlen($nonce)<=100&&preg_match('/\A(?:tokn|src)_(?:test_)?[a-z0-9]+\z/D',$nonce),422,'provider_token_required');
  DB::transaction(function()use($s,$savedCard){
   $o=$this->orderReady((int)$s->finance_order_id,(int)$s->user_id);
   if($savedCard!==null){$locked=DB::table('customer_saved_cards')->where('id',$savedCard->id)->lockForUpdate()->first();\App\Support\CustomerSavedCards::usable($locked);}
   abort_unless((int)$o->version===(int)$s->order_version&&(int)$o->amount_satang===(int)$s->amount_satang,409,'order_changed');
   abort_unless(DB::table('payment_gateway_sessions')->where('id',$s->id)->where('state','created')
      ->update(['state'=>'processing','updated_at'=>now()->utc()])===1,409,'checkout_already_started_do_not_pay_again');
  });
  // No automatic retries of remote creation after a timeout.
  try{
  if($s->provider==='omise'){
   $data=['amount'=>(int)$s->amount_satang,'currency'=>'THB','return_uri'=>$return,'ref_id'=>$s->id,
    'metadata'=>['checkout_session'=>$s->id],'description'=>'Open Beauty '.strtoupper($s->mode).' '.$s->id];
   if($savedCard!==null){$data['customer']=$savedCard->provider_customer_id;$data['card']=$savedCard->provider_card_id;}
   else $data[str_starts_with($nonce,'tokn_')?'card':'source']=$nonce;
   if($savedCard===null&&str_starts_with($nonce,'src_')){
    $source=GatewayPayments::omise('sources/'.rawurlencode($nonce));
    abort_unless(($source['livemode']??null)===($s->mode==='live')&&($source['amount']??null)===(int)$s->amount_satang
      &&strtoupper($source['currency']??'')==='THB'&&in_array($source['type']??'',[
       'promptpay','mobile_banking_kbank','mobile_banking_bbl','mobile_banking_scb','mobile_banking_ktb','mobile_banking_bay'],true),409,'source_mismatch');
   }
   $p=GatewayPayments::omise('charges',$data);
   abort_unless(($p['livemode']??null)===($s->mode==='live')&&is_string($p['id']??null),502,'provider_mode_mismatch');
   $qr=$p['source']['scannable_code']['image']['download_uri']??null;
   if($qr!==null)$qr=GatewayPayments::url($qr,'omise');
   DB::table('payment_gateway_sessions')->where('id',$id)->update(['provider_id'=>$p['id'],'state'=>'pending','qr_url'=>$qr]);
   if(!empty($p['authorize_uri']))return redirect()->away(GatewayPayments::url($p['authorize_uri'],'omise'))->header('Referrer-Policy','no-referrer');
   return redirect($return);
  }
  $p=GatewayPayments::paypal('v2/checkout/orders',[
   'intent'=>'CAPTURE',
   'purchase_units'=>[['reference_id'=>$s->id,'custom_id'=>$s->id,'invoice_id'=>'OB-'.$s->id,
     'payee'=>['merchant_id'=>config('payment_gateway.paypal_merchant')],
     'amount'=>['currency_code'=>'THB','value'=>BookingFlow::baht((int)$s->amount_satang)]]],
   'payment_source'=>['paypal'=>['experience_context'=>['return_url'=>$return,'cancel_url'=>$return,'user_action'=>'PAY_NOW','shipping_preference'=>'NO_SHIPPING']]],
  ],$s->id.'-create');
  abort_unless(is_string($p['id']??null),502,'provider_id_missing');
  DB::table('payment_gateway_sessions')->where('id',$id)->update(['provider_id'=>$p['id'],'state'=>'pending']);
  foreach($p['links']??[] as $link)if(in_array($link['rel']??'',['payer-action','approve'],true))
    return redirect()->away(GatewayPayments::url($link['href'],'paypal'))->header('Referrer-Policy','no-referrer');
  abort(502,'provider_approval_url_missing');
  }catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){
   if($e->getStatusCode()===422&&$e->getMessage()==='provider_rejected_request'){
    DB::table('payment_gateway_sessions')->where('id',$id)->update(['state'=>'failed']);
    GatewayLedger::releaseFailed($s);
   }
   throw $e;
  }
 }
 public function check(Request $r,string $id){
  $s=$this->session($r,$id);
  abort_unless($r->all()===[],422,'unsupported_fields');
  $state=$this->reconcile($s);
  return $this->json(['mode'=>$s->mode,'session_id'=>$id,'status'=>$state,'amount_satang'=>(int)$s->amount_satang,
    'order_changed'=>$s->mode==='live','clinic_payout_authorized'=>false]);
 }
 public function reconcile(object $s):string {
  abort_unless($s->mode===GatewayPayments::mode(),409,'gateway_mode_changed');
  $id=$s->id;
  abort_unless($s->provider_id!==null,409,'remote_result_unknown_or_not_started');
  abort_unless(DB::table('payment_gateway_sessions')->where('id',$id)->where(function($q){$q->where('state','!=','checking')->orWhere('updated_at','<',now()->utc()->subMinutes(5));})
     ->update(['state'=>'checking','updated_at'=>now()->utc()])===1,409,'check_in_progress');
  try{
   if($s->provider==='omise'){
    $p=GatewayPayments::omise('charges/'.rawurlencode($s->provider_id));
    $state=GatewayPayments::validateOmise($p,$s);$capture=null;
   }else{
    $p=GatewayPayments::paypal('v2/checkout/orders/'.rawurlencode($s->provider_id));
    GatewayPayments::validatePaypal($p,$s); // Always check merchant, amount and identity before capture.
    if(($p['status']??'')==='APPROVED'){
     DB::transaction(function()use($s){
      $o=$this->orderReady((int)$s->finance_order_id,(int)$s->user_id);
      abort_unless((int)$o->version===(int)$s->order_version,409,'order_changed');
     });
     GatewayPayments::paypal('v2/checkout/orders/'.rawurlencode($s->provider_id).'/capture',[],$s->id.'-capture');
     $p=GatewayPayments::paypal('v2/checkout/orders/'.rawurlencode($s->provider_id));
    }
    [$state,$capture]=GatewayPayments::validatePaypal($p,$s);
   }
   if($state==='paid')GatewayLedger::captured($s,$capture);
   if($state==='needs_review')GatewayLedger::block($s,'provider_reversal_or_hold');
   if($state==='failed')GatewayLedger::releaseFailed($s);
   DB::table('payment_gateway_sessions')->where('id',$id)->update(['state'=>$state,'capture_id'=>$capture,'checked_at'=>now()->utc()]);
  }catch(\Throwable $e){$mismatch=$e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface&&$e->getStatusCode()===409;
   if($mismatch)GatewayLedger::block($s,'provider_verification_failed');
   DB::table('payment_gateway_sessions')->where('id',$id)->update(['state'=>$mismatch?'needs_review':'pending','checked_at'=>now()->utc()]);throw $e;}
  return $state;
 }
 public function cancel(Request $r,string $id){
  $s=$this->session($r,$id);abort_unless($r->all()===[],422);
  DB::transaction(function()use($s){
   $o=DB::table('finance_orders')->where('id',$s->finance_order_id)->lockForUpdate()->first();
   $session=DB::table('payment_gateway_sessions')->where('id',$s->id)->lockForUpdate()->first();
   abort_unless($session->state==='created'&&$session->provider_id===null,409,'provider_payment_requires_review');
   DB::table('payment_gateway_sessions')->where('id',$s->id)->update(['state'=>'cancelled','active_order_id'=>null]);
   if($s->mode==='live'&&$o->payment_status==='pending'&&(int)$o->version===(int)$s->order_version)
    DB::table('finance_orders')->where('id',$o->id)->update(['payment_status'=>'unpaid','version'=>(int)$o->version+1,'updated_at'=>now()->utc()]);
  });
  return $this->json(['status'=>'cancelled','mode'=>$s->mode]);
 }
 public function webhook(Request $r,string $provider){
  $this->ready();abort_unless(GatewayPayments::ready($provider),503);
  if($provider==='omise'){
   $id=$r->input('id');abort_unless(is_string($id)&&preg_match('/\Aevnt_(?:test_)?[a-z0-9]+\z/D',$id),422);
   // Treat body as a notification only. Re-fetch the canonical event with merchant credentials.
   $event=GatewayPayments::omise('events/'.rawurlencode($id));
   abort_unless(($event['id']??null)===$id&&($event['livemode']??null)===(GatewayPayments::mode()==='live'),403);
   $charge=$event['data']['object']??null;
   $chargeId=is_array($charge)?($charge['id']??null):($event['data']['charge']??$event['data']['id']??null);
   if(!is_string($chargeId)||!str_starts_with($chargeId,'chrg_'))return response()->json(['received'=>true]);
   $s=DB::table('payment_gateway_sessions')->where('mode',GatewayPayments::mode())->where('provider','omise')->where('provider_id',$chargeId)->first();
  }else{
   abort_unless(is_string(config('payment_gateway.paypal_webhook_id'))&&config('payment_gateway.paypal_webhook_id')!=='',503,'webhook_id_required');
   $valid=GatewayPayments::paypal('v1/notifications/verify-webhook-signature',[
    'auth_algo'=>$r->header('paypal-auth-algo'),'cert_url'=>$r->header('paypal-cert-url'),
    'transmission_id'=>$r->header('paypal-transmission-id'),'transmission_sig'=>$r->header('paypal-transmission-sig'),
    'transmission_time'=>$r->header('paypal-transmission-time'),'webhook_id'=>config('payment_gateway.paypal_webhook_id'),
    'webhook_event'=>$r->json()->all(),
   ]);
   abort_unless(($valid['verification_status']??null)==='SUCCESS',403);
   $resource=$r->input('resource',[]);
   $order=$resource['supplementary_data']['related_ids']['order_id']??null;
   if(($r->input('event_type'))==='CHECKOUT.ORDER.APPROVED')$order=$resource['id']??null;
   $s=is_string($order)?DB::table('payment_gateway_sessions')->where('mode',GatewayPayments::mode())->where('provider','paypal')->where('provider_id',$order)->first():null;
   if(!$s){
    $capture=$resource['supplementary_data']['related_ids']['capture_id']??$resource['disputed_transactions'][0]['seller_transaction_id']??null;
    if(is_string($capture)){
     $receipt=DB::table('finance_gateway_receipts')->where('provider','paypal')->where('capture_id',$capture)->first();
     if($receipt)$s=DB::table('payment_gateway_sessions')->where('id',$receipt->session_id)->where('mode',GatewayPayments::mode())->first();
    }
   }
   // Verified adverse events block payouts even if the original order still says COMPLETED.
   if($s&&in_array($r->input('event_type'),['PAYMENT.CAPTURE.REFUNDED','PAYMENT.CAPTURE.REVERSED','PAYMENT.CAPTURE.DENIED','CUSTOMER.DISPUTE.CREATED','CUSTOMER.DISPUTE.UPDATED','CUSTOMER.DISPUTE.RESOLVED'],true)){
    GatewayLedger::block($s,'verified_paypal_adverse_event');
    DB::table('payment_gateway_sessions')->where('id',$s->id)->update(['state'=>'needs_review','checked_at'=>now()->utc()]);
    return response()->json(['received'=>true]);
   }
  }
  if($s)$this->reconcile($s);
  return response()->json(['received'=>true]);
 }

}
