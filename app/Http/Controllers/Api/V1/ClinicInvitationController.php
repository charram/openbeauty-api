<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\BookingFlow;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class ClinicInvitationController extends Controller
{
    public function create(Request $request): JsonResponse
    {
        $actor = BookingFlow::user($request, 'owner');
        $this->ready();
        $input = $request->validate([
            'email' => ['required', 'email', 'max:254'],
            'clinic_id' => ['required', 'integer', 'exists:clinics,id'],
        ]);
        $email = Str::lower(trim($input['email']));
        abort_if(User::whereRaw('LOWER(email) = ?', [$email])->exists(), 409, 'account_already_exists');

        $secret = bin2hex(random_bytes(24));
        $expires = now()->utc()->addHours(24);
        $now = now()->utc();
        DB::transaction(function () use ($actor, $input, $email, $secret, $expires, $now) {
            DB::table('clinic_admin_invitations')->upsert([[
                'email' => $email, 'clinic_id' => (int) $input['clinic_id'], 'created_by' => $actor->id,
                'token_hash' => hash('sha256', $secret), 'expires_at' => $expires,
                'accepted_at' => null, 'created_at' => $now, 'updated_at' => $now,
            ]], ['email'], ['clinic_id', 'created_by', 'token_hash', 'expires_at', 'accepted_at', 'updated_at']);
            \App\Support\PlatformActivity::record((int) $actor->id, (int) $input['clinic_id'], 'clinic_invitation.created');
        });

        return $this->response([
            'email' => $email, 'code' => $secret, 'expires_at' => $expires->toIso8601String(),
            'setup_url' => url('/api/v1/clinic-admin-setup'),
        ], 201);
    }

    public function accept(Request $request): JsonResponse
    {
        $this->ready();
        $input = $request->validate([
            'email' => ['required', 'email', 'max:254'],
            'code' => ['required', 'string', 'regex:/^[0-9a-f]{48}$/D'],
            'name' => ['required', 'string', 'max:120'],
            'password' => ['required', 'string', 'min:12', 'max:72', 'confirmed'],
        ]);
        abort_if(strlen($input['password']) > 72, 422, 'password_too_long');
        $email = Str::lower(trim($input['email']));
        DB::transaction(function () use ($email, $input) {
            $scope = DB::table('clinic_admin_invitations')->where('email', $email);
            $invite = (clone $scope)->lockForUpdate()->first();
            abort_unless($invite && $invite->accepted_at === null &&
                CarbonImmutable::parse($invite->expires_at, 'UTC')->isFuture() &&
                hash_equals($invite->token_hash, hash('sha256', $input['code'])), 404, 'invitation_invalid');
            abort_if(User::whereRaw('LOWER(email) = ?', [$email])->exists(), 409, 'account_already_exists');

            $account = new User();
            $account->name = $input['name'];
            $account->email = $email;
            $account->password = $input['password'];
            $account->role = User::ROLE_CLINIC_ADMIN;
            $account->clinic_invite_accepted_at = now()->utc();
            $account->save();
            $account->clinics()->attach($invite->clinic_id, ['is_active' => true]);
            $scope->update(['accepted_at' => now()->utc(), 'updated_at' => now()->utc()]);
            \App\Support\PlatformActivity::record((int) $account->id, (int) $invite->clinic_id, 'clinic_invitation.accepted');
        }, 3);

        return $this->response(['accepted' => true], 201);
    }

    private function ready(): void
    {
        abort_unless(Schema::hasTable('clinic_admin_invitations'), 503, 'invitation_setup_required');
    }

    private function response(array $data, int $status): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data], $status)
            ->header('Cache-Control', 'no-store, private');
    }
}
