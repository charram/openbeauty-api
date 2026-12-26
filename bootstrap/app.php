<?php

use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(\App\Http\Middleware\ProtectApiResponses::class);
        $middleware->api(append: [\App\Http\Middleware\EnforceApiBoundary::class]);

        // API ไม่ต้อง Redirect ไปหน้า login
        $middleware->redirectGuestsTo(
            fn (Request $request) => $request->is('api/*')
                ? null
                : '/login'
        );

    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->respond(function (\Symfony\Component\HttpFoundation\Response $response) {
            if (request()->is('api', 'api/*')) {
                $response->headers->set('Cache-Control', 'private, no-store');
                $response->headers->set('X-Content-Type-Options', 'nosniff');
            }
            return $response;
        });

        // API ต้องตอบกลับ JSON เสมอ
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request, \Throwable $e): bool =>
                $request->is('api/*') || $request->expectsJson(),
        );

        // ไม่มี Sanctum Token ให้ตอบ HTTP 401
        $exceptions->render(
            function (AuthenticationException $e, Request $request) {

                if ($request->is('api/*')) {
                    return response()->json([
                        'message' => 'Unauthenticated.',
                    ], 401);
                }

                return null;
            }
        );

    })->create();