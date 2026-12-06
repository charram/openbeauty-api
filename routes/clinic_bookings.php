<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\V1\ClinicBookingController;
Route::prefix('v1')->middleware('auth:sanctum')->group(function(){
 Route::get('bookings',[ClinicBookingController::class,'mine']);
 Route::post('bookings',[ClinicBookingController::class,'store'])->middleware('throttle:10,1');
 Route::get('admin/clinics/{clinic}/bookings',[ClinicBookingController::class,'clinic']);
 Route::patch('admin/clinics/{clinic}/bookings/{booking}',[ClinicBookingController::class,'decide'])->whereNumber('booking')->middleware('throttle:30,1');
});
