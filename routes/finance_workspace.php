<?php
use App\Http\Controllers\Api\V1\FinanceWorkspaceController;
use Illuminate\Support\Facades\Route;
Route::middleware(['auth:sanctum','throttle:120,1'])->group(function(){
    Route::get('v1/finance/bookings',[FinanceWorkspaceController::class,'customerIndex']);
    Route::get('v1/finance/bookings/{booking}',[FinanceWorkspaceController::class,'customerShow'])->whereNumber('booking');
    Route::get('v1/finance/activity',[FinanceWorkspaceController::class,'customerActivity']);
    Route::post('v1/finance/activity/{event}/read',[FinanceWorkspaceController::class,'customerRead'])->whereNumber('event');
    Route::get('v1/admin/clinics/{clinic}/finance/bookings',[FinanceWorkspaceController::class,'clinicIndex'])->whereNumber('clinic');
    Route::get('v1/admin/clinics/{clinic}/finance/bookings/{booking}',[FinanceWorkspaceController::class,'clinicShow'])->whereNumber(['clinic','booking']);
    Route::get('v1/admin/clinics/{clinic}/finance/activity',[FinanceWorkspaceController::class,'clinicActivity'])->whereNumber('clinic');
    Route::post('v1/admin/clinics/{clinic}/finance/activity/{event}/read',[FinanceWorkspaceController::class,'clinicRead'])->whereNumber(['clinic','event']);
    Route::get('v1/super-admin/finance/bookings',[FinanceWorkspaceController::class,'ownerIndex']);
    Route::get('v1/super-admin/finance/bookings/{booking}',[FinanceWorkspaceController::class,'ownerShow'])->whereNumber('booking');
    Route::get('v1/super-admin/finance/activity',[FinanceWorkspaceController::class,'ownerActivity']);
    Route::post('v1/super-admin/finance/activity/{event}/read',[FinanceWorkspaceController::class,'ownerRead'])->whereNumber('event');
});

Route::middleware(['auth:sanctum', \App\Http\Middleware\RequireSuperAdminOwner::class, 'throttle:120,1'])
    ->prefix('v1/super-admin/notification-center')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\V1\SuperAdmin\NotificationCenterController::class, 'index']);
        Route::post('{event}/read', [\App\Http\Controllers\Api\V1\SuperAdmin\NotificationCenterController::class, 'read'])->whereNumber('event');
        Route::post('{event}/dismiss', [\App\Http\Controllers\Api\V1\SuperAdmin\NotificationCenterController::class, 'dismiss'])->whereNumber('event');
    });
