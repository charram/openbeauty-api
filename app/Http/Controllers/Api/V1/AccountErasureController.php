<?php
namespace App\Http\Controllers\Api\V1;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Support\AccountErasure;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
class AccountErasureController extends Controller {
 public function store(Request $request) {
  abort_unless($request->user()->isCustomer(),403);
  $request->validate(['confirmation'=>'required|in:DELETE']);
  $id=DB::transaction(function() use ($request) {
   $uid=$request->user()->id;
   $user=DB::table('users')->where('id',$uid)->lockForUpdate()->first();
   abort_unless($user && $user->role==='customer',403);
   $existing=DB::table('account_erasure_requests')->where('user_id',$uid)->first();
   $contacts=[];
   if ($user->email && $user->email_verified_at) $contacts[]=strtolower(trim($user->email));
   if ($user->phone && $user->phone_verified_at) $contacts[]=trim($user->phone);
   if ($contacts!==[]) DB::table('account_erasure_requests')->whereNull('user_id')
    ->whereIn('status',['unverified','needs_verification'])->whereIn(DB::raw('lower(trim(contact))'),$contacts)
    ->update(['contact'=>null,'status'=>'superseded','updated_at'=>now()]);
   if ($existing) return $existing->id;
   return DB::table('account_erasure_requests')->insertGetId(['user_id'=>$uid,'status'=>'pending_review','created_at'=>now(),'updated_at'=>now()]);
  });
  return response()->json(['request_id'=>$id,'status'=>DB::table('account_erasure_requests')->where('id',$id)->value('status')],202);
 }
 public function status(Request $request) {
  abort_unless($request->user()->isCustomer(),403);
  $row=DB::table('account_erasure_requests')->where('user_id',$request->user()->id)->first(['id','status','updated_at']);
  return response()->json(['data'=>$row])->header('Cache-Control','no-store, private');
 }
 public function index(Request $request) {
  abort_unless(\App\Support\SuperAdminAccess::allows($request->user()),403);
  return response()->json(['data'=>['requests'=>DB::table('account_erasure_requests')->orderByDesc('id')->paginate(30)]])->header('Cache-Control','no-store, private');
 }
 public function review(Request $request, int $id) {
  abort_unless(\App\Support\SuperAdminAccess::allows($request->user()),403);
  $request->validate(['status'=>'required|in:under_review,needs_verification']);
  DB::transaction(function() use ($request,$id) {
   $row=DB::table('account_erasure_requests')->where('id',$id)->lockForUpdate()->first();
   abort_unless($row,404);
   abort_unless(in_array($row->status,['pending_review','unverified','under_review','needs_verification'],true),409);
   abort_if($row->user_id===null && $request->status==='under_review',422,'Verify identity through authenticated request first.');
   DB::table('account_erasure_requests')->where('id',$id)->update(['status'=>$request->status,'updated_at'=>now()]);
  });
  return response()->json(['data'=>['updated'=>true]]);
 }
 public function preflight(Request $request, int $id) {
  abort_unless(\App\Support\SuperAdminAccess::allows($request->user()),403);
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
  abort_unless(\App\Support\SuperAdminAccess::allows($request->user()),403);
  $request->validate(['confirmation'=>'required|in:DELETE']);
  app(AccountErasure::class)->execute($id);
  return response()->json(['data'=>['completed'=>true]])->header('Cache-Control','no-store, private');
 }
 public function web(Request $request) {
  $data=$request->validate(['contact'=>'required|string|max:255','confirmation'=>'accepted']);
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
     if ($users->count()!==1 || !\Illuminate\Support\Facades\Hash::check($password,$users->first()->password)) return;
     $user=$users->first();
     if (!DB::table('account_erasure_requests')->where('user_id',$user->id)->exists()) {
      DB::table('account_erasure_requests')->insert(['user_id'=>$user->id,'status'=>'pending_review','created_at'=>now(),'updated_at'=>now()]);
     }
    });
   }
   return back()->with('submitted',true);
  }
  // Rate-limit duplicate mail even when a caller changes IP addresses.
  $recent=DB::table('account_erasure_requests')->whereNull('user_id')
   ->where('contact',$contact)->where('created_at','>=',now()->subMinutes(10))->exists();
  if (!$recent) {
   $id=DB::table('account_erasure_requests')->insertGetId(['contact'=>$contact,'status'=>'unverified','created_at'=>now(),'updated_at'=>now()]);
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
  $subject=filter_var($request->query('subject'), FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  abort_unless($subject,403);
  if ($request->isMethod('get')) {
   return response()->view('privacy.verify_deletion')->header('Cache-Control','no-store, private')->header('Referrer-Policy','no-referrer');
  }
  $request->validate(['confirmation'=>'accepted']);
  DB::transaction(function() use ($subject,$id) {
   $user=DB::table('users')->where('id',$subject)->lockForUpdate()->first();
   $row=DB::table('account_erasure_requests')->where('id',$id)->lockForUpdate()->first();
   abort_unless($user && $row && $user->role==='customer' && $user->email_verified_at,409);
   abort_unless($row->user_id===null && in_array($row->status,['unverified','needs_verification'],true)
    && is_string($row->contact) && strtolower(trim($user->email ?? ''))===strtolower(trim($row->contact)),409,'Request is no longer available.');
   $existing=DB::table('account_erasure_requests')->where('user_id',$subject)->first();
   DB::table('account_erasure_requests')->where('id',$id)->update([
    'user_id'=>$existing?null:$subject,'contact'=>null,'status'=>$existing?'superseded':'pending_review','updated_at'=>now()]);
  });
  return redirect('/account-deletion')->with('verified',true);
 }
}
