<?php
use App\Http\Controllers\Api\V1\CommunitySafetyController as Safety;
use Illuminate\Support\Facades\Route;
Route::middleware(['auth:sanctum','throttle:30,1'])->prefix('v1/community')->group(function () {
    Route::post('report',[Safety::class,'report'])->middleware('throttle:10,1');
    Route::get('reports',[Safety::class,'mine']);
    Route::post('review-block',[Safety::class,'reviewBlock']);
    Route::post('chat-block',[Safety::class,'chatBlock']);
    Route::get('blocks',[Safety::class,'blocks']);
    Route::post('unblock',[Safety::class,'unblock']);
});
Route::middleware(['auth:sanctum','throttle:30,1'])->prefix('v1/super-admin/community-reports')->group(function () {
    Route::get('/',[Safety::class,'index']);
    Route::post('{report}',[Safety::class,'resolve'])->whereNumber('report');
    Route::post('{report}/account',[Safety::class,'restrictAccount'])->whereNumber('report');
});
