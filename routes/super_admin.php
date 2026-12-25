<?php

use App\Http\Controllers\Api\V1\SuperAdmin\SessionController;
use App\Http\Controllers\Api\V1\SuperAdmin\PlatformController;
use App\Http\Middleware\RequireSuperAdminOwner;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/super-admin')
    ->middleware(['auth:sanctum', RequireSuperAdminOwner::class, 'throttle:120,1'])
    ->group(function () {
        Route::post('account-erasure/{id}/execute', [\App\Http\Controllers\Api\V1\AccountErasureController::class, 'execute'])->whereNumber('id')->middleware('throttle:5,1');
        Route::get('account-erasure/{id}/preflight', [\App\Http\Controllers\Api\V1\AccountErasureController::class, 'preflight'])->whereNumber('id')->middleware('throttle:20,1');
        Route::get('account-erasure', [\App\Http\Controllers\Api\V1\AccountErasureController::class, 'index']);
        Route::post('account-erasure/{id}', [\App\Http\Controllers\Api\V1\AccountErasureController::class, 'review'])->whereNumber('id')->middleware('throttle:20,1');
        Route::get('platform-owner', [\App\Http\Controllers\Api\V1\SuperAdmin\PlatformOwnerController::class, 'show']);
        Route::post('platform-owner/transfer', [\App\Http\Controllers\Api\V1\SuperAdmin\PlatformOwnerController::class, 'transfer'])
            ->middleware('throttle:3,1');
        Route::get('profile', [\App\Http\Controllers\Api\V1\SuperAdmin\OwnerProfileController::class, 'show']);
        Route::post('profile', [\App\Http\Controllers\Api\V1\SuperAdmin\OwnerProfileController::class, 'update'])
            ->middleware('throttle:10,1');
        Route::post('profile/password', [\App\Http\Controllers\Api\V1\SuperAdmin\OwnerProfileController::class, 'password'])
            ->middleware('throttle:3,1');
        Route::get('session', [SessionController::class, 'show']);
        Route::post('clinic-invitations', [\App\Http\Controllers\Api\V1\ClinicInvitationController::class, 'create'])
            ->middleware('throttle:10,1');
        Route::post('reviews/{review}/visibility', [\App\Http\Controllers\Api\V1\ClinicEngagementController::class, 'moderateReview'])
            ->whereNumber('review')->middleware('throttle:20,1');
        Route::get('complaints', [\App\Http\Controllers\Api\V1\BookingComplaintController::class, 'index']);
        Route::post('complaints/{complaint}', [\App\Http\Controllers\Api\V1\BookingComplaintController::class, 'update'])->whereNumber('complaint')->middleware('throttle:20,1');
        Route::get('finance/refund-cases', [\App\Http\Controllers\Api\V1\SuperAdmin\RefundCaseController::class, 'index']);
        Route::post('finance/refund-cases', [\App\Http\Controllers\Api\V1\SuperAdmin\RefundCaseController::class, 'store'])->middleware('throttle:20,1');
        Route::post('finance/refund-cases/{case}', [\App\Http\Controllers\Api\V1\SuperAdmin\RefundCaseController::class, 'transition'])->whereNumber('case')->middleware('throttle:20,1');
        Route::get('finance/report', \App\Http\Controllers\Api\V1\SuperAdmin\FinanceReportController::class);
        Route::get('finance/overview', [\App\Http\Controllers\Api\V1\SuperAdmin\FinanceController::class, 'overview']);
        Route::get('finance/orders', [\App\Http\Controllers\Api\V1\SuperAdmin\FinanceController::class, 'index']);
        Route::post('finance/orders', [\App\Http\Controllers\Api\V1\SuperAdmin\FinanceController::class, 'store']);
        Route::get('finance/orders/{order}', [\App\Http\Controllers\Api\V1\SuperAdmin\FinanceController::class, 'show'])->whereNumber('order');
        Route::put('finance/orders/{order}/terms', [\App\Http\Controllers\Api\V1\SuperAdmin\FinanceController::class, 'terms'])->whereNumber('order');
        Route::get('dashboard/queues', [\App\Http\Controllers\Api\V1\SuperAdmin\DashboardController::class, 'queues']);
        Route::get('dashboard/popular-services', [\App\Http\Controllers\Api\V1\SuperAdmin\DashboardController::class, 'popularServices']);
        Route::get('dashboard/trend', [\App\Http\Controllers\Api\V1\SuperAdmin\DashboardController::class, 'trend']);
        Route::get('dashboard/records', [\App\Http\Controllers\Api\V1\SuperAdmin\DashboardController::class, 'records']);
        Route::get('master-data', [\App\Http\Controllers\Api\V1\SuperAdmin\MasterDataController::class, 'index']);
        Route::post('master-data/service-categories', [\App\Http\Controllers\Api\V1\SuperAdmin\MasterDataController::class, 'save'])
            ->middleware('throttle:20,1');
        Route::post('master-data/references/{kind}', [\App\Http\Controllers\Api\V1\SuperAdmin\MasterDataController::class, 'saveReference'])
            ->whereIn('kind', ['country', 'clinic_type'])->middleware('throttle:20,1');
        Route::get('overview', [PlatformController::class, 'overview']);
        Route::get('role-access', [\App\Http\Controllers\Api\V1\SuperAdmin\OperationalConsoleController::class, 'roleAccess']);
        Route::get('users', [\App\Http\Controllers\Api\V1\SuperAdmin\OperationalConsoleController::class, 'users']);
        Route::get('users/{user}/clinic-access', [\App\Http\Controllers\Api\V1\SuperAdmin\ClinicAccessController::class, 'index'])->whereNumber('user');
        Route::post('users/{user}/clinic-access/{clinic}', [\App\Http\Controllers\Api\V1\SuperAdmin\ClinicAccessController::class, 'update'])
            ->whereNumber(['user','clinic'])->middleware('throttle:20,1');
        Route::get('audit-events', [\App\Http\Controllers\Api\V1\SuperAdmin\OperationalConsoleController::class, 'audit']);
        Route::get('runtime-settings/clinic-push/readiness', [\App\Http\Controllers\Api\V1\SuperAdmin\ClinicPushReadinessController::class, 'index']);
        Route::post('runtime-settings/clinic-push/test/{clinic}', [\App\Http\Controllers\Api\V1\SuperAdmin\ClinicPushReadinessController::class, 'send'])
            ->whereNumber('clinic')->middleware('throttle:3,1');
        Route::get('runtime-settings/readiness', [\App\Http\Controllers\Api\V1\SuperAdmin\OperationalConsoleController::class, 'readiness']);
        Route::get('runtime-settings', [\App\Http\Controllers\Api\V1\SuperAdmin\OperationalConsoleController::class, 'settings']);
        Route::post('runtime-settings/finance', [\App\Http\Controllers\Api\V1\SuperAdmin\OperationalConsoleController::class, 'updateFinanceControl'])
            ->middleware('throttle:10,1');
        Route::post('runtime-settings/bookings', [\App\Http\Controllers\Api\V1\SuperAdmin\OperationalConsoleController::class, 'updateBookingControl'])
            ->middleware('throttle:10,1');
        Route::post('runtime-settings/clinic-push', [\App\Http\Controllers\Api\V1\SuperAdmin\OperationalConsoleController::class, 'updatePush'])
            ->middleware('throttle:10,1');
        Route::get('clinics', [PlatformController::class, 'clinics']);
        Route::get('clinics/{clinic}', [PlatformController::class, 'clinic']);
        Route::post('clinics/{clinic}/catalog-moderation', [\App\Http\Controllers\Api\V1\SuperAdmin\CatalogModerationController::class, 'update'])
            ->whereNumber('clinic')->middleware('throttle:20,1');
        Route::put('clinics/{clinic}/publication', [PlatformController::class, 'publication']);
    });

require __DIR__.'/finance_workspace.php';

require __DIR__.'/payment_disputes.php';
