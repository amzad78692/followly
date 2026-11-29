<?php

use App\Discovery\LeaderboardRanker;
use App\Discovery\Pulse;
use App\Enums\Platform;
use App\Models\AccountSnapshot;
use App\Models\Collection;
use App\Models\Country;
use App\Models\Influencer;
use App\Models\InfluencerAccount;
use App\Models\Post;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Volt\Volt;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
});

function pulseCreator(string $name, Platform $platform = Platform::YouTube, int $followers = 1000, array $attributes = []): Influencer
{
    $influencer = Influencer::factory()->create(['name' => $name] + $attributes);
    InfluencerAccount::factory()->for($influencer)->create(['platform' => $platform, 'handle' => '@'.Str::slug($name), 'followers' => $followers]);

    return $influencer->fresh('accounts');
}

function pulsePost(Influencer $influencer, int $hoursAgo = 1, int $likes = 0, array $topics = [], ?Platform $platform = null): Post
{
    $account = $platform ? $influencer->accounts->firstWhere('platform', $platform) : $influencer->accounts->first();
    $post = Post::factory()->for($account, 'account')->create(['published_at' => now()->subHours($hoursAgo), 'metrics' => ['likes' => $likes, 'comments' => 0]]);
    $post->topics()->attach(collect($topics)->pluck('id'));

    return $post;
}

function pulseCountry(string $iso2, string $name): Country
{
    return Country::create(['iso2' => $iso2, 'iso3' => $iso2.'X', 'name' => $name, 'phone_code' => '1', 'region' => 'Asia', 'subregion' => 'Asia']);
}

it('counts posts, creators and countries against the previous period', function () {
    $kw = pulseCountry('KW', 'Kuwait');
    $a = pulseCreator('Alpha', attributes: ['country_id' => $kw->id]);
    $b = pulseCreator('Beta');

    pulsePost($a, 2);
    pulsePost($a, 3);
    pulsePost($b, 5);
    pulsePost($b, 30); // previous 24h

    expect((new Pulse)->stats())->toMatchArray([
        'posts' => 3, 'previous_posts' => 1, 'change' => 200.0, 'creators' => 2, 'countries' => 1,
    ]);
});

it('filters Pulse by platform, country, language and range', function () {
    $kw = pulseCountry('KW', 'Kuwait');
    $yt = pulseCreator('Tube', attributes: ['country_id' => $kw->id, 'language' => 'Arabic']);
    $x = pulseCreator('Xer', Platform::X);

    pulsePost($yt, 2);
    pulsePost($x, 2);
    pulsePost($x, 24 * 5);

    expect((new Pulse(platform: Platform::X))->stats()['posts'])->toBe(1)
        ->and((new Pulse(platform: Platform::X, range: '7d'))->stats()['posts'])->toBe(2)
        ->and((new Pulse(countryId: $kw->id))->stats()['posts'])->toBe(1)
        ->and((new Pulse(language: 'Arabic'))->stats()['posts'])->toBe(1)
        ->and((new Pulse(range: 'bogus'))->range)->toBe('24h');
});

it('trends topics with percent change and a sparkline', function () {
    $cooking = Topic::factory()->create(['name' => 'Cooking']);
    $tech = Topic::factory()->create(['name' => 'Tech']);
    $creator = pulseCreator('Chef');

    pulsePost($creator, 1, topics: [$cooking]);
    pulsePost($creator, 2, topics: [$cooking]);
    pulsePost($creator, 3, topics: [$cooking, $tech]);
    pulsePost($creator, 30, topics: [$cooking]);

    $topics = (new Pulse)->topics();

    expect($topics->pluck('topic.name')->all())->toBe(['Cooking', 'Tech'])
        ->and($topics[0])->toMatchArray(['posts' => 3, 'previous' => 1, 'change' => 200.0])
        ->and(array_sum($topics[0]['spark']))->toBe(3)
        ->and($topics[1]['change'])->toBeNull()
        ->and(Pulse::sparkline([0, 1, 2]))->toBe('0,22 40,12 80,2');
});

it('ranks popular posts by engagement against the creator usual', function () {
    $big = pulseCreator('Big');
    $small = pulseCreator('Small');

    pulsePost($big, 48, 1000);
    $bigToday = pulsePost($big, 1, 1200); // 1.1× usual
    pulsePost($small, 48, 10);
    $smallToday = pulsePost($small, 1, 100); // 1.8× usual

    expect((new Pulse)->popularPosts()->pluck('id')->all())->toBe([$smallToday->id, $bigToday->id]);
});

it('shows rising creators, countries and live activity on the Pulse page', function () {
    $kw = pulseCountry('KW', 'Kuwait');
    $riser = pulseCreator('Riser', attributes: ['country_id' => $kw->id]);
    AccountSnapshot::create(['influencer_account_id' => $riser->accounts->first()->id, 'followers' => 1000, 'captured_on' => today()->subDays(5)]);
    AccountSnapshot::create(['influencer_account_id' => $riser->accounts->first()->id, 'followers' => 1500, 'captured_on' => today()]);
    pulsePost($riser, 1);

    expect((new Pulse)->rising()->first()->growth)->toBe(50.0)
        ->and((new Pulse)->countries()->first()['country']->iso2)->toBe('KW')
        ->and(Pulse::flag('KW'))->toBe('🇰🇼');

    Volt::test('pulse')
        ->assertSee('Riser')
        ->assertSee('Kuwait')
        ->assertSeeInOrder(['@riser', 'uploaded a video on YouTube'])
        ->assertSeeHtml('wire:poll')
        ->set('platform', 'x')
        ->assertDontSee('uploaded a video on YouTube');
});

it('keeps filters in the URL and caches the numbers', function () {
    $creator = pulseCreator('Cached');
    pulsePost($creator, 1);
    expect((new Pulse)->stats()['posts'])->toBe(1);

    pulsePost($creator, 2);
    expect((new Pulse)->stats()['posts'])->toBe(1); // cached for Pulse::CACHE_SECONDS

    $this->travel(Pulse::CACHE_SECONDS + 60)->seconds();
    expect((new Pulse)->stats()['posts'])->toBe(2);

    pulsePost($creator, 3);
    $this->artisan('pulse:warm')->assertSuccessful();
    expect((new Pulse)->stats()['posts'])->toBe(3); // warmed ahead of the visitor

    pulsePost(pulseCreator('Poster', Platform::X), 1);

    $this->get('/pulse?platform=x')->assertOk()->assertSee('@poster')->assertDontSee('@cached');
});

it('writes leaderboard ranks nightly, leaving platforms without follower counts out', function () {
    $tube = pulseCreator('Tube', Platform::YouTube, 5000);
    InfluencerAccount::factory()->for($tube)->create(['platform' => Platform::Spotify, 'handle' => 'show', 'followers' => 0]);
    $podcast = pulseCreator('Podcaster', Platform::ApplePodcasts, 0);
    pulsePost($tube, 2, 100);

    $this->artisan('influencers:rank --leaderboard')->assertSuccessful();

    $all = DB::table('creator_ranks')->where('platform', LeaderboardRanker::ALL)->get()->keyBy('influencer_id');

    expect($all[$tube->id]->followers)->toBe(5000)
        ->and($all[$tube->id]->engagement_rate)->toEqual(2.0)
        ->and($all[$podcast->id]->followers)->toBeNull()
        ->and(DB::table('creator_ranks')->where('platform', 'spotify')->value('followers'))->toBeNull()
        ->and(DB::table('creator_ranks')->count())->toBe(5);
});

it('orders the leaderboard by the chosen sort and filters', function () {
    $kw = pulseCountry('KW', 'Kuwait');
    $big = pulseCreator('Big One', Platform::YouTube, 9000);
    $mid = pulseCreator('Mid One', Platform::X, 5000, ['country_id' => $kw->id]);
    pulseCreator('Podcast One', Platform::ApplePodcasts, 0);
    pulsePost($mid, 2, 500);
    pulsePost($big, 2, 90);
    foreach ([[$big, 9000, 9900], [$mid, 5000, 5100]] as [$who, $from, $to]) {
        AccountSnapshot::create(['influencer_account_id' => $who->accounts->first()->id, 'followers' => $from, 'captured_on' => today()->subDays(5)]);
        AccountSnapshot::create(['influencer_account_id' => $who->accounts->first()->id, 'followers' => $to, 'captured_on' => today()]);
    }

    app(LeaderboardRanker::class)->rank();

    $names = fn ($component) => $component->instance()->creators->pluck('name')->all();

    expect($names(Volt::test('leaderboard')))->toBe(['Big One', 'Mid One'])
        ->and($names(Volt::test('leaderboard')->set('sort', 'engagement')))->toBe(['Mid One', 'Big One'])
        ->and($names(Volt::test('leaderboard')->set('sort', 'growth7')))->toBe(['Big One', 'Mid One'])
        ->and($names(Volt::test('leaderboard')->set('country', 'KW')))->toBe(['Mid One'])
        ->and($names(Volt::test('leaderboard')->set('platform', 'x')))->toBe(['Mid One'])
        ->and($names(Volt::test('leaderboard')->set('platform', 'apple_podcasts')))->toBe([]);

    Volt::test('leaderboard')->assertSee('Big One')->assertDontSee('Podcast One');
});

it('lists top public collections and topics', function () {
    $owner = User::factory()->create();
    Collection::create(['user_id' => $owner->id, 'name' => 'Small List', 'is_public' => true, 'followers_count' => 2]);
    Collection::create(['user_id' => $owner->id, 'name' => 'Big List', 'is_public' => true, 'followers_count' => 9]);
    Collection::create(['user_id' => $owner->id, 'name' => 'Private List', 'is_public' => false, 'followers_count' => 99]);
    $topic = Topic::factory()->create(['name' => 'Gaming']);
    $this->user->followedTopics()->attach($topic);

    Volt::test('leaderboard')->call('setTab', 'collections')
        ->assertSeeInOrder(['Big List', 'Small List'])
        ->assertDontSee('Private List')
        ->call('setTab', 'topics')
        ->assertSee('Gaming');
});
