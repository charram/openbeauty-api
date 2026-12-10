<?php

use App\Http\Controllers\Api\V1\SuperAdmin\SessionController;
use App\Http\Controllers\Api\V1\SuperAdmin\PlatformController;
use App\Http\Middleware\RequireSuperAdminOwner;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/super-admin')
    ->middleware(['auth:sanctum', RequireSuperAdminOwner::class, 'throttle:120,1'])
    ->group(function () {
        Route::get('session', [SessionController::class, 'show']);
        Route::get('finance/overview', [\App\Http\Controllers\Api\V1\SuperAdmin\FinanceController::class, 'overview']);
        Route::get('finance/orders', [\App\Http\Controllers\Api\V1\SuperAdmin\FinanceController::class, 'index']);
        Route::post('finance/orders', [\App\Http\Controllers\Api\V1\SuperAdmin\FinanceController::class, 'store']);
        Route::get('finance/orders/{order}', [\App\Http\Controllers\Api\V1\SuperAdmin\FinanceController::class, 'show'])->whereNumber('order');
        Route::put('finance/orders/{order}/terms', [\App\Http\Controllers\Api\V1\SuperAdmin\FinanceController::class, 'terms'])->whereNumber('order');
        Route::get('dashboard/trend', [\App\Http\Controllers\Api\V1\SuperAdmin\DashboardController::class, 'trend']);
        Route::get('dashboard/records', [\App\Http\Controllers\Api\V1\SuperAdmin\DashboardController::class, 'records']);
        Route::get('overview', [PlatformController::class, 'overview']);
        Route::get('clinics', [PlatformController::class, 'clinics']);
        Route::get('clinics/{clinic}', [PlatformController::class, 'clinic']);
        Route::put('clinics/{clinic}/publication', [PlatformController::class, 'publication']);
    });

require __DIR__.'/finance_workspace.php';
