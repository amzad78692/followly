<?php

use App\Enums\Platform;
use App\Models\AccountSnapshot;
use App\Models\Influencer;
use App\Models\InfluencerAccount;
use App\Models\Post;
use App\Models\Topic;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 11, 18)->setTime(12, 0));
    $this->user = actingAsMobile();
});

function statsCreator(string $name, Platform ...$platforms): Influencer
{
    $influencer = Influencer::factory()->create(['name' => $name]);
    foreach ($platforms ?: [Platform::YouTube] as $platform) {
        InfluencerAccount::factory()->for($influencer)->create(['platform' => $platform]);
    }

    return $influencer->fresh('accounts');
}

function statsPost(Influencer $influencer, string $at, array $metrics = [], ?Platform $platform = null, array $attributes = []): Post
{
    $account = $platform ? $influencer->accounts->firstWhere('platform', $platform) : $influencer->accounts->first();

    return Post::factory()->for($account, 'account')->create(['published_at' => $at, 'metrics' => $metrics ?: null] + $attributes);
}

describe('analytics', function () {
    it('reports on every followed creator together, with top performers', function () {
        $big = statsCreator('Big');
        $small = statsCreator('Small');
        $stranger = statsCreator('Stranger');
        $this->user->follow($big);
        $this->user->follow($small);

        statsPost($big, '2026-11-17 09:00', ['views' => 1000, 'likes' => 10, 'comments' => 5]);
        statsPost($small, '2026-11-16 09:00', ['views' => 100, 'likes' => 1]);
        statsPost($big, '2026-10-10 09:00', ['views' => 500]);
        statsPost($stranger, '2026-11-17 09:00', ['views' => 99999]);

        $this->getJson('/api/v1/analytics')
            ->assertOk()
            ->assertJsonPath('data.creators_count', 2)
            ->assertJsonPath('data.kpis.0', ['key' => 'posts', 'value' => 2, 'change' => 100])
            ->assertJsonPath('data.kpis.1', ['key' => 'views', 'value' => 1100, 'change' => 120])
            ->assertJsonCount(31, 'data.daily.views')
            ->assertJsonPath('data.daily.views.30', ['date' => '2026-11-18', 'value' => 0])
            ->assertJsonPath('data.daily.views.29', ['date' => '2026-11-17', 'value' => 1000])
            ->assertJsonPath('data.platforms.0', ['platform' => 'youtube', 'count' => 2, 'percent' => 100])
            ->assertJsonPath('data.top.0.influencer.name', 'Big')
            ->assertJsonPath('data.top.0.views', 1000)
            ->assertJsonPath('data.top.0.engagement', 15)
            ->assertJsonPath('data.top.0.change', 100)
            ->assertJsonPath('data.top.1.influencer.name', 'Small')
            ->assertJsonPath('meta.days', 30);

        $this->getJson('/api/v1/analytics?days=7')->assertJsonCount(8, 'data.daily.views')->assertJsonPath('meta.days', 7);
        $this->getJson('/api/v1/analytics?days=14')->assertUnprocessable();
    });

    it('reports on one followed creator with best posts, habits and follower growth', function () {
        $creator = statsCreator('Big');
        $this->user->follow($creator);
        $best = statsPost($creator, '2026-11-17 09:00', ['views' => 1000]);
        statsPost($creator, '2026-11-16 09:00', ['views' => 10]);
        $account = $creator->accounts->first();
        AccountSnapshot::create(['influencer_account_id' => $account->id, 'followers' => 1000, 'captured_on' => today()->subDays(5)]);
        AccountSnapshot::create(['influencer_account_id' => $account->id, 'followers' => 1100, 'captured_on' => today()]);

        $this->getJson("/api/v1/analytics/creators/{$creator->slug}")
            ->assertOk()
            ->assertJsonPath('data.influencer.name', 'Big')
            ->assertJsonPath('data.best.0.id', $best->id)
            ->assertJsonPath('data.most_active_day', 'Tuesday')
            ->assertJsonPath('data.growth.0.platform', 'youtube')
            ->assertJsonPath('data.growth.0.first', 1000)
            ->assertJsonPath('data.growth.0.last', 1100)
            ->assertJsonPath('data.growth.0.change', 10)
            ->assertJsonCount(2, 'data.growth.0.points');

        $this->getJson('/api/v1/analytics/creators/'.statsCreator('Stranger')->slug)->assertNotFound();
    });
});

describe('smartlink', function () {
    it('shows one card per story, with versions and stats, and every post when ungrouped', function () {
        $creator = statsCreator('Multi', Platform::YouTube, Platform::X);
        $this->user->follow($creator);
        $video = statsPost($creator, '2026-11-17 09:00', platform: Platform::YouTube, attributes: ['permalink' => 'https://www.youtube.com/watch?v=abc123']);
        $tweet = statsPost($creator, '2026-11-17 10:00', platform: Platform::X, attributes: ['permalink' => 'https://x.com/multi/status/1']);
        $video->update(['group_id' => $video->id]);
        $tweet->update(['group_id' => $video->id]);
        $solo = statsPost($creator, '2026-11-16 10:00', platform: Platform::X);

        $this->getJson('/api/v1/smartlink')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $video->id)
            ->assertJsonCount(2, 'data.0.versions')
            ->assertJsonPath('data.1.id', $solo->id)
            ->assertJsonPath('meta.stats', ['posts' => 3, 'groups' => 1, 'merged' => 1])
            ->assertJsonPath('meta.grouped', true)
            ->assertJsonPath('meta.creators.0.name', 'Multi');

        expect(allPages($this, '/api/v1/smartlink?grouped=0', 1))->toBe([$tweet->id, $video->id, $solo->id]);
        $this->getJson('/api/v1/smartlink?platform=x&grouped=0')->assertJsonCount(2, 'data');
    });

    it('filters by topic', function () {
        $creator = statsCreator('Cook');
        $this->user->follow($creator);
        $topic = Topic::factory()->create(['slug' => 'cooking']);
        $cooking = statsPost($creator, '2026-11-17 09:00');
        $cooking->topics()->attach($topic);
        statsPost($creator, '2026-11-17 10:00');

        $this->getJson('/api/v1/smartlink?topic=cooking')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $cooking->id);
    });

    it('opens a pasted link: found, not synced yet, or an unknown creator', function () {
        $creator = statsCreator('Tube');
        $video = statsPost($creator, '2026-11-17 09:00', attributes: ['permalink' => 'https://www.youtube.com/watch?v=abc123']);

        $this->postJson('/api/v1/smartlink/lookup', ['link' => 'https://youtu.be/abc123?si=track'])
            ->assertOk()
            ->assertJsonPath('data.status', 'found')
            ->assertJsonPath('data.post.id', $video->id);

        $this->postJson('/api/v1/smartlink/lookup', ['link' => 'https://www.youtube.com/watch?v=zzz999'])
            ->assertOk()
            ->assertJsonPath('data.status', 'unknown_creator')
            ->assertJsonPath('data.post', null);

        $this->postJson('/api/v1/smartlink/lookup', ['link' => 'https://example.com/post/1'])->assertUnprocessable()->assertJsonValidationErrors('link');
        $this->postJson('/api/v1/smartlink/lookup', ['link' => 'not a link'])->assertUnprocessable();
    });
});
