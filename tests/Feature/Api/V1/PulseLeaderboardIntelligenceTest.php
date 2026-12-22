<?php

use App\Discovery\LeaderboardRanker;
use App\Enums\DigestFrequency;
use App\Enums\Platform;
use App\Models\AccountSnapshot;
use App\Models\AiBriefing;
use App\Models\Collection;
use App\Models\Country;
use App\Models\Influencer;
use App\Models\InfluencerAccount;
use App\Models\Post;
use App\Models\Taxonomy;
use App\Models\Topic;
use App\Models\User;
use App\Settings\AiSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = actingAsMobile();
});

function v1Creator(string $name, Platform $platform = Platform::YouTube, int $followers = 1000, array $attributes = []): Influencer
{
    $influencer = Influencer::factory()->create(['name' => $name] + $attributes);
    InfluencerAccount::factory()->for($influencer)->create(['platform' => $platform, 'handle' => '@'.Str::slug($name), 'followers' => $followers]);

    return $influencer->fresh('accounts');
}

function v1Post(Influencer $influencer, int $hoursAgo = 1, int $likes = 0, array $attributes = []): Post
{
    return Post::factory()->for($influencer->accounts->first(), 'account')->create(['published_at' => now()->subHours($hoursAgo), 'metrics' => ['likes' => $likes, 'comments' => 0]] + $attributes);
}

function v1Country(string $iso2, string $name): Country
{
    return Country::create(['iso2' => $iso2, 'iso3' => $iso2.'X', 'name' => $name, 'phone_code' => '1', 'region' => 'Asia', 'subregion' => 'Asia']);
}

describe('Pulse', function () {
    it('returns totals, topics, countries and activity', function () {
        $kw = v1Country('KW', 'Kuwait');
        $cooking = Topic::factory()->create(['name' => 'Cooking']);
        $chef = v1Creator('Chef', attributes: ['country_id' => $kw->id, 'language' => 'Arabic']);
        $other = v1Creator('Other', Platform::X);

        v1Post($chef, 2)->topics()->attach($cooking);
        v1Post($chef, 3)->topics()->attach($cooking);
        v1Post($other, 4);
        v1Post($other, 30); // the 24 hours before
        $this->user->follow($chef);

        $this->getJson('/api/v1/pulse')
            ->assertOk()
            ->assertJsonPath('data.stats.posts', 3)
            ->assertJsonPath('data.stats.previous_posts', 1)
            ->assertJsonPath('data.stats.change', 200)
            ->assertJsonPath('data.stats.creators', 2)
            ->assertJsonPath('data.topics.0.topic.name', 'Cooking')
            ->assertJsonPath('data.topics.0.posts', 2)
            ->assertJsonCount(7, 'data.topics.0.spark')
            ->assertJsonPath('data.countries.0.country.iso2', 'KW')
            ->assertJsonPath('data.countries.0.posts', 2)
            ->assertJsonPath('data.activity.0.action', fn (string $action) => str_ends_with($action, 'on X'))
            ->assertJsonPath('data.activity.0.post.influencer.name', 'Other')
            ->assertJsonPath('meta.range', '24h')
            ->assertJsonPath('meta.languages', fn (array $languages) => in_array('Arabic', $languages, true))
            ->assertJsonCount(3, 'meta.ranges');
    });

    it('filters by platform, country, category, language and range', function () {
        $kw = v1Country('KW', 'Kuwait');
        $food = Taxonomy::create(['type' => 'category', 'name' => 'Food', 'slug' => 'food']);
        $chef = v1Creator('Chef', attributes: ['country_id' => $kw->id, 'category_id' => $food->id, 'language' => 'Arabic']);
        $other = v1Creator('Other', Platform::X);
        v1Post($chef, 2);
        v1Post($other, 2);
        v1Post($other, 24 * 5);

        $posts = fn (string $query) => $this->getJson('/api/v1/pulse?'.$query)->assertOk()->json('data.stats.posts');

        expect($posts('platform=x'))->toBe(1)
            ->and($posts('platform=x&range=7d'))->toBe(2)
            ->and($posts('country=KW'))->toBe(1)
            ->and($posts('category=food'))->toBe(1)
            ->and($posts('language=Arabic'))->toBe(1);

        $this->getJson('/api/v1/pulse?category=nope&country=ZZ&range=1y&platform=myspace')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['category', 'country', 'range', 'platform']);
    });

    it('lists posts doing better than usual and fast-growing creators', function () {
        $star = v1Creator('Star');
        foreach ([10, 10, 10] as $i => $likes) {
            v1Post($star, 24 * ($i + 3), $likes);
        }
        $hit = v1Post($star, 2, 100);
        AccountSnapshot::create(['influencer_account_id' => $star->accounts->first()->id, 'followers' => 1000, 'captured_on' => today()->subDays(6)]);
        AccountSnapshot::create(['influencer_account_id' => $star->accounts->first()->id, 'followers' => 1500, 'captured_on' => today()]);

        $response = $this->getJson('/api/v1/pulse')->assertOk();

        expect($response->json('data.popular.0.post.id'))->toBe($hit->id)
            ->and($response->json('data.popular.0.lift'))->toBeGreaterThan(1)
            ->and($response->json('data.popular.0.post.saved'))->toBeFalse()
            ->and($response->json('data.rising.0.influencer.name'))->toBe('Star')
            ->and($response->json('data.rising.0.growth'))->toEqual(50)
            ->and($response->json('data.rising.0.influencer.following'))->toBeFalse();
    });

    it('serves the live activity on its own, uncached', function () {
        $creator = v1Creator('Poster');
        $this->getJson('/api/v1/pulse/activity')->assertOk()->assertJsonPath('data', []);

        v1Post($creator, 1);

        $this->getJson('/api/v1/pulse/activity')->assertOk()->assertJsonPath('data.0.post.influencer.name', 'Poster');
    });
});

describe('Leaderboard', function () {
    it('ranks creators by the chosen sort and filters', function () {
        $kw = v1Country('KW', 'Kuwait');
        $big = v1Creator('Big One', Platform::YouTube, 9000);
        $mid = v1Creator('Mid One', Platform::X, 5000, ['country_id' => $kw->id]);
        v1Creator('Podcast One', Platform::ApplePodcasts, 0);
        v1Post($mid, 2, 500);
        v1Post($big, 2, 90);
        foreach ([[$big, 9000, 9900], [$mid, 5000, 5100]] as [$who, $from, $to]) {
            AccountSnapshot::create(['influencer_account_id' => $who->accounts->first()->id, 'followers' => $from, 'captured_on' => today()->subDays(5)]);
            AccountSnapshot::create(['influencer_account_id' => $who->accounts->first()->id, 'followers' => $to, 'captured_on' => today()]);
        }
        app(LeaderboardRanker::class)->rank();
        $this->user->follow($mid);

        $names = fn (string $query = '') => collect($this->getJson('/api/v1/leaderboard?'.$query)->assertOk()->json('data'))->pluck('influencer.name')->all();

        expect($names())->toBe(['Big One', 'Mid One'])
            ->and($names('sort=engagement'))->toBe(['Mid One', 'Big One'])
            ->and($names('sort=growth7'))->toBe(['Big One', 'Mid One'])
            ->and($names('country=KW'))->toBe(['Mid One'])
            ->and($names('platform=x'))->toBe(['Mid One'])
            ->and($names('platform=apple_podcasts'))->toBe([]);

        $this->getJson('/api/v1/leaderboard')
            ->assertJsonPath('data.0.position', 1)
            ->assertJsonPath('data.0.followers', 9000)
            ->assertJsonPath('data.0.growth_7d', 10)
            ->assertJsonPath('data.1.influencer.following', true)
            ->assertJsonPath('meta.tab', 'creators')
            ->assertJsonPath('meta.sort', 'followers')
            ->assertJsonCount(4, 'meta.sorts');

        expect($this->getJson('/api/v1/leaderboard')->json('meta.ranked_at'))->not->toBeNull();
    });

    it('lists top public collections and topics', function () {
        $owner = User::factory()->create();
        Collection::create(['user_id' => $owner->id, 'name' => 'Small List', 'is_public' => true, 'followers_count' => 2]);
        $big = Collection::create(['user_id' => $owner->id, 'name' => 'Big List', 'is_public' => true, 'followers_count' => 9]);
        Collection::create(['user_id' => $owner->id, 'name' => 'Private List', 'is_public' => false, 'followers_count' => 99]);
        $this->user->followedCollections()->attach($big);
        $gaming = Topic::factory()->create(['name' => 'Gaming']);
        Topic::factory()->create(['name' => 'Quiet']);
        $this->user->followedTopics()->attach($gaming);

        $this->getJson('/api/v1/leaderboard?tab=collections')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.collection.name', 'Big List')
            ->assertJsonPath('data.0.collection.following', true)
            ->assertJsonPath('data.1.collection.following', false)
            ->assertJsonPath('meta.ranked_at', null);

        $this->getJson('/api/v1/leaderboard?tab=topics')
            ->assertOk()
            ->assertJsonPath('data.0.topic.name', 'Gaming')
            ->assertJsonPath('data.0.topic.followers_count', 1)
            ->assertJsonPath('data.0.topic.posts_count', 0)
            ->assertJsonPath('data.0.topic.following', true);
    });
});

describe('AI Intelligence', function () {
    beforeEach(function () {
        $this->creator = v1Creator('Briefing Creator');
        $this->user->follow($this->creator);
        $this->topic = Topic::factory()->create(['name' => 'Space Travel', 'slug' => 'space-travel']);
        $this->post = v1Post($this->creator, 2, 0, ['summary' => 'Rocket launch recap.', 'summarized_at' => now()]);
        $this->post->topics()->attach($this->topic);
    });

    it('returns no briefing until one is written', function () {
        $this->getJson('/api/v1/intelligence/briefing')
            ->assertOk()
            ->assertJsonPath('data', null)
            ->assertJsonPath('meta.ai_available', false);
    });

    it('returns today\'s briefing with the posts behind each section', function () {
        $hidden = v1Post($this->creator, 3, 0, ['hidden_at' => now()]);
        AiBriefing::create(['user_id' => $this->user->id, 'date' => today(), 'content' => [
            'headline' => 'Rockets everywhere',
            'sections' => [['topic' => 'Space Travel', 'summary' => 'A launch.', 'post_ids' => [$this->post->id, $hidden->id, 424242]]],
            'compare' => null,
        ]]);

        $this->getJson('/api/v1/intelligence/briefing')
            ->assertOk()
            ->assertJsonPath('data.date', today()->toDateString())
            ->assertJsonPath('data.today', true)
            ->assertJsonPath('data.headline', 'Rockets everywhere')
            ->assertJsonPath('data.sections.0.summary', 'A launch.')
            ->assertJsonCount(1, 'data.sections.0.posts')
            ->assertJsonPath('data.sections.0.posts.0.id', $this->post->id)
            ->assertJsonPath('data.sections.0.posts.0.saved', false)
            ->assertJsonPath('data.compare', null);
    });

    it('keeps yesterday\'s briefing until today\'s is written, but not older ones', function () {
        AiBriefing::create(['user_id' => $this->user->id, 'date' => today()->subDays(2), 'content' => ['headline' => 'Old', 'sections' => []]]);
        $this->getJson('/api/v1/intelligence/briefing')->assertJsonPath('data', null);

        AiBriefing::create(['user_id' => $this->user->id, 'date' => today()->subDay(), 'content' => ['headline' => 'Yesterday', 'sections' => []]]);
        $this->getJson('/api/v1/intelligence/briefing')->assertJsonPath('data.headline', 'Yesterday')->assertJsonPath('data.today', false);
    });

    it('says whether AI is writing briefings now', function () {
        config(['services.openai.key' => 'test-key']);
        $this->getJson('/api/v1/intelligence/briefing')->assertJsonPath('meta.ai_available', true);
        $this->getJson('/api/v1/intelligence')->assertJsonPath('meta.ai_available', true);

        $settings = app(AiSettings::class);
        $settings->paused = true;
        $settings->save();

        $this->getJson('/api/v1/intelligence/briefing')->assertJsonPath('meta.ai_available', false);
    });

    it('returns the catch-up, topic highlights, compare and summaries', function () {
        $second = v1Creator('Second Creator');
        $this->user->follow($second);
        v1Post($second, 1, 0, ['summary' => 'Another launch.', 'summarized_at' => now()])->topics()->attach($this->topic);

        $this->getJson('/api/v1/intelligence')
            ->assertOk()
            ->assertJsonPath('data.catch_up.posts', 2)
            ->assertJsonPath('data.catch_up.alerts', 0)
            ->assertJsonCount(2, 'data.catch_up.creators')
            ->assertJsonPath('data.highlights.0.topic.name', 'Space Travel')
            ->assertJsonPath('data.highlights.0.label', 'Hot')
            ->assertJsonPath('data.highlights.0.posts', 2)
            ->assertJsonPath('data.compare.topic.name', 'Space Travel')
            ->assertJsonPath('data.compare.takeaway', null)
            ->assertJsonCount(2, 'data.compare.posts')
            ->assertJsonCount(2, 'data.summarized')
            ->assertJsonPath('data.preferences', ['topics' => [], 'style' => 'short', 'digest' => 'off', 'briefing_push' => false])
            ->assertJsonCount(2, 'meta.styles');
    });

    it('uses the briefing\'s compare and its takeaway when there is one', function () {
        $second = v1Creator('Second Creator');
        $this->user->follow($second);
        $other = v1Post($second, 1, 0, ['summary' => 'Another launch.', 'summarized_at' => now()]);
        $other->topics()->attach($this->topic);
        AiBriefing::create(['user_id' => $this->user->id, 'date' => today(), 'content' => [
            'headline' => 'Rockets',
            'sections' => [],
            'compare' => ['topic_id' => $this->topic->id, 'post_ids' => [$this->post->id, $other->id], 'takeaway' => 'They agree it went well.'],
        ]]);

        $this->getJson('/api/v1/intelligence')->assertJsonPath('data.compare.takeaway', 'They agree it went well.');
        $this->getJson('/api/v1/intelligence/briefing')
            ->assertJsonPath('data.compare.takeaway', 'They agree it went well.')
            ->assertJsonPath('data.compare.posts.0.id', $this->post->id);
    });

    it('saves AI preferences', function () {
        $this->patchJson('/api/v1/intelligence/preferences', ['topics' => [$this->topic->id], 'style' => 'detailed', 'digest' => 'weekly', 'briefing_push' => true])
            ->assertOk()
            ->assertJsonPath('data', ['topics' => [$this->topic->id], 'style' => 'detailed', 'digest' => 'weekly', 'briefing_push' => true]);

        $this->user->refresh();
        expect($this->user->followedTopics->pluck('id')->all())->toBe([$this->topic->id])
            ->and($this->user->user_preferences['ai']['summary_style'])->toBe('detailed')
            ->and($this->user->email_digest)->toBe(DigestFrequency::Weekly);

        // Only what is sent changes.
        $this->patchJson('/api/v1/intelligence/preferences', ['digest' => 'off'])
            ->assertJsonPath('data', ['topics' => [$this->topic->id], 'style' => 'detailed', 'digest' => 'off', 'briefing_push' => true]);

        $this->patchJson('/api/v1/intelligence/preferences', ['topics' => [999999], 'style' => 'long', 'digest' => 'hourly'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['topics.0', 'style', 'digest']);
    });
});
