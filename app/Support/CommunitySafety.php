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
        if ($version === self::TERMS_VERSION) {
            DB::table('community_terms_acceptances')->insertOrIgnore([
                'user_id'=>$user,'version'=>self::TERMS_VERSION,'accepted_at'=>now()->utc(),
            ]);
            return;
        }
        abort_unless(self::accepted($user), 422, 'community_terms_required');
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
        if (!$media) return false;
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
