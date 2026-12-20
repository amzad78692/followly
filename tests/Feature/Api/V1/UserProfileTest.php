<?php

use App\Models\Collection;
use App\Models\Influencer;
use App\Models\SmartFeed;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = actingAsMobile();
    $this->sara = User::factory()->create(['name' => 'Sara', 'username' => 'sara', 'is_public' => true, 'bio' => 'Food lover', 'location' => 'Kuwait']);
});

it('shows a public profile with its public collections, feeds, topics and similar users', function () {
    $creator = Influencer::factory()->create();
    $this->sara->follow($creator);
    $this->sara->followedTopics()->attach(Topic::factory()->create(['name' => 'Cooking']));
    $public = Collection::create(['user_id' => $this->sara->id, 'name' => 'Kitchen', 'is_public' => true, 'share_token' => 'k']);
    Collection::create(['user_id' => $this->sara->id, 'name' => 'Secret', 'is_public' => false]);
    $feed = SmartFeed::create(['user_id' => $this->sara->id, 'name' => 'Dinner', 'is_public' => true, 'rules' => ['creators' => [$creator->id]]]);
    SmartFeed::create(['user_id' => $this->sara->id, 'name' => 'Private feed', 'is_public' => false]);
    $this->user->followedCollections()->attach($public);

    $twin = User::factory()->create(['name' => 'Twin', 'username' => 'twin', 'is_public' => true]);
    $twin->follow($creator);
    User::factory()->create(['is_public' => false])->follow($creator);
    $this->user->follow($creator);
    $twin->following()->attach($this->sara);

    $this->getJson('/api/v1/users/sara')
        ->assertOk()
        ->assertJsonPath('data.name', 'Sara')
        ->assertJsonPath('data.username', 'sara')
        ->assertJsonPath('data.bio', 'Food lover')
        ->assertJsonPath('data.location', 'Kuwait')
        ->assertJsonPath('data.me', false)
        ->assertJsonPath('data.following', false)
        ->assertJsonPath('data.followers_count', 1)
        ->assertJsonPath('data.creators_count', 1)
        ->assertJsonPath('data.topics.0.name', 'Cooking')
        ->assertJsonCount(1, 'data.collections')
        ->assertJsonPath('data.collections.0.id', $public->id)
        ->assertJsonPath('data.collections.0.following', true)
        ->assertJsonCount(1, 'data.feeds')
        ->assertJsonPath('data.feeds.0.id', $feed->id)
        ->assertJsonPath('data.similar', fn ($similar) => count($similar) === 1 && $similar[0]['username'] === 'twin' && $similar[0]['shared_creators'] === 1);
});

it('hides a private profile from everyone but its owner', function () {
    User::factory()->create(['username' => 'hidden', 'is_public' => false]);

    $this->getJson('/api/v1/users/hidden')->assertNotFound();
    $this->getJson('/api/v1/users/hidden/followers')->assertNotFound();
    $this->postJson('/api/v1/users/hidden/follow')->assertNotFound();
    $this->getJson('/api/v1/users/nobody')->assertNotFound();

    $this->user->update(['username' => 'me-myself', 'is_public' => false]);
    $this->getJson('/api/v1/users/me-myself')->assertOk()->assertJsonPath('data.me', true)->assertJsonPath('data.public', false);
});

it('follows and unfollows users, but not yourself', function () {
    $this->postJson('/api/v1/users/sara/follow')
        ->assertOk()
        ->assertJsonPath('data.following', true)
        ->assertJsonPath('data.followers_count', 1);
    $this->postJson('/api/v1/users/sara/follow')->assertOk()->assertJsonPath('data.followers_count', 1);
    $this->getJson('/api/v1/users/sara')->assertJsonPath('data.following', true);

    $this->deleteJson('/api/v1/users/sara/follow')->assertNoContent();
    expect($this->sara->followers()->count())->toBe(0);

    $this->user->update(['username' => 'me-myself']);
    $this->postJson('/api/v1/users/me-myself/follow')->assertUnprocessable();
});

it('pages followers and following, public users only, newest first', function () {
    $older = User::factory()->create(['username' => 'older', 'is_public' => true]);
    $newer = User::factory()->create(['username' => 'newer', 'is_public' => true]);
    $hidden = User::factory()->create(['is_public' => false]);
    $this->travel(-2)->days();
    $older->following()->attach($this->sara);
    $this->travelBack();
    $newer->following()->attach($this->sara);
    $hidden->following()->attach($this->sara);
    $this->sara->following()->attach($older);
    $this->user->following()->attach($newer);

    expect(allPages($this, '/api/v1/users/sara/followers', 1))->toBe([$newer->id, $older->id]);
    $this->getJson('/api/v1/users/sara/followers')
        ->assertJsonPath('data.0.username', 'newer')
        ->assertJsonPath('data.0.following', true)
        ->assertJsonPath('data.1.following', false);

    $this->getJson('/api/v1/users/sara/following')->assertJsonCount(1, 'data')->assertJsonPath('data.0.username', 'older');
});
