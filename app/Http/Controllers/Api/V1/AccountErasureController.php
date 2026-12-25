<?php
namespace App\Http\Controllers\Api\V1;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
class AccountErasureController extends Controller {
 public function store(Request $request) {
  abort_unless($request->user()->isCustomer(),403);
  $request->validate(['confirmation'=>'required|in:DELETE']);
  $id=DB::transaction(function() use ($request) {
   $uid=$request->user()->id;
   DB::table('users')->where('id',$uid)->lockForUpdate()->first();
   $existing=DB::table('account_erasure_requests')->where('user_id',$uid)->first();
   if ($existing) return $existing->id;
   return DB::table('account_erasure_requests')->insertGetId(['user_id'=>$uid,'status'=>'pending_review','created_at'=>now(),'updated_at'=>now()]);
  });
  return response()->json(['request_id'=>$id,'status'=>DB::table('account_erasure_requests')->where('id',$id)->value('status')],202);
 }
 public function status(Request $request) {
  abort_unless($request->user()->isCustomer(),403);
  $row=DB::table('account_erasure_requests')->where('user_id',$request->user()->id)->first(['id','status','updated_at']);
  return response()->json(['data'=>$row]);
 }
 public function index(Request $request) {
  abort_unless(\App\Support\SuperAdminAccess::allows($request->user()),403);
  return response()->json(['data'=>['requests'=>DB::table('account_erasure_requests')->orderByDesc('id')->paginate(30)]]);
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
  [$blocks,$counts]=$this->inspectDependencies($row,$user);
  return response()->json(['data'=>['blockers'=>$blocks,'counts'=>$counts,'read_only'=>true,'eligible_for_limited_review'=>count($blocks)===0,'execution_enabled'=>(bool)config('account_erasure.enabled',false)]])->header('Cache-Control','no-store, private');
 }
 // PostgreSQL catalog inspection prevents silent cascading deletion of unknown related records.
 private function inspectDependencies($row,$user): array {
  $blocks=[]; $counts=[];
  if (!$user || $user->role!=='customer') return [['verified_customer_required'],[]];
  if ($row->status!=='under_review') $blocks[]='review_required';
  if ($user->phone) $blocks[]='phone_identity';
  if ($user->avatar_path) $blocks[]='avatar_media';
  if (DB::connection()->getDriverName()!=='pgsql') return [array_merge($blocks,['postgresql_required']),[]];
  $allowed=['account_erasure_requests'];
  $refs=DB::select("SELECT ns.nspname AS schema_name, rel.relname AS table_name, att.attname AS column_name, cardinality(c.conkey) AS key_size, target.attname AS target_column FROM pg_constraint c JOIN pg_class rel ON rel.oid=c.conrelid JOIN pg_namespace ns ON ns.oid=rel.relnamespace JOIN pg_attribute att ON att.attrelid=c.conrelid AND att.attnum=c.conkey[1] JOIN pg_attribute target ON target.attrelid=c.confrelid AND target.attnum=c.confkey[1] WHERE c.contype='f' AND c.confrelid=to_regclass('users')");
  if (!$refs) $blocks[]='foreign_key_inventory_empty';
  foreach ($refs as $ref) {
   $key=$ref->schema_name.'.'.$ref->table_name.'.'.$ref->column_name;
   if ((int)$ref->key_size!==1 || $ref->target_column!=='id' || $ref->schema_name!=='public') { $blocks[]='unsupported_reference:'.$key; continue; }
   $counts[$key]=DB::table($ref->schema_name.'.'.$ref->table_name)->where($ref->column_name,$user->id)->count();
   if ($counts[$key]>0 && !(in_array($ref->table_name,$allowed,true) && $ref->column_name==='user_id')) $blocks[]=$key;
  }
  // Explicit checks also cover expected relationships if a foreign key is absent.
  foreach (['social_accounts'=>'user_id','customer_saved_cards'=>'user_id','clinic_booking_requests'=>'user_id','finance_orders'=>'user_id','appointments'=>'user_id','reviews'=>'user_id','clinic_user'=>'user_id','clinic_chat_messages'=>'customer_id','payment_gateway_sessions'=>'user_id'] as $table=>$column) {
   if (!\Illuminate\Support\Facades\Schema::hasColumn($table,$column)) { $blocks[]='schema_check:'.$table; continue; }
   $counts[$table]=DB::table($table)->where($column,$user->id)->count();
   if ($counts[$table]>0) $blocks[]=$table;
  }
  return [array_values(array_unique($blocks)),$counts];
 }
 public function execute(Request $request, int $id) {
  abort_unless(\App\Support\SuperAdminAccess::allows($request->user()),403);
  $request->validate(['confirmation'=>'required|in:DELETE']);
  abort_unless(config('account_erasure.enabled', false),409,'Deletion execution disabled.');
  DB::transaction(function () use ($request,$id) {
   $candidate=DB::table('account_erasure_requests')->where('id',$id)->first();
   abort_unless($candidate,404);
   if ($candidate->status==='completed' && $candidate->user_id===null) return;
   abort_if($candidate->user_id===null,409,'Verified customer required.');
   $user=DB::table('users')->where('id',$candidate->user_id)->lockForUpdate()->first();
   $row=DB::table('account_erasure_requests')->where('id',$id)->lockForUpdate()->first();
   abort_unless($user && $row && (int)$row->user_id===(int)$user->id,409);
   [$blocks,$counts]=$this->inspectDependencies($row,$user);
   abort_if(count($blocks)>0,409,'Related records or external identities require separate cleanup.');
   $uid=$user->id;
   DB::table('personal_access_tokens')->where('tokenable_type',\App\Models\User::class)->where('tokenable_id',$uid)->delete();
   DB::table('sessions')->where('user_id',$uid)->delete();
   if ($user->email) DB::table('password_reset_tokens')->where('email',$user->email)->delete();
   DB::table('account_erasure_requests')->where('id',$id)->update(['user_id'=>null,'contact'=>null,'status'=>'completed','updated_at'=>now()]);
   DB::table('users')->where('id',$uid)->delete();
  });
  return response()->json(['data'=>['completed'=>true]]);
 }
 public function web(Request $request) {
  $data=$request->validate(['contact'=>'required|string|max:255','confirmation'=>'accepted']);
  DB::table('account_erasure_requests')->insert(['contact'=>$data['contact'],'status'=>'unverified','created_at'=>now(),'updated_at'=>now()]);
  return back()->with('submitted',true);
 }
}
