<?php

use App\Enums\Platform;
use App\Feed\SmartFeed;
use App\Models\Collection;
use App\Models\Influencer;
use App\Models\InfluencerAccount;
use App\Models\Post;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function apiCreator(string $name, array $platforms = ['youtube']): Influencer
{
    $influencer = Influencer::factory()->create(['name' => $name]);

    foreach ($platforms as $platform) {
        InfluencerAccount::factory()->for($influencer)->create(['platform' => $platform, 'handle' => '@'.str($name)->slug().'_'.$platform]);
    }

    return $influencer->fresh('accounts');
}

function apiPost(Influencer $influencer, string $platform = 'youtube', array $attributes = []): Post
{
    return Post::factory()->for($influencer->accounts->firstWhere('platform', Platform::from($platform)), 'account')->create($attributes);
}

/**
 * Every page of a list endpoint, following next_cursor.
 */
function allPages($test, string $uri, int $perPage = 2): array
{
    $ids = [];
    $cursor = null;

    do {
        $separator = str_contains($uri, '?') ? '&' : '?';
        $page = $test->getJson($uri.$separator.'per_page='.$perPage.($cursor ? '&cursor='.urlencode($cursor) : ''))->assertOk()->json();
        $ids = [...$ids, ...array_column($page['data'], 'id')];
        $cursor = $page['meta']['next_cursor'];
    } while ($cursor);

    return $ids;
}

beforeEach(function () {
    $this->user = actingAsMobile();
});

describe('My Feed', function () {
    it('shows only posts from tracked accounts and filters by platform', function () {
        $followed = apiCreator('Followed', ['youtube', 'x']);
        $other = apiCreator('Other');
        $this->user->follow($followed);

        $video = apiPost($followed, 'youtube');
        $tweet = apiPost($followed, 'x');
        apiPost($other);
        apiPost($followed, 'youtube', ['hidden_at' => now()]);

        expect(collect($this->getJson('/api/v1/feed')->assertOk()->json('data'))->pluck('id')->sort()->values()->all())
            ->toBe(collect([$video->id, $tweet->id])->sort()->values()->all());

        $this->getJson('/api/v1/feed?platform=x')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $tweet->id);
    });

    it('pages the Smart feed in the same order as the website, without repeats', function () {
        $a = apiCreator('A', ['youtube', 'x']);
        $b = apiCreator('B');
        $this->user->follow($a);
        $this->user->follow($b);
        $this->user->follows()->where('influencer_id', $b->id)->update(['watchlisted_at' => now()]);

        foreach (range(1, 4) as $i) {
            apiPost($a, 'youtube', ['published_at' => now()->subHours($i * 5), 'metrics' => ['likes' => $i === 3 ? 900 : 10]]);
            apiPost($a, 'x', ['published_at' => now()->subHours($i * 3)]);
            apiPost($b, 'youtube', ['published_at' => now()->subHours($i * 7)]);
        }

        $web = app(SmartFeed::class)->query($this->user->fresh())->pluck('posts.id')->all();

        expect(allPages($this, '/api/v1/feed'))->toBe($web)->toHaveCount(12);
    });

    it('pages the latest-first feed newest first', function () {
        $a = apiCreator('A');
        $this->user->follow($a);
        $posts = collect(range(1, 5))->map(fn ($i) => apiPost($a, 'youtube', ['published_at' => now()->subHours($i)]));

        expect(allPages($this, '/api/v1/feed?sort=latest'))->toBe($posts->pluck('id')->all());
    });

    it('shows a SmartLink group once, with every version', function () {
        $a = apiCreator('A', ['youtube', 'x']);
        $this->user->follow($a);
        $video = apiPost($a, 'youtube');
        $tweet = apiPost($a, 'x');
        $video->update(['group_id' => $video->id]);
        $tweet->update(['group_id' => $video->id]);

        $this->getJson('/api/v1/feed')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $video->id)
            ->assertJsonCount(2, 'data.0.versions');
    });

    it('marks saved posts and followed creators', function () {
        $a = apiCreator('A');
        $this->user->follow($a);
        $saved = apiPost($a);
        apiPost($a, 'youtube', ['published_at' => now()->subDay()]);
        $this->user->savedPosts()->attach($saved);

        $data = collect($this->getJson('/api/v1/feed?sort=latest')->json('data'))->keyBy('id');

        expect($data[$saved->id]['saved'])->toBeTrue()
            ->and($data->except($saved->id)->first()['saved'])->toBeFalse()
            ->and($data[$saved->id]['influencer']['following'])->toBeTrue();
    });

    it('narrows to the watchlist', function () {
        $starred = apiCreator('Starred');
        $plain = apiCreator('Plain');
        $this->user->follow($starred);
        $this->user->follow($plain);
        $this->user->follows()->where('influencer_id', $starred->id)->update(['watchlisted_at' => now()]);
        $post = apiPost($starred);
        apiPost($plain);

        $this->getJson('/api/v1/feed?scope=watchlist')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $post->id);
    });

    it('shows an own collection or a followed public one, but not someone else\'s private one', function () {
        $inside = apiCreator('Inside');
        apiCreator('Outside');
        $post = apiPost($inside);

        $own = Collection::create(['user_id' => $this->user->id, 'name' => 'Mine']);
        $own->influencers()->attach($inside);

        $public = Collection::create(['user_id' => User::factory()->create()->id, 'name' => 'Public', 'is_public' => true]);
        $public->influencers()->attach($inside);
        $this->user->followedCollections()->attach($public);

        $private = Collection::create(['user_id' => User::factory()->create()->id, 'name' => 'Private']);

        $this->getJson("/api/v1/feed?scope=collection&collection_id={$own->id}")->assertJsonPath('data.0.id', $post->id);
        $this->getJson("/api/v1/feed?scope=collection&collection_id={$public->id}")->assertJsonPath('data.0.id', $post->id);
        $this->getJson("/api/v1/feed?scope=collection&collection_id={$private->id}")->assertNotFound();
        $this->getJson('/api/v1/feed?scope=collection')->assertUnprocessable()->assertJsonValidationErrors('collection_id');
    });

    it('lists saved posts newest save first, across pages', function () {
        $a = apiCreator('A');
        $posts = collect(range(1, 3))->map(fn () => apiPost($a));
        $this->user->savedPosts()->attach($posts[1]);
        $this->user->savedPosts()->attach($posts[0]);
        $this->user->savedPosts()->attach($posts[2]);

        expect(allPages($this, '/api/v1/feed?scope=saved'))->toBe([$posts[2]->id, $posts[0]->id, $posts[1]->id]);
    });

    it('says whether the user follows anyone, for the empty state', function () {
        $this->getJson('/api/v1/feed')->assertJsonPath('meta.following_anyone', false)->assertJsonCount(0, 'data');
    });

    it('counts posts that arrived since a time', function () {
        $a = apiCreator('A');
        $this->user->follow($a);
        $this->travel(-1)->hours();
        apiPost($a);
        $this->travelBack();
        $since = now()->subMinutes(5)->toIso8601String();
        apiPost($a);
        apiPost(apiCreator('Not followed'));

        $this->getJson('/api/v1/feed/new-count?since='.urlencode($since))->assertExactJson(['data' => ['count' => 1]]);
    });
});

describe('posts', function () {
    it('shows a post with its creator, account and topics', function () {
        $post = apiPost(apiCreator('A'));
        $post->topics()->attach(Topic::factory()->create());

        $this->getJson("/api/v1/posts/{$post->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $post->id)
            ->assertJsonPath('data.influencer.name', 'A')
            ->assertJsonPath('data.account.platform', 'youtube')
            ->assertJsonCount(1, 'data.topics')
            ->assertJsonPath('data.saved', false);
    });

    it('does not show a post an admin hid', function () {
        $post = apiPost(apiCreator('A'), 'youtube', ['hidden_at' => now()]);

        $this->getJson("/api/v1/posts/{$post->id}")->assertNotFound();
    });
});

describe('For You', function () {
    it('ranks followed and topic posts like the website, across pages', function () {
        $followed = apiCreator('Followed');
        $stranger = apiCreator('Stranger');
        $topic = Topic::factory()->create();
        $this->user->follow($followed);
        $this->user->followedTopics()->attach($topic);

        foreach (range(1, 3) as $i) {
            apiPost($followed, 'youtube', ['published_at' => now()->subHours($i * 4)]);
            apiPost($stranger, 'youtube', ['published_at' => now()->subHours($i * 5)])->topics()->attach($topic);
            apiPost($stranger, 'youtube', ['published_at' => now()->subHours($i)]); // neither followed nor in a topic
        }

        $web = app(SmartFeed::class)->personalized($this->user->fresh())->pluck('posts.id')->all();

        expect(allPages($this, '/api/v1/for-you'))->toBe($web)->toHaveCount(6);
        expect(allPages($this, '/api/v1/for-you?filter=recommended'))->toHaveCount(3);
    });

    it('asks a new user to onboard, then follows what they picked', function () {
        $topic = Topic::factory()->create();
        $creator = apiCreator('Pick Me');

        $this->getJson('/api/v1/for-you/overview')->assertOk()->assertJsonPath('data.onboarding', true);
        $this->getJson('/api/v1/for-you/onboarding')->assertOk()->assertJsonPath('data.creators.0.id', $creator->id);

        $this->postJson('/api/v1/for-you/onboarding', ['topic_ids' => [$topic->id], 'influencer_ids' => [$creator->id]])->assertOk();

        expect($this->user->followedTopics()->pluck('topics.id')->all())->toBe([$topic->id])
            ->and($this->user->isFollowing($creator))->toBeTrue();
        $this->getJson('/api/v1/for-you/overview')->assertJsonPath('data.onboarding', false);
    });

    it('lets a user skip onboarding', function () {
        $this->postJson('/api/v1/for-you/onboarding/skip')->assertOk();

        $this->getJson('/api/v1/for-you/overview')->assertJsonPath('data.onboarding', false);
    });

    it('saves the Recommendation Controls without losing other preferences', function () {
        $this->user->update(['user_preferences' => ['ai_language' => 'ar']]);

        $this->patchJson('/api/v1/for-you/preferences', ['content_mix' => 'discovery', 'platforms' => ['youtube']])
            ->assertOk()
            ->assertJsonPath('data', ['content_mix' => 'discovery', 'freshness' => 'relevant', 'post_types' => [], 'platforms' => ['youtube']]);

        expect($this->user->fresh()->user_preferences)->toMatchArray(['ai_language' => 'ar', 'content_mix' => 'discovery']);
        $this->patchJson('/api/v1/for-you/preferences', ['content_mix' => 'random'])->assertUnprocessable();
    });
});
