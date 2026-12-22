<?php

use App\Models\AccountSnapshot;
use App\Models\Country;
use App\Models\Influencer;
use App\Models\InfluencerAccount;
use App\Models\Post;
use App\Models\Taxonomy;
use App\Models\Topic;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = actingAsMobile();
    $this->food = Taxonomy::create(['type' => 'category', 'name' => 'Food', 'slug' => 'food', 'meta' => ['emoji' => '🍕']]);
    $this->kuwait = Country::create(['name' => 'Kuwait', 'iso2' => 'KW', 'iso3' => 'KWT', 'phone_code' => '965', 'region' => 'Asia', 'subregion' => 'Western Asia']);
});

describe('search', function () {
    it('finds creators, posts, topics, categories and countries', function () {
        $chef = Influencer::factory()->create(['name' => 'Chef Sara', 'category_id' => $this->food->id, 'country_id' => $this->kuwait->id]);
        $account = InfluencerAccount::factory()->for($chef)->create(['platform' => 'youtube']);
        Post::factory()->for($account, 'account')->create(['title' => 'Best food in town']);
        Topic::factory()->create(['name' => 'Food Trucks', 'slug' => 'food-trucks']);
        $this->user->follow($chef);

        $this->getJson('/api/v1/search?q=food')
            ->assertOk()
            ->assertJsonPath('meta.searchable', true)
            ->assertJsonPath('data.influencers.0.id', $chef->id)
            ->assertJsonPath('data.influencers.0.following', true)
            ->assertJsonPath('data.posts.0.title', 'Best food in town')
            ->assertJsonPath('data.topics.0.name', 'Food Trucks')
            ->assertJsonPath('data.categories.0', ['id' => $this->food->id, 'slug' => 'food', 'name' => 'Food', 'emoji' => '🍕', 'influencers_count' => 1]);

        $this->getJson('/api/v1/search?q=kuwait')->assertJsonPath('data.countries.0.iso2', 'KW');
    });

    it('narrows to one group', function () {
        Influencer::factory()->create(['name' => 'Food Lover']);

        $this->getJson('/api/v1/search?q=food&type=posts')
            ->assertJsonPath('data.influencers', [])
            ->assertJsonPath('data.posts', []);
    });

    it('does not search for a single letter', function () {
        Influencer::factory()->create(['name' => 'Ali']);

        $this->getJson('/api/v1/search?q=a')
            ->assertOk()
            ->assertJsonPath('meta.searchable', false)
            ->assertJsonPath('data.influencers', []);
    });
});

describe('Discover', function () {
    it('suggests creators the user does not follow, narrowed by category and country', function () {
        $followed = Influencer::factory()->create(['category_id' => $this->food->id]);
        $suggested = Influencer::factory()->create(['category_id' => $this->food->id, 'country_id' => $this->kuwait->id]);
        Influencer::factory()->create(['category_id' => $this->food->id]);
        $this->user->follow($followed);

        $sections = $this->getJson('/api/v1/discover')->assertOk()->json('data.sections');

        expect($sections)->toHaveCount(1)
            ->and($sections[0]['key'])->toBe('suggested')
            ->and(collect($sections[0]['influencers'])->pluck('id'))->not->toContain($followed->id);

        $this->getJson('/api/v1/discover?country=kw')
            ->assertJsonCount(1, 'data.sections.0.influencers')
            ->assertJsonPath('data.sections.0.influencers.0.id', $suggested->id)
            ->assertJsonPath('data.filters.country.iso2', 'KW');
    });

    it('shows Trending Now and Rising This Week', function () {
        $hot = Influencer::factory()->create();
        $hot->forceFill(['trending_score' => 99])->save();
        $rising = Influencer::factory()->create();
        $account = InfluencerAccount::factory()->for($rising)->create(['platform' => 'youtube']);
        AccountSnapshot::create(['influencer_account_id' => $account->id, 'followers' => 1000, 'captured_on' => today()->subDays(5)]);
        AccountSnapshot::create(['influencer_account_id' => $account->id, 'followers' => 2000, 'captured_on' => today()]);

        $this->getJson('/api/v1/discover?tab=trending')
            ->assertJsonPath('data.sections.0.key', 'trending')
            ->assertJsonPath('data.sections.0.influencers.0.id', $hot->id)
            ->assertJsonPath('data.sections.1.key', 'rising')
            ->assertJsonPath('data.sections.1.influencers.0.id', $rising->id);
    });

    it('lists popular topics with a few top creators', function () {
        $topic = Topic::factory()->create();
        $topic->influencers()->attach(Influencer::factory()->count(5)->create(), ['weight' => 0.5]);
        $this->user->followedTopics()->attach($topic);

        $this->getJson('/api/v1/discover/topics')
            ->assertOk()
            ->assertJsonPath('data.0.id', $topic->id)
            ->assertJsonPath('data.0.following', true)
            ->assertJsonPath('data.0.followers_count', 1)
            ->assertJsonPath('data.0.influencers_count', 5)
            ->assertJsonCount(3, 'data.0.influencers');
    });

    it('lists categories and the countries that have creators', function () {
        Cache::flush();
        Influencer::factory()->create(['category_id' => $this->food->id, 'country_id' => $this->kuwait->id]);
        Country::create(['name' => 'Nowhere', 'iso2' => 'NW', 'iso3' => 'NWH', 'phone_code' => '1', 'region' => 'Asia', 'subregion' => 'Asia']);

        $this->getJson('/api/v1/categories')->assertJsonPath('data.0.slug', 'food')->assertJsonPath('data.0.influencers_count', 1);
        $this->getJson('/api/v1/countries')->assertExactJson(['data' => [['id' => $this->kuwait->id, 'name' => 'Kuwait', 'iso2' => 'KW', 'influencers_count' => 1]]]);
    });
});

describe('topics', function () {
    it('follows and unfollows a topic', function () {
        $topic = Topic::factory()->create();

        $this->postJson("/api/v1/topics/{$topic->id}/follow")->assertOk()->assertJsonPath('data.following', true);
        $this->getJson('/api/v1/topics?followed=1')->assertJsonCount(1, 'data');

        $this->deleteJson("/api/v1/topics/{$topic->id}/follow")->assertNoContent();
        $this->getJson('/api/v1/topics?followed=1')->assertJsonCount(0, 'data');
    });

    it('adds a topic by name, reusing one that exists', function () {
        $this->postJson('/api/v1/topics', ['name' => 'street food'])->assertCreated()->assertJsonPath('data.name', 'Street Food');
        $this->postJson('/api/v1/topics', ['name' => 'Street Food'])->assertOk();

        expect(Topic::count())->toBe(1);
    });
});
