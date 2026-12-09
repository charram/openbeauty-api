<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\SuperAdminAccess;
use Closure;
use Illuminate\Http\Request;

class RequireSuperAdminOwner
{
    public function handle(Request $request, Closure $next)
    {
        $authenticated = $request->user();
        abort_unless($authenticated, 401);
        $current = User::find($authenticated->getAuthIdentifier());
        abort_unless(SuperAdminAccess::allows($current), 403);
        return $next($request);
    }
}
