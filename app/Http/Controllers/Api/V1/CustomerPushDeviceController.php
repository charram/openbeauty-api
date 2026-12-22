<?php

namespace App\Http\Controllers\Api\V1;

use App\Support\BookingFlow;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

final class CustomerPushDeviceController
{
    public function store(Request $request)
    {
        abort_unless(config('customer_push.enabled'), 503);
        BookingFlow::user($request, 'customer');
        $session = $request->user()->currentAccessToken();
        abort_unless($session instanceof PersonalAccessToken, 403);
        $data = $request->validate(['token' => ['required', 'string', 'max:4096']]);
        $token = $data['token'];
        DB::table('customer_push_devices')->upsert([[
            'token_hash' => hash('sha256', $token),
            'fcm_token' => $token,
            'access_token_id' => $session->getKey(),
            'updated_at' => now(),
        ]], ['token_hash'], ['fcm_token', 'access_token_id', 'updated_at']);

        return response()->noContent();
    }
}
