<?php

use App\Enums\Platform;
use App\Models\Collection;
use App\Models\Influencer;
use App\Models\InfluencerAccount;
use App\Models\Post;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 11, 18)->setTime(12, 0));
    $this->user = actingAsMobile();
});

function apiCalCreator(string $name, Platform $platform = Platform::YouTube): Influencer
{
    $influencer = Influencer::factory()->create(['name' => $name]);
    InfluencerAccount::factory()->for($influencer)->create(['platform' => $platform]);

    return $influencer->fresh('accounts');
}

function apiCalPost(Influencer $influencer, string $at, array $metrics = []): Post
{
    return Post::factory()->for($influencer->accounts->first(), 'account')->create(['published_at' => $at, 'metrics' => $metrics ?: null]);
}

describe('calendar', function () {
    it('counts followed creators\' posts per day and platform, with filters', function () {
        $tube = apiCalCreator('Tube');
        $xer = apiCalCreator('Xer', Platform::X);
        $stranger = apiCalCreator('Stranger');
        $this->user->follow($tube);
        $this->user->follow($xer);

        apiCalPost($tube, '2026-11-18 09:00');
        apiCalPost($tube, '2026-11-18 10:00');
        apiCalPost($xer, '2026-11-18 11:00');
        apiCalPost($stranger, '2026-11-18 11:00');
        apiCalPost($xer, '2026-11-02 09:00');
        apiCalPost($tube, '2026-10-31 09:00');

        $this->getJson('/api/v1/calendar')
            ->assertOk()
            ->assertJsonPath('data.from', '2026-11-01')
            ->assertJsonPath('data.to', '2026-11-30')
            ->assertJsonPath('data.days', [
                ['date' => '2026-11-02', 'total' => 1, 'platforms' => ['x' => 1]],
                ['date' => '2026-11-18', 'total' => 3, 'platforms' => ['youtube' => 2, 'x' => 1]],
            ])
            ->assertJsonPath('meta.today', '2026-11-18')
            ->assertJsonPath('meta.creators.0.name', 'Tube');

        $this->getJson('/api/v1/calendar?from=2026-10-26&to=2026-11-01')->assertJsonPath('data.days.0.date', '2026-10-31');
        $this->getJson('/api/v1/calendar?platform=x')->assertJsonCount(2, 'data.days')->assertJsonPath('data.days.1.total', 1);
        $this->getJson("/api/v1/calendar?creator={$tube->id}")->assertJsonCount(1, 'data.days');

        $collection = Collection::create(['user_id' => $this->user->id, 'name' => 'Pals']);
        $collection->influencers()->attach($xer);
        $this->getJson("/api/v1/calendar?collection={$collection->id}")->assertJsonPath('data.days.1.platforms', ['x' => 1])
            ->assertJsonPath('meta.collections.0.name', 'Pals');

        // Someone else's private collection does not filter.
        $theirs = Collection::create(['user_id' => User::factory()->create()->id, 'name' => 'Theirs']);
        $this->getJson("/api/v1/calendar?collection={$theirs->id}")->assertJsonPath('data.days.1.total', 3);
    });

    it('limits the range to 42 days', function () {
        $this->getJson('/api/v1/calendar?from=2026-11-01&to=2026-12-31')->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->getJson('/api/v1/calendar?from=2026-11-10&to=2026-11-01')->assertUnprocessable();
    });

    it('pages one day\'s posts, newest first', function () {
        $tube = apiCalCreator('Tube');
        $this->user->follow($tube);
        $early = apiCalPost($tube, '2026-11-18 08:00');
        $late = apiCalPost($tube, '2026-11-18 20:00');
        apiCalPost($tube, '2026-11-17 20:00');

        expect(allPages($this, '/api/v1/calendar/posts?date=2026-11-18', 1))->toBe([$late->id, $early->id]);
        $this->getJson('/api/v1/calendar/posts')->assertUnprocessable()->assertJsonValidationErrors('date');
    });

    it('lists upcoming premieres from followed accounts, soonest first', function () {
        $tube = apiCalCreator('Tube');
        $this->user->follow($tube);
        $tube->accounts->first()->update(['upcoming' => [
            ['external_id' => 'b', 'title' => 'Later', 'permalink' => 'https://youtu.be/b', 'starts_at' => '2026-11-20T18:00:00Z'],
            ['external_id' => 'a', 'title' => 'Soon', 'permalink' => 'https://youtu.be/a', 'starts_at' => '2026-11-19T18:00:00Z'],
            ['external_id' => 'c', 'title' => 'Gone', 'permalink' => 'https://youtu.be/c', 'starts_at' => '2026-11-01T18:00:00Z'],
        ]]);

        $this->getJson('/api/v1/calendar')
            ->assertJsonCount(2, 'data.upcoming')
            ->assertJsonPath('data.upcoming.0.title', 'Soon')
            ->assertJsonPath('data.upcoming.0.url', 'https://youtu.be/a')
            ->assertJsonPath('data.upcoming.0.starts_at', '2026-11-19T18:00:00Z')
            ->assertJsonPath('data.upcoming.0.influencer.name', 'Tube');

        $this->getJson('/api/v1/calendar?platform=x')->assertJsonCount(0, 'data.upcoming');
    });
});

describe('compare', function () {
    it('compares creators in the order given, with missing metrics as null', function () {
        $a = apiCalCreator('Alpha');
        $b = apiCalCreator('Bravo', Platform::Instagram);
        $topic = Topic::factory()->create(['name' => 'Cooking']);
        $a->topics()->attach($topic, ['weight' => 0.9]);
        apiCalPost($a, '2026-11-15 09:00', ['views' => 1000, 'likes' => 10, 'comments' => 2]);
        apiCalPost($a, '2026-11-16 09:00', ['views' => 500, 'likes' => 20, 'comments' => 4]);
        apiCalPost($a, '2026-09-01 09:00', ['views' => 9999]);
        apiCalPost($b, '2026-11-17 09:00');
        $this->user->follow($b);

        $this->getJson("/api/v1/compare?influencers[]={$b->id}&influencers[]={$a->id}&influencers[]=999999")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.influencer.name', 'Bravo')
            ->assertJsonPath('data.0.influencer.following', true)
            ->assertJsonPath('data.0.posts', 1)
            ->assertJsonPath('data.0.views', null)
            ->assertJsonPath('data.0.engagement', null)
            ->assertJsonPath('data.0.platforms', ['instagram'])
            ->assertJsonPath('data.1.posts', 2)
            ->assertJsonPath('data.1.per_week', 0.5)
            ->assertJsonPath('data.1.views', 1500)
            ->assertJsonPath('data.1.engagement', 18)
            ->assertJsonPath('data.1.topics', ['Cooking'])
            ->assertJsonPath('meta.period', 30)
            ->assertJsonPath('meta.max', 5);

        $this->getJson("/api/v1/compare?influencers[]={$a->id}&period=90")->assertJsonPath('data.0.posts', 3)
            ->assertJson(fn ($json) => $json->where('meta.share_url', fn ($url) => str_contains($url, 'period=90'))->etc());
        $this->getJson("/api/v1/compare?influencers[]={$a->id}&period=14")->assertUnprocessable();
        $this->getJson('/api/v1/compare')->assertUnprocessable();
    });

    it('gives the AI takeaway for two or more creators, cached, and null when AI is off', function () {
        config(['services.openai.key' => 'test-key', 'services.openai.models' => ['small' => 'gpt-6.1-terra', 'large' => 'gpt-6.2-sol'], 'services.openai.monthly_budget_usd' => 0]);
        Http::fake(['api.openai.com/*' => Http::response([
            'choices' => [['message' => ['content' => json_encode(['takeaway' => 'Alpha posts twice as often.'])]]],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
        ])]);
        $a = apiCalCreator('Alpha');
        $b = apiCalCreator('Bravo');

        $this->getJson("/api/v1/compare/takeaway?influencers[]={$a->id}")->assertJsonPath('data.takeaway', null);
        $this->getJson("/api/v1/compare/takeaway?influencers[]={$a->id}&influencers[]={$b->id}")
            ->assertOk()
            ->assertJsonPath('data.takeaway', 'Alpha posts twice as often.')
            ->assertJsonPath('meta.ai_available', true);
        $this->getJson("/api/v1/compare/takeaway?influencers[]={$b->id}&influencers[]={$a->id}")->assertJsonPath('data.takeaway', 'Alpha posts twice as often.');
        Http::assertSentCount(1);

        config(['services.openai.key' => null]);
        $this->getJson("/api/v1/compare/takeaway?influencers[]={$a->id}&influencers[]={$b->id}&period=7")
            ->assertJsonPath('data.takeaway', null)
            ->assertJsonPath('meta.ai_available', false);
    });
});
