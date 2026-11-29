<?php

use App\Discovery\Recommendations;
use App\Enums\RadarType;
use App\Feed\SmartFeed;
use App\Models\Influencer;
use App\Models\InfluencerAccount;
use App\Models\Post;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
});

function topicCreator(string $name, array $topics = []): Influencer
{
    $influencer = Influencer::factory()->create(['name' => $name]);
    InfluencerAccount::factory()->for($influencer)->create(['platform' => 'youtube']);
    $influencer->topics()->attach(collect($topics)->mapWithKeys(fn (Topic $t) => [$t->id => ['weight' => 0.5]]));

    return $influencer->fresh();
}

function topicPost(Influencer $influencer, string $title, array $topics = [], int $hoursAgo = 1): Post
{
    $post = Post::factory()->for($influencer->accounts->first(), 'account')->create(['title' => $title, 'published_at' => now()->subHours($hoursAgo)]);
    $post->topics()->attach(collect($topics)->pluck('id'));

    return $post;
}

it('recommends creators sharing topics or followed by similar users, never followed ones', function () {
    $cooking = Topic::factory()->create();
    $followed = topicCreator('Followed Chef', [$cooking]);
    $sameTopic = topicCreator('Other Chef', [$cooking]);
    $coFollowed = topicCreator('Co Followed');
    topicCreator('Unrelated');

    $this->user->follow($followed);
    $similar = User::factory()->create();
    $similar->follow($followed);
    $similar->follow($coFollowed);

    $names = app(Recommendations::class)->for($this->user)->pluck('name');

    expect($names->all())->toEqualCanonicalizing(['Other Chef', 'Co Followed'])
        ->and($names)->not->toContain('Followed Chef');
});

it('never suggests followed creators on Discover', function () {
    $topic = Topic::factory()->create();
    $followed = topicCreator('Followed One', [$topic]);
    topicCreator('Suggested One', [$topic]);
    $this->user->follow($followed);

    Volt::test('discover')->assertSee('Suggested One')->assertDontSee('Followed One');
});

it('changes the For You order with the content mix and freshness preferences', function () {
    $topic = Topic::factory()->create();
    $this->user->followedTopics()->attach($topic);
    $followed = topicCreator('Followed');
    $stranger = topicCreator('Stranger', [$topic]);
    $this->user->follow($followed);

    topicPost($followed, 'Followed newer', hoursAgo: 2);
    topicPost($stranger, 'Discovery older', [$topic], hoursAgo: 10);

    $order = fn () => app(SmartFeed::class)->personalized($this->user->fresh())->pluck('title')->all();

    // Relevant: the topic match (48h) outweighs 8 hours of age.
    expect($order())->toBe(['Discovery older', 'Followed newer']);

    // Latest with a followed mix: the topic boost shrinks and followed posts get lifted.
    $this->user->update(['user_preferences' => ['content_mix' => 'followed', 'freshness' => 'latest']]);
    expect($order())->toBe(['Followed newer', 'Discovery older']);
});

it('filters For You by following, recommended and topic', function () {
    $topic = Topic::factory()->create();
    $this->user->followedTopics()->attach($topic);
    $followed = topicCreator('Followed');
    $stranger = topicCreator('Stranger');
    $this->user->follow($followed);

    topicPost($followed, 'Mine');
    topicPost($stranger, 'In my topic', [$topic]);
    topicPost($stranger, 'Off topic');

    Volt::test('for-you')->assertSee('Mine')->assertSee('In my topic')->assertDontSee('Off topic')
        ->call('setFilter', 'following')->assertSee('Mine')->assertDontSee('In my topic')
        ->call('setFilter', 'recommended')->assertDontSee('Mine')->assertSee('In my topic')
        ->call('setFilter', 'topics', $topic->id)->assertSee('In my topic')->assertDontSee('Mine');
});

it('saves onboarding topics and creators', function () {
    $topic = Topic::factory()->create(['name' => 'Gaming']);
    $creator = topicCreator('Gamer', [$topic]);

    Volt::test('for-you')
        ->assertSee('Welcome! What are you into?')
        ->set('pickedTopics', [$topic->id])
        ->set('pickedCreators', [$creator->id])
        ->call('completeOnboarding')
        ->assertHasNoErrors()
        ->assertDontSee('Welcome! What are you into?');

    $user = $this->user->fresh();
    expect($user->followedTopics->pluck('id')->all())->toBe([$topic->id])
        ->and($user->isFollowing($creator))->toBeTrue()
        ->and($user->user_preferences['onboarded_at'])->not->toBeNull();
});

it('saves recommendation controls without dropping other preference keys', function () {
    $this->user->update(['user_preferences' => ['ai_tone' => 'short']]);

    Volt::test('for-you')
        ->set('contentMix', 'discovery')
        ->set('freshness', 'latest')
        ->set('postTypes', ['video'])
        ->set('platforms', ['youtube'])
        ->call('saveControls')
        ->assertHasNoErrors();

    expect($this->user->fresh()->user_preferences)->toMatchArray([
        'ai_tone' => 'short',
        'content_mix' => 'discovery',
        'freshness' => 'latest',
        'post_types' => ['video'],
        'platforms' => ['youtube'],
    ]);

    Volt::test('for-you')->set('contentMix', 'everything')->call('saveControls')->assertHasErrors('contentMix');
});

it('follows, unfollows and adds topics', function () {
    $topic = Topic::factory()->create();

    Volt::test('for-you')
        ->call('followTopic', $topic->id)
        ->set('newTopic', 'street food')
        ->call('addTopic');

    expect($this->user->followedTopics()->pluck('name')->all())->toEqualCanonicalizing([$topic->name, 'Street Food']);

    Volt::test('for-you')->call('unfollowTopic', $topic->id);
    expect($this->user->followedTopics()->pluck('name')->all())->toBe(['Street Food']);
});

it('shows the personalized match and keyword alerts', function () {
    $topic = Topic::factory()->create();
    $this->user->followedTopics()->attach($topic);
    $followed = topicCreator('Followed');
    $this->user->follow($followed);
    topicPost($followed, 'On topic', [$topic]);
    topicPost($followed, 'Off topic');
    $this->user->radars()->create(['type' => RadarType::Keyword, 'target' => 'giveaway']);

    expect(app(SmartFeed::class)->matchPercent($this->user))->toBe(50);
    Volt::test('for-you')->assertSee('50%')->assertSee('giveaway');
});

it('follows topics from Discover and searches topics', function () {
    $topic = Topic::factory()->create(['name' => 'Fitness']);

    Volt::test('discover')
        ->set('q', 'fitn')
        ->assertSee('Fitness')
        ->call('toggleTopic', $topic->id);

    expect($this->user->followedTopics()->whereKey($topic->id)->exists())->toBeTrue();
});

it('redirects explore to discover, keeping the query', function () {
    $this->get('/explore?category=tech')->assertRedirect(route('discover', ['category' => 'tech']))->assertStatus(301);
});
