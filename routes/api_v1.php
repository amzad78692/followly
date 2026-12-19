<?php

use App\Http\Controllers\Api\V1\AddCreatorController;
use App\Http\Controllers\Api\V1\AppConfigController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\CountryController;
use App\Http\Controllers\Api\V1\DiscoverController;
use App\Http\Controllers\Api\V1\FeedController;
use App\Http\Controllers\Api\V1\FollowController;
use App\Http\Controllers\Api\V1\ForYouController;
use App\Http\Controllers\Api\V1\InfluencerController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\PostController;
use App\Http\Controllers\Api\V1\SearchController;
use App\Http\Controllers\Api\V1\SessionController;
use App\Http\Controllers\Api\V1\TopicController;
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

    // My Feed and posts
    Route::get('feed', [FeedController::class, 'index'])->name('feed');
    Route::get('feed/new-count', [FeedController::class, 'newCount'])->name('feed.new-count');
    Route::get('posts/{post}', [PostController::class, 'show'])->whereNumber('post')->name('posts.show');

    // For You
    Route::prefix('for-you')->name('for-you.')->controller(ForYouController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('overview', 'overview')->name('overview');
        Route::patch('preferences', 'updatePreferences')->name('preferences');
        Route::get('onboarding', 'onboardingChoices')->name('onboarding');
        Route::post('onboarding', 'completeOnboarding')->name('onboarding.complete');
        Route::post('onboarding/skip', 'skipOnboarding')->name('onboarding.skip');
    });

    // Topics
    Route::get('topics', [TopicController::class, 'index'])->name('topics.index');
    Route::post('topics', [TopicController::class, 'store'])->name('topics.store');
    Route::post('topics/{topic}/follow', [TopicController::class, 'follow'])->whereNumber('topic')->name('topics.follow');
    Route::delete('topics/{topic}/follow', [TopicController::class, 'unfollow'])->whereNumber('topic')->name('topics.unfollow');

    // Creators (addressed by slug) and following them
    Route::get('me/influencers', [FollowController::class, 'index'])->name('me.influencers');
    Route::post('influencers/lookup', [AddCreatorController::class, 'lookup'])->middleware('throttle:20,1')->name('influencers.lookup');
    Route::post('influencers/track', [AddCreatorController::class, 'track'])->name('influencers.track');
    Route::get('influencers/{influencer}', [InfluencerController::class, 'show'])->name('influencers.show');
    Route::get('influencers/{influencer}/posts', [InfluencerController::class, 'posts'])->name('influencers.posts');
    Route::get('influencers/{influencer}/related', [InfluencerController::class, 'related'])->name('influencers.related');
    Route::get('influencers/{influencer}/sync-status', [InfluencerController::class, 'syncStatus'])->name('influencers.sync-status');
    Route::post('influencers/{influencer}/follow', [FollowController::class, 'store'])->name('influencers.follow');
    Route::patch('influencers/{influencer}/follow', [FollowController::class, 'update'])->name('influencers.follow.update');
    Route::delete('influencers/{influencer}/follow', [FollowController::class, 'destroy'])->name('influencers.unfollow');

    // Search and Discover
    Route::get('search', SearchController::class)->name('search');
    Route::get('discover', [DiscoverController::class, 'index'])->name('discover');
    Route::get('discover/topics', [DiscoverController::class, 'topics'])->name('discover.topics');
    Route::get('categories', CategoryController::class)->name('categories');
    Route::get('countries', CountryController::class)->name('countries');
});
