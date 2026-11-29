<?php

use App\Models\Collection;
use App\Models\Influencer;
use App\Models\InfluencerAccount;
use App\Models\Post;
use App\Models\SmartFeed;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;

uses(RefreshDatabase::class);

it('gives every new user a unique username', function () {
    $a = User::factory()->create(['name' => 'Sara Ali']);
    $b = User::factory()->create(['name' => 'Sara Ali']);

    expect($a->username)->toBe('sara_ali')->and($b->username)->toBe('sara_ali2');
});

it('shows a public profile to guests and 404s a private one', function () {
    $public = User::factory()->create(['is_public' => true, 'bio' => 'I curate tech creators']);
    $private = User::factory()->create(['is_public' => false]);

    $this->get("/u/{$public->username}")->assertOk()->assertSee('I curate tech creators');
    $this->get("/u/{$private->username}")->assertNotFound();
    $this->actingAs(User::factory()->create())->get("/u/{$private->username}")->assertNotFound();
    $this->actingAs($private)->get("/u/{$private->username}")->assertOk();
});

it('follows and unfollows a user', function () {
    $me = User::factory()->create();
    $other = User::factory()->create(['is_public' => true]);

    $this->actingAs($me);
    Volt::test('profiles.show', ['username' => $other->username])->call('toggleFollow')->assertSee('Following');

    expect($me->following()->pluck('users.id')->all())->toBe([$other->id])
        ->and($other->followers()->count())->toBe(1);

    Volt::test('profiles.show', ['username' => $other->username])->call('toggleFollow');
    expect($me->following()->count())->toBe(0);
});

it('follows a public collection and filters the feed by it', function () {
    $me = User::factory()->create();
    $collection = Collection::create(['user_id' => User::factory()->create()->id, 'name' => 'Chefs', 'is_public' => true, 'share_token' => 'tok']);
    $collection->update(['featured_at' => now()]);

    $this->actingAs($me);
    Volt::test('collections.explore')->assertSee('Chefs')->call('toggleFollow', $collection->id)->assertSee('Following');

    expect($me->followedCollections()->pluck('collections.id')->all())->toBe([$collection->id])
        ->and($collection->fresh()->followers_count)->toBe(1);

    Volt::test('dashboard')->assertSee('Followed collections')->call('scope', 'collection', $collection->id)
        ->assertSet('collection', $collection->id)
        ->assertSee('Chefs');
});

it('creates a feed from rules and shows matching posts to guests', function () {
    $owner = User::factory()->create();
    $influencer = Influencer::factory()->create();
    $owner->follow($influencer);

    $this->actingAs($owner);
    Volt::test('feeds.index')->call('create')
        ->set('name', 'Recipes')
        ->set('creators', [(string) $influencer->id])
        ->set('keywords', 'pasta, soup')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('Recipes');

    $feed = SmartFeed::sole();
    expect($feed->rules['keywords'])->toBe(['pasta', 'soup']);

    $account = InfluencerAccount::factory()->for($influencer)->create();
    Post::factory()->for($account, 'account')->create(['title' => 'Best pasta ever']);
    Post::factory()->for($account, 'account')->create(['title' => 'Car review']);

    auth()->logout();
    $this->get("/f/{$feed->share_token}")->assertOk()->assertSee('Best pasta ever')->assertDontSee('Car review')->assertSee('og:image', false);
});

it('404s a private feed link for everyone but the owner', function () {
    $feed = SmartFeed::create(['user_id' => User::factory()->create()->id, 'name' => 'Secret', 'is_public' => false, 'rules' => ['keywords' => ['x']]]);

    $this->get("/f/{$feed->share_token}")->assertNotFound();
    $this->actingAs(User::factory()->create())->get("/f/{$feed->share_token}")->assertNotFound();
    $this->actingAs($feed->user)->get("/f/{$feed->share_token}")->assertOk();
});

it('lets only the owner edit, unpublish or delete a feed', function () {
    $feed = SmartFeed::create(['user_id' => User::factory()->create()->id, 'name' => 'Mine', 'is_public' => true, 'rules' => ['keywords' => ['x']]]);

    $this->actingAs(User::factory()->create());
    Volt::test('feeds.index')->call('edit', $feed->id)->assertForbidden();
    Volt::test('feeds.index')->call('togglePublic', $feed->id)->assertForbidden();
    Volt::test('feeds.index')->call('delete', $feed->id)->assertForbidden();

    $this->actingAs($feed->user);
    Volt::test('feeds.index')->call('togglePublic', $feed->id);
    expect($feed->fresh()->is_public)->toBeFalse();
    Volt::test('feeds.index')->call('delete', $feed->id);
    expect(SmartFeed::count())->toBe(0);
});

it('follows a public feed', function () {
    $feed = SmartFeed::create(['user_id' => User::factory()->create()->id, 'name' => 'News', 'is_public' => true, 'rules' => ['keywords' => ['x']]]);
    $me = User::factory()->create();

    $this->actingAs($me);
    Volt::test('feeds.index', ['tab' => 'popular'])->call('toggleFollow', $feed->id);

    expect($me->followedSmartFeeds()->count())->toBe(1)->and($feed->fresh()->followers_count)->toBe(1);
});

it('saves username, bio, location and the public switch in Settings', function () {
    $user = User::factory()->create();

    $this->actingAs($user);
    Volt::test('settings')
        ->set('username', 'new_name')
        ->set('bio', 'Hello')
        ->set('location', 'Kuwait City')
        ->set('isPublic', true)
        ->call('saveProfile')
        ->assertHasNoErrors();

    expect($user->fresh())->username->toBe('new_name')->bio->toBe('Hello')->location->toBe('Kuwait City')->is_public->toBeTrue();

    Volt::test('settings')->set('username', 'Bad Name!')->call('saveProfile')->assertHasErrors('username');
});
