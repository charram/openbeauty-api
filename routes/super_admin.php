<?php

use App\Http\Controllers\Api\V1\SuperAdmin\SessionController;
use App\Http\Controllers\Api\V1\SuperAdmin\PlatformController;
use App\Http\Middleware\RequireSuperAdminOwner;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/super-admin')
    ->middleware(['auth:sanctum', RequireSuperAdminOwner::class, 'throttle:120,1'])
    ->group(function () {
        Route::get('session', [SessionController::class, 'show']);
        Route::get('dashboard/trend', [\App\Http\Controllers\Api\V1\SuperAdmin\DashboardController::class, 'trend']);
        Route::get('dashboard/records', [\App\Http\Controllers\Api\V1\SuperAdmin\DashboardController::class, 'records']);
        Route::get('overview', [PlatformController::class, 'overview']);
        Route::get('clinics', [PlatformController::class, 'clinics']);
        Route::get('clinics/{clinic}', [PlatformController::class, 'clinic']);
        Route::put('clinics/{clinic}/publication', [PlatformController::class, 'publication']);
    });
