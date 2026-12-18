<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Support\BookingFlow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ClinicMembersController extends Controller
{
    public function __invoke(Request $request, Clinic $clinic): JsonResponse
    {
        BookingFlow::user($request, 'clinic', (int) $clinic->id);
        $input = $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        $members = $clinic->users()->wherePivot('is_active', true)
            ->where('users.role', 'clinic_admin')
            ->orderBy('users.name')->orderBy('users.id')
            ->paginate(30, ['users.id', 'users.name', 'users.role'], 'page', $input['page'] ?? 1);

        return response()->json(['success' => true, 'data' => [
            'clinic_id' => (int) $clinic->id,
            'members' => $members->getCollection()->map(fn ($user) => $user->only(['id','name','role']))->values()->all(),
            'has_more' => $members->hasMorePages(),
        ]])->header('Cache-Control', 'no-store, private');
    }
}
