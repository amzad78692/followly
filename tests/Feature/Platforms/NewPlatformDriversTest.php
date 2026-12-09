<?php

use App\Enums\Platform;
use App\Enums\PostType;
use App\Jobs\SyncAccountProfile;
use App\Models\Influencer;
use App\Models\InfluencerAccount;
use App\Models\User;
use App\Platforms\Exceptions\AccountNotFoundException;
use App\Platforms\Exceptions\PlatformException;
use App\Platforms\PlatformManager;
use App\Sync\SyncDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

function driverFor(Platform $platform)
{
    return app(PlatformManager::class)->driver($platform);
}

/**
 * A new manager, so it picks the Instagram driver from the current config (the app keeps one).
 */
function freshManager(): PlatformManager
{
    app()->forgetInstance(PlatformManager::class);

    return app(PlatformManager::class);
}

function apifyItems(array $items): void
{
    config(['services.apify.token' => 'apify-test', 'services.apify.wait_seconds' => 1]);

    Http::fake([
        // Each run gets its own id: runs are logged with a unique run id.
        'api.apify.com/v2/acts/*' => fn () => Http::response(['data' => ['id' => uniqid('run-'), 'status' => 'SUCCEEDED', 'defaultDatasetId' => 'ds-1', 'usageTotalUsd' => 0.01]]),
        'api.apify.com/v2/datasets/ds-1/items*' => Http::response($items),
    ]);
}

// Apple Podcasts

it('reads an Apple Podcasts show and its episodes from one lookup', function () {
    Http::fake(['itunes.apple.com/lookup*' => Http::response(['resultCount' => 3, 'results' => [
        ['wrapperType' => 'track', 'kind' => 'podcast', 'collectionId' => 1200361736, 'collectionName' => 'The Daily', 'artistName' => 'The New York Times', 'primaryGenreName' => 'News',
            'collectionViewUrl' => 'https://podcasts.apple.com/us/podcast/the-daily/id1200361736?uo=4', 'artworkUrl600' => 'https://is1.mzstatic.com/600.jpg', 'feedUrl' => 'https://feeds.simplecast.com/daily'],
        ['wrapperType' => 'podcastEpisode', 'kind' => 'podcast-episode', 'trackId' => 1, 'trackName' => 'Older', 'releaseDate' => '2026-11-20T10:00:00Z', 'trackTimeMillis' => 1500000, 'trackViewUrl' => 'https://podcasts.apple.com/e/1'],
        ['wrapperType' => 'podcastEpisode', 'kind' => 'podcast-episode', 'trackId' => 2, 'trackName' => 'Newer', 'description' => 'Today on the show', 'releaseDate' => '2026-11-27T10:00:00Z', 'trackTimeMillis' => 1800000, 'trackViewUrl' => 'https://podcasts.apple.com/e/2', 'artworkUrl600' => 'https://is1.mzstatic.com/ep.jpg'],
    ]])]);

    $account = driverFor(Platform::ApplePodcasts)->resolve('https://podcasts.apple.com/us/podcast/the-daily/id1200361736');

    expect($account->externalId)->toBe('1200361736')
        ->and($account->name)->toBe('The Daily')
        ->and($account->handle)->toBe('the-daily')
        ->and($account->url)->toBe('https://podcasts.apple.com/us/podcast/the-daily/id1200361736')
        ->and($account->bio)->toBe('The New York Times · News')
        ->and($account->followers)->toBe(0);

    $posts = driverFor(Platform::ApplePodcasts)->fetchRecentPosts(InfluencerAccount::make(['external_id' => '1200361736']), now()->setDate(2026, 11, 21));

    expect($posts)->toHaveCount(1)
        ->and($posts[0]->type)->toBe(PostType::Episode)
        ->and($posts[0]->title)->toBe('Newer')
        ->and($posts[0]->durationSeconds)->toBe(1800)
        ->and($posts[0]->images)->toBe(['https://is1.mzstatic.com/ep.jpg']);

    // The profile and the posts share one lookup.
    Http::assertSentCount(1);
});

it('ignores Apple Podcasts links without a show id', function () {
    Http::fake();

    expect(driverFor(Platform::ApplePodcasts)->resolve('https://podcasts.apple.com/us/browse'))->toBeNull();
    Http::assertNothingSent();
});

// Spotify through Apify

it('reads a Spotify show and its episodes through Apify', function () {
    apifyItems([
        ['rowType' => 'show', 'showId' => '4rOoJ6Egrf8K2IrywzwOMk', 'url' => 'https://open.spotify.com/show/4rOoJ6Egrf8K2IrywzwOMk', 'name' => 'The Joe Rogan Experience',
            'publisher' => 'Joe Rogan', 'description' => 'More at https://example.com', 'coverArtUrl' => 'https://i.scdn.co/show.jpg', 'youtubeUrl' => 'https://youtube.com/@joerogan'],
        ['rowType' => 'episode', 'episodeId' => 'ep1', 'showId' => '4rOoJ6Egrf8K2IrywzwOMk', 'url' => 'https://open.spotify.com/episode/ep1', 'name' => '#2593 - Dave Stewart',
            'description' => 'Hello', 'releaseDate' => '2026-12-08T18:00:00Z', 'durationMs' => 9981438, 'coverArtUrl' => 'https://i.scdn.co/ep1.jpg'],
        ['rowType' => 'show', 'showId' => '7gKwwMLFLc6RmjmRpbMtEO', 'name' => 'Another show'],
    ]);

    $driver = driverFor(Platform::Spotify);
    $account = $driver->resolve('https://open.spotify.com/intl-de/show/4rOoJ6Egrf8K2IrywzwOMk?si=abc');
    $posts = $driver->fetchRecentPosts(InfluencerAccount::make(['handle' => 'the-joe-rogan-experience', 'external_id' => '4rOoJ6Egrf8K2IrywzwOMk']));

    expect($account->externalId)->toBe('4rOoJ6Egrf8K2IrywzwOMk')
        ->and($account->handle)->toBe('the-joe-rogan-experience')
        ->and($account->avatarUrl)->toBe('https://i.scdn.co/show.jpg')
        ->and($account->links)->toBe(['https://youtube.com/@joerogan', 'https://example.com'])
        ->and($posts)->toHaveCount(1)
        ->and($posts[0]->type)->toBe(PostType::Episode)
        ->and($posts[0]->title)->toBe('#2593 - Dave Stewart')
        ->and($posts[0]->durationSeconds)->toBe(9981);

    // The show id keeps its case, and the actor's example search is switched off.
    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'foxlabs~spotify-podcast-scraper')
        && $request['showUrls'] === ['https://open.spotify.com/show/4rOoJ6Egrf8K2IrywzwOMk'] && $request['searchQueries'] === []);
});

// Threads through Apify

it('reads a Threads profile and its own posts through Apify', function () {
    apifyItems([
        ['type' => 'profile', 'username' => 'zuck', 'fullName' => 'Mark Zuckerberg', 'biography' => 'Building https://meta.com', 'followerCount' => 5792926,
            'isVerified' => true, 'profilePicUrlHd' => 'https://cdn/zuck.jpg', 'userId' => '63055343223', 'bioLinks' => ['https://muse.ai']],
        ['type' => 'post', 'postId' => '1', 'username' => 'zuck', 'text' => 'Hello Threads', 'mediaType' => 'text', 'media' => [], 'likeCount' => 10, 'replyCount' => 2, 'repostCount' => 1,
            'isReply' => false, 'isRepost' => false, 'date' => '2026-12-07T10:00:00.000Z', 'url' => 'https://www.threads.com/t/A'],
        ['type' => 'post', 'postId' => '2', 'username' => 'zuck', 'text' => 'Shipped', 'mediaType' => 'video', 'media' => [['type' => 'video', 'url' => 'https://cdn/v.jpg', 'videoUrl' => 'https://cdn/v.mp4']],
            'likeCount' => 6635, 'isReply' => false, 'isRepost' => false, 'date' => '2026-12-08T10:00:00.000Z'],
        ['type' => 'post', 'postId' => '3', 'username' => 'zuck', 'text' => 'A reply', 'isReply' => true, 'isRepost' => false, 'date' => '2026-12-08T11:00:00.000Z'],
        ['type' => 'post', 'postId' => '4', 'username' => 'zuck', 'isReply' => false, 'isRepost' => true, 'date' => '2026-12-08T12:00:00.000Z'],
    ]);

    $driver = driverFor(Platform::Threads);
    $account = $driver->resolve('https://www.threads.com/@zuck/post/A');
    $posts = $driver->fetchRecentPosts(InfluencerAccount::make(['handle' => '@zuck']));

    expect($account->handle)->toBe('zuck')
        ->and($account->externalId)->toBe('63055343223')
        ->and($account->followers)->toBe(5792926)
        ->and($account->isVerified)->toBeTrue()
        ->and($account->links)->toBe(['https://muse.ai', 'https://meta.com'])
        ->and($posts->pluck('externalId')->all())->toBe(['2', '1'])
        ->and($posts[0]->type)->toBe(PostType::Video)
        ->and($posts[0]->images)->toBe(['https://cdn/v.jpg'])
        ->and($posts[1]->type)->toBe(PostType::Text)
        ->and($posts[1]->metrics)->toBe(['likes' => 10, 'comments' => 2, 'shares' => 1]);

    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'automation-lab~threads-scraper') && $request['usernames'] === ['zuck'] && $request['mode'] === 'posts');
});

it('reports missing Meta access instead of a missing account', function () {
    config(['services.meta.token' => 'meta-token', 'services.meta.instagram_user_id' => '17841400000000000']);
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['code' => 10, 'error_subcode' => 4279067, 'message' => 'Application does not have permission for this action']], 400)]);

    freshManager()->driver(Platform::Instagram)->resolve('bluebottle');
})->throws(PlatformException::class, 'Meta App Review may be needed');

// Instagram through the Graph API

it('needs the Meta keys for Instagram', function () {
    Http::fake();

    expect(fn () => freshManager()->driver(Platform::Instagram)->resolve('https://www.instagram.com/bluebottle/'))
        ->toThrow(PlatformException::class, 'META_ACCESS_TOKEN');
    Http::assertNothingSent();
});

it('reads an Instagram creator through Business Discovery', function () {
    config(['services.meta.token' => 'meta-token', 'services.meta.instagram_user_id' => '17841400000000000']);
    Http::fake(['graph.facebook.com/*' => Http::response(['business_discovery' => [
        'id' => '17841401441775531', 'username' => 'bluebottle', 'name' => 'Blue Bottle Coffee', 'biography' => 'Coffee', 'website' => 'https://bluebottlecoffee.com', 'followers_count' => 267788,
        'media' => ['data' => [
            ['id' => 'm1', 'media_type' => 'VIDEO', 'media_url' => 'https://cdn/r.mp4', 'thumbnail_url' => 'https://cdn/r.jpg', 'timestamp' => '2026-11-27T10:00:00+0000', 'comments_count' => 50, 'view_count' => 7757],
            ['id' => 'm2', 'media_type' => 'CAROUSEL_ALBUM', 'media_url' => 'https://cdn/c.jpg', 'timestamp' => '2026-11-26T10:00:00+0000', 'like_count' => 2997, 'comments_count' => 11],
        ]],
    ], 'id' => '17841400000000000'])]);

    $driver = freshManager()->driver(Platform::Instagram);
    $account = $driver->resolve('https://www.instagram.com/bluebottle/');
    $posts = $driver->fetchRecentPosts(InfluencerAccount::make(['handle' => '@bluebottle']));

    expect($account->externalId)->toBe('17841401441775531')
        ->and($account->followers)->toBe(267788)
        ->and($account->links)->toBe(['https://bluebottlecoffee.com'])
        ->and($posts)->toHaveCount(2)
        ->and($posts[0]->metrics)->toBe(['views' => 7757, 'comments' => 50])
        ->and($posts[0]->images)->toBe(['https://cdn/r.jpg'])
        ->and($posts[1]->type)->toBe(PostType::Carousel)
        ->and($posts[1]->metrics)->toBe(['likes' => 2997, 'comments' => 11]);

    // Profile and posts share one call.
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => str_contains(urldecode($request->url()), 'business_discovery.username(bluebottle)') && $request['access_token'] === 'meta-token');
});

it('reports an Instagram account Business Discovery cannot read as not found', function () {
    config(['services.meta.token' => 'meta-token', 'services.meta.instagram_user_id' => '17841400000000000']);
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['code' => 110, 'error_subcode' => 2207013, 'message' => 'Cannot find User']], 400)]);

    $account = InfluencerAccount::factory()->create(['platform' => Platform::Instagram, 'handle' => '@personal', 'external_id' => '99']);

    expect(fn () => freshManager()->driver(Platform::Instagram)->fetchProfile($account))->toThrow(AccountNotFoundException::class);
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'apify'));
});

// LinkedIn and Facebook through Apify

it('reads a LinkedIn profile from its posts and skips reposts', function () {
    apifyItems([
        ['type' => 'post', 'id' => '7329', 'content' => 'Child mortality has halved', 'linkedinUrl' => 'https://www.linkedin.com/posts/williamhgates_x-activity-7329',
            'author' => ['publicIdentifier' => 'williamhgates', 'name' => 'Bill Gates', 'info' => 'Chair, Gates Foundation', 'website' => 'https://gatesnotes.com', 'avatar' => ['url' => 'https://media.licdn.com/bill.jpg']],
            'postedAt' => ['timestamp' => 1764237600000, 'date' => '2026-11-27T10:00:00.000Z'],
            'postImages' => [], 'document' => ['title' => ' Better data ', 'coverPages' => [['imageUrls' => ['https://media.licdn.com/cover.jpg']]]],
            'engagement' => ['likes' => 2916, 'comments' => 328, 'shares' => 153]],
        ['type' => 'post', 'id' => '7330', 'content' => 'A repost', 'author' => ['publicIdentifier' => 'someone-else', 'name' => 'Someone'], 'postedAt' => ['date' => '2026-11-26T10:00:00.000Z']],
    ]);

    $driver = driverFor(Platform::LinkedIn);
    $account = $driver->resolve('https://www.linkedin.com/in/williamhgates/');
    $posts = $driver->fetchRecentPosts(InfluencerAccount::make(['handle' => '@williamhgates']));

    expect($account->name)->toBe('Bill Gates')
        ->and($account->bio)->toBe('Chair, Gates Foundation')
        ->and($account->url)->toBe('https://www.linkedin.com/in/williamhgates')
        ->and($posts)->toHaveCount(1)
        ->and($posts[0]->title)->toBe('Better data')
        ->and($posts[0]->type)->toBe(PostType::Image)
        ->and($posts[0]->metrics)->toBe(['likes' => 2916, 'comments' => 328, 'shares' => 153]);

    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'harvestapi~linkedin-profile-posts')
        && $request['targetUrls'] === ['https://www.linkedin.com/in/williamhgates']);
});

it('reads a Facebook page from its posts', function () {
    apifyItems([[
        'facebookUrl' => 'https://www.facebook.com/cern', 'inputUrl' => 'https://www.facebook.com/cern', 'postId' => '1315686150601111', 'pageName' => 'cern',
        'url' => 'https://www.facebook.com/cern/posts/pfbid02', 'time' => '2026-11-27T13:00:05.000Z', 'text' => '380 million Higgs bosons',
        'user' => ['id' => '100064792144187', 'name' => 'CERN', 'profilePic' => 'https://scontent/cern.jpg'],
        'likes' => 146, 'comments' => 3, 'shares' => 27,
        'media' => [['__typename' => 'Photo', 'thumbnail' => 'https://scontent/photo.jpg']],
    ]]);

    $driver = driverFor(Platform::Facebook);
    $account = $driver->resolve('https://www.facebook.com/cern/posts/pfbid02');
    $posts = $driver->fetchRecentPosts(InfluencerAccount::make(['handle' => '@cern']));

    expect($account->externalId)->toBe('100064792144187')
        ->and($account->name)->toBe('CERN')
        ->and($account->url)->toBe('https://www.facebook.com/cern')
        ->and($posts)->toHaveCount(1)
        ->and($posts[0]->type)->toBe(PostType::Image)
        ->and($posts[0]->images)->toBe(['https://scontent/photo.jpg'])
        ->and($posts[0]->metrics)->toBe(['likes' => 146, 'comments' => 3, 'shares' => 27]);

    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'apify~facebook-posts-scraper')
        && $request['startUrls'] === [['url' => 'https://www.facebook.com/cern']]);
});

// Discovery and syncing

it('detects every new platform from a link', function (string $url, Platform $platform) {
    expect(Platform::fromUrl($url))->toBe($platform);
})->with([
    ['https://www.facebook.com/cern', Platform::Facebook],
    ['https://www.threads.net/@zuck', Platform::Threads],
    ['https://www.linkedin.com/in/williamhgates', Platform::LinkedIn],
    ['https://open.spotify.com/show/4rOoJ6Egrf8K2IrywzwOMk', Platform::Spotify],
    ['https://podcasts.apple.com/us/podcast/the-daily/id1200361736', Platform::ApplePodcasts],
]);

it('never guesses a bare username on paid or podcast platforms', function () {
    config(['services.youtube.key' => null]);
    apifyItems([]);

    app(PlatformManager::class)->resolve('somebody');

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'linkedin') || str_contains($request->url(), 'facebook')
        || str_contains($request->url(), 'spotify') || str_contains($request->url(), 'itunes'));
});

it('refreshes official-API profiles daily, but not Apify ones', function () {
    Queue::fake();
    $user = User::factory()->create();

    foreach ([Platform::Spotify, Platform::ApplePodcasts, Platform::Threads, Platform::LinkedIn, Platform::Facebook] as $platform) {
        $account = InfluencerAccount::factory()->create(['platform' => $platform, 'influencer_id' => Influencer::factory(), 'external_id' => $platform->value]);
        $user->follow($account->influencer, [$account->id]);
    }

    expect(app(SyncDispatcher::class)->profiles())->toBe(1);
    Queue::assertPushed(SyncAccountProfile::class, 1);
    Queue::assertNotPushed(SyncAccountProfile::class, fn (SyncAccountProfile $job) => $job->account->platform !== Platform::ApplePodcasts);
});

afterEach(fn () => Cache::flush());
