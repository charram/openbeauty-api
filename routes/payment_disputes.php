<?php

use App\Http\Controllers\Api\V1\SuperAdmin\PaymentDisputeController;
use App\Http\Middleware\RequireSuperAdminOwner;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/super-admin/finance/orders/{order}')
    ->middleware(['auth:sanctum', RequireSuperAdminOwner::class, 'throttle:20,1'])
    ->where(['order' => '[0-9]+'])
    ->group(function () {
        Route::get('paypal-disputes', [PaymentDisputeController::class, 'paypalIndex']);
        Route::get('paypal-disputes/{dispute}', [PaymentDisputeController::class, 'paypalShow']);
        Route::post('paypal-disputes/{dispute}/evidence', [PaymentDisputeController::class, 'paypalEvidence']);
        Route::get('omise-disputes', [PaymentDisputeController::class, 'omiseIndex']);
        Route::get('omise-disputes/{dispute}', [PaymentDisputeController::class, 'omiseShow']);
        Route::post('omise-disputes/{dispute}/evidence', [PaymentDisputeController::class, 'omiseEvidence']);
    });
