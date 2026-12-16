<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\V1\CustomerSavedCardController as Cards;
Route::prefix('v1')->middleware(['auth:sanctum','throttle:30,1'])->group(function(){
 Route::get('payment-methods/cards',[Cards::class,'index']);
 Route::post('payment-methods/cards/register',[Cards::class,'create'])->middleware('throttle:5,1');
 Route::post('payment-methods/cards/{id}/remove',[Cards::class,'remove'])->whereUuid('id')->middleware('throttle:5,1');
});
Route::prefix('v1/card-registration')->middleware('throttle:20,1')->group(function(){
 Route::get('{id}',[Cards::class,'page'])->whereUuid('id');
 Route::post('{id}/complete',[Cards::class,'complete'])->whereUuid('id')->middleware('throttle:5,1');
});
