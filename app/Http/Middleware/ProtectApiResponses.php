<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

final class ProtectApiResponses
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);
        if ($request->is('api', 'api/*')) {
            $response->headers->set('X-Content-Type-Options', 'nosniff');
            $response->headers->set('Cache-Control', 'private, no-store');
        }
        return $response;
    }
}
