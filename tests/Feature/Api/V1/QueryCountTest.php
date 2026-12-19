<?php

use App\Enums\Platform;
use App\Models\Influencer;
use App\Models\InfluencerAccount;
use App\Models\Post;
use App\Models\Topic;
use App\Models\User;
use App\Notifications\KeywordAlertNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * Give the user $count followed creators, each with a post, topic, collection entry, radar
 * and Radar alert, so every list below holds $count rows.
 */
function seedLists(User $user, int $count, int $offset = 0): void
{
    $collection = $user->collections()->firstOrCreate(['name' => 'All'], ['is_public' => true, 'share_token' => 'all']);

    foreach (range(1, $count) as $i) {
        $influencer = Influencer::factory()->create();
        $account = InfluencerAccount::factory()->for($influencer)->create(['platform' => Platform::YouTube]);
        $post = Post::factory()->for($account, 'account')->create(['published_at' => now()->subMinutes($i + $offset)]);
        $post->topics()->attach($topic = Topic::factory()->create());
        $user->follow($influencer);
        $collection->influencers()->attach($influencer);
        $user->radars()->create(['type' => 'creator', 'target' => (string) $influencer->id]);
        $user->notify(new KeywordAlertNotification($post, [$influencer->name], ['creator']));
        $topic->followers()->attach($user);
    }
}

function queriesFor(string $uri): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    test()->getJson($uri)->assertOk();
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $count;
}

it('runs as many queries for a long list as for a short one', function (string $uri) {
    $user = actingAsMobile();

    seedLists($user, 2);
    $this->getJson($uri)->assertOk(); // the first request also records the token's use
    $few = queriesFor($uri);

    seedLists($user, 8, offset: 10);
    $many = queriesFor($uri);

    expect($many)->toBe($few, "{$uri}: {$few} queries for 2 rows, {$many} for 10");
})->with([
    '/api/v1/feed?sort=latest',
    '/api/v1/feed',
    '/api/v1/me/influencers',
    '/api/v1/me/collections',
    '/api/v1/collections/explore',
    '/api/v1/radars',
    '/api/v1/radar/alerts',
    '/api/v1/radar/options',
    '/api/v1/notifications',
    '/api/v1/topics?followed=1',
    '/api/v1/search?q=a',
    '/api/v1/discover',
]);
