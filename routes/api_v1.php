<?php

use App\Http\Controllers\Api\V1\AppConfigController;
use App\Http\Controllers\Api\V1\MeController;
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

Route::middleware(['auth:sanctum', CheckAbilities::class.':mobile', 'throttle:mobile-api'])->group(function () {
    Route::get('me', [MeController::class, 'show'])->name('me');
});
