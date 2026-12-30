<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class CommunitySafety
{
    public const TERMS_VERSION = '2026-12-26-v1';

    public static function ready(): void
    {
        abort_unless(Schema::hasTable('community_reports') &&
            Schema::hasTable('community_terms_acceptances') &&
            Schema::hasTable('community_review_blocks') &&
            Schema::hasTable('community_chat_blocks') &&
            Schema::hasTable('community_account_restrictions') &&
            Schema::hasTable('community_moderation_events') &&
            Schema::hasColumn('clinic_showcases','community_consent_at'), 503, 'community_safety_not_ready');
    }

    public static function accepted(int $user): bool
    {
        self::ready();
        return DB::table('community_terms_acceptances')
            ->where('user_id',$user)->where('version',self::TERMS_VERSION)->exists();
    }

    public static function requireTerms(int $user, mixed $version = null): void
    {
        self::ready();
        self::requireActive($user);
        if ($version === self::TERMS_VERSION) {
            DB::table('community_terms_acceptances')->insertOrIgnore([
                'user_id'=>$user,'version'=>self::TERMS_VERSION,'accepted_at'=>now()->utc(),
            ]);
            return;
        }
        abort_unless(self::accepted($user), 422, 'community_terms_required');
    }

    public static function requireActive(int $user): void
    {
        self::ready();
        // Content writes recheck inside their transaction; suspension uses this same user lock.
        abort_unless(DB::table('users')->where('id',$user)->lockForUpdate()->first(),401);
        abort_if(DB::table('community_account_restrictions')->where('user_id', $user)
            ->where('suspended', true)->exists(), 403, 'community_account_suspended');
    }

    public static function contentIssues(string $text): array
    {
        $issues = [];
        if (preg_match('/(?:guaranteed|100\s*%|ไม่มีผลข้างเคียง|รับประกันผล|หายขาด|ปลอดภัยแน่นอน)/iu', $text)) {
            $issues[] = 'potential_exaggerated_claim';
        }
        // Signals require human review; they are never a claim of legal/medical compliance.
        return $issues;
    }

    public static function audit(int $actor, string $type, int $target, string $action, string $reason,
        ?int $report = null, ?int $subject = null, array $details = []): void
    {
        DB::table('community_moderation_events')->insert([
            'actor_id'=>$actor, 'report_id'=>$report, 'subject_user_id'=>$subject,
            'target_type'=>$type, 'target_id'=>$target, 'action'=>$action, 'reason'=>$reason,
            'details'=>json_encode($details, JSON_THROW_ON_ERROR), 'created_at'=>now()->utc(),
        ]);
    }

    public static function filterReviewAuthors($query, $viewer, string $column = 'r.user_id')
    {
        if ($viewer && $viewer->role === 'customer') {
            self::ready();
            $query->whereNotIn($column, DB::table('community_review_blocks')
                ->where('user_id',$viewer->id)->select('blocked_user_id'));
        }
        return $query;
    }

    public static function filterClinics($query, $viewer, string $column = 'clinic_id')
    {
        if ($viewer && $viewer->role === 'customer') {
            self::ready();
            $query->whereNotIn($column, DB::table('community_chat_blocks')
                ->where('customer_id',$viewer->id)->where('blocked_by','customer')->select('clinic_id'));
        }
        return $query;
    }

    public static function chatState(int $clinic, int $customer, string $side): array
    {
        self::ready();
        $sides = DB::table('community_chat_blocks')->where('clinic_id',$clinic)
            ->where('customer_id',$customer)->pluck('blocked_by');
        return ['chat_blocked'=>$sides->isNotEmpty(),'blocked_by_me'=>$sides->contains($side)];
    }

    public static function setChatBlock(int $clinic, int $customer, string $side, bool $blocked): array
    {
        self::ready();
        return DB::transaction(function () use ($clinic,$customer,$side,$blocked) {
            // Chat sends and block changes share this lock; no send can race past a committed block.
            abort_unless(DB::table('clinics')->where('id',$clinic)->lockForUpdate()->first(),404);
            $key=['clinic_id'=>$clinic,'customer_id'=>$customer,'blocked_by'=>$side];
            if ($blocked) DB::table('community_chat_blocks')->insertOrIgnore($key+['created_at'=>now()->utc()]);
            else DB::table('community_chat_blocks')->where($key)->delete();
            return self::chatState($clinic,$customer,$side);
        },3);
    }

    public static function validShowcaseMedia(array $media, string $kind): bool
    {
        if (!$media || count($media) > 7) return false;
        $videos = 0;
        foreach ($media as $entry) {
            if (!is_array($entry) || !in_array($entry['type'] ?? null, ['image','video'], true)
                || !is_string($entry['id'] ?? null) || $entry['id'] === ''
                || !is_string($entry['url'] ?? null) || filter_var($entry['url'], FILTER_VALIDATE_URL) === false
                || parse_url($entry['url'], PHP_URL_SCHEME) !== 'https'
                || parse_url($entry['url'], PHP_URL_USER) !== null || parse_url($entry['url'], PHP_URL_PASS) !== null) return false;
            if ($entry['type'] === 'video') {
                if (($entry['role'] ?? null) !== 'video' || ++$videos > 1) return false;
            } elseif (!in_array($entry['role'] ?? null, ['image','before','after'], true)) return false;
        }
        $before = array_filter($media,fn($m)=>is_array($m)&&($m['type']??'')==='image'&&($m['role']??'')==='before');
        $after = array_filter($media,fn($m)=>is_array($m)&&($m['type']??'')==='image'&&($m['role']??'')==='after');
        $hasPairRole = collect($media)->contains(fn($m)=>in_array($m['role']??'', ['before','after'],true));
        if ($hasPairRole || $kind==='before_after') {
            return count($before)===1 && count($after)===1 &&
                !empty(array_values($before)[0]['id']) &&
                !empty(array_values($after)[0]['id']) &&
                array_values($before)[0]['id']!==array_values($after)[0]['id'] &&
                (array_values($before)[0]['url']??null)!==(array_values($after)[0]['url']??null) &&
                (empty(array_values($before)[0]['sha256']) || empty(array_values($after)[0]['sha256']) ||
                    array_values($before)[0]['sha256']!==array_values($after)[0]['sha256']);
        }
        return true;
    }
}
