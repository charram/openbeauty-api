<?php

namespace App\Http\Middleware;

use App\Models\Clinic;
use App\Models\User;
use App\Support\SuperAdminAccess;
use Closure;
use Illuminate\Http\Request;

final class EnforceApiBoundary
{
    public function handle(Request $request, Closure $next)
    {
        if (!$request->is('api/v1/admin', 'api/v1/admin/*',
            'api/v1/super-admin', 'api/v1/super-admin/*',
            'api/v1/finance', 'api/v1/finance/*',
            'api/v1/payment-methods/*')) {
            return $next($request);
        }

        $user = $request->user('sanctum');
        abort_unless($user instanceof User, 401);

        if ($request->is('api/v1/super-admin', 'api/v1/super-admin/*')) {
            abort_unless(SuperAdminAccess::allows($user), 403);
        } elseif ($request->is('api/v1/admin', 'api/v1/admin/*')) {
            abort_unless($user->isClinicAdmin() || SuperAdminAccess::allows($user), 403);
            $clinic = $request->route('clinic');
            if ($clinic !== null && $user->isClinicAdmin()) {
                $id = $clinic instanceof Clinic ? $clinic->getKey() : $clinic;
                abort_unless(is_scalar($id) && ctype_digit((string) $id), 404);
                abort_unless($user->clinics()->whereKey($id)
                    ->wherePivot('is_active', true)->exists(), 403);
            }
        } else {
            abort_unless($user->isCustomer(), 403);
        }
        return $next($request);
    }
}
