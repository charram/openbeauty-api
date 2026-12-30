<?php

namespace App\Support;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Kreait\Firebase\Factory;

/** Identity proofs are produced by verified tokens, never by an email/phone lookup. */
final class AccountErasureIdentity
{
    public static function tokenAbilities(object $user, string $method): array
    {
        if (!in_array($method, ['password', 'firebase'], true)) return ['*'];
        try {
            if (!Schema::hasColumn('social_accounts', 'identity_verification_method')) return ['*'];
            return ['*', 'erasure:method:'.$method, 'erasure:identity:'.self::fingerprint($user)];
        } catch (\Throwable) { return ['*']; }
    }

    public static function validUid(mixed $uid): bool
    {
        return is_string($uid) && $uid !== '' && strlen($uid) <= 128
            && preg_match('/[\x00-\x20\x7f]/', $uid) === 0;
    }

    public function verifyToken(string $idToken): array
    {
        abort_unless($idToken !== '' && strlen($idToken) <= 8192, 422, 'firebase_token_required');
        $credentials = config('services.firebase.credentials');
        abort_unless(is_string($credentials) && is_file($credentials), 503, 'firebase_verification_unavailable');
        $auth = (new Factory())->withServiceAccount($credentials)->createAuth();
        $claims = $auth->verifyIdToken($idToken, true)->claims()->all();
        $uid = $claims['sub'] ?? null;
        $provider = $claims['firebase']['sign_in_provider'] ?? null;
        $authenticated = $claims['auth_time'] ?? null;
        if ($authenticated instanceof DateTimeInterface) $authenticated = $authenticated->getTimestamp();
        abort_unless(self::validUid($uid)
            && in_array($provider, ['phone', 'google.com', 'facebook.com', 'apple.com'], true)
            && (is_int($authenticated) || (is_string($authenticated) && ctype_digit($authenticated)))
            && (int) $authenticated >= time() - 600 && (int) $authenticated <= time() + 60,
            403, 'fresh_linked_identity_required');
        return [
            'firebase_uid' => $uid, 'provider' => $provider,
            'phone' => $claims['phone_number'] ?? null,
            'authenticated_at' => (int) $authenticated,
        ];
    }

    /**
     * Caller must hold the authenticated customer row lock. A bearer obtained by
     * looking up a recycled phone number is not stable proof for a legacy link.
     * $stableAccountProof means the controller checked the current local password.
     */
    public function bindProof(object $user, array $proof, bool $stableAccountProof = false): array
    {
        abort_unless(DB::transactionLevel() > 0 && ($user->role ?? null) === 'customer', 403, 'verified_customer_required');
        $uid = $proof['firebase_uid'] ?? null;
        $authenticated = $proof['authenticated_at'] ?? null;
        abort_unless(self::validUid($uid) && is_int($authenticated)
            && $authenticated >= time() - 600 && $authenticated <= time() + 60,
            403, 'fresh_linked_identity_required');
        abort_if(DB::table('social_accounts')->where('firebase_uid', $uid)
            ->where('user_id', '<>', $user->id)->exists(), 409, 'shared_firebase_identity');
        $link = DB::table('social_accounts')->where('user_id', $user->id)->where('firebase_uid', $uid)->first();
        $provenPhone = $link && $link->provider === 'phone' && ($link->identity_verified_at ?? null)
            && in_array($link->identity_verification_method ?? null, ['firebase_account_creation', 'password_and_firebase'], true);
        if (!$link || ($link->provider === 'phone' && !$provenPhone)) {
            $phone = $proof['phone'] ?? null;
            abort_unless($stableAccountProof && ($proof['provider'] ?? null) === 'phone'
                && is_string($phone) && preg_match('/^\+[1-9]\d{7,14}$/D', $phone)
                && ($user->phone_verified_at ?? null) !== null && $phone === ($user->phone ?? null),
                409, 'legacy_identity_recovery_required');
            abort_if(DB::table('users')->where('phone', $phone)->where('id', '<>', $user->id)->exists()
                || DB::table('social_accounts')->where('user_id', $user->id)->where('provider', 'phone')
                    ->where('firebase_uid', '<>', $uid)->exists(), 409, 'identity_reconciliation_required');
            if ($link) DB::table('social_accounts')->where('id', $link->id)->update([
                'identity_verified_at' => now(), 'identity_verification_method' => 'password_and_firebase', 'updated_at' => now(),
            ]);
            else DB::table('social_accounts')->insert([
                'user_id' => $user->id, 'provider' => 'phone', 'provider_user_id' => $uid,
                'firebase_uid' => $uid, 'identity_verified_at' => now(),
                'identity_verification_method' => 'password_and_firebase', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        return ['method' => 'firebase', 'firebase_uid' => $uid, 'authenticated_at' => $authenticated];
    }

    public static function fingerprint(object $user): string
    {
        $key = (string) config('app.key');
        abort_unless($key !== '', 503, 'identity_fingerprint_unavailable');
        $date = static function (mixed $value): ?string {
            if ($value === null || $value === '') return null;
            $parsed = $value instanceof DateTimeInterface
                ? DateTimeImmutable::createFromInterface($value)
                : new DateTimeImmutable((string) $value, new DateTimeZone('UTC'));
            return $parsed->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
        };
        $links = DB::table('social_accounts')->where('user_id', $user->id)
            ->orderBy('provider')->orderBy('firebase_uid')->orderBy('provider_user_id')
            ->get(['provider', 'firebase_uid', 'provider_user_id', 'identity_verified_at', 'identity_verification_method'])
            ->map(static function ($row) use ($date) {
                $values = (array) $row;
                $values['identity_verified_at'] = $date($values['identity_verified_at']);
                return $values;
            })->all();
        $storedDate = static fn (string $column) => $user instanceof \App\Models\User
            ? $user->getRawOriginal($column) : ($user->$column ?? null);
        return hash_hmac('sha256', json_encode([
            'id' => (int) $user->id, 'role' => $user->role,
            'email' => $user->email ?? null, 'email_verified_at' => $date($storedDate('email_verified_at')),
            'phone' => $user->phone ?? null, 'phone_verified_at' => $date($storedDate('phone_verified_at')),
            'password_hash' => $user->password ?? null, 'links' => $links,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $key);
    }

    /** The result is private and must not be included in public preflight output. */
    public function linkedUids(object $user): array
    {
        $uids = [];
        $blockers = [];
        foreach (DB::table('social_accounts')->where('user_id', $user->id)->get() as $link) {
            if (!self::validUid($link->firebase_uid)
                || !in_array($link->provider, ['phone', 'google', 'facebook', 'apple'], true)) {
                $blockers[] = 'unverified_firebase_link';
                continue;
            }
            if ($link->provider === 'phone' && (!($link->identity_verified_at ?? null)
                || !in_array($link->identity_verification_method ?? null, ['firebase_account_creation', 'password_and_firebase'], true))) {
                $blockers[] = 'legacy_identity_recovery_required';
                continue;
            }
            if (DB::table('social_accounts')->where('firebase_uid', $link->firebase_uid)
                ->where('user_id', '<>', $user->id)->exists()) $blockers[] = 'shared_firebase_identity';
            $uids[] = $link->firebase_uid;
        }
        if (($user->phone ?? null) && (!$uids || !($user->phone_verified_at ?? null))) {
            $blockers[] = 'legacy_identity_recovery_required';
        }
        $uids = array_values(array_unique($uids));
        sort($uids, SORT_STRING);
        return ['uids' => $uids, 'blockers' => array_values(array_unique($blockers))];
    }
}
