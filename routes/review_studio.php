<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\V1\ReviewStudioController as Studio;
Route::middleware('throttle:60,1')->group(function(){
    Route::get('v1/review-studio/customer-reviews',[Studio::class,'publicFeedback']);
    Route::get('v1/clinic-showcases',[Studio::class,'publicIndex']);
    Route::get('v1/clinic-showcases/{post}',[Studio::class,'publicShow'])->whereNumber('post');
    Route::get('v1/clinics/{clinic}/review-studio/reviews',[Studio::class,'publicReviews'])->whereNumber('clinic');
});
Route::middleware(['auth:sanctum','throttle:60,1'])->group(function(){
    $base='v1/admin/clinics/{clinic}/review-studio';
    Route::get($base,[Studio::class,'dashboard'])->whereNumber('clinic');
    Route::get($base.'/posts',[Studio::class,'clinicPosts'])->whereNumber('clinic');
    Route::post($base.'/posts',[Studio::class,'save'])->whereNumber('clinic')->middleware('throttle:10,1');
    Route::post($base.'/posts/{post}',[Studio::class,'save'])->whereNumber(['clinic','post'])->middleware('throttle:10,1');
    Route::post($base.'/posts/{post}/state',[Studio::class,'state'])->whereNumber(['clinic','post']);
    Route::get($base.'/reviews',[Studio::class,'reviews'])->whereNumber('clinic');
    Route::post($base.'/reviews/{review}/reply',[Studio::class,'reply'])->whereNumber(['clinic','review']);
    Route::get($base.'/invitations',[Studio::class,'invites'])->whereNumber('clinic');
    Route::post($base.'/invitations/{booking}',[Studio::class,'invite'])->whereNumber(['clinic','booking']);
    Route::get('v1/super-admin/review-studio/posts',[Studio::class,'ownerPosts']);
    Route::post('v1/super-admin/review-studio/posts/{post}/moderate',[Studio::class,'moderate'])->whereNumber('post');
});
