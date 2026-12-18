<?php

namespace App\Http\Controllers\Api\V1\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Models\User;
use App\Support\BookingFlow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ClinicAccessController extends Controller
{
    public function index(Request $request, User $user): JsonResponse
    {
        BookingFlow::user($request, 'owner');
        abort_unless($user->isClinicAdmin(), 404);
        $filters = $request->validate(['page' => ['sometimes','integer','min:1']]);
        $page = DB::table('clinics as c')
            ->leftJoin('clinic_user as member', function ($join) use ($user) {
                $join->on('member.clinic_id', '=', 'c.id')->where('member.user_id', $user->id);
            })
            ->orderBy('c.name')->orderBy('c.id')
            ->paginate(25, ['c.id as clinic_id','c.name','member.is_active'], 'page', $filters['page'] ?? 1);
        return $this->response([
            'user_id' => (int) $user->id,
            'clinics' => $page->getCollection()->map(fn ($row) => [
                'clinic_id' => (int) $row->clinic_id, 'name' => $row->name,
                'active' => in_array($row->is_active, [true, 1, '1', 't'], true),
            ])->values(),
            'has_more' => $page->hasMorePages(),
        ]);
    }

    public function update(Request $request, User $user, Clinic $clinic): JsonResponse
    {
        $actor = BookingFlow::user($request, 'owner');
        $data = $request->validate([
            'active' => ['required','boolean'],
            'expected_active' => ['required','boolean'],
        ]);
        abort_unless(Schema::hasTable('clinic_access_events'), 503, 'clinic_access_audit_not_ready');
        $active = (bool) $data['active'];
        DB::transaction(function () use ($user, $clinic, $actor, $data, $active) {
            $account = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_unless($account->isClinicAdmin(), 404);
            $membership = DB::table('clinic_user')->where('clinic_id', $clinic->id)->where('user_id', $user->id);
            $existing = (clone $membership)->lockForUpdate()->first();
            $current = in_array($existing?->is_active, [true, 1, '1', 't'], true);
            if ($current === $active) return;
            abort_unless($current === (bool) $data['expected_active'], 409, 'membership_changed');

            $now = now();
            if ($existing) {
                $membership->update(['is_active' => $active, 'updated_at' => $now]);
            } else {
                DB::table('clinic_user')->insert([
                    'clinic_id' => $clinic->id, 'user_id' => $user->id,
                    'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            DB::table('clinic_access_events')->insert([
                'clinic_id' => $clinic->id, 'user_id' => $user->id, 'actor_id' => $actor->id,
                'action' => $active ? 'clinic_access_granted' : 'clinic_access_revoked',
                'created_at' => $now,
            ]);
        }, 3);
        return $this->response([
            'user_id' => (int) $user->id, 'clinic_id' => (int) $clinic->id, 'active' => $active,
        ]);
    }

    private function response(array $data): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data])->header('Cache-Control', 'no-store, private');
    }
}
