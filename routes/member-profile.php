<?php

use App\Http\Controllers\API\MemberProfileController as C;
use Illuminate\Support\Facades\Route;

// Public routes. Add to routes/api.php:  require __DIR__.'/member-profile.php';
// After POST /verify every call needs the header  X-Member-Token: <token>
Route::prefix('member-profile')->group(function () {
    Route::post('start',  [C::class, 'start'])->middleware('throttle:6,1');
    Route::post('verify', [C::class, 'verify'])->middleware('throttle:10,1');

    Route::middleware('throttle:60,1')->group(function () {
        Route::get('status',          [C::class, 'status']);
        Route::post('personal',       [C::class, 'personal']);
        Route::post('contact/otp',    [C::class, 'contactOtp']);
        Route::post('contact/verify', [C::class, 'contactVerify']);
        Route::post('identity',       [C::class, 'identity']);
        Route::post('bank',           [C::class, 'bank']);
        Route::post('location',       [C::class, 'location']);
        Route::get('review',          [C::class, 'review']);
        Route::post('submit',         [C::class, 'submit']);
    });
});
