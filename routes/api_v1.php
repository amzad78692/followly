<?php

use App\Http\Controllers\Api\V1\AppConfigController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\SessionController;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

/*
| The phone app's API, served under /api/v1 with route names api.v1.*. Loaded from
| bootstrap/app.php with the `api` and MobileClient middleware. See mobile-app-plan.md.
|
| Tokens carry the `mobile` ability. Watch and companion tokens (`watch`) are refused here,
| and mobile tokens are refused on /api/watch.
*/

// Public: read by the app before anyone signs in.
Route::middleware('throttle:mobile-api')->group(function () {
    Route::get('app/config', AppConfigController::class)->name('app.config');
});

// Signing in. Limited per email and IP, so guessing passwords is slow.
Route::prefix('auth')->name('auth.')->middleware('throttle:mobile-auth')->controller(AuthController::class)->group(function () {
    Route::post('register', 'register')->name('register');
    Route::post('login', 'login')->name('login');
    Route::post('google', 'google')->name('google');
    Route::post('apple', 'apple')->name('apple');
    Route::post('forgot-password', 'forgotPassword')->name('forgot-password');
});

Route::middleware(['auth:sanctum', CheckAbilities::class.':mobile', 'throttle:mobile-api'])->group(function () {
    Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
    Route::post('auth/email/resend', [AuthController::class, 'resendVerification'])->middleware('throttle:6,1')->name('auth.email.resend');

    Route::get('me', [MeController::class, 'show'])->name('me');
    Route::get('me/sessions', [SessionController::class, 'index'])->name('me.sessions.index');
    Route::delete('me/sessions/{session}', [SessionController::class, 'destroy'])->whereNumber('session')->name('me.sessions.destroy');
});
