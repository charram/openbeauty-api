<?php
namespace App\Http\Controllers\Api\V1;
use App\Http\Controllers\Controller;
use App\Support\{BookingFlow,GatewayPayments,CustomerSavedCards};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Crypt};
use Illuminate\Support\Str;
use Carbon\CarbonImmutable;
final class CustomerSavedCardController extends Controller {
 private function json(array $data){return response()->json(['success'=>true,'data'=>$data])->header('Cache-Control','no-store, private');}
 private function url(object $c,string $access,string $suffix=''):string {
  $base=rtrim(config('payment_gateway.public_url'),'/');abort_unless(parse_url($base,PHP_URL_SCHEME)==='https',503,'https_card_url_required');
  return $base.'/api/v1/card-registration/'.$c->id.$suffix.'?access='.rawurlencode($access);
 }
 private function publicCard(Request $r,string $id):object {
  abort_unless(CustomerSavedCards::schema(),503,'saved_cards_schema_required');$c=DB::table('customer_saved_cards')->find($id);
  abort_unless($c&&$c->mode===GatewayPayments::mode()&&is_string($r->input('access'))
   &&hash_equals($c->token_hash,hash('sha256',$r->input('access'))),404);
  abort_if(CarbonImmutable::parse($c->expires_at,'UTC')->isPast(),410,'card_registration_expired');return $c;
 }
 public function index(Request $r){
  $u=BookingFlow::user($r,'customer');abort_unless($r->all()===[],422);
  $cards=CustomerSavedCards::schema()?DB::table('customer_saved_cards')->where('user_id',$u->id)->where('mode',GatewayPayments::mode())
   ->whereIn('status',['active','processing','needs_review','deleting'])->orderByDesc('created_at')->limit(30)->get()->map(fn($c)=>CustomerSavedCards::publicCard($c))->all():[];
  return $this->json(['mode'=>GatewayPayments::mode(),'schema_ready'=>CustomerSavedCards::schema(),
   'can_add'=>CustomerSavedCards::schema()&&GatewayPayments::ready('omise'),'cards'=>$cards]);
 }
 public function create(Request $r){
  $u=BookingFlow::user($r,'customer');abort_unless(CustomerSavedCards::schema(),503,'saved_cards_schema_required');
  abort_unless(array_diff(array_keys($r->all()),['language'])===[],422,'unsupported_fields');
  $d=$r->validate(['language'=>['required','in:th,en,ja,zh,ar,fr,zh_TW']]);
  $id=(string)Str::uuid();$access=bin2hex(random_bytes(32));
  DB::table('customer_saved_cards')->insert(['id'=>$id,'user_id'=>$u->id,'mode'=>GatewayPayments::mode(),'status'=>'created',
   'token_hash'=>hash('sha256',$access),'encrypted_access'=>Crypt::encryptString($access),
   'expires_at'=>now()->utc()->addMinutes(15),'created_at'=>now()->utc(),'updated_at'=>now()->utc()]);
  return $this->json(['id'=>$id,'mode'=>GatewayPayments::mode(),'url'=>$this->url((object)['id'=>$id],$access).'&language='.rawurlencode($d['language']),
   'ready'=>GatewayPayments::ready('omise'),'payment_taken'=>false]);
 }
 public function page(Request $r,string $id){
  $c=$this->publicCard($r,$id);$lang=$r->query('language','en');
  abort_unless(is_string($lang)&&in_array($lang,['th','en','ja','zh','ar','fr','zh_TW'],true),422);
  return response()->view('customer-add-card',['card'=>$c,'language'=>$lang,'ready'=>GatewayPayments::ready('omise'),
   'publicKey'=>GatewayPayments::ready('omise')?config('payment_gateway.omise_public'):'',
   'action'=>$this->url($c,$r->input('access'),'/complete')])
   ->header('Cache-Control','no-store, private')->header('Referrer-Policy','no-referrer')->header('X-Frame-Options','DENY')
   ->header('X-Robots-Tag','noindex, nofollow')->header('Permissions-Policy','camera=(), microphone=(), geolocation=()');
 }
 public function complete(Request $r,string $id){
  $c=$this->publicCard($r,$id);abort_unless(GatewayPayments::ready('omise'),503,'card_provider_not_configured');
  abort_unless(array_diff(array_keys($r->all()),['access','card_token','consent'])===[],422,'raw_card_data_not_accepted');
  $d=$r->validate(['card_token'=>['required','string','max:100','regex:/\Atokn_(?:test_)?[a-z0-9]+\z/D'],'consent'=>['required','accepted']]);
  if($c->mode==='live')abort_if(str_starts_with($d['card_token'],'tokn_test_'),422,'live_token_required');
  if($c->mode==='sandbox')abort_unless(str_starts_with($d['card_token'],'tokn_test_'),422,'test_token_required');
  try { abort_unless(DB::table('customer_saved_cards')->where('id',$id)->where('status','created')->update([
   'status'=>'processing','consumed_token_hash'=>hash('sha256',$d['card_token']),'consented_at'=>now()->utc(),'updated_at'=>now()->utc()])===1,409,'card_registration_already_started'); } catch(\Illuminate\Database\QueryException $e) { if(in_array((string)$e->getCode(),['23000','23505'],true)) abort(409,'card_token_already_used'); throw $e; }
  // A token is single use. Never automatically retry customer creation after an unknown remote result.
  try{
   $remote=GatewayPayments::omise('customers',['card'=>$d['card_token'],'metadata'=>['openbeauty_card'=>$id],
    'description'=>'Open Beauty saved card '.$id]);
   CustomerSavedCards::metadata($remote,$c);
   DB::table('customer_saved_cards')->where('id',$id)->update(['provider_customer_id'=>$remote['id'],'updated_at'=>now()->utc()]);
   $remote=GatewayPayments::omise('customers/'.rawurlencode($remote['id']));
   $c=DB::table('customer_saved_cards')->find($id);$details=CustomerSavedCards::attachedCard($remote,$c);
   DB::table('customer_saved_cards')->where('id',$id)->update(['status'=>'active','provider_card_id'=>$details['id'],
    'brand'=>$details['brand'],'last_digits'=>$details['last_digits'],'expiration_month'=>$details['expiration_month'],
    'expiration_year'=>$details['expiration_year'],'updated_at'=>now()->utc()]);
  }catch(\Throwable $e){DB::table('customer_saved_cards')->where('id',$id)->update(['status'=>'needs_review','updated_at'=>now()->utc()]);throw $e;}
  // Redirect avoids reposting the token on browser refresh. Enrollment never creates a charge or receipt.
  return redirect($this->url($c,$r->input('access')),303)->header('Referrer-Policy','no-referrer');
 }
 public function remove(Request $r,string $id){
  $u=BookingFlow::user($r,'customer');abort_unless($r->all()===[],422,'unsupported_fields');$c=CustomerSavedCards::owned($id,(int)$u->id);abort_unless(GatewayPayments::ready('omise'),503,'card_provider_not_configured');
  DB::transaction(function()use($c){
   $current=DB::table('customer_saved_cards')->where('id',$c->id)->lockForUpdate()->first();
   abort_unless(in_array($current->status,['active','deleting'],true),409,'card_not_removable');
   abort_if(DB::table('payment_gateway_sessions')->where('saved_card_id',$c->id)->whereNotNull('active_order_id')
    ->whereIn('state',['created','processing','pending','checking','needs_review'])->exists(),409,'card_has_pending_payment');
   DB::table('customer_saved_cards')->where('id',$c->id)->update(['status'=>'deleting','updated_at'=>now()->utc()]);
  });
  $remote=GatewayPayments::omise('customers/'.rawurlencode($c->provider_customer_id));CustomerSavedCards::metadata($remote,$c);
  $exists=collect($remote['cards']['data']??[])->contains(fn($v)=>($v['id']??null)===$c->provider_card_id);
  if($exists)CustomerSavedCards::deleteRemote($c);
  $remote=GatewayPayments::omise('customers/'.rawurlencode($c->provider_customer_id));CustomerSavedCards::metadata($remote,$c);
  abort_if(collect($remote['cards']['data']??[])->contains(fn($v)=>($v['id']??null)===$c->provider_card_id),502,'card_removal_not_confirmed');
  DB::table('customer_saved_cards')->where('id',$c->id)->update(['status'=>'removed','removed_at'=>now()->utc(),'updated_at'=>now()->utc()]);
  return $this->json(['removed'=>true,'payment_taken'=>false]);
 }
}
