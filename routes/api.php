<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

use App\Http\Controllers\Api\ClinicController;
use App\Http\Controllers\Api\BranchController;
use App\Http\Controllers\Api\ServiceController;
use App\Http\Controllers\Api\PromotionController;
use App\Http\Controllers\Api\AppointmentController;

use App\Http\Controllers\Api\V1\Auth\AuthController;
use App\Http\Controllers\Api\V1\Auth\OtpController;
use App\Http\Controllers\Api\V1\Auth\FirebaseAuthController;
use App\Http\Controllers\Api\V1\Auth\PasswordSetupController;
use App\Http\Controllers\Api\V1\Auth\SocialAuthController;

use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\ProfilePhoneController;
use App\Http\Controllers\Api\V1\Admin\ClinicManagementController;

/*
|--------------------------------------------------------------------------
| OpenBeauty API
|--------------------------------------------------------------------------
*/

Route::get('/', function () {
    return response()->json([
        'status' => 'success',
        'message' => 'OpenBeauty API is running',
        'version' => '1.0.0',
    ]);
});

/*
|--------------------------------------------------------------------------
| Public APIs
|--------------------------------------------------------------------------
*/

Route::apiResource('clinics', ClinicController::class)->only(['index', 'show']);

Route::prefix('v1')->group(function () {
    Route::get('/clinics', [ClinicController::class, 'index']);
});

// Legacy unimplemented resource disabled.




/*
|--------------------------------------------------------------------------
| Protected APIs
|--------------------------------------------------------------------------
*/

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/user', function (Request $request) {
        return $request->user();
    });
});

/*
|--------------------------------------------------------------------------
| OpenBeauty Authentication API v1
|--------------------------------------------------------------------------
*/

Route::prefix('v1/auth')->group(function () {

    /*
    |--------------------------------------------------------------------------
    | Public Authentication Routes
    |--------------------------------------------------------------------------
    */

    // Register with email and password
    Route::post('/register', [AuthController::class, 'register'])
        ->middleware('throttle:5,1');

    // Login with email and password
    Route::post('/login', [AuthController::class, 'login'])
        ->middleware('throttle:10,1');

    // Request email OTP
    Route::post('/otp/request', [OtpController::class, 'requestOtp'])
        ->middleware('throttle:5,1');

    // Verify email OTP
    Route::post('/otp/verify', [OtpController::class, 'verifyOtp'])
        ->middleware('throttle:10,1');

    /*
    |--------------------------------------------------------------------------
    | Firebase Phone Authentication
    |--------------------------------------------------------------------------
    |
    | Flutter verifies the phone OTP with Firebase.
    | Laravel verifies the Firebase ID Token.
    | Supabase stores the user.
    | Laravel Sanctum issues the API token.
    |
    */

    Route::post('/firebase/verify', [FirebaseAuthController::class, 'verify'])
        ->middleware('throttle:10,1');

    /*
    |--------------------------------------------------------------------------
    | Firebase Social Authentication
    |--------------------------------------------------------------------------
    |
    | Supported providers:
    | - Google
    | - Facebook
    | - Apple
    |
    */

    Route::post('/social/firebase', [SocialAuthController::class, 'login'])
        ->middleware('throttle:10,1');

    /*
    |--------------------------------------------------------------------------
    | Protected Authentication Routes
    |--------------------------------------------------------------------------
    */

    Route::middleware('auth:sanctum')->group(function () {

        // Current authenticated user
        Route::get('/me', [AuthController::class, 'me']);

        // Logout
        Route::post('/logout', [AuthController::class, 'logout']);

        // Set password after Firebase phone verification
        Route::post('/password/setup', [PasswordSetupController::class, 'setup']);
    });
});

/*
|--------------------------------------------------------------------------
| OpenBeauty Profile API v1
|--------------------------------------------------------------------------
|
| Requires Laravel Sanctum authentication.
|
*/

Route::prefix('v1')
    ->middleware('auth:sanctum')
    ->group(function () {

        // Get current user profile
        Route::get('/profile', [ProfileController::class, 'show']);
        Route::get('/profile/deletion-request', [\App\Http\Controllers\Api\V1\AccountErasureController::class, 'status']);
        Route::post('/profile/deletion-request', [\App\Http\Controllers\Api\V1\AccountErasureController::class, 'store'])->middleware('throttle:5,1');
        Route::post('/profile/deletion-request/reauthenticate', [\App\Http\Controllers\Api\V1\AccountErasureController::class, 'reauthenticate'])->middleware('throttle:5,1');

        // Update current user profile
        Route::put('/profile', [ProfileController::class, 'update']);

        // Upload current user's profile avatar
        Route::post('/profile/avatar', [ProfileController::class, 'uploadAvatar'])
            ->middleware('throttle:10,1');

        // Link a Firebase-verified phone to the current user
        Route::post('/profile/phone/verify', [ProfilePhoneController::class, 'verify'])
            ->middleware('throttle:5,1');
    });

/*
|--------------------------------------------------------------------------
| Clinic Management API v1
|--------------------------------------------------------------------------
|
| Sanctum authenticates the user.
| ClinicManagementController checks roles and clinic memberships.
|
*/

Route::prefix('v1/admin')
    ->middleware('auth:sanctum')
    ->group(function () {
        Route::get('/clinics', [ClinicManagementController::class, 'index']);
    });Route::prefix('v1/admin')
    ->middleware('auth:sanctum')
    ->group(function () {
        Route::get('/clinics', [ClinicManagementController::class, 'index']);

        Route::post('/clinics', [ClinicManagementController::class, 'store'])
            ->middleware('throttle:5,1');
    });

Route::post(
    'v1/admin/clinics/{clinic}/cover',
    [\App\Http\Controllers\Api\V1\Admin\ClinicCoverController::class, 'store']
)->middleware(['auth:sanctum', 'throttle:10,1']);

Route::middleware('auth:sanctum')->group(function () {
 Route::get('v1/admin/clinics/{clinic}/content', [\App\Http\Controllers\Api\V1\Admin\ClinicContentController::class, 'show']);
 Route::post('v1/admin/clinics/{clinic}/content', [\App\Http\Controllers\Api\V1\Admin\ClinicContentController::class, 'save'])->middleware('throttle:10,1');
});
Route::get('v1/clinics/{clinic}', [\App\Http\Controllers\Api\ClinicController::class, 'show']);

Route::put('v1/admin/clinics/{clinic}/publication', [\App\Http\Controllers\Api\V1\Admin\ClinicContentController::class, 'publish'])
    ->middleware(['auth:sanctum', 'throttle:10,1']);

require __DIR__.'/clinic_bookings.php';
Route::get('v1/clinic-admin-setup', fn () => response()->view('clinic-admin-setup')
    ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer'))->middleware('throttle:30,1');
Route::post('v1/clinic-admin-setup', [\App\Http\Controllers\Api\V1\ClinicInvitationController::class, 'accept'])
    ->middleware('throttle:5,1');
Route::get('v1/bookings/{booking}/complaint', [\App\Http\Controllers\Api\V1\BookingComplaintController::class, 'customer'])
    ->whereNumber('booking')->middleware(['auth:sanctum','throttle:60,1']);
Route::post('v1/bookings/{booking}/complaint', [\App\Http\Controllers\Api\V1\BookingComplaintController::class, 'customer'])
    ->whereNumber('booking')->middleware(['auth:sanctum','throttle:10,1']);
Route::middleware(['auth:sanctum','throttle:60,1'])->group(function () {
    Route::get('v1/clinics/{clinic}/chat', [\App\Http\Controllers\Api\V1\ClinicChatController::class, 'customer'])->whereNumber('clinic');
    Route::post('v1/clinics/{clinic}/chat', [\App\Http\Controllers\Api\V1\ClinicChatController::class, 'customer'])->whereNumber('clinic')->middleware('throttle:20,1');
    Route::get('v1/admin/clinics/{clinic}/chat', [\App\Http\Controllers\Api\V1\ClinicChatController::class, 'inbox'])->whereNumber('clinic');
    Route::get('v1/admin/clinics/{clinic}/chat/{customer}', [\App\Http\Controllers\Api\V1\ClinicChatController::class, 'clinic'])->whereNumber(['clinic','customer']);
    Route::post('v1/admin/clinics/{clinic}/chat/{customer}', [\App\Http\Controllers\Api\V1\ClinicChatController::class, 'clinic'])->whereNumber(['clinic','customer'])->middleware('throttle:20,1');
});
Route::middleware(['auth:sanctum','throttle:20,1'])->group(function () {
    Route::post('v1/bookings/{booking}/archive', [\App\Http\Controllers\Api\V1\BookingFlowController::class, 'customerArchive'])->whereNumber('booking');
    Route::post('v1/booking-flow/events/read-all', [\App\Http\Controllers\Api\V1\BookingFlowController::class, 'customerReadAll']);
});
Route::get('v1/admin/clinics/{clinic}/members', \App\Http\Controllers\Api\V1\Admin\ClinicMembersController::class)
    ->whereNumber('clinic')->middleware(['auth:sanctum','throttle:60,1']);
Route::post('v1/admin/clinics/{clinic}/bookings', [\App\Http\Controllers\Api\V1\ClinicBookingController::class, 'createForClinic'])
    ->whereNumber('clinic')->middleware(['auth:sanctum','throttle:10,1']);

require __DIR__.'/super_admin.php';

require __DIR__.'/booking_flow.php';

require __DIR__.'/manual_transfers.php';

require __DIR__.'/payment_gateway.php';

require __DIR__.'/customer_saved_cards.php';

Route::get('v1/clinic-reference-options', [\App\Http\Controllers\Api\V1\SuperAdmin\MasterDataController::class, 'publicReferences'])
    ->middleware('throttle:60,1');
Route::get('v1/treatment-categories', [\App\Http\Controllers\Api\V1\SuperAdmin\MasterDataController::class, 'publicIndex'])
    ->middleware('throttle:60,1');
Route::get('v1/treatments', \App\Http\Controllers\Api\V1\TreatmentCatalogController::class)->middleware('throttle:60,1');

Route::get('v1/clinics/{clinic}/reviews', [\App\Http\Controllers\Api\V1\ClinicEngagementController::class, 'publicReviews'])
    ->whereNumber('clinic')->middleware('throttle:60,1');

Route::middleware(['auth:sanctum', 'throttle:60,1'])->group(function () {
    Route::get('v1/clinic-favorites', [\App\Http\Controllers\Api\V1\ClinicEngagementController::class, 'favoriteIndex']);
    Route::get('v1/clinics/{clinic}/favorite', [\App\Http\Controllers\Api\V1\ClinicEngagementController::class, 'favorite'])->whereNumber('clinic');
    Route::put('v1/clinics/{clinic}/favorite', [\App\Http\Controllers\Api\V1\ClinicEngagementController::class, 'saveFavorite'])->whereNumber('clinic');
    Route::get('v1/admin/clinics/{clinic}/reviews', [\App\Http\Controllers\Api\V1\ClinicEngagementController::class, 'clinicReviews'])->whereNumber('clinic');
    Route::get('v1/super-admin/clinics/{clinic}/reviews', [\App\Http\Controllers\Api\V1\ClinicEngagementController::class, 'ownerReviews'])->whereNumber('clinic');
    Route::get('v1/super-admin/reviews', [\App\Http\Controllers\Api\V1\ClinicEngagementController::class, 'ownerReviewIndex']);
});

Route::middleware(['auth:sanctum', 'throttle:30,1'])->group(function () {
    Route::get('v1/super-admin/bookings/{booking}/internal-note', [\App\Http\Controllers\Api\V1\BookingOwnerNoteController::class, 'show'])->whereNumber('booking');
    Route::post('v1/super-admin/bookings/{booking}/internal-note', [\App\Http\Controllers\Api\V1\BookingOwnerNoteController::class, 'store'])->whereNumber('booking');
});

Route::middleware(['auth:sanctum','throttle:20,1'])->group(function () {
    Route::post('v1/admin/clinics/{clinic}/booking-flow/{booking}/complete-visit', [\App\Http\Controllers\Api\V1\BookingFlowController::class, 'completeVisit'])->whereNumber(['clinic','booking']);
    Route::post('v1/booking-flow/{booking}/visit-review', [\App\Http\Controllers\Api\V1\BookingFlowController::class, 'submitVisitReview'])->whereNumber('booking');
});

Route::middleware(['auth:sanctum','throttle:20,1'])->group(function () {
    Route::get('v1/admin/clinics/{clinic}/booking-flow/push-settings', [\App\Http\Controllers\Api\V1\ClinicPushController::class, 'settings'])->whereNumber('clinic');
    Route::post('v1/admin/clinics/{clinic}/booking-flow/push-settings', [\App\Http\Controllers\Api\V1\ClinicPushController::class, 'update'])->whereNumber('clinic');
});

require __DIR__.'/review_studio.php';

require __DIR__.'/community_safety.php';

Route::get('v1/profile/onboarding', function (\Illuminate\Http\Request $request) {
    abort_unless($request->user()->isCustomer(), 403);
    $row = \Illuminate\Support\Facades\DB::table('customer_onboarding_preferences')->where('user_id', $request->user()->id)->first();
    return response()->json(['success' => true, 'data' => $row ? json_decode($row->preferences, true) : null]);
})->middleware(['auth:sanctum', 'throttle:30,1']);
