<?php

use App\Enums\Platform;
use App\Http\Resources\V1\CollectionResource;
use App\Http\Resources\V1\InfluencerResource;
use App\Http\Resources\V1\NotificationResource;
use App\Http\Resources\V1\PostResource;
use App\Http\Resources\V1\UserResource;
use App\Models\Collection;
use App\Models\Influencer;
use App\Models\InfluencerAccount;
use App\Models\Post;
use App\Models\Topic;
use App\Models\User;
use App\Notifications\KeywordAlertNotification;
use App\Notifications\NewPostNotification;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

uses(RefreshDatabase::class);

function resolveResource($resource): array
{
    return json_decode($resource->toResponse(Request::create('/api/v1/x'))->getContent(), true)['data'];
}

it('sends the compact creator in lists and the full one on profiles', function () {
    $influencer = Influencer::factory()->create(['name' => 'Poster', 'is_verified' => true]);
    InfluencerAccount::factory()->for($influencer)->create(['platform' => Platform::YouTube, 'handle' => 'poster', 'followers' => 5000]);
    $influencer->topics()->attach(Topic::factory()->create(), ['weight' => 0.4]);

    $compact = resolveResource(new InfluencerResource($influencer));

    expect($compact)->toHaveKeys(['id', 'slug', 'name', 'avatar', 'verified', 'followers_count', 'combined_reach', 'web_url'])
        ->not->toHaveKeys(['bio', 'accounts', 'topics', 'following'])
        ->and($compact['verified'])->toBeTrue();

    $full = resolveResource(new InfluencerResource($influencer->load('accounts', 'topics', 'category')));

    expect($full)->toHaveKeys(['bio', 'cover', 'category', 'accounts', 'topics'])
        ->and($full['accounts'][0])->toMatchArray(['platform' => 'youtube', 'platform_label' => 'YouTube', 'handle' => 'poster', 'followers' => 5000, 'followers_unit' => 'Subscribers'])
        ->and($full['topics'][0]['weight'])->toBe(0.4);
});

it('adds following when the query asked for it', function () {
    $user = User::factory()->create();
    $influencer = Influencer::factory()->create();
    $user->follow($influencer);

    $loaded = Influencer::withExists(['follows as following' => fn ($q) => $q->where('user_id', $user->id)])->find($influencer->id);

    expect(resolveResource(new InfluencerResource($loaded))['following'])->toBeTrue();
});

it('sends a post with its creator, account and topics when loaded', function () {
    $post = Post::factory()->create();
    $post->topics()->attach(Topic::factory()->create());

    $data = resolveResource(new PostResource($post->load('influencer', 'account', 'topics')));

    expect($data['influencer']['id'])->toBe($post->influencer_id)
        ->and($data['account']['id'])->toBe($post->influencer_account_id)
        ->and($data['topics'])->toHaveCount(1)
        ->and($data['images'])->toBeArray()
        ->and($data['metrics'])->toBe([]);
});

it('never sends another user\'s email in a collection', function () {
    $owner = User::factory()->create(['email' => 'owner@example.com']);
    $collection = Collection::create(['user_id' => $owner->id, 'name' => 'Tech']);

    $data = resolveResource(new CollectionResource($collection->load('user')->loadCount('influencers')));

    expect($data)->toMatchArray(['name' => 'Tech', 'public' => false, 'share_url' => null, 'influencers_count' => 0])
        ->and($data['owner'])->toHaveKeys(['id', 'name', 'username', 'avatar'])
        ->and(json_encode($data))->not->toContain('owner@example.com');
});

it('sends the signed-in user their private fields', function () {
    $user = User::factory()->create(['email_verified_at' => null]);

    expect(resolveResource(new UserResource($user)))->toMatchArray(['email' => $user->email, 'email_verified' => false, 'has_password' => true]);
});

it('turns a new-post notification into a fixed shape', function () {
    $user = User::factory()->create();
    $influencer = Influencer::factory()->create(['name' => 'Poster']);
    $account = InfluencerAccount::factory()->for($influencer)->create(['platform' => Platform::YouTube]);
    $posts = Post::factory()->count(2)->for($account, 'account')->create();
    $user->notifyNow(new NewPostNotification($account, new EloquentCollection($posts->all())));

    $data = resolveResource(new NotificationResource($user->notifications()->first()));

    expect($data)->toMatchArray(['type' => 'new-post', 'read' => false, 'platform' => 'youtube', 'count' => 2])
        ->and($data['creator'])->toMatchArray(['slug' => $influencer->slug, 'name' => 'Poster'])
        ->and($data['post_ids'])->toHaveCount(2)
        ->not->toHaveKeys(['matched', 'breaking']);
});

it('gives a Radar alert the post it matched', function () {
    $user = User::factory()->create();
    $account = InfluencerAccount::factory()->for(Influencer::factory())->create(['platform' => Platform::YouTube]);
    $post = Post::factory()->for($account, 'account')->create();
    $user->notifyNow(new KeywordAlertNotification($post, ['Messi'], ['keyword']));

    $data = resolveResource(new NotificationResource($user->notifications()->first()));

    expect($data)->toMatchArray(['type' => 'keyword-alert', 'post_ids' => [$post->id], 'matched' => ['Messi']]);
});
