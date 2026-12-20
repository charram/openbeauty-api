<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\BookingFlow;
use App\Support\ClinicPushControl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\PersonalAccessToken;

final class ClinicPushController extends Controller
{
    public static function configured(): bool
    {
        return self::providerConfigured() && !ClinicPushControl::paused();
    }

    public static function providerConfigured(): bool
    {
        return !in_array(false, self::providerChecks(), true);
    }

    public static function providerChecks(): array
    {
        $firebase = config('clinic_push.firebase', []);
        $webConfigured = true;
        foreach (['apiKey', 'projectId', 'messagingSenderId', 'appId'] as $key) {
            $value = $firebase[$key] ?? null;
            $webConfigured = $webConfigured && is_string($value) && trim($value) !== '';
        }
        return [
            'enabled' => config('clinic_push.enabled') === true,
            'service_account_file' => is_file((string) config('services.firebase.credentials')),
            'vapid_format' => preg_match('/^[A-Za-z0-9_-]{80,150}$/D', (string) config('clinic_push.vapid')) === 1,
            'firebase_web_config' => $webConfigured,
            'subscriptions_table' => Schema::hasTable('clinic_push_subscriptions'),
        ];
    }

    private function result(array $data): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data])
            ->header('Cache-Control', 'no-store, private');
    }

    private function session(Request $request, int $clinic): array
    {
        $owner = BookingFlow::user($request, 'clinic', $clinic);
        $session = $request->user()->currentAccessToken();
        abort_unless($session instanceof PersonalAccessToken && $session->getKey(), 403, 'push_requires_session_token');
        return [(int) $owner->id, (int) $session->getKey()];
    }

    public function settings(Request $request, int $clinic): JsonResponse
    {
        [, $session] = $this->session($request, $clinic);
        $data = $request->validate(['device_id' => ['required','uuid']]);
        $configured = self::configured();
        return $this->result([
            'configured' => $configured,
            'subscribed' => $configured && DB::table('clinic_push_subscriptions')
                ->where('session_id', $session)->where('clinic_id', $clinic)
                ->where('device_id', $data['device_id'])->exists(),
            'web' => $configured ? ['firebase' => config('clinic_push.firebase'), 'vapid' => config('clinic_push.vapid')] : null,
        ]);
    }

    public function update(Request $request, int $clinic): JsonResponse
    {
        [$user, $session] = $this->session($request, $clinic);
        $data = $request->validate([
            'device_id' => ['required','uuid'],
            'enabled' => ['required','boolean'],
            'token' => ['required_if:enabled,true,1','nullable','string','max:4096','regex:/^[A-Za-z0-9:_-]{20,4096}$/D'],
        ]);
        $device = $data['device_id'];
        abort_unless(Schema::hasTable('clinic_push_subscriptions'), 503, 'clinic_push_migration_required');
        if (!$data['enabled']) {
            DB::table('clinic_push_subscriptions')->where('session_id', $session)
                ->where('device_id', $device)->delete();
            return $this->result(['subscribed' => false]);
        }
        abort_unless(self::configured(), 503, 'clinic_push_not_configured');
        $token = $data['token'] ?? '';
        abort_unless($token !== '', 422, 'push_token_required');

        DB::transaction(function () use ($session, $device, $user, $clinic, $token) {
            User::whereKey($user)->lockForUpdate()->firstOrFail();
            $hash = hash('sha256', $token);
            $subscriptions = DB::table('clinic_push_subscriptions');
            (clone $subscriptions)->where('session_id', $session)->where('device_id', $device)
                ->where('token_hash', '!=', $hash)->delete();
            $now = now();
            $subscriptions->upsert([[
                'token_hash' => $hash, 'encrypted_token' => Crypt::encryptString($token),
                'user_id' => $user, 'session_id' => $session, 'clinic_id' => $clinic, 'device_id' => $device,
                'booking_cursor' => DB::table('booking_flow_events')->max('id') ?? 0,
                'finance_cursor' => DB::table('finance_order_events')->max('id') ?? 0,
                'last_checked_at' => $now, 'failures' => 0, 'created_at' => $now, 'updated_at' => $now,
            ]], ['token_hash'], [
                'encrypted_token','user_id','session_id','clinic_id','device_id',
                'booking_cursor','finance_cursor','last_checked_at','failures','updated_at',
            ]);
        }, 3);

        return $this->result(['subscribed' => true]);
    }
}
