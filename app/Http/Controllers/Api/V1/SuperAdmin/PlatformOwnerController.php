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
use Illuminate\Support\Facades\Schema;

final class PlatformOwnerController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $actor = BookingFlow::user($request, 'owner');
        $row = SuperAdminAccess::current();
        return $this->respond([
            'user_id' => (int) $actor->id,
            'email' => $actor->email,
            'version' => $row ? (int) $row->version : null,
        ]);
    }

    public function transfer(Request $request): JsonResponse
    {
        $actor = BookingFlow::user($request, 'owner');
        $data = $request->validate([
            'target_id' => ['required', 'integer', 'min:1'],
            'target_email' => ['required', 'email', 'max:254'],
            'current_password' => ['required', 'string', 'max:1024'],
            'version' => ['required', 'integer', 'min:0'],
        ]);
        abort_unless(Schema::hasTable('platform_owner') && Schema::hasTable('platform_activity_events'),
            503, 'owner_transfer_not_ready');
        abort_if((int) $actor->id === (int) $data['target_id'], 422, 'owner_already_assigned');

        DB::transaction(function () use ($actor, $data) {
            $scope = DB::table('platform_owner')->where('id', 1);
            $row = (clone $scope)->lockForUpdate()->first();
            abort_unless($row, 503, 'owner_transfer_not_ready');
            $current = User::whereKey($actor->id)->lockForUpdate()->first();
            abort_unless(SuperAdminAccess::matches($current, (int) $row->user_id, $row->email), 403);
            abort_if((int) $row->version !== (int) $data['version'], 409, 'owner_changed');
            abort_unless(Hash::check($data['current_password'], (string) $current->getAuthPassword()),
                403, 'owner_password_invalid');
            $target = User::whereKey($data['target_id'])->lockForUpdate()->first();
            $email = strtolower($data['target_email']);
            abort_unless(SuperAdminAccess::matches($target, (int) $data['target_id'], $email)
                && !empty($target->getAuthPassword())
                && !empty($target->email_verified_at), 422, 'target_not_verified_super_admin');
            $scope->update([
                'user_id' => (int) $target->id, 'email' => $email, 'version' => (int) $row->version + 1,
            ]);
            PlatformActivity::record((int) $actor->id, (int) $target->id, 'platform_owner.transferred');
        }, 3);

        return $this->respond(['transferred' => true]);
    }

    private function respond(array $data): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data])->header('Cache-Control', 'no-store, private');
    }
}
