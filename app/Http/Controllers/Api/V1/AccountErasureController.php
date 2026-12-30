<?php
namespace App\Http\Controllers\Api\V1;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Support\AccountErasure;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use App\Models\User;
use App\Support\AccountErasureIdentity;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
class AccountErasureController extends Controller {
 public function store(Request $request) {
  return $this->authenticatedRequest($request,false);
 }
 public function reauthenticate(Request $request) {
  return $this->authenticatedRequest($request,true);
 }
 private function authenticatedRequest(Request $request,bool $requireProof) {
  abort_unless($request->user()?->isCustomer(),403);
  $this->ready();
  $data=$request->validate(['confirmation'=>'required|in:DELETE','password'=>'nullable|string|max:1024','firebase_id_token'=>'nullable|string|max:8192']);
  $password=$data['password']??'';
  $firebaseToken=$data['firebase_id_token']??'';
  if ($requireProof && $password==='' && $firebaseToken==='') throw ValidationException::withMessages(['identity'=>'Fresh account verification is required.']);
  $identity=app(AccountErasureIdentity::class);
  $proof=$firebaseToken!==''?$identity->verifyToken($firebaseToken):null;
  $id=DB::transaction(function() use ($request,$password,$proof,$identity) {
   $uid=$request->user()->id;
   $user=User::whereKey($uid)->lockForUpdate()->first();
   abort_unless($user?->isCustomer(),403);
   if ($proof!==null) $this->assertLiveBearer($request,$user);
   $passwordVerified=$password!=='' && $this->verifyPassword($user,$password);
   $tokenMethod=$this->tokenProofMethod($request,$user);
   $method=$passwordVerified?'password':$tokenMethod;
   if ($proof!==null) $method=$identity->bindProof($user,$proof,$passwordVerified || $tokenMethod==='password')['method'];
   $existing=DB::table('account_erasure_requests')->where('user_id',$uid)->lockForUpdate()->first();
   $contacts=[];
   if ($user->email && $user->email_verified_at) $contacts[]=strtolower(trim($user->email));
   if ($user->phone && $user->phone_verified_at) $contacts[]=trim($user->phone);
   if ($contacts!==[]) DB::table('account_erasure_requests')->whereNull('user_id')
    ->whereIn('status',['unverified','needs_verification'])->whereIn(DB::raw('lower(trim(contact))'),$contacts)
    ->update(['contact'=>null,'status'=>'superseded','updated_at'=>now()]);
   if ($existing) {
    abort_unless(in_array($existing->status,['pending_review','under_review','needs_verification'],true),409,'Request is not available for reauthentication.');
    $id=(int)$existing->id;
   } else {
    $id=DB::table('account_erasure_requests')->insertGetId(['user_id'=>$uid,'status'=>'pending_review','channel'=>'app','created_at'=>now(),'updated_at'=>now()]);
    $this->event($id,$user->id,'requested',['channel'=>'app']);
   }
   if ($method!==null) $this->recordProof($id,$user,$method,'app');
   return $id;
  },3);
  $row=DB::table('account_erasure_requests')->find($id);
  return response()->json(['request_id'=>$id,'status'=>$row->status,'identity_verified'=>$row->identity_verified_at!==null,
   'reauthentication_required'=>$row->identity_verified_at===null],202)->header('Cache-Control','no-store, private');
 }
 public function status(Request $request) {
  abort_unless($request->user()->isCustomer(),403);
  $this->ready();
  $row=DB::table('account_erasure_requests')->where('user_id',$request->user()->id)->first(['id','status','updated_at','identity_verified_at']);
  return response()->json(['data'=>$row])->header('Cache-Control','no-store, private');
 }
 public function index(Request $request) {
  $this->owner($request);
  $this->ready();
  return response()->json(['data'=>['requests'=>DB::table('account_erasure_requests')->select(['id','user_id','contact','status','channel','identity_method','identity_verified_at','reviewed_by','reviewed_at','approved_at','created_at','updated_at'])->orderByDesc('id')->paginate(30)]])->header('Cache-Control','no-store, private');
 }
 public function review(Request $request, int $id) {
  $actor=$this->owner($request);
  $this->ready();
  $request->validate(['status'=>'required|in:under_review,needs_verification','password'=>'nullable|string|max:1024']);
  $this->assertRecentOwnerAuthentication($request,$actor);
  DB::transaction(function() use ($request,$id,$actor) {
   $candidate=DB::table('account_erasure_requests')->find($id);
   abort_unless($candidate,404);
   $user=$candidate->user_id?User::whereKey($candidate->user_id)->lockForUpdate()->first():null;
   $row=DB::table('account_erasure_requests')->where('id',$id)->lockForUpdate()->first();
   abort_unless($row && $row->user_id===$candidate->user_id,409);
   abort_unless(in_array($row->status,['pending_review','unverified','under_review','needs_verification'],true),409);
   abort_if($row->user_id!==null && (int)$row->user_id===(int)$actor->id,403,'Self approval is not permitted.');
   $approved=$request->input('status')==='under_review';
   if ($approved) abort_unless($user?->isCustomer() && $row->identity_verified_at && $row->identity_method
    && is_string($row->identity_fingerprint) && hash_equals($row->identity_fingerprint,AccountErasureIdentity::fingerprint($user)),
    422,'Verify the current account identity before approval.');
   DB::table('account_erasure_requests')->where('id',$id)->update(['status'=>$request->input('status'),
    'reviewed_by'=>$actor->id,'reviewed_at'=>now(),'approved_at'=>$approved?now():null,'updated_at'=>now()]);
   $this->event($id,$actor->id,$approved?'approved':'verification_requested');
  },3);
  return response()->json(['data'=>['updated'=>true]])->header('Cache-Control','no-store, private');
 }
 public function preflight(Request $request, int $id) {
  $this->owner($request);
  $this->ready();
  $row=DB::table('account_erasure_requests')->where('id',$id)->first();
  abort_unless($row,404);
  $user=$row->user_id===null?null:DB::table('users')->where('id',$row->user_id)->first();
  $plan=app(AccountErasure::class)->inspect($row,$user);
  return response()->json(['data'=>$plan+['read_only'=>true,
   'eligible_for_limited_review'=>$plan['blockers']===[],
   'execution_enabled'=>(bool)config('account_erasure.enabled',false),
   'web_execution_allowed'=>$plan['blockers']===[] && $plan['external']===[] && (bool)config('account_erasure.enabled',false) && (bool)config('account_erasure.web_enabled',false)
  ]])->header('Cache-Control','no-store, private');
 }
 public function execute(Request $request, int $id) {
  $actor=$this->owner($request);
  $this->ready();
  $request->validate(['confirmation'=>'required|in:DELETE','password'=>'nullable|string|max:1024']);
  $this->assertRecentOwnerAuthentication($request,$actor);
  abort_unless(DB::table('account_erasure_requests')->where('id',$id)->exists(),404);
  $this->event($id,$actor->id,'execution_requested');
  app(AccountErasure::class)->execute($id);
  return response()->json(['data'=>['completed'=>true]])->header('Cache-Control','no-store, private');
 }
 public function web(Request $request) {
  $this->ready();
  $data=$request->validate(['contact'=>'required|string|max:255','confirmation'=>'accepted','password'=>'nullable|string|max:1024']);
  $contact=strtolower(trim($data['contact']));
  if (preg_match('/^0[0-9]{8,9}$/D',$contact)) $contact='+66'.substr($contact,1);
  abort_unless(filter_var($contact,FILTER_VALIDATE_EMAIL) || preg_match('/^\+[1-9][0-9]{7,14}$/D',$contact),422,'Enter a registered email or telephone number.');
  // Fix12 password accounts may not have a verified email. Authenticate
  // the existing customer rather than treating mailbox ownership as proof.
  $password=$request->input('password');
  if (is_string($password) && $password!=='' && strlen($password)<=1024 && filter_var($contact,FILTER_VALIDATE_EMAIL)) {
   $key='erasure-password:'.hash('sha256',$contact);
   if (!\Illuminate\Support\Facades\RateLimiter::tooManyAttempts($key,5)) {
    \Illuminate\Support\Facades\RateLimiter::hit($key,600);
    DB::transaction(function() use ($contact,$password) {
     $users=\App\Models\User::where('role','customer')->whereRaw('lower(email) = ?',[$contact])->limit(2)->lockForUpdate()->get();
     if ($users->count()!==1 || !$this->passwordMatches($users->first(),$password)) return;
     $user=$users->first();
     $row=DB::table('account_erasure_requests')->where('user_id',$user->id)->lockForUpdate()->first();
     if ($row && !in_array($row->status,['pending_review','under_review','needs_verification'],true)) return;
     $id=$row?->id??DB::table('account_erasure_requests')->insertGetId(['user_id'=>$user->id,'status'=>'pending_review','channel'=>'web','created_at'=>now(),'updated_at'=>now()]);
     if (!$row) $this->event($id,$user->id,'requested',['channel'=>'web']);
     $this->recordProof((int)$id,$user,'password','web');
    },3);
   }
   return back()->with('submitted',true);
  }
  // Rate-limit duplicate mail even when a caller changes IP addresses.
  $recent=DB::table('account_erasure_requests')->whereNull('user_id')
   ->where('contact',$contact)->where('created_at','>=',now()->subMinutes(10))->exists();
  if (!$recent) {
   $id=DB::table('account_erasure_requests')->insertGetId(['contact'=>$contact,'status'=>'unverified','channel'=>'web','created_at'=>now(),'updated_at'=>now()]);
   $this->event($id,null,'unverified_request',['channel'=>'web']);
   if (filter_var($contact,FILTER_VALIDATE_EMAIL)) {
    $matches=DB::table('users')->where('role','customer')->whereNotNull('email_verified_at')
     ->whereRaw('lower(email) = ?',[$contact])->limit(2)->get(['id','email']);
    $base=rtrim((string)config('app.url'),'/');
    if ($matches->count()===1 && parse_url($base,PHP_URL_SCHEME)==='https'
        && in_array(config('mail.default'),['smtp','ses','ses-v2','postmark','resend','mailgun'],true)) {
     $user=$matches->first();
     $relative=URL::temporarySignedRoute('account-erasure.verify',now()->addMinutes(30),['id'=>$id,'subject'=>$user->id],absolute:false);
     try {
      Mail::raw("Open Beauty: confirm your account deletion request using this link within 30 minutes. If you did not request deletion, ignore this email.\n\n".$base.$relative,
       fn($message)=>$message->to($user->email)->subject('Open Beauty account deletion verification'));
     } catch (\Throwable $e) {
      // Public response deliberately does not reveal account existence or mail failure.
      \Illuminate\Support\Facades\Log::warning('Account erasure verification email not delivered.');
     }
    }
   }
  }
  return back()->with('submitted',true);
 }
 public function webVerify(Request $request, int $id) {
  $this->ready();
  $subject=filter_var($request->query('subject'), FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  abort_unless($subject,403);
  if ($request->isMethod('get')) {
   return response()->view('privacy.verify_deletion')->header('Cache-Control','no-store, private')->header('Referrer-Policy','no-referrer');
  }
  $request->validate(['confirmation'=>'accepted']);
  DB::transaction(function() use ($subject,$id) {
   $user=User::whereKey($subject)->lockForUpdate()->first();
   $row=DB::table('account_erasure_requests')->where('id',$id)->lockForUpdate()->first();
   abort_unless($user && $row && $user->role==='customer' && $user->email_verified_at,409);
   if ((int)$row->user_id===(int)$subject && $row->identity_method==='verified_email_link') return;
   abort_unless($row->user_id===null && in_array($row->status,['unverified','needs_verification'],true)
    && is_string($row->contact) && strtolower(trim($user->email ?? ''))===strtolower(trim($row->contact)),409,'Request is no longer available.');
   $existing=DB::table('account_erasure_requests')->where('user_id',$subject)->lockForUpdate()->first();
   DB::table('account_erasure_requests')->where('id',$id)->update([
    'user_id'=>$existing?null:$subject,'contact'=>null,'status'=>$existing?'superseded':'pending_review','updated_at'=>now()]);
   if ($existing) {
    $this->event($id,$subject,'superseded');
    if (in_array($existing->status,['pending_review','under_review','needs_verification'],true)) $this->recordProof((int)$existing->id,$user,'verified_email_link','web');
   } else $this->recordProof($id,$user,'verified_email_link','web');
  },3);
  return redirect('/account-deletion')->with('verified',true);
 }
 private function recordProof(int $id,User $user,string $method,string $channel): void {
  $fingerprint=AccountErasureIdentity::fingerprint($user);
  $current=DB::table('account_erasure_requests')->where('id',$id)->lockForUpdate()->first();
  // A duplicate submission of the same verified identity must not revoke a
  // completed review or create a new deletion request/effect.
  if ($current && $current->identity_verified_at && $current->identity_method===$method
    && is_string($current->identity_fingerprint) && hash_equals($current->identity_fingerprint,$fingerprint)
    && in_array($current->status,['pending_review','under_review'],true)) return;
  DB::table('account_erasure_requests')->where('id',$id)->update(['identity_verified_at'=>now(),'identity_method'=>$method,
   'identity_fingerprint'=>$fingerprint,'status'=>'pending_review','reviewed_by'=>null,
   'reviewed_at'=>null,'approved_at'=>null,'contact'=>null,'channel'=>$channel,'updated_at'=>now()]);
  $this->event($id,$user->id,'identity_verified',['method'=>$method,'channel'=>$channel]);
 }
 private function verifyPassword(User $user,string $password): bool {
  if (!$this->passwordMatches($user,$password)) throw ValidationException::withMessages(['identity'=>'Identity verification failed.']);
  return true;
 }
 private function passwordMatches(User $user,string $password): bool {
  if (!$user->password) return false;
  try { return Hash::check($password,$user->password); }
  catch (\RuntimeException) { return false; }
 }
 private function assertLiveBearer(Request $request,User $user): PersonalAccessToken {
  $authenticated=$request->user()?->currentAccessToken();
  abort_unless($request->bearerToken() && $authenticated instanceof PersonalAccessToken,401,'A current account bearer token is required.');
  $token=$user->tokens()->whereKey($authenticated->getKey())->lockForUpdate()->first();
  abort_unless($token instanceof PersonalAccessToken && (!$token->expires_at || $token->expires_at->isFuture()),401);
  return $token;
 }
 private function assertRecentOwnerAuthentication(Request $request,User $actor): void {
  $password=$request->input('password');
  if (is_string($password) && $password!=='') { $this->verifyPassword($actor,$password); return; }
  abort_unless($this->tokenProofMethod($request,$actor)==='password',403,'Sign in again before approving or executing deletion.');
 }
 private function tokenProofMethod(Request $request,User $user): ?string {
  $authenticated=$request->user()?->currentAccessToken();
  if (!$request->bearerToken() || !($authenticated instanceof PersonalAccessToken)) return null;
  $token=$user->tokens()->whereKey($authenticated->getKey())->lockForUpdate()->first();
  $window=max(60,min(600,(int)config('account_erasure.reauthentication_seconds',600)));
  if (!($token instanceof PersonalAccessToken) || ($token->expires_at && !$token->expires_at->isFuture())
    || !$token->created_at || !$token->created_at->gte(now()->subSeconds($window)) || !$token->created_at->lte(now()->addSeconds(60))) return null;
  $abilities=is_array($token->abilities)?$token->abilities:[];
  // Sanctum tokenCan() treats '*' as every ability. Exact marker membership is
  // mandatory: an old generic bearer can never become an erasure proof.
  if (!in_array('erasure:identity:'.AccountErasureIdentity::fingerprint($user),$abilities,true)) return null;
  foreach (['password','firebase'] as $method) if (in_array('erasure:method:'.$method,$abilities,true)) return $method;
  return null;
 }
 private function owner(Request $request): User {
  $actor=$request->user()?User::find($request->user()->getAuthIdentifier()):null;
  abort_unless(\App\Support\SuperAdminAccess::allows($actor),403);
  return $actor;
 }
 private function ready(): void {
  abort_unless(Schema::hasColumns('account_erasure_requests',['identity_verified_at','identity_method','identity_fingerprint','reviewed_by','reviewed_at','approved_at','channel'])
   && Schema::hasColumns('social_accounts',['identity_verified_at','identity_verification_method'])
   && Schema::hasTable('account_erasure_jobs') && Schema::hasTable('account_erasure_events'),503,'Account deletion requires the current schema.');
 }
 private function event(int $id,?int $actor,string $action,array $details=[]): void {
  DB::table('account_erasure_events')->insert(['request_id'=>$id,'actor_user_id'=>$actor,'action'=>$action,'details'=>json_encode($details,JSON_THROW_ON_ERROR),'created_at'=>now()]);
 }
}
