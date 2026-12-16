<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\V1\GatewayPaymentController as Gateway;
Route::prefix('v1')->middleware(['auth:sanctum','throttle:30,1'])->group(function(){
 Route::get('gateway-checkout/options',[Gateway::class,'options']);
 Route::post('bookings/{booking}/gateway-checkout',[Gateway::class,'create'])->whereNumber('booking')->middleware('throttle:5,1');
 Route::post('gateway-checkout/{id}/cancel',[Gateway::class,'cancel'])->whereUuid('id');
 Route::post('gateway-checkout/{id}/check',[Gateway::class,'check'])->whereUuid('id')->middleware('throttle:10,1');
});
Route::prefix('v1/gateway-checkout')->middleware('throttle:20,1')->group(function(){
 Route::get('{id}',[Gateway::class,'page'])->whereUuid('id');
 Route::post('{id}/start',[Gateway::class,'start'])->whereUuid('id')->middleware('throttle:5,1');
});

Route::post('v1/gateway-webhooks/{provider}',[Gateway::class,'webhook'])->whereIn('provider',['omise','paypal'])->middleware('throttle:120,1');
Route::prefix('v1/super-admin/finance')->middleware(['auth:sanctum','throttle:60,1'])->group(function(){
 Route::get('orders/{order}/gateway',[\App\Http\Controllers\Api\V1\GatewaySettlementController::class,'show'])->whereNumber('order');
 Route::post('orders/{order}/gateway/recover',[\App\Http\Controllers\Api\V1\GatewaySettlementController::class,'recover'])->whereNumber('order');
 Route::post('orders/{order}/gateway/refresh',[\App\Http\Controllers\Api\V1\GatewaySettlementController::class,'refresh'])->whereNumber('order');
 Route::post('orders/{order}/gateway/settlement',[\App\Http\Controllers\Api\V1\GatewaySettlementController::class,'settle'])->whereNumber('order')->middleware('throttle:5,1');
});
