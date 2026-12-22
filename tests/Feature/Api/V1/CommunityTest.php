<?php

use App\Models\Collection;
use App\Models\Influencer;
use App\Models\InfluencerAccount;
use App\Models\Post;
use App\Models\Topic;
use App\Models\TopicSuggestion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = actingAsMobile();
    $this->topic = Topic::factory()->create(['name' => 'Cooking', 'slug' => 'cooking', 'is_featured' => true]);
});

function apiCommunityPost(Topic $topic, ?Influencer $influencer = null, int $hoursAgo = 1, int $likes = 0, array $attributes = []): Post
{
    $influencer ??= Influencer::factory()->create();
    $account = $influencer->accounts()->first() ?? InfluencerAccount::factory()->for($influencer)->create();
    $post = Post::factory()->for($account, 'account')->create(['published_at' => now()->subHours($hoursAgo), 'metrics' => ['likes' => $likes, 'comments' => 0]] + $attributes);
    $post->topics()->attach($topic);

    return $post;
}

it('lists topics, featured first, with counts, and the ones the user follows', function () {
    $tech = Topic::factory()->create(['name' => 'Tech', 'slug' => 'tech']);
    apiCommunityPost($this->topic);
    $this->user->followedTopics()->attach($tech);

    $this->getJson('/api/v1/community')
        ->assertOk()
        ->assertJsonPath('data.topics.0.slug', 'cooking')
        ->assertJsonPath('data.topics.0.posts_count', 1)
        ->assertJsonPath('data.topics.0.following', false)
        ->assertJsonPath('data.topics.1.slug', 'tech')
        ->assertJsonPath('data.topics.1.following', true)
        ->assertJsonPath('data.followed.0.slug', 'tech')
        ->assertJsonPath('data.followed.0.followers_count', 1);

    $this->getJson('/api/v1/community?q=tec')->assertJsonCount(1, 'data.topics')->assertJsonPath('data.topics.0.slug', 'tech');
});

it('takes topic suggestions', function () {
    $this->postJson('/api/v1/community/suggestions', ['name' => ' Gardening ', 'reason' => 'Lots of creators'])
        ->assertCreated()
        ->assertJsonPath('data.suggested', true);

    expect(TopicSuggestion::sole())->name->toBe('Gardening')->reason->toBe('Lots of creators')->user_id->toBe($this->user->id);

    $this->postJson('/api/v1/community/suggestions', ['name' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('name');
});

it('shows a topic hub with stats, top creators and trending discussions', function () {
    $chef = Influencer::factory()->create(['name' => 'Chef']);
    $chef->topics()->attach($this->topic, ['weight' => 0.9]);
    $hot = apiCommunityPost($this->topic, $chef, 2, 500);
    apiCommunityPost($this->topic, null, 3, 5);
    apiCommunityPost($this->topic, null, 24 * 10, 9999); // too old to trend
    apiCommunityPost($this->topic, null, 1, 0, ['hidden_at' => now()]);
    $this->user->followedTopics()->attach($this->topic);

    $this->getJson('/api/v1/community/cooking')
        ->assertOk()
        ->assertJsonPath('data.topic.slug', 'cooking')
        ->assertJsonPath('data.topic.following', true)
        ->assertJsonPath('data.stats', ['followers' => 1, 'posts' => 3, 'active_creators' => 3])
        ->assertJsonPath('data.top_creators.0.name', 'Chef')
        ->assertJsonCount(2, 'data.discussions')
        ->assertJsonPath('data.discussions.0.id', $hot->id)
        ->assertJsonCount(3, 'meta.tabs');

    $this->getJson('/api/v1/community/nope')->assertNotFound();
});

it('pages the topic feed, creator updates and trending posts', function () {
    $followed = Influencer::factory()->create();
    $this->user->follow($followed);
    $mine = apiCommunityPost($this->topic, $followed, 5, 10);
    $popular = apiCommunityPost($this->topic, null, 2, 900);
    $newest = apiCommunityPost($this->topic, null, 1, 1);
    apiCommunityPost($this->topic, null, 24 * 10, 9999);
    apiCommunityPost(Topic::factory()->create(), null, 1); // another topic

    $ids = fn (string $query) => collect($this->getJson('/api/v1/community/cooking/posts'.$query)->assertOk()->json('data'))->pluck('id')->all();

    expect($ids(''))->toHaveCount(4)->and($ids('')[0])->toBe($newest->id)
        ->and($ids('?tab=updates'))->toBe([$mine->id])
        ->and($ids('?tab=trending'))->toBe([$popular->id, $mine->id, $newest->id]);

    $pages = allPages($this, '/api/v1/community/cooking/posts?tab=trending', 2);
    expect($pages)->toBe([$popular->id, $mine->id, $newest->id]);
});

it('lists public collections with creators from the topic', function () {
    $chef = Influencer::factory()->create();
    $chef->topics()->attach($this->topic, ['weight' => 0.5]);
    $owner = User::factory()->create();
    $public = Collection::create(['user_id' => $owner->id, 'name' => 'Kitchens', 'is_public' => true, 'followers_count' => 3]);
    $private = Collection::create(['user_id' => $owner->id, 'name' => 'Secret', 'is_public' => false]);
    $public->influencers()->attach($chef);
    $private->influencers()->attach($chef);
    $this->user->followedCollections()->attach($public);

    $this->getJson('/api/v1/community/cooking/collections')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Kitchens')
        ->assertJsonPath('data.0.following', true)
        ->assertJsonPath('data.0.influencers_count', 1)
        ->assertJsonPath('data.0.owner.name', $owner->name);
});
