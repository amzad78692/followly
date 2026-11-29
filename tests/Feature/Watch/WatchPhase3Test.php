<?php

use App\Enums\Platform;
use App\Models\Influencer;
use App\Models\InfluencerAccount;
use App\Models\Post;
use App\Models\User;
use App\Notifications\NewPostNotification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->withToken($this->user->createToken('My Watch', ['watch'])->plainTextToken);
    $this->influencer = Influencer::factory()->create(['name' => 'Poster']);
});

function radarAlert(User $user, Influencer $influencer, array $data = []): void
{
    $user->notifications()->create([
        'id' => (string) Str::uuid(),
        'type' => 'keyword-alert',
        'data' => [
            'keywords' => ['coffee'],
            'influencer_name' => $influencer->name,
            'influencer_slug' => $influencer->slug,
            'platform' => 'threads',
            'permalink' => 'https://threads.net/p/1',
            ...$data,
        ],
    ]);
}

it('lists Radar alerts apart from new-post updates', function () {
    radarAlert($this->user, $this->influencer, ['breaking' => true]);

    $items = $this->getJson('/api/watch/radar')->assertOk()->json('items');

    expect($items)->toHaveCount(1)
        ->and($items[0])->matched->toBe(['coffee'])->breaking->toBeTrue()->platform->toBe('threads');
    $this->getJson('/api/watch/updates')->assertOk()->assertJsonCount(0, 'items');
});

it('sends updates from the new platforms', function (Platform $platform) {
    $account = InfluencerAccount::factory()->for($this->influencer)->create(['platform' => $platform]);
    $this->user->notifyNow(new NewPostNotification($account, new Collection([Post::factory()->for($account, 'account')->create()])));

    $this->getJson('/api/watch/updates')->assertOk()->assertJsonPath('items.0.platform', $platform->value);
})->with([Platform::Threads, Platform::Facebook, Platform::LinkedIn, Platform::Spotify]);

it('returns the daily briefing with its posts', function () {
    $account = InfluencerAccount::factory()->for($this->influencer)->create(['platform' => Platform::YouTube]);
    $post = Post::factory()->for($account, 'account')->create(['permalink' => 'https://youtu.be/x']);
    $this->user->aiBriefings()->create(['date' => today(), 'content' => [
        'headline' => 'Big day',
        'sections' => [['topic' => 'Tech', 'summary' => 'Phones.', 'post_ids' => [$post->id, 999]]],
    ]]);

    $this->getJson('/api/watch/briefing')->assertOk()
        ->assertJsonPath('briefing.headline', 'Big day')
        ->assertJsonPath('briefing.sections.0.posts', [['creator' => 'Poster', 'platform' => 'youtube', 'permalink' => 'https://youtu.be/x']]);
});

it('returns no briefing when none was written', function () {
    $this->getJson('/api/watch/briefing')->assertOk()->assertExactJson(['briefing' => null]);
});
