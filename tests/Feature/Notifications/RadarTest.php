<?php

use App\Enums\Platform;
use App\Enums\RadarType;
use App\Events\PostsSynced;
use App\Jobs\SendPush;
use App\Models\DeviceToken;
use App\Models\Influencer;
use App\Models\InfluencerAccount;
use App\Models\Post;
use App\Models\Topic;
use App\Models\User;
use App\Notifications\NewPostsDigest;
use App\Notifications\NotificationPreferences;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Volt\Volt;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create(['email_digest' => 'daily']);
    $this->influencer = Influencer::factory()->create(['name' => 'Poster']);
    $this->account = InfluencerAccount::factory()->for($this->influencer)->create(['platform' => Platform::Instagram]);
});

function radarSync(InfluencerAccount $account, array $captions, array $attributes = []): Collection
{
    $posts = new Collection(array_map(fn ($caption) => Post::factory()->for($account, 'account')->create(['title' => $caption, 'body' => null, 'published_at' => now(), ...$attributes]), $captions));

    PostsSynced::dispatch($account, $posts);

    return $posts;
}

function radarDevice(User $user): void
{
    DeviceToken::create([
        'user_id' => $user->id,
        'personal_access_token_id' => $user->createToken('Device', ['watch'])->accessToken->id,
        'platform' => 'ios',
        'token' => 'device-'.$user->id,
        'last_seen_at' => now(),
    ]);
}

function alertedPushes(): int
{
    return Queue::pushed(SendPush::class)->filter(fn ($job) => $job->title !== null)->count();
}

it('gives one alert when one post matches two rules, and no separate new post update', function () {
    $this->travelTo(now()->subDay());
    $this->user->follow($this->influencer);
    $this->travelBack();

    $this->user->radars()->create(['type' => RadarType::Keyword, 'target' => 'giveaway']);
    $this->user->radars()->create(['type' => RadarType::Creator, 'target' => (string) $this->influencer->id]);

    radarSync($this->account, ['Giveaway time']);

    $notifications = $this->user->notifications()->get();

    expect($notifications)->toHaveCount(1)
        ->and($notifications->first()->type)->toBe('keyword-alert')
        ->and($notifications->first()->data)->toMatchArray(['keywords' => ['Poster', 'giveaway'], 'kinds' => ['creator', 'keyword'], 'kind' => 'creator']);
});

it('matches topics by tag or name, and only on the chosen platforms', function () {
    $topic = Topic::factory()->create(['name' => 'Football']);
    $this->user->radars()->create(['type' => RadarType::Topic, 'target' => (string) $topic->id]);
    $this->user->radars()->create(['type' => RadarType::Keyword, 'target' => 'launch', 'platforms' => [Platform::X]]);

    [$byName, $launch] = radarSync($this->account, ['Big football night', 'launch day']);

    expect($this->user->notifications()->pluck('data')->pluck('post_id')->all())->toBe([$byName->id]);
});

it('flags a post far above the creator’s usual engagement as Breaking', function () {
    Post::factory()->for($this->account, 'account')->count(3)->create(['metrics' => ['likes' => 10], 'published_at' => now()->subDays(3)]);
    $this->travelTo(now()->subDay());
    $this->user->follow($this->influencer);
    $this->travelBack();

    radarSync($this->account, ['Viral one'], ['metrics' => ['likes' => 1000]]);

    $alert = $this->user->notifications()->first();

    expect($alert->type)->toBe('keyword-alert')
        ->and($alert->data)->toMatchArray(['breaking' => true, 'kind' => 'breaking']);

    $this->actingAs($this->user);
    Volt::test('notifications.index')->set('filter', 'breaking')->assertSee('Viral one')
        ->set('filter', 'posts')->assertDontSee('Viral one');
});

it('holds pushes during quiet hours and the digest carries them', function () {
    Queue::fake([SendPush::class]);
    radarDevice($this->user);
    $this->user->keywordAlerts()->create(['target' => 'giveaway']);
    // Email is off for keyword alerts, so only a held push puts one in the digest.
    $this->user->update(['user_preferences' => ['notifications' => [
        'types' => ['keyword' => ['email' => false]],
        'quiet_hours' => ['start' => '00:00', 'end' => '23:59', 'timezone' => 'UTC'],
    ]]]);

    radarSync($this->account, ['giveaway']);

    expect(alertedPushes())->toBe(0)
        ->and($this->user->notifications()->first()->data['held'])->toBeTrue();

    Notification::fake();
    $this->artisan('notifications:digest daily')->assertSuccessful();
    Notification::assertSentTo($this->user, NewPostsDigest::class, fn ($digest) => $digest->total === 1);
});

it('knows quiet hours that wrap past midnight', function () {
    $this->user->user_preferences = ['notifications' => ['quiet_hours' => ['start' => '22:00', 'end' => '07:00', 'timezone' => 'UTC']]];

    expect(NotificationPreferences::inQuietHours($this->user, now('UTC')->setTime(23, 0)))->toBeTrue()
        ->and(NotificationPreferences::inQuietHours($this->user, now('UTC')->setTime(6, 59)))->toBeTrue()
        ->and(NotificationPreferences::inQuietHours($this->user, now('UTC')->setTime(12, 0)))->toBeFalse();
});

it('caps pushes per hour and sends the overflow to the digest', function () {
    config(['notifications.push.max_per_hour' => 2]);
    Queue::fake([SendPush::class]);
    radarDevice($this->user);
    $this->user->keywordAlerts()->create(['target' => 'giveaway']);
    $this->user->update(['user_preferences' => ['notifications' => ['types' => ['keyword' => ['email' => false]]]]]);

    radarSync($this->account, ['giveaway one', 'giveaway two', 'giveaway three']);

    expect(alertedPushes())->toBe(2)
        ->and($this->user->notifications()->get()->where('data.held', true))->toHaveCount(1);

    Notification::fake();
    $this->artisan('notifications:digest daily')->assertSuccessful();
    Notification::assertSentTo($this->user, NewPostsDigest::class, fn ($digest) => $digest->total === 1);
});

it('skips push for a type with push switched off', function () {
    Queue::fake([SendPush::class]);
    radarDevice($this->user);
    $this->user->keywordAlerts()->create(['target' => 'giveaway']);
    $this->user->update(['user_preferences' => ['notifications' => ['types' => ['keyword' => ['push' => false]]]]]);

    radarSync($this->account, ['giveaway']);

    expect(alertedPushes())->toBe(0)
        ->and($this->user->notifications()->count())->toBe(1);
});

it('redirects /alerts to /radar', function () {
    $this->actingAs($this->user)->get('/alerts')->assertRedirect(route('radar'));
});

it('renders Radar with its tabs and adds creator and topic alerts', function () {
    $topic = Topic::factory()->create(['name' => 'Football']);
    $this->user->follow($this->influencer);
    $this->user->keywordAlerts()->create(['target' => 'giveaway']);

    $this->actingAs($this->user)->get(route('radar'))->assertOk()
        ->assertSee('Followly Radar')->assertSee('All Alerts')->assertSee('Creators')->assertSee('Topics')->assertSee('Keywords')
        ->assertSee('giveaway');

    $page = Volt::test('radar')
        ->call('startAdd', 'creator')->set('creatorId', $this->influencer->id)->set('platforms', ['instagram'])->call('save')->assertHasNoErrors()
        ->call('startAdd', 'topic')->set('topicId', $topic->id)->call('save')->assertHasNoErrors()
        ->call('startAdd', 'topic')->set('topicId', $topic->id)->call('save')->assertHasErrors('topicId');

    expect($this->user->radars()->where('type', 'creator')->first()->platforms->all())->toBe([Platform::Instagram]);

    $page->set('tab', 'topics')->assertSee('Football')->assertDontSee('giveaway')
        ->set('tab', 'creators')->assertSee('Poster');
});

it('saves delivery preferences and quiet hours', function () {
    $this->actingAs($this->user);

    Volt::test('radar')
        ->set('channels.breaking.push', false)
        ->set('quietStart', '22:00')->set('quietEnd', '07:00')->set('timezone', 'Asia/Kuwait')
        ->call('savePreferences')->assertHasNoErrors();

    $user = $this->user->fresh();

    expect(NotificationPreferences::wants($user, 'breaking', 'push'))->toBeFalse()
        ->and(NotificationPreferences::wants($user, 'keyword', 'push'))->toBeTrue()
        ->and($user->user_preferences['notifications']['quiet_hours'])->toBe(['start' => '22:00', 'end' => '07:00', 'timezone' => 'Asia/Kuwait']);
});
