<?php

namespace App\Http\Controllers\Api\V1\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\SuperAdminAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SessionController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        // Re-read the role from the database. The client cannot supply this role.
        $user = $request->user();
        abort_unless($user, 401);
        $current = User::find($user->getAuthIdentifier());
        abort_unless(SuperAdminAccess::allows($current), 403);

        return response()->json([
            'success' => true,
            'data' => ['user' => [
                'id' => $current->id,
                'name' => $current->name,
                'email' => $current->email,
                'role' => $current->role,
            ]],
        ])->header('Cache-Control', 'no-store, private');
    }
}
