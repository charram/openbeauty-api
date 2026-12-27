<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

class OtpController extends Controller
{
    private const PURPOSE = 'email_verification';
    private const EXPIRY_MINUTES = 5;
    private const MAX_ATTEMPTS = 5;

    /**
     * POST /api/v1/auth/otp/request
     */
    public function requestOtp(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['nullable', 'string', 'max:255'],
        ]);

        $email = $validated['email'];
        $apiKey = config('services.resend.key');
        $sender = config('mail.from.address');
        if (!$apiKey || !$sender || $sender === 'hello@example.com') {
            return response()->json(['success' => false, 'message' => 'Email delivery unavailable.'], 503);
        }

        $key = 'otp-request:' . hash(
            'sha256',
            mb_strtolower($email) . '|' . $request->ip()
        );

        if (RateLimiter::tooManyAttempts($key, 3)) {
            return response()->json([
                'success' => false,
                'message' => 'Too many OTP requests. Please try again later.',
            ], 429);
        }

        RateLimiter::hit($key, 900);

        $user = User::where('email', $email)->first();

        // ไม่เปิดเผยว่ามีอีเมลนี้ในระบบหรือไม่
        if (!$user || $user->email_verified_at !== null || ($user->isCustomer() && (!$user->password || !Hash::check($validated['password'] ?? '', $user->password)))) {
            return response()->json([
                'success' => true,
                'message' => 'If verification is required, an OTP has been generated.',
            ]);
        }

        $emailKey = 'otp-email:' . hash('sha256', mb_strtolower($email));
        if (RateLimiter::tooManyAttempts($emailKey, 3)) {
            return response()->json(['success' => false, 'message' => 'Too many OTP requests.'], 429);
        }
        RateLimiter::hit($emailKey, 900);
        $code = (string) random_int(100000, 999999);

        $otpId = DB::transaction(function () use ($user, $code) {
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            // ยกเลิก OTP เดิมที่ยังไม่ได้ใช้
            DB::table('otp_codes')
                ->where('user_id', $user->id)
                ->where('purpose', self::PURPOSE)
                ->whereNull('used_at')
                ->update([
                    'used_at' => now(),
                    'updated_at' => now(),
                ]);

            return DB::table('otp_codes')->insertGetId([
                'user_id' => $user->id,
                'code_hash' => Hash::make($code),
                'purpose' => self::PURPOSE,
                'expires_at' => now()->addMinutes(self::EXPIRY_MINUTES),
                'attempts' => 0,
                'used_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        try {
            $response = Http::withToken($apiKey)->acceptJson()->timeout(15)
                ->post('https://api.resend.com/emails', [
                    'from' => $sender,
                    'to' => [$user->email],
                    'subject' => 'Open Beauty verification code',
                    'text' => "Your Open Beauty verification code is {$code}. It expires in 5 minutes. Do not share this code.",
                ]);
            if (!$response->successful() || !$response->json('id')) {
                \Illuminate\Support\Facades\Log::warning('OTP_RESEND_REJECTED', [
                    'http_status' => $response->status(),
                    'error_type' => $response->json('name'),
                ]);
                throw new \RuntimeException('Email delivery rejected');
            }
        } catch (\Throwable $e) {
            DB::table('otp_codes')->where('id', $otpId)->update(['used_at' => now(), 'updated_at' => now()]);
            return response()->json(['success' => false, 'message' => 'Email delivery unavailable. Please retry later.'], 503);
        }

        return response()->json([
            'success' => true,
            'message' => 'If verification is required, an OTP has been generated.',
        ]);
    }

    /**
     * POST /api/v1/auth/otp/verify
     */
    public function verifyOtp(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'code' => ['required', 'digits:6'],
            'password' => ['nullable', 'string', 'max:255'],
        ]);

        $key = 'otp-verify:' . hash(
            'sha256',
            mb_strtolower($validated['email']) . '|' . $request->ip()
        );

        if (RateLimiter::tooManyAttempts($key, 10)) {
            return response()->json([
                'success' => false,
                'message' => 'Too many verification attempts.',
            ], 429);
        }

        $result = DB::transaction(function () use ($validated) {
            $user = User::where('email', $validated['email'])
                ->lockForUpdate()
                ->first();

            if (!$user || $user->email_verified_at !== null) {
                return false;
            }

            if ($user->isCustomer() && (!$user->password || !Hash::check($validated['password'] ?? '', $user->password))) {
                return false;
            }

            $otp = DB::table('otp_codes')
                ->where('user_id', $user->id)
                ->where('purpose', self::PURPOSE)
                ->whereNull('used_at')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if (!$otp) {
                return false;
            }

            if (now()->greaterThan($otp->expires_at)) {
                return false;
            }

            if ($otp->attempts >= self::MAX_ATTEMPTS) {
                return false;
            }

            if (!Hash::check($validated['code'], $otp->code_hash)) {
                DB::table('otp_codes')
                    ->where('id', $otp->id)
                    ->increment('attempts');

                return false;
            }

            DB::table('otp_codes')
                ->where('id', $otp->id)
                ->update([
                    'used_at' => now(),
                    'updated_at' => now(),
                ]);

            $user->forceFill([
                'email_verified_at' => now(),
            ])->save();

            return true;
        });

        if (!$result) {
            RateLimiter::hit($key, 900);

            return response()->json([
                'success' => false,
                'message' => 'Invalid or expired OTP.',
            ], 422);
        }

        RateLimiter::clear($key);

        return response()->json([
            'success' => true,
            'message' => 'Email verified successfully.',
        ]);
    }
}