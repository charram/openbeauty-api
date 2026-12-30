<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\SocialAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Schema;
use Kreait\Firebase\Factory;
use Kreait\Firebase\Exception\Auth\FailedToVerifyToken;

class FirebaseAuthController extends Controller
{
    /**
     * POST /api/v1/auth/firebase/verify
     */
    public function verify(Request $request): JsonResponse
    {
        $startedAt = microtime(true);

        Log::info('OTP VERIFY: Request received');

        $validator = Validator::make($request->all(), [
            'id_token' => ['required', 'string', 'max:8192'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'กรุณาส่ง Firebase ID Token',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $credentials = config('services.firebase.credentials');

            if (!$credentials || !is_file($credentials)) {
                Log::error('OTP VERIFY: Firebase credentials missing');

                return response()->json([
                    'success' => false,
                    'message' => 'ระบบยืนยันตัวตนยังไม่พร้อมใช้งาน',
                ], 503);
            }

            Log::info('OTP VERIFY: Initializing Firebase');

            $auth = (new Factory())
                ->withServiceAccount($credentials)
                ->createAuth();

            Log::info('OTP VERIFY: Verifying Firebase token');

            $verifiedToken = $auth->verifyIdToken(
                $request->input('id_token'), true
            );

            Log::info('OTP VERIFY: Firebase token verified', [
                'elapsed_seconds' => round(microtime(true) - $startedAt, 2),
            ]);

            $claims = $verifiedToken->claims()->all();

            $firebaseUid = $claims['sub'] ?? null;

            if (!$firebaseUid) {
                return response()->json([
                    'success' => false,
                    'message' => 'Firebase Token ไม่ถูกต้อง',
                ], 401);
            }

            $signInProvider = $claims['firebase']['sign_in_provider'] ?? null;

            if ($signInProvider !== 'phone') {
                return response()->json([
                    'success' => false,
                    'message' => 'กรุณายืนยันตัวตนด้วย OTP เบอร์โทรศัพท์',
                ], 403);
            }

            $authTime = $claims['auth_time'] ?? null;
            if ($authTime instanceof \DateTimeInterface) $authTime = $authTime->getTimestamp();
            if ((!is_int($authTime) && !(is_string($authTime) && ctype_digit($authTime)))
                || (int) $authTime < time() - 600 || (int) $authTime > time() + 60) {
                return response()->json(['success'=>false,'message'=>'Fresh phone verification required.'], 403);
            }

            $phone = $claims['phone_number'] ?? null;

            if (
                !is_string($phone) ||
                !preg_match('/^\+[1-9]\d{7,14}$/', $phone)
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'ไม่พบเบอร์โทรศัพท์ที่ยืนยันแล้ว',
                ], 403);
            }

            Log::info('OTP VERIFY: Starting database transaction', [
                'elapsed_seconds' => round(microtime(true) - $startedAt, 2),
            ]);

            $user = DB::transaction(function () use ($phone, $firebaseUid) {
                abort_unless(Schema::hasColumns('social_accounts', ['identity_verified_at', 'identity_verification_method']),
                    503, 'Phone identity verification requires the current schema.');
                $user = User::where('phone', $phone)->lockForUpdate()->first();

                if ($user && !$user->isCustomer()) {
                    throw new \DomainException('Customer account required.');
                }
                $created = !$user;
                if ($created) {
                    if (SocialAccount::where('firebase_uid', $firebaseUid)->exists()) {
                        throw new \DomainException('Phone identity requires reconciliation.');
                    }
                    $user = User::create([
                        'name' => 'Open Beauty User',
                        'phone' => $phone,
                        'phone_verified_at' => now(),
                    ])->refresh();
                } else {
                    $trusted = SocialAccount::where('user_id', $user->id)->where('provider', 'phone')
                        ->where('firebase_uid', $firebaseUid)->whereNotNull('identity_verified_at')
                        ->whereIn('identity_verification_method', ['firebase_account_creation', 'password_and_firebase'])->exists();
                    if (!$trusted || !$user->phone_verified_at) {
                        throw new \DomainException('Legacy phone identity requires account recovery.');
                    }
                }

                if ($user->isCustomer()) {
                    if (SocialAccount::where('firebase_uid',$firebaseUid)->where('user_id','<>',$user->id)->exists()
                        || SocialAccount::where('user_id',$user->id)->where('provider','phone')->where('firebase_uid','<>',$firebaseUid)->exists()) {
                        throw new \DomainException('Phone identity requires reconciliation.');
                    }
                    if ($created) {
                        $link = new SocialAccount();
                        $link->user_id = $user->id;
                        $link->provider = 'phone';
                        $link->provider_user_id = $firebaseUid;
                        $link->firebase_uid = $firebaseUid;
                        $link->identity_verified_at = now();
                        $link->identity_verification_method = 'firebase_account_creation';
                        $link->save();
                    } else {
                        $link = SocialAccount::where('user_id', $user->id)->where('provider', 'phone')
                            ->where('firebase_uid', $firebaseUid)->firstOrFail();
                    }
                    if ((int)$link->user_id !== (int)$user->id) throw new \DomainException('Phone identity requires reconciliation.');
                }
                return $user;
            });

            Log::info('OTP VERIFY: Database transaction completed', [
                'user_id' => $user->id,
                'elapsed_seconds' => round(microtime(true) - $startedAt, 2),
            ]);

            $token = $user
                ->createToken('open-beauty-mobile', \App\Support\AccountErasureIdentity::tokenAbilities($user, 'firebase'))
                ->plainTextToken;

            Log::info('OTP VERIFY: Sanctum token created', [
                'user_id' => $user->id,
                'elapsed_seconds' => round(microtime(true) - $startedAt, 2),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'ยืนยันเบอร์โทรศัพท์สำเร็จ',
                'data' => [
                    'token' => $token,
                    'token_type' => 'Bearer',
                    'user' => [
                        'id' => $user->id,
                        'name' => $user->name,
                        'email' => $user->email,
                        'phone' => $user->phone,
                        'phone_verified_at' => $user->phone_verified_at,
                        'role' => $user->role,
                    ],
                ],
            ]);

        } catch (\DomainException $e) {
            return response()->json(['success'=>false,'message'=>'Customer identity requires verification.','code'=>'identity_recovery_required'], 403);
        } catch (FailedToVerifyToken $e) {
            Log::warning('OTP VERIFY: Invalid Firebase token', [
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Firebase Token ไม่ถูกต้องหรือหมดอายุ',
            ], 401);

        } catch (\Throwable $e) {
            Log::error('OTP VERIFY: Authentication failed', [
                'exception' => get_class($e),
                'elapsed_seconds' => round(microtime(true) - $startedAt, 2),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'เกิดข้อผิดพลาดในการยืนยันตัวตน',
            ], 500);
        }
    }
}
