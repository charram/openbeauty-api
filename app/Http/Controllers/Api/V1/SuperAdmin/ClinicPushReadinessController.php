<?php

namespace App\Http\Controllers\Api\V1\SuperAdmin;

use App\Http\Controllers\Api\V1\ClinicPushController;
use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Support\BookingFlow;
use App\Support\ClinicPushControl;
use App\Support\ClinicPushRecipients;
use App\Support\PlatformActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Kreait\Firebase\Factory;
use Kreait\Firebase\Messaging\CloudMessage;
use Throwable;

final class ClinicPushReadinessController extends Controller
{
    public function index(): JsonResponse
    {
        $state = ClinicPushControl::state();
        $checks = ClinicPushController::providerChecks();
        $checks['runtime_control'] = $state !== null;

        return $this->result([
            'checks' => $checks,
            'paused' => $state === null ? null : (bool) $state->paused,
            'can_test' => $state !== null && !$state->paused && !in_array(false, $checks, true),
        ]);
    }

    public function send(Request $request, Clinic $clinic): JsonResponse
    {
        $owner = BookingFlow::user($request, 'owner');
        if (ClinicPushControl::state() === null || !ClinicPushController::configured()) {
            return $this->result(['result' => 'not_ready']);
        }
        $recipient = ClinicPushRecipients::eligible()->where('clinic_id', $clinic->getKey())
            ->orderByDesc('id')->first(['id', 'encrypted_token', 'updated_at']);
        if ($recipient === null) {
            return $this->result(['result' => 'no_device']);
        }

        try {
            $messaging = (new Factory())->withServiceAccount(config('services.firebase.credentials'))->createMessaging();
            if (!ClinicPushController::configured() || !ClinicPushRecipients::eligible()
                ->where('id', $recipient->id)->where('updated_at', $recipient->updated_at)->exists()) {
                return $this->result(['result' => 'not_ready']);
            }
            $messaging->send(CloudMessage::fromArray([
                'token' => Crypt::decryptString($recipient->encrypted_token),
                'data' => ['kind' => 'clinic_push_test'],
                'webpush' => ['headers' => ['TTL' => '120', 'Topic' => 'open-beauty-clinic-test']],
            ]));
        } catch (Throwable $error) {
            Log::warning('Clinic push test failed', ['exception' => get_class($error)]);
            return $this->result(['result' => 'provider_unconfirmed']);
        }

        try {
            PlatformActivity::record((int) $owner->id, (int) $clinic->getKey(), 'clinic_push.test_accepted');
        } catch (Throwable $error) {
            Log::warning('Clinic push test audit failed', ['exception' => get_class($error)]);
        }
        return $this->result(['result' => 'provider_accepted']);
    }

    private function result(array $data): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data])
            ->header('Cache-Control', 'private, no-store');
    }
}
