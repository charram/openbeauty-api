<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\V1\BookingFlowController as Flow;
Route::middleware(['auth:sanctum','throttle:120,1'])->group(function(){
    Route::post('v1/customer-push/devices', [\App\Http\Controllers\Api\V1\CustomerPushDeviceController::class, 'store'])
        ->middleware('throttle:10,1');
    Route::get('v1/super-admin/finance/orders/{order}/manual-payout',[\App\Http\Controllers\Api\V1\ManualClinicPayoutController::class,'ownerShow'])->whereNumber('order');
    Route::post('v1/super-admin/finance/orders/{order}/manual-payout',[\App\Http\Controllers\Api\V1\ManualClinicPayoutController::class,'store'])->whereNumber('order')->middleware('throttle:5,1');
    Route::get('v1/super-admin/finance/manual-payouts/{payout}/image',[\App\Http\Controllers\Api\V1\ManualClinicPayoutController::class,'ownerImage'])->whereNumber('payout');
    Route::get('v1/admin/clinics/{clinic}/finance/manual-payouts',[\App\Http\Controllers\Api\V1\ManualClinicPayoutController::class,'clinicIndex'])->whereNumber('clinic');
    Route::get('v1/admin/clinics/{clinic}/finance/manual-payouts/{payout}/image',[\App\Http\Controllers\Api\V1\ManualClinicPayoutController::class,'clinicImage'])->whereNumber(['clinic','payout']);
    Route::post('v1/admin/clinics/{clinic}/finance/manual-payouts/{payout}/confirm',[\App\Http\Controllers\Api\V1\ManualClinicPayoutController::class,'confirm'])->whereNumber(['clinic','payout'])->middleware('throttle:5,1');
    Route::get('v1/admin/clinics/{clinic}/finance/payout-account',[\App\Http\Controllers\Api\V1\ClinicPayoutAccountController::class,'show'])->whereNumber('clinic');
    Route::post('v1/admin/clinics/{clinic}/finance/payout-account',[\App\Http\Controllers\Api\V1\ClinicPayoutAccountController::class,'save'])->whereNumber('clinic')->middleware('throttle:10,1');
    Route::get('v1/super-admin/clinics/{clinic}/finance/payout-account',[\App\Http\Controllers\Api\V1\ClinicPayoutAccountController::class,'ownerShow'])->whereNumber('clinic');
    Route::get('v1/admin/clinics/{clinic}/finance/dashboard',[\App\Http\Controllers\Api\V1\ClinicFinanceDashboardController::class,'show'])->whereNumber('clinic');
    Route::get('v1/super-admin/booking-flow/receipt-issuer',[Flow::class,'issuerShow']);
    Route::post('v1/super-admin/booking-flow/receipt-issuer',[Flow::class,'issuer'])->middleware('throttle:10,1');
    Route::post('v1/super-admin/booking-flow/events/{event}/dismiss', [Flow::class, 'ownerDismiss'])->where('event', '[a-zA-Z0-9_]+');
    foreach (['customer'=>'v1','clinic'=>'v1/admin/clinics/{clinic}','owner'=>'v1/super-admin'] as $role=>$prefix) {
        Route::get($prefix.'/booking-flow/events',[Flow::class,$role.'Events']);
        Route::post($prefix.'/booking-flow/events/{event}/read',[Flow::class,$role.'Read'])->where('event','[a-zA-Z0-9_]+');
        Route::get($prefix.'/booking-flow/{booking}',[Flow::class,match($role){'customer'=>'show','clinic'=>'clinicShow',default=>'ownerShow'}])->whereNumber('booking');
        Route::post($prefix.'/booking-flow/{booking}/documents',[Flow::class,$role.'Documents'])->whereNumber('booking');
    }
    Route::post('v1/admin/clinics/{clinic}/booking-flow/{booking}/proposals',[Flow::class,'propose'])->whereNumber(['clinic','booking'])->middleware('throttle:20,1');
    Route::post('v1/booking-flow/{booking}/respond',[Flow::class,'respond'])->whereNumber('booking')->middleware('throttle:20,1');
    Route::post('v1/booking-flow/{booking}/cancel',[Flow::class,'cancel'])->whereNumber('booking')->middleware('throttle:20,1');
});
