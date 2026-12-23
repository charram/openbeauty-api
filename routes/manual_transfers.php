<?php
use App\Http\Middleware\RequireSuperAdminOwner;
use Illuminate\Support\Facades\Route;
// Manual bank transfer evidence: customers only see their own orders.
Route::prefix('v1/finance')->middleware(['auth:sanctum','throttle:30,1'])->group(function () {
    Route::get('orders', [\App\Http\Controllers\Api\V1\ManualTransferController::class, 'mine']);
    Route::get('orders/{order}/promptpay', [\App\Http\Controllers\Api\V1\ManualTransferController::class, 'promptPay'])->whereNumber('order');
    Route::get('transfer-instructions', [\App\Http\Controllers\Api\V1\ManualTransferController::class, 'instructions']);
    Route::post('orders/{order}/transfer-evidence', [\App\Http\Controllers\Api\V1\ManualTransferController::class, 'submit'])->whereNumber('order')->middleware('throttle:5,1');
});
Route::prefix('v1/super-admin/finance')->middleware(['auth:sanctum',RequireSuperAdminOwner::class,'throttle:60,1'])->group(function () {
    Route::get('promptpay-control', [\App\Http\Controllers\Api\V1\PromptPayControlController::class, 'show']);
    Route::post('promptpay-control', [\App\Http\Controllers\Api\V1\PromptPayControlController::class, 'save']);
    Route::get('transfer-evidence', [\App\Http\Controllers\Api\V1\ManualTransferController::class, 'queue']);
    Route::get('transfer-evidence/{evidence}', [\App\Http\Controllers\Api\V1\ManualTransferController::class, 'detail'])->whereNumber('evidence');
    Route::post('orders/{order}/transfer-evidence', [\App\Http\Controllers\Api\V1\ManualTransferController::class, 'submit'])->whereNumber('order')->middleware('throttle:5,1');
    Route::post('transfer-evidence/{evidence}/decision', [\App\Http\Controllers\Api\V1\ManualTransferController::class, 'decide'])->whereNumber('evidence')->middleware('throttle:10,1');
});
