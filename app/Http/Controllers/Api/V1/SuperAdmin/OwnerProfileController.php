<?php

namespace App\Http\Controllers\Api\V1\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\BookingFlow;
use App\Support\PlatformActivity;
use App\Support\SuperAdminAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final class OwnerProfileController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return $this->profile(BookingFlow::user($request, 'owner'));
    }

    public function update(Request $request): JsonResponse
    {
        $actor = BookingFlow::user($request, 'owner');
        $input = $request->validate(['name' => ['required', 'string', 'max:120']]);
        $name = trim($input['name']);
        abort_if($name === '', 422, 'name_required');

        $current = DB::transaction(function () use ($actor, $name) {
            $user = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            abort_unless(SuperAdminAccess::allows($user), 403);
            if ($user->name !== $name) {
                $user->name = $name;
                $user->save();
                PlatformActivity::record((int) $user->id, (int) $user->id, 'platform_owner.profile_updated');
            }
            return $user;
        }, 3);

        return $this->profile($current);
    }

    public function password(Request $request): JsonResponse
    {
        $actor = BookingFlow::user($request, 'owner');
        $input = $request->validate([
            'current_password' => ['required', 'string', 'max:1024'],
            'password' => ['required', 'string', 'min:12', 'max:72', 'confirmed', 'different:current_password'],
        ]);
        abort_if(strlen($input['password']) > 72, 422, 'password_too_long');
        $token = $request->user()->currentAccessToken();
        abort_unless($token instanceof \Laravel\Sanctum\PersonalAccessToken, 403);

        DB::transaction(function () use ($actor, $input, $token) {
            $user = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            abort_unless(SuperAdminAccess::allows($user), 403);
            abort_unless(Hash::check($input['current_password'], (string) $user->getAuthPassword()), 422, 'invalid_current_password');
            $user->password = Hash::make($input['password']);
            $user->save();
            $user->tokens()->where('id', '<>', $token->getKey())->delete();
            PlatformActivity::record((int) $user->id, (int) $user->id, 'platform_owner.password_updated');
        }, 3);

        return $this->response(['updated' => true]);
    }

    private function profile(User $user): JsonResponse
    {
        return $this->response(['user' => $user->only(['id', 'name', 'email', 'phone', 'role'])]);
    }

    private function response(array $data): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data])->header('Cache-Control', 'no-store, private');
    }
}
