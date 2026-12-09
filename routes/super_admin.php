<?php

use App\Http\Controllers\Api\V1\SuperAdmin\SessionController;
use App\Http\Middleware\RequireSuperAdminOwner;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/super-admin')
    ->middleware(['auth:sanctum', RequireSuperAdminOwner::class, 'throttle:120,1'])
    ->group(function () {
        Route::get('session', [SessionController::class, 'show']);
    });
