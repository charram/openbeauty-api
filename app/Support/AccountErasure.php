<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Explicit, fail-closed deletion for customers without booking or financial
 * obligations. External effects are only permitted from a maintenance CLI.
 */
final class AccountErasure
{
    private const CLEAN = [
        'customer_onboarding_preferences' => 'user_id',
        'favorites' => 'user_id',
        'notifications' => 'user_id',
        'otp_codes' => 'user_id',
        'phone_verification_challenges' => 'user_id',
        'finance_activity_reads' => 'user_id',
        'booking_flow_reads' => 'user_id',
        'clinic_chat_messages' => 'customer_id',
        'social_accounts' => 'user_id',
        'reviews' => 'user_id',
        'customer_saved_cards' => 'user_id',
        'community_terms_acceptances' => 'user_id',
        'community_review_blocks' => 'user_id',
        'community_chat_blocks' => 'customer_id',
    ];

    public function inspect(object $row, ?object $user): array
    {
        $blocks = [];
        $counts = [];
        $external = [];
        if (!$user || $user->role !== 'customer' || (int)($row->user_id ?? 0) !== (int)$user->id) {
            return ['blockers' => ['verified_customer_required'], 'counts' => [], 'external' => []];
        }
        if ($row->status !== 'under_review') $blocks[] = 'review_required';
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return ['blockers' => ['postgresql_required'], 'counts' => [], 'external' => []];
        }
        foreach (['account_erasure_jobs','account_erasure_events','customer_push_devices','clinic_push_subscriptions','sessions','personal_access_tokens','password_reset_tokens'] as $table) {
            if (!Schema::hasTable($table)) $blocks[]='schema_check:'.$table;
        }
        if (!Schema::hasColumn('account_erasure_jobs','execution_token')) $blocks[]='schema_check:account_erasure_jobs.execution_token';
        try {
            if (!in_array($row->identity_method ?? null,['password','firebase','verified_email_link'],true)
                || !($row->identity_verified_at ?? null) || !is_string($row->identity_fingerprint ?? null)
                || !hash_equals(AccountErasureIdentity::fingerprint($user),$row->identity_fingerprint)) $blocks[]='identity_verification_required';
            if (!($row->approved_at ?? null) || !($row->reviewed_at ?? null) || !($row->reviewed_by ?? null)
                || !DB::table('users')->where('id',$row->reviewed_by)->where('role','super_admin')->exists()
                || !($row->identity_verified_at ?? null)
                || \Carbon\CarbonImmutable::parse($row->approved_at,'UTC')->lessThan(\Carbon\CarbonImmutable::parse($row->identity_verified_at,'UTC'))
                || \Carbon\CarbonImmutable::parse($row->identity_verified_at,'UTC')->isFuture()) $blocks[]='super_admin_approval_required';
        } catch (\Throwable) { $blocks[]='identity_verification_required'; }
        $usersSchema=DB::selectOne("select n.nspname as name from pg_class c join pg_namespace n on n.oid=c.relnamespace where c.oid=to_regclass('users')");
        $refs = DB::select("SELECT ns.nspname AS schema_name, rel.relname AS table_name, att.attname AS column_name, cardinality(c.conkey) AS key_size, target.attname AS target_column FROM pg_constraint c JOIN pg_class rel ON rel.oid=c.conrelid JOIN pg_namespace ns ON ns.oid=rel.relnamespace JOIN pg_attribute att ON att.attrelid=c.conrelid AND att.attnum=c.conkey[1] JOIN pg_attribute target ON target.attrelid=c.confrelid AND target.attnum=c.confkey[1] WHERE c.contype='f' AND c.confrelid=to_regclass('users')");
        if (!$refs) $blocks[] = 'foreign_key_inventory_empty';
        foreach ($refs as $ref) {
            $key = $ref->schema_name.'.'.$ref->table_name.'.'.$ref->column_name;
            if ((int)$ref->key_size !== 1 || $ref->target_column !== 'id' || $ref->schema_name !== ($usersSchema->name ?? null)) {
                $blocks[] = 'unsupported_reference:'.$key;
                continue;
            }
            $n = DB::table($ref->schema_name.'.'.$ref->table_name)->where($ref->column_name, $user->id)->count();
            $counts[$key] = $n;
            if ($n && (self::CLEAN[$ref->table_name] ?? null) !== $ref->column_name
                && !($ref->table_name === 'account_erasure_requests' && $ref->column_name === 'user_id')
                && !($ref->table_name === 'account_erasure_jobs' && $ref->column_name === 'user_id')
                && !($ref->table_name === 'community_review_blocks' && $ref->column_name === 'blocked_user_id')) {
                $blocks[] = 'retention_review:'.$key;
            }
        }
        // Explicit non-FK and required relationships. Never infer that a table
        // is safe to erase based only on the existence of a cascading FK.
        foreach (array_merge(self::CLEAN, [
            'clinic_booking_requests'=>'user_id', 'finance_orders'=>'user_id',
            'appointments'=>'user_id', 'clinic_user'=>'user_id',
            'payment_gateway_sessions'=>'user_id', 'clinic_access_events'=>'user_id',
            'platform_activity_events'=>'actor_id',
        ]) as $table => $column) {
            if (!Schema::hasColumn($table, $column)) {
                $blocks[] = 'schema_check:'.$table;
                continue;
            }
            $counts[$table] = DB::table($table)->where($column, $user->id)->count();
            if ($counts[$table] && !isset(self::CLEAN[$table])) $blocks[] = 'retention_review:'.$table;
        }
        if (Schema::hasColumn('reviews', 'media') && Schema::hasColumn('reviews', 'booking_id')) {
            foreach (DB::table('reviews')->where('user_id', $user->id)->get() as $review) {
                if ($review->booking_id !== null || ($review->media !== null && trim($review->media) !== '[]')) {
                    $blocks[] = 'review_media_or_booking_review_required';
                }
            }
        } else $blocks[] = 'schema_check:reviews.media';
        if (Schema::hasColumn('clinic_access_events','actor_id') && DB::table('clinic_access_events')->where('actor_id',$user->id)->exists()) {
            $blocks[]='retention_review:clinic_access_events.actor_id';
        }
        $identities=(new AccountErasureIdentity())->linkedUids($user);
        array_push($blocks,...$identities['blockers']);
        if ($identities['uids']) $external[]='firebase';
        $media=(new AccountErasureMedia())->avatar($user);
        array_push($blocks,...$media['blockers']);
        if ($media['targets']) $external[]='avatar';
        foreach (['community_account_restrictions'=>['user_id'],'community_moderation_events'=>['actor_id','subject_user_id']] as $table=>$columns) {
            foreach ($columns as $column) {
                if (!Schema::hasColumn($table,$column)) { $blocks[]='schema_check:'.$table.'.'.$column; continue; }
                $counts[$table.'.'.$column]=DB::table($table)->where($column,$user->id)->count();
                if ($counts[$table.'.'.$column]) $blocks[]='retention_review:'.$table.'.'.$column;
            }
        }
        if (Schema::hasTable('community_reports')) {
            $reviews=DB::table('reviews')->where('user_id',$user->id)->select('id');
            $messages=DB::table('clinic_chat_messages')->where('customer_id',$user->id)->select('id');
            if (DB::table('community_reports')->where('target_type','review')->whereIn('target_id',$reviews)->exists()
                || DB::table('community_reports')->whereIn('target_type',['chat','chat_message'])->whereIn('target_id',$messages)->exists()) $blocks[]='retention_review:reported_content';
        }
        if ($user->email && DB::table('users')->whereRaw('lower(email) = ?',[strtolower($user->email)])->where('id','<>',$user->id)->exists()) $blocks[]='shared_email_identity';
        if (Schema::hasTable('customer_saved_cards')) {
            foreach (DB::table('customer_saved_cards')->where('user_id', $user->id)->get() as $card) {
                if ($card->status === 'created' && !$card->provider_customer_id && !$card->provider_card_id
                    && !$card->consumed_token_hash && !\Carbon\CarbonImmutable::parse($card->expires_at, 'UTC')->isFuture()) continue;
                if (in_array($card->status,['active','removed','deleting'],true) && $card->provider_customer_id
                    && $card->mode === config('payment_gateway.mode')
                    && !DB::table('payment_gateway_sessions')->where('saved_card_id',$card->id)->exists()) {
                    $external[]='saved_cards';
                } else $blocks[]='saved_card_provider_cleanup_required';
            }
        }
        $retained=array_values(array_filter(array_unique($blocks),fn($block)=>str_starts_with($block,'retention_review:')));
        return ['blockers'=>array_values(array_unique($blocks)), 'counts'=>$counts, 'external'=>array_values(array_unique($external)),
            'erasable'=>array_intersect_key($counts,self::CLEAN),'retained'=>$retained,'retention_policy_required'=>$retained!==[],
            'identity'=>['linked_firebase_accounts'=>count($identities['uids'])],'media'=>['owned_avatars'=>count($media['targets'])]];
    }


    private function targets(object $user): array
    {
        $targets = [];
        $identity = (new AccountErasureIdentity())->linkedUids($user);
        abort_if($identity['blockers'] !== [],409,'identity_reconciliation_required');
        foreach($identity['uids'] as $uid)$targets[]=['kind'=>'firebase','uid'=>$uid];
        $media=(new AccountErasureMedia())->avatar($user);
        abort_if($media['blockers'] !== [],409,'avatar_ownership_changed');
        array_push($targets,...$media['targets']);
        foreach(DB::table('customer_saved_cards')->where('user_id',$user->id)->whereNotNull('provider_customer_id')->orderBy('id')->get() as $card){
            $targets[]=['kind'=>'saved_card','card_id'=>(string)$card->id,'mode'=>$card->mode,
                'customer_id'=>$card->provider_customer_id,'provider_card_id'=>$card->provider_card_id];
        }
        return $targets;
    }

    private function event(int $request, ?int $actor, string $action, array $details=[]): void
    {
        DB::table('account_erasure_events')->insert(['request_id'=>$request,'actor_user_id'=>$actor,
            'action'=>$action,'details'=>json_encode($details,JSON_THROW_ON_ERROR),'created_at'=>now()->utc()]);
    }

    public function execute(int $id, bool $maintenance = false): void
    {
        abort_unless(config('account_erasure.enabled',false),409,'Deletion execution disabled.');
        abort_unless(DB::connection()->getDriverName()==='pgsql',409,'PostgreSQL required.');
        if($maintenance)abort_unless(app()->runningInConsole() && app()->isDownForMaintenance(),409,'Maintenance mode required.');
        else abort_unless(config('account_erasure.web_enabled',false),409,'Use maintenance command.');
        $execution=bin2hex(random_bytes(32));
        $jobId=null;
        try{
            $work=DB::transaction(function()use($id,$maintenance,$execution,&$jobId){
                $candidate=DB::table('account_erasure_requests')->find($id);
                abort_unless($candidate,404);
                if($candidate->status==='completed' && $candidate->user_id===null)return null;
                abort_unless($candidate->user_id!==null,409,'Verified customer required.');
                $user=DB::table('users')->where('id',$candidate->user_id)->lockForUpdate()->first();
                $row=DB::table('account_erasure_requests')->where('id',$id)->lockForUpdate()->first();
                abort_unless($user && $row && (int)$row->user_id===(int)$user->id,409,'erasure_identity_changed');
                $plan=$this->inspect($row,$user);
                abort_if($plan['blockers']!==[],409,'Unresolved dependencies; retention or provider review required.');
                abort_if($plan['external']!==[] && !$maintenance,409,'External cleanup requires maintenance command.');
                $targets=$this->targets($user);
                $payload=['fingerprint'=>AccountErasureIdentity::fingerprint($user),'targets'=>$targets];
                $job=DB::table('account_erasure_jobs')->where('request_id',$id)->lockForUpdate()->first();
                $receipts=[];
                if($job){
                    abort_if($job->status==='running',409,'erasure_in_progress_or_reconciliation_required');
                    abort_unless(in_array($job->status,['prepared','failed'],true),409,'erasure_job_requires_reconciliation');
                    try{
                        $wrapper=json_decode($job->payload,true,512,JSON_THROW_ON_ERROR);
                        $saved=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($wrapper['encrypted']),true,512,JSON_THROW_ON_ERROR);
                        $receipts=json_decode($job->receipts??'[]',true,512,JSON_THROW_ON_ERROR);
                    }catch(\Throwable){abort(409,'erasure_job_evidence_invalid');}
                    abort_unless(is_array($receipts) && $saved===$payload,409,'erasure_targets_changed_reconcile');
                    $jobId=(int)$job->id;
                    DB::table('account_erasure_jobs')->where('id',$jobId)->update(['status'=>'running',
                        'execution_token'=>$execution,'error_code'=>null,'updated_at'=>now()->utc()]);
                }else{
                    $jobId=DB::table('account_erasure_jobs')->insertGetId(['request_id'=>$id,'user_id'=>$user->id,
                        'status'=>'running','execution_token'=>$execution,
                        'payload'=>json_encode(['encrypted'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode($payload,JSON_THROW_ON_ERROR))],JSON_THROW_ON_ERROR),
                        'receipts'=>'[]','started_at'=>now()->utc(),'created_at'=>now()->utc(),'updated_at'=>now()->utc()]);
                }
                $this->event($id,$row->reviewed_by,'execution_started',['external_targets'=>count($targets)]);
                return ['user'=>$user,'targets'=>$targets,'receipts'=>$receipts,'fingerprint'=>$payload['fingerprint']];
            },3);
            if($work===null)return;
            $provider=new AccountErasureExternal();
            // Check every target before the first irreversible effect.
            if($work['targets']!==[])$provider->preflight($work['user'],$work['targets']);
            foreach($work['targets'] as $target){
                $key=hash('sha256',json_encode($target,JSON_THROW_ON_ERROR));
                if(isset($work['receipts'][$key]))continue;
                $user=DB::table('users')->where('id',$work['user']->id)->first();
                abort_unless($user && hash_equals($work['fingerprint'],AccountErasureIdentity::fingerprint($user)),409,'erasure_identity_changed');
                $job=DB::table('account_erasure_jobs')->where('id',$jobId)->first();
                abort_unless($job && $job->status==='running' && hash_equals($execution,(string)$job->execution_token),409,'erasure_execution_changed');
                $provider->delete($user,$target);
                DB::transaction(function()use($jobId,$execution,$key,$target,$id){
                    $job=DB::table('account_erasure_jobs')->where('id',$jobId)->lockForUpdate()->first();
                    abort_unless($job && $job->status==='running' && hash_equals($execution,(string)$job->execution_token),409,'erasure_execution_changed');
                    $receipts=json_decode($job->receipts??'[]',true,512,JSON_THROW_ON_ERROR);
                    $receipts[$key]=['kind'=>$target['kind'],'confirmed_at'=>now()->utc()->toIso8601String()];
                    DB::table('account_erasure_jobs')->where('id',$jobId)->update(['receipts'=>json_encode($receipts,JSON_THROW_ON_ERROR),'updated_at'=>now()->utc()]);
                    $this->event($id,null,'external_target_confirmed',['kind'=>$target['kind'],'target_digest'=>$key]);
                },3);
            }
            DB::transaction(function()use($id,$jobId,$execution,$work){
                $user=DB::table('users')->where('id',$work['user']->id)->lockForUpdate()->first();
                $row=DB::table('account_erasure_requests')->where('id',$id)->lockForUpdate()->first();
                $job=DB::table('account_erasure_jobs')->where('id',$jobId)->lockForUpdate()->first();
                abort_unless($user && $row && (int)$row->user_id===(int)$user->id && $job
                    && $job->status==='running' && hash_equals($execution,(string)$job->execution_token),409,'erasure_execution_changed');
                abort_unless(hash_equals($work['fingerprint'],AccountErasureIdentity::fingerprint($user))
                    && $this->targets($user)===$work['targets'],409,'erasure_identity_or_targets_changed');
                abort_if($this->inspect($row,$user)['blockers']!==[],409,'Dependencies changed; keep evidence for reconciliation.');
                $receipts=json_decode($job->receipts??'[]',true,512,JSON_THROW_ON_ERROR);
                foreach($work['targets'] as $target)abort_unless(isset($receipts[hash('sha256',json_encode($target,JSON_THROW_ON_ERROR))]),409,'external_cleanup_not_confirmed');
                $tokenIds=DB::table('personal_access_tokens')->where('tokenable_type',User::class)->where('tokenable_id',$user->id)->pluck('id');
                DB::table('customer_push_devices')->whereIn('access_token_id',$tokenIds)->delete();
                DB::table('clinic_push_subscriptions')->where('user_id',$user->id)->delete();
                foreach(self::CLEAN as $table=>$column)DB::table($table)->where($column,$user->id)->delete();
                DB::table('community_review_blocks')->where('blocked_user_id',$user->id)->delete();
                DB::table('personal_access_tokens')->where('tokenable_type',User::class)->where('tokenable_id',$user->id)->delete();
                DB::table('sessions')->where('user_id',$user->id)->delete();
                if($user->email)DB::table('password_reset_tokens')->whereRaw('lower(email) = ?',[strtolower($user->email)])->delete();
                DB::table('account_erasure_requests')->where('id',$id)->update(['user_id'=>null,'contact'=>null,
                    'identity_fingerprint'=>null,'status'=>'completed','updated_at'=>now()->utc()]);
                DB::table('account_erasure_jobs')->where('id',$jobId)->update(['user_id'=>null,'status'=>'completed',
                    'execution_token'=>null,'payload'=>null,'error_code'=>null,'completed_at'=>now()->utc(),'updated_at'=>now()->utc()]);
                abort_unless(DB::table('users')->where('id',$user->id)->where('role','customer')->delete()===1,409,'erasure_user_changed');
                $this->event($id,$row->reviewed_by,'completed',['external_targets_confirmed'=>count($work['targets'])]);
            },1);
        }catch(\Throwable $error){
            if($jobId!==null){
                DB::transaction(function()use($jobId,$execution,$id){
                    $scope=DB::table('account_erasure_jobs')->where('id',$jobId)->where('status','running')->where('execution_token',$execution);
                    if((clone $scope)->lockForUpdate()->first()){
                        $scope->update(['status'=>'failed','execution_token'=>null,'error_code'=>'erasure_step_unconfirmed','updated_at'=>now()->utc()]);
                        $this->event($id,null,'execution_unconfirmed');
                    }
                },1);
            }
            throw $error;
        }
    }
}
