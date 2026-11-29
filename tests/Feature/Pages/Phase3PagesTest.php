<?php

use App\Enums\Platform;
use App\Models\Influencer;
use App\Models\InfluencerAccount;
use App\Models\Post;
use App\Models\SmartFeed;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// Every page Phase 3 added renders over HTTP with some data in it, signed in and (for the public ones) as a guest.

beforeEach(function () {
    $this->user = User::factory()->create(['is_public' => true]);
    $this->topic = Topic::factory()->create(['is_featured' => true]);

    foreach ([Platform::YouTube, Platform::Threads, Platform::LinkedIn, Platform::Spotify] as $platform) {
        $account = InfluencerAccount::factory()->for(Influencer::factory())->create(['platform' => $platform]);
        Post::factory()->for($account, 'account')->create()->topics()->attach($this->topic);
        $this->user->follow($account->influencer);
    }

    $this->topic->followers()->attach($this->user);
    $this->feed = SmartFeed::create(['user_id' => $this->user->id, 'name' => 'My feed', 'is_public' => true, 'rules' => ['topics' => [$this->topic->id]]]);
});

it('renders every Phase 3 page for a signed-in user', function (string $uri) {
    $this->actingAs($this->user)->get($uri)->assertOk();
})->with([
    '/smartlink',
    '/intelligence',
    '/for-you',
    '/discover',
    '/pulse',
    '/leaderboard',
    '/community',
    '/collections/explore',
    '/feeds',
]);

it('renders the topic, profile and shared feed pages', function () {
    $this->actingAs($this->user)->get("/community/{$this->topic->slug}")->assertOk()->assertSee($this->topic->name);
    $this->get("/u/{$this->user->username}")->assertOk();
    $this->get("/f/{$this->feed->share_token}")->assertOk()->assertSee('My feed');
});

it('sends guests to login from the signed-in pages', function (string $uri) {
    $this->get($uri)->assertRedirect(route('login'));
})->with(['/pulse', '/leaderboard', '/feeds', '/intelligence']);
