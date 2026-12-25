<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::view('/account-deletion', 'privacy.deletion');
Route::post('/account-deletion', [\App\Http\Controllers\Api\V1\AccountErasureController::class,'web'])->middleware('throttle:3,60');
Route::view('/privacy-policy', 'privacy.policy');
Route::view('/terms-of-service', 'privacy.terms');
