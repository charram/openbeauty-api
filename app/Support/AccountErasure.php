<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Http;
use Kreait\Firebase\Exception\Auth\UserNotFound;
use Kreait\Firebase\Factory;

/**
 * Explicit, fail-closed deletion for customers without booking or financial
 * obligations. External effects are only permitted from a maintenance CLI.
 */
final class AccountErasure
{
    private const CLEAN = [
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
        if (!$user || $user->role !== 'customer') {
            return ['blockers' => ['verified_customer_required'], 'counts' => [], 'external' => []];
        }
        if ($row->status !== 'under_review') $blocks[] = 'review_required';
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return ['blockers' => ['postgresql_required'], 'counts' => [], 'external' => []];
        }
        $refs = DB::select("SELECT ns.nspname AS schema_name, rel.relname AS table_name, att.attname AS column_name, cardinality(c.conkey) AS key_size, target.attname AS target_column FROM pg_constraint c JOIN pg_class rel ON rel.oid=c.conrelid JOIN pg_namespace ns ON ns.oid=rel.relnamespace JOIN pg_attribute att ON att.attrelid=c.conrelid AND att.attnum=c.conkey[1] JOIN pg_attribute target ON target.attrelid=c.confrelid AND target.attnum=c.confkey[1] WHERE c.contype='f' AND c.confrelid=to_regclass('users')");
        if (!$refs) $blocks[] = 'foreign_key_inventory_empty';
        foreach ($refs as $ref) {
            $key = $ref->schema_name.'.'.$ref->table_name.'.'.$ref->column_name;
            if ((int)$ref->key_size !== 1 || $ref->target_column !== 'id' || $ref->schema_name !== 'public') {
                $blocks[] = 'unsupported_reference:'.$key;
                continue;
            }
            $n = DB::table($ref->schema_name.'.'.$ref->table_name)->where($ref->column_name, $user->id)->count();
            $counts[$key] = $n;
            if ($n && (self::CLEAN[$ref->table_name] ?? null) !== $ref->column_name
                && !($ref->table_name === 'account_erasure_requests' && $ref->column_name === 'user_id')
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
        if ($user->phone && !($counts['social_accounts'] ?? 0)) $blocks[] = 'phone_identity_requires_fresh_login';
        if ($user->phone || ($counts['social_accounts'] ?? 0)) $external[] = 'firebase';
        if ($user->avatar_path) {
            if (!$this->validAvatar($user)) $blocks[] = 'unrecognized_avatar_path';
            else $external[] = 'avatar';
        }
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
        return ['blockers'=>array_values(array_unique($blocks)), 'counts'=>$counts, 'external'=>array_values(array_unique($external))];
    }

    private function validAvatar(object $user): bool
    {
        return is_string($user->avatar_path)
            && preg_match('~^supabase-avatars/'.preg_quote((string)$user->id, '~').'/[A-Za-z0-9_-]+\.[A-Za-z0-9]+$~D', $user->avatar_path) === 1;
    }

    public function execute(int $id, bool $maintenance = false): void
    {
        abort_unless(config('account_erasure.enabled', false), 409, 'Deletion execution disabled.');
        if (!$maintenance) abort_unless(config('account_erasure.web_enabled', false), 409, 'Use maintenance command.');
        if ($maintenance) {
            abort_unless(app()->runningInConsole() && app()->isDownForMaintenance(), 409, 'Maintenance mode required.');
        }
        DB::transaction(function () use ($id, $maintenance) {
            // Serialize operations for this request, then obtain the user lock
            // in the same order as the authenticated request creator.
            $candidate = DB::table('account_erasure_requests')->find($id);
            abort_unless($candidate, 404);
            if ($candidate->status === 'completed' && $candidate->user_id === null) return;
            abort_if($candidate->user_id === null, 409, 'Verified customer required.');
            $user = DB::table('users')->where('id', $candidate->user_id)->lockForUpdate()->first();
            $row = DB::table('account_erasure_requests')->where('id', $id)->lockForUpdate()->first();
            abort_unless($user && $row && (int)$row->user_id === (int)$user->id, 409);
            $plan = $this->inspect($row, $user);
            abort_if($plan['blockers'] !== [], 409, 'Unresolved dependencies; retention or provider review required.');
            // Keep remote effects out of ordinary web requests; operator must
            // drain HTTP/queue workers before running the maintenance command.
            abort_if($plan['external'] !== [] && !$maintenance, 409, 'External cleanup requires maintenance command.');
            if (in_array('saved_cards', $plan['external'], true)) $this->deleteSavedCards($user);
            if (in_array('firebase', $plan['external'], true)) $this->deleteFirebase($user);
            if (in_array('avatar', $plan['external'], true)) {
                $disk = Storage::disk('supabase');
                abort_unless($disk->delete($user->avatar_path) && !$disk->exists($user->avatar_path), 502, 'Avatar deletion not confirmed.');
            }
            // Re-check after external calls: a conflicting new reference must
            // stop the delete rather than silently cascade a financial record.
            abort_if($this->inspect($row, $user)['blockers'] !== [], 409, 'Dependencies changed.');
            foreach (self::CLEAN as $table => $column) {
                DB::table($table)->where($column, $user->id)->delete();
            }
            DB::table('community_review_blocks')->where('blocked_user_id',$user->id)->delete();
            DB::table('personal_access_tokens')->where('tokenable_type', User::class)->where('tokenable_id', $user->id)->delete();
            DB::table('sessions')->where('user_id', $user->id)->delete();
            if ($user->email) DB::table('password_reset_tokens')->where('email', $user->email)->delete();
            DB::table('account_erasure_requests')->where('id',$id)->update([
                'user_id'=>null, 'contact'=>null, 'status'=>'completed', 'updated_at'=>now(),
            ]);
            abort_unless(DB::table('users')->where('id',$user->id)->where('role','customer')->delete() === 1, 409);
        }, 1);
    }

    private function deleteSavedCards(object $user): void
    {
        abort_unless(GatewayPayments::ready('omise'),503,'Payment provider unavailable.');
        $cards=DB::table('customer_saved_cards')->where('user_id',$user->id)->whereNotNull('provider_customer_id')->lockForUpdate()->get();
        foreach ($cards as $card) {
            abort_unless($card->mode===GatewayPayments::mode(),409,'Payment mode mismatch.');
            $remote=GatewayPayments::omise('customers/'.rawurlencode($card->provider_customer_id));
            CustomerSavedCards::metadata($remote,$card);
            abort_if(DB::table('payment_gateway_sessions')->where('saved_card_id',$card->id)->exists(),409,'Payment history requires retention review.');
            $response=Http::timeout(30)->connectTimeout(10)->withoutRedirecting()
                ->withBasicAuth(config('payment_gateway.omise_secret'),'')->acceptJson()
                ->delete('https://api.omise.co/customers/'.rawurlencode($card->provider_customer_id));
            abort_unless($response->successful() && $response->json('deleted')===true
                && $response->json('id')===$card->provider_customer_id,502,'Provider deletion not confirmed.');
            // Persist the verified state in the same transaction, so the
            // eventual account cleanup removes the local credential record.
            DB::table('customer_saved_cards')->where('id',$card->id)->update([
                'status'=>'created','provider_customer_id'=>null,'provider_card_id'=>null,
                'consumed_token_hash'=>null,'expires_at'=>now()->subMinute(),'updated_at'=>now(),
            ]);
        }
    }

    private function deleteFirebase(object $user): void
    {
        $credentials = config('services.firebase.credentials');
        abort_unless(is_string($credentials) && is_file($credentials), 503, 'Firebase credentials unavailable.');
        $auth = (new Factory())->withServiceAccount($credentials)->createAuth();
        $uids = DB::table('social_accounts')->where('user_id', $user->id)->pluck('firebase_uid')->all();
        if ($user->phone) {
            abort_unless($user->phone_verified_at && preg_match('/^\+[1-9]\d{7,14}$/D', $user->phone), 409, 'Unverified phone identity.');
            // Never infer Firebase ownership from the phone number alone:
            // an old number may have been reassigned to someone else.
            try {
                $phoneUid=$auth->getUserByPhoneNumber($user->phone)->uid;
                abort_unless(in_array($phoneUid,$uids,true),409,'Phone identity must be linked by fresh login.');
            } catch (UserNotFound $e) { /* Already absent; stored UIDs remain authoritative. */ }
        }
        $uids = array_unique($uids);
        // Check ALL identities before deleting any. A Firebase user can be
        // shared by login providers and must never delete another local user.
        foreach ($uids as $uid) {
            abort_unless(is_string($uid) && $uid !== '', 409, 'Invalid Firebase identity.');
            abort_if(DB::table('social_accounts')->where('firebase_uid',$uid)->where('user_id','<>',$user->id)->exists(), 409, 'Shared Firebase identity.');
            try { $remote = $auth->getUser($uid); }
            catch (UserNotFound $e) { continue; }
            if ($remote->phoneNumber) {
                abort_if(DB::table('users')->where('phone',$remote->phoneNumber)->where('id','<>',$user->id)->exists(), 409, 'Shared phone identity.');
            }
            if ($remote->email) {
                abort_if(DB::table('users')->whereRaw('lower(email) = ?', [strtolower($remote->email)])->where('id','<>',$user->id)->exists(), 409, 'Shared email identity.');
            }
        }
        foreach ($uids as $uid) {
            try {
                $auth->revokeRefreshTokens($uid);
                $auth->deleteUser($uid);
            } catch (UserNotFound $e) { /* Already absent. */ }
            try { $auth->getUser($uid); }
            catch (UserNotFound $e) { continue; }
            abort(502, 'Firebase deletion not confirmed.');
        }
    }
}
