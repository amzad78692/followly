<?php

use App\Http\Controllers\Api\V1\AddCreatorController;
use App\Http\Controllers\Api\V1\AnalyticsController;
use App\Http\Controllers\Api\V1\AppConfigController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CalendarController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\CollectionController;
use App\Http\Controllers\Api\V1\CommunityController;
use App\Http\Controllers\Api\V1\CompareController;
use App\Http\Controllers\Api\V1\CountryController;
use App\Http\Controllers\Api\V1\DeviceController;
use App\Http\Controllers\Api\V1\DiscoverController;
use App\Http\Controllers\Api\V1\FeedController;
use App\Http\Controllers\Api\V1\FollowController;
use App\Http\Controllers\Api\V1\ForYouController;
use App\Http\Controllers\Api\V1\InfluencerController;
use App\Http\Controllers\Api\V1\IntelligenceController;
use App\Http\Controllers\Api\V1\LeaderboardController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\ModerationController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\PostController;
use App\Http\Controllers\Api\V1\PulseController;
use App\Http\Controllers\Api\V1\RadarController;
use App\Http\Controllers\Api\V1\SearchController;
use App\Http\Controllers\Api\V1\SessionController;
use App\Http\Controllers\Api\V1\SmartFeedController;
use App\Http\Controllers\Api\V1\SmartLinkController;
use App\Http\Controllers\Api\V1\TopicController;
use App\Http\Controllers\Api\V1\UserProfileController;
use App\Http\Controllers\Api\V1\WatchlistController;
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

    // The signed-in user: profile, settings, password, account
    Route::controller(MeController::class)->prefix('me')->name('me.')->group(function () {
        Route::get('/', 'show')->name('show');
        Route::delete('/', 'destroy')->middleware('throttle:6,1')->name('destroy');
        Route::get('settings', 'settings')->name('settings');
        Route::patch('settings', 'updateSettings')->name('settings.update');
        Route::patch('profile', 'updateProfile')->name('profile.update');
        Route::post('avatar', 'uploadAvatar')->name('avatar.upload');
        Route::delete('avatar', 'deleteAvatar')->name('avatar.delete');
        Route::post('banner', 'uploadBanner')->name('banner.upload');
        Route::delete('banner', 'deleteBanner')->name('banner.delete');
        Route::put('password', 'updatePassword')->middleware('throttle:6,1')->name('password.update');
    });
    Route::post('me/devices', [DeviceController::class, 'store'])->name('me.devices.store');
    Route::delete('me/devices', [DeviceController::class, 'destroy'])->name('me.devices.destroy');
    Route::get('me/sessions', [SessionController::class, 'index'])->name('me.sessions.index');
    Route::delete('me/sessions/{session}', [SessionController::class, 'destroy'])->whereNumber('session')->name('me.sessions.destroy');

    // My Feed and posts
    Route::get('feed', [FeedController::class, 'index'])->name('feed');
    Route::get('feed/new-count', [FeedController::class, 'newCount'])->name('feed.new-count');
    Route::get('posts/{post}', [PostController::class, 'show'])->whereNumber('post')->name('posts.show');
    Route::post('posts/{post}/save', [PostController::class, 'save'])->whereNumber('post')->name('posts.save');
    Route::delete('posts/{post}/save', [PostController::class, 'unsave'])->whereNumber('post')->name('posts.unsave');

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

    // Watchlist
    Route::get('me/watchlist', [WatchlistController::class, 'index'])->name('me.watchlist');
    Route::put('me/watchlist', [WatchlistController::class, 'reorder'])->name('me.watchlist.reorder');
    Route::post('influencers/{influencer}/watchlist', [WatchlistController::class, 'store'])->name('influencers.watchlist');
    Route::delete('influencers/{influencer}/watchlist', [WatchlistController::class, 'destroy'])->name('influencers.unwatchlist');

    // Collections
    Route::get('me/collections', [CollectionController::class, 'index'])->name('me.collections');
    Route::get('me/collections/followed', [CollectionController::class, 'followed'])->name('me.collections.followed');
    Route::controller(CollectionController::class)->prefix('collections')->name('collections.')->group(function () {
        Route::post('/', 'store')->name('store');
        Route::get('explore', 'explore')->name('explore');
        Route::get('shared/{token}', 'shared')->name('shared');
        Route::whereNumber('collection')->group(function () {
            Route::get('{collection}', 'show')->name('show');
            Route::patch('{collection}', 'update')->name('update');
            Route::delete('{collection}', 'destroy')->name('destroy');
            Route::post('{collection}/cover', 'uploadCover')->name('cover.upload');
            Route::delete('{collection}/cover', 'deleteCover')->name('cover.delete');
            Route::post('{collection}/influencers', 'addInfluencers')->name('influencers.add');
            Route::delete('{collection}/influencers/{influencer}', 'removeInfluencer')->name('influencers.remove');
            Route::post('{collection}/share', 'share')->name('share');
            Route::delete('{collection}/share', 'unshare')->name('unshare');
            Route::put('{collection}/public', 'setPublic')->name('public');
            Route::post('{collection}/follow', 'follow')->name('follow');
            Route::delete('{collection}/follow', 'unfollow')->name('unfollow');
            Route::post('{collection}/follow-all', 'followAll')->name('follow-all');
        });
    });

    // Radar
    Route::controller(RadarController::class)->group(function () {
        Route::get('radars', 'index')->name('radars.index');
        Route::post('radars', 'store')->name('radars.store');
        Route::patch('radars/{radar}', 'update')->whereNumber('radar')->name('radars.update');
        Route::delete('radars/{radar}', 'destroy')->whereNumber('radar')->name('radars.destroy');
        Route::get('radar/alerts', 'alerts')->name('radar.alerts');
        Route::get('radar/spiking', 'spiking')->name('radar.spiking');
        Route::get('radar/options', 'options')->name('radar.options');
        Route::get('radar/preferences', 'preferences')->name('radar.preferences');
        Route::patch('radar/preferences', 'updatePreferences')->name('radar.preferences.update');
    });

    // Notifications
    Route::controller(NotificationController::class)->prefix('notifications')->name('notifications.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('unread-count', 'unreadCount')->name('unread-count');
        Route::post('read-all', 'readAll')->name('read-all');
        Route::post('{notification}/read', 'read')->whereUuid('notification')->name('read');
    });

    // Search and Discover
    Route::get('search', SearchController::class)->name('search');
    Route::get('discover', [DiscoverController::class, 'index'])->name('discover');
    Route::get('discover/topics', [DiscoverController::class, 'topics'])->name('discover.topics');
    Route::get('categories', CategoryController::class)->name('categories');
    Route::get('countries', CountryController::class)->name('countries');

    // Pulse and Leaderboard
    Route::get('pulse', [PulseController::class, 'index'])->name('pulse');
    Route::get('pulse/activity', [PulseController::class, 'activity'])->name('pulse.activity');
    Route::get('leaderboard', [LeaderboardController::class, 'index'])->name('leaderboard');

    // Profiles
    Route::controller(UserProfileController::class)->prefix('users/{user:username}')->name('users.')->group(function () {
        Route::get('/', 'show')->name('show');
        Route::post('follow', 'follow')->name('follow');
        Route::delete('follow', 'unfollow')->name('unfollow');
        Route::get('followers', 'followers')->name('followers');
        Route::get('following', 'following')->name('following');
    });

    // Reporting and blocking (Google Play's User Generated Content policy)
    Route::controller(ModerationController::class)->group(function () {
        Route::get('me/blocks', 'blocked')->name('me.blocks');
        Route::post('users/{user:username}/report', 'reportUser')->middleware('throttle:mobile-report')->name('users.report');
        Route::post('collections/{token}/report', 'reportCollection')->middleware('throttle:mobile-report')->name('collections.report');
        Route::post('users/{user:username}/block', 'block')->middleware('throttle:30,1')->name('users.block');
        Route::delete('users/{user:username}/block', 'unblock')->middleware('throttle:30,1')->name('users.unblock');
    });

    // Analytics and SmartLink
    Route::get('analytics', [AnalyticsController::class, 'index'])->name('analytics');
    Route::get('analytics/creators/{influencer}', [AnalyticsController::class, 'show'])->name('analytics.creator');
    Route::get('smartlink', [SmartLinkController::class, 'index'])->name('smartlink');
    Route::post('smartlink/lookup', [SmartLinkController::class, 'lookup'])->middleware('throttle:30,1')->name('smartlink.lookup');

    // Calendar and Compare
    Route::get('calendar', [CalendarController::class, 'index'])->name('calendar');
    Route::get('calendar/posts', [CalendarController::class, 'posts'])->name('calendar.posts');
    Route::get('compare', [CompareController::class, 'index'])->name('compare');
    Route::get('compare/takeaway', [CompareController::class, 'takeaway'])->middleware('throttle:20,1')->name('compare.takeaway');

    // Smart Feeds
    Route::controller(SmartFeedController::class)->prefix('feeds')->name('feeds.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::get('options', 'options')->name('options');
        Route::get('shared/{token}', 'shared')->name('shared');
        Route::get('shared/{token}/posts', 'posts')->name('posts');
        Route::whereNumber('feed')->group(function () {
            Route::patch('{feed}', 'update')->name('update');
            Route::delete('{feed}', 'destroy')->name('destroy');
            Route::post('{feed}/follow', 'follow')->name('follow');
            Route::delete('{feed}/follow', 'unfollow')->name('unfollow');
        });
    });

    // Community
    Route::controller(CommunityController::class)->prefix('community')->name('community.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('suggestions', 'suggest')->middleware('throttle:10,1')->name('suggest');
        Route::get('{topic:slug}', 'show')->name('show');
        Route::get('{topic:slug}/posts', 'posts')->name('posts');
        Route::get('{topic:slug}/collections', 'collections')->name('collections');
    });

    // AI Intelligence
    Route::controller(IntelligenceController::class)->prefix('intelligence')->name('intelligence.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('briefing', 'briefing')->name('briefing');
        Route::patch('preferences', 'updatePreferences')->name('preferences');
    });
});
