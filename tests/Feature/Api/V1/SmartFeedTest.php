<?php

use App\Models\Influencer;
use App\Models\InfluencerAccount;
use App\Models\Post;
use App\Models\SmartFeed;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = actingAsMobile();
    $this->creator = Influencer::factory()->create(['name' => 'Noura']);
    $this->topic = Topic::factory()->create(['name' => 'Cooking', 'is_featured' => true]);
});

function smartFeedPost(Influencer $influencer, array $attributes = [], int $hoursAgo = 1): Post
{
    $account = $influencer->accounts()->first() ?? InfluencerAccount::factory()->for($influencer)->create();

    return Post::factory()->for($account, 'account')->create(['published_at' => now()->subHours($hoursAgo)] + $attributes);
}

it('creates a feed from rules and lists it with names', function () {
    $this->postJson('/api/v1/feeds', [
        'name' => 'Kitchen',
        'description' => '',
        'public' => false,
        'rules' => ['creators' => [$this->creator->id], 'topics' => [$this->topic->id], 'keywords' => [' rice ', 'rice', '']],
    ])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Kitchen')
        ->assertJsonPath('data.description', null)
        ->assertJsonPath('data.public', false)
        ->assertJsonPath('data.mine', true)
        ->assertJsonPath('data.rules.creators.0.name', 'Noura')
        ->assertJsonPath('data.rules.topics.0.name', 'Cooking')
        ->assertJsonPath('data.rules.keywords', ['rice']);

    $this->getJson('/api/v1/feeds')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.rules.creators.0.name', 'Noura')
        ->assertJsonPath('data.0.owner.id', $this->user->id);
});

it('needs at least one rule and valid ids', function () {
    $this->postJson('/api/v1/feeds', ['name' => 'Empty', 'rules' => ['keywords' => ['  ']]])
        ->assertUnprocessable()->assertJsonValidationErrors('rules');

    $this->postJson('/api/v1/feeds', ['name' => 'Bad', 'rules' => ['creators' => [999999], 'platforms' => ['myspace']]])
        ->assertUnprocessable()->assertJsonValidationErrors(['rules.creators.0', 'rules.platforms.0']);
});

it('gives the rule options: followed creators and featured or followed topics', function () {
    Influencer::factory()->create(['name' => 'Not followed']);
    $this->user->follow($this->creator);
    $followed = Topic::factory()->create(['name' => 'Art', 'is_featured' => false]);
    Topic::factory()->create(['name' => 'Hidden', 'is_featured' => false]);
    $this->user->followedTopics()->attach($followed);

    $this->getJson('/api/v1/feeds/options')
        ->assertOk()
        ->assertJsonPath('data.creators', [['id' => $this->creator->id, 'name' => 'Noura']])
        ->assertJsonPath('data.topics.0.name', 'Art')
        ->assertJsonPath('data.topics.1.name', 'Cooking')
        ->assertJsonCount(2, 'data.topics')
        ->assertJsonPath('data.max_keywords', 10);
});

it('pages a feed\'s posts by its rules, newest first', function () {
    $feed = $this->user->smartFeeds()->create(['name' => 'Mine', 'is_public' => false, 'rules' => ['creators' => [$this->creator->id], 'keywords' => ['rice']]]);
    $old = smartFeedPost($this->creator, ['title' => 'Rice pudding'], 5);
    $new = smartFeedPost($this->creator, ['title' => 'Fried rice'], 1);
    smartFeedPost($this->creator, ['title' => 'Pasta', 'body' => 'Nothing here']);
    smartFeedPost(Influencer::factory()->create(), ['title' => 'More rice']);

    expect(allPages($this, "/api/v1/feeds/shared/{$feed->share_token}/posts", 1))->toBe([$new->id, $old->id]);

    $this->getJson("/api/v1/feeds/shared/{$feed->share_token}")->assertOk()->assertJsonPath('data.id', $feed->id);
});

it('hides a private feed from everyone but its owner', function () {
    $feed = SmartFeed::create(['user_id' => User::factory()->create()->id, 'name' => 'Secret', 'is_public' => false, 'rules' => ['topics' => [$this->topic->id]]]);

    $this->getJson("/api/v1/feeds/shared/{$feed->share_token}")->assertNotFound();
    $this->getJson("/api/v1/feeds/shared/{$feed->share_token}/posts")->assertNotFound();
    $this->postJson("/api/v1/feeds/{$feed->id}/follow")->assertNotFound();
});

it('lets only the owner change or delete a feed', function () {
    $feed = $this->user->smartFeeds()->create(['name' => 'Mine', 'is_public' => true, 'rules' => ['topics' => [$this->topic->id]]]);
    $theirs = SmartFeed::create(['user_id' => User::factory()->create()->id, 'name' => 'Theirs', 'is_public' => true, 'rules' => ['topics' => [$this->topic->id]]]);

    $this->patchJson("/api/v1/feeds/{$feed->id}", ['name' => 'Renamed', 'public' => false])
        ->assertOk()
        ->assertJsonPath('data.name', 'Renamed')
        ->assertJsonPath('data.public', false)
        ->assertJsonPath('data.rules.topics.0.id', $this->topic->id);

    $this->patchJson("/api/v1/feeds/{$theirs->id}", ['name' => 'Mine now'])->assertForbidden();
    $this->deleteJson("/api/v1/feeds/{$theirs->id}")->assertForbidden();

    $this->deleteJson("/api/v1/feeds/{$feed->id}")->assertNoContent();
    expect(SmartFeed::find($feed->id))->toBeNull();
});

it('follows public feeds and lists popular and followed ones', function () {
    $owner = User::factory()->create();
    $popular = SmartFeed::create(['user_id' => $owner->id, 'name' => 'Popular', 'is_public' => true, 'followers_count' => 50]);
    $picked = SmartFeed::create(['user_id' => $owner->id, 'name' => 'Picked', 'is_public' => true, 'featured_at' => now()]);
    SmartFeed::create(['user_id' => $owner->id, 'name' => 'Private', 'is_public' => false]);
    $mine = $this->user->smartFeeds()->create(['name' => 'Mine', 'is_public' => true, 'rules' => ['topics' => [$this->topic->id]]]);

    $this->getJson('/api/v1/feeds?tab=popular')
        ->assertOk()
        ->assertJsonPath('data.0.id', $picked->id)
        ->assertJsonPath('data.0.featured', true)
        ->assertJsonPath('data.1.id', $popular->id)
        ->assertJsonCount(3, 'data');

    $this->postJson("/api/v1/feeds/{$popular->id}/follow")
        ->assertOk()
        ->assertJsonPath('data.following', true)
        ->assertJsonPath('data.followers_count', 1);
    $this->postJson("/api/v1/feeds/{$mine->id}/follow")->assertUnprocessable();

    $this->getJson('/api/v1/feeds?tab=following')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $popular->id);

    $this->deleteJson("/api/v1/feeds/{$popular->id}/follow")->assertNoContent();
    expect($popular->refresh()->followers_count)->toBe(0);
    $this->getJson('/api/v1/feeds?tab=following')->assertJsonCount(0, 'data');
});
