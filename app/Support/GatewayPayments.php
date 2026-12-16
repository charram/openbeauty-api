<?php
namespace App\Support;
use Illuminate\Support\Facades\Http;
final class GatewayPayments {
 public static function mode():string { $m=config('payment_gateway.mode');abort_unless(in_array($m,['sandbox','live'],true),503,'invalid_payment_mode');return $m;}
 public static function enabled():bool {return config('payment_gateway.enabled')===true;}
 public static function ready(string $p):bool {
  if(!self::enabled())return false;
  if($p==='omise')return str_starts_with((string)config('payment_gateway.omise_public'),self::mode()==='live'?'pkey_live_':'pkey_test_')
    &&str_starts_with((string)config('payment_gateway.omise_secret'),self::mode()==='live'?'skey_live_':'skey_test_');
  return $p==='paypal'&&config('payment_gateway.paypal_client')&&config('payment_gateway.paypal_secret')&&config('payment_gateway.paypal_merchant');
 }
 private static function response($r):array {if(in_array($r->status(),[400,401,403,404,422],true))abort(422,'provider_rejected_request');abort_unless($r->successful()&&is_array($r->json()),502,'provider_unavailable');return $r->json();}
 public static function omise(string $path,?array $body=null):array {
  abort_unless(self::ready('omise'),503,'omise_credentials_required');
  $h=Http::timeout(30)->connectTimeout(10)->withoutRedirecting()->withBasicAuth(config('payment_gateway.omise_secret'),'')->acceptJson();
  return self::response($body===null?$h->get('https://api.omise.co/'.$path):$h->asForm()->post('https://api.omise.co/'.$path,$body));
 }
 public static function paypal(string $path,?array $body=null,?string $key=null):array {
  abort_unless(self::ready('paypal'),503,'paypal_credentials_required');
  $t=self::response(Http::timeout(20)->withoutRedirecting()->withBasicAuth(config('payment_gateway.paypal_client'),config('payment_gateway.paypal_secret'))
   ->asForm()->post((self::mode()==='live'?'https://api-m.paypal.com/':'https://api-m.sandbox.paypal.com/').'v1/oauth2/token',['grant_type'=>'client_credentials']));
  abort_unless(is_string($t['access_token']??null),502,'invalid_provider_token');
  $h=Http::timeout(30)->connectTimeout(10)->withoutRedirecting()->withToken($t['access_token'])->acceptJson();
  if($key)$h=$h->withHeaders(['PayPal-Request-Id'=>$key]);
  $url=(self::mode()==='live'?'https://api-m.paypal.com/':'https://api-m.sandbox.paypal.com/').$path;
  if($body===null)return self::response($h->get($url));
  if($body===[])return self::response($h->withBody('{}','application/json')->post($url));
  return self::response($h->asJson()->post($url,$body));
 }
 public static function url(string $value,string $provider):string {
  $p=parse_url($value);
  $hosts=$provider==='paypal'?(self::mode()==='live'?['www.paypal.com','paypal.com']:['www.sandbox.paypal.com','sandbox.paypal.com']):['api.omise.co','pay.omise.co'];
  abort_unless(($p['scheme']??null)==='https'&&in_array($p['host']??'',$hosts,true)&&!isset($p['user'])&&!isset($p['pass']),502,'unexpected_provider_url');
  return $value;
 }
 public static function validateOmise(array $c,object $s):string {
  abort_unless(($c['id']??null)===$s->provider_id&&($c['livemode']??null)===($s->mode==='live')
    &&($c['amount']??null)===(int)$s->amount_satang&&strtoupper($c['currency']??'')==='THB'
    &&($c['metadata']['checkout_session']??null)===$s->id,409,'provider_payment_mismatch');
  if(($s->saved_card_id??null)!==null){
   $saved=\Illuminate\Support\Facades\DB::table('customer_saved_cards')->find($s->saved_card_id);
   abort_unless($saved&&($c['customer']??null)===$saved->provider_customer_id&&($c['card']['id']??null)===$saved->provider_card_id,409,'saved_charge_card_mismatch');
  }
  if(($c['refunded_amount']??0)!==0||($c['disputed']??false)===true)return 'needs_review';
  if(($c['status']??'')==='successful'&&($c['paid']??false)===true&&($c['captured']??false)===true)return 'paid';
  if(in_array($c['status']??'', ['failed','expired','reversed'],true))return 'failed';
  return 'pending';
 }
 public static function validatePaypal(array $o,object $s):array {
  $units=$o['purchase_units']??[];
  abort_unless(($o['id']??null)===$s->provider_id&&count($units)===1,409,'provider_payment_mismatch');
  $u=$units[0];$expected=BookingFlow::baht((int)$s->amount_satang);
  abort_unless(($u['custom_id']??null)===$s->id&&($u['amount']['currency_code']??null)==='THB'
    &&($u['amount']['value']??null)===$expected&&($u['payee']['merchant_id']??null)===config('payment_gateway.paypal_merchant'),409,'provider_payment_mismatch');
  $captures=$u['payments']['captures']??[];
  if(($o['status']??'')!=='COMPLETED')return ['pending',null];
  abort_unless(count($captures)===1,409,'unexpected_capture_count');$c=$captures[0];
  abort_unless(($c['amount']['currency_code']??null)==='THB'&&($c['amount']['value']??null)===$expected
    &&($c['final_capture']??null)===true&&is_string($c['id']??null),409,'capture_mismatch');
  return [($c['status']??'')==='COMPLETED'?'paid':'needs_review',$c['id']];
 }
}
