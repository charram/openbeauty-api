<?php
namespace App\Support;
use Illuminate\Support\Facades\{DB,Schema,Http};
final class CustomerSavedCards {
 public static function schema():bool {return Schema::hasTable('customer_saved_cards')&&Schema::hasColumn('payment_gateway_sessions','saved_card_id');}
 public static function owned(string $id,int $user):object {
  abort_unless(self::schema(),503,'saved_cards_schema_required');
  $c=DB::table('customer_saved_cards')->where('id',$id)->where('user_id',$user)->where('mode',GatewayPayments::mode())->first();
  abort_unless($c,404);return $c;
 }
 public static function usable(object $c):void {
  abort_unless($c->mode===GatewayPayments::mode()&&$c->status==='active'&&is_string($c->provider_card_id)&&is_string($c->provider_customer_id),409,'card_not_available');
  $year=(int)now()->format('Y');$month=(int)now()->format('n');
  abort_if((int)$c->expiration_year<$year||((int)$c->expiration_year===$year&&(int)$c->expiration_month<$month),409,'card_expired');
 }
 public static function publicCard(object $c):array {
  return ['id'=>$c->id,'mode'=>$c->mode,'status'=>$c->status,'brand'=>$c->brand,
   'last_digits'=>$c->last_digits,'expiration_month'=>$c->expiration_month===null?null:(int)$c->expiration_month,
   'expiration_year'=>$c->expiration_year===null?null:(int)$c->expiration_year];
 }
 public static function metadata(array $remote,object $local):void {
  abort_unless(is_string($remote['id']??null)&&str_starts_with($remote['id'],'cust_')&&($remote['livemode']??null)===($local->mode==='live')
    &&($remote['metadata']['openbeauty_card']??null)===$local->id,409,'saved_card_provider_mismatch');
  if($local->provider_customer_id!==null)abort_unless($remote['id']===$local->provider_customer_id,409,'saved_card_provider_mismatch');
 }
 public static function attachedCard(array $remote,object $local):array {
  self::metadata($remote,$local);$cards=$remote['cards']['data']??[];
  abort_unless(is_array($cards)&&count($cards)===1,409,'unexpected_saved_card_count');$card=$cards[0];
  abort_unless(is_string($card['id']??null)&&str_starts_with($card['id'],'card_')
   &&($card['livemode']??null)===($local->mode==='live')&&is_string($card['brand']??null)&&strlen($card['brand'])<=40
   &&is_string($card['last_digits']??null)&&preg_match('/\A[0-9]{4}\z/D',$card['last_digits'])
   &&is_int($card['expiration_month']??null)&&$card['expiration_month']>=1&&$card['expiration_month']<=12
   &&is_int($card['expiration_year']??null)&&$card['expiration_year']>=2000&&$card['expiration_year']<=2200,409,'invalid_saved_card_details');
  if($local->provider_card_id!==null)abort_unless($card['id']===$local->provider_card_id,409,'saved_card_provider_mismatch');
  return $card;
 }
 public static function verifyForPayment(object $c):void {
  self::usable($c);$remote=GatewayPayments::omise('customers/'.rawurlencode($c->provider_customer_id));
  self::attachedCard($remote,$c);
 }
 public static function deleteRemote(object $c):void {
  abort_unless(GatewayPayments::ready('omise'),503,'card_provider_not_configured');
  $r=Http::timeout(30)->connectTimeout(10)->withoutRedirecting()->withBasicAuth(config('payment_gateway.omise_secret'),'')->acceptJson()
   ->delete('https://api.omise.co/customers/'.rawurlencode($c->provider_customer_id).'/cards/'.rawurlencode($c->provider_card_id));
  abort_unless($r->successful()&&$r->json('deleted')===true&&$r->json('id')===$c->provider_card_id,502,'card_removal_not_confirmed');
 }
}
