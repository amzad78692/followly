<?php

use App\Enums\Platform;
use App\Models\Collection;
use App\Models\Influencer;
use App\Models\InfluencerAccount;
use App\Models\Post;
use App\Models\Topic;
use App\Models\User;
use App\Sync\AccountSyncer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Volt\Volt;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 11, 18)->setTime(12, 0));
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
});

function calCreator(string $name, Platform $platform = Platform::YouTube): Influencer
{
    $influencer = Influencer::factory()->create(['name' => $name]);
    InfluencerAccount::factory()->for($influencer)->create(['platform' => $platform, 'handle' => '@'.Str::slug($name)]);

    return $influencer->fresh('accounts');
}

function calPost(Influencer $influencer, string $at, string $title, array $metrics = []): Post
{
    return Post::factory()->for($influencer->accounts->first(), 'account')->create(['published_at' => $at, 'title' => $title, 'metrics' => $metrics ?: null]);
}

describe('calendar', function () {
    it('shows only followed creators and filters by creator, platform and collection', function () {
        $tube = calCreator('Tube');
        $xer = calCreator('Xer', Platform::X);
        $stranger = calCreator('Stranger');
        $this->user->follow($tube);
        $this->user->follow($xer);

        calPost($tube, '2026-11-18 09:00', 'Tube video');
        calPost($xer, '2026-11-18 10:00', 'Xer tweet');
        calPost($stranger, '2026-11-18 11:00', 'Stranger video');
        calPost($tube, '2026-11-10 09:00', 'Older tube');

        $page = Volt::test('calendar')
            ->assertSee('Tube video')->assertSee('Xer tweet')->assertDontSee('Stranger video')
            ->assertSee('2 posts'); // 18 Nov in the month grid

        expect($page->get('date'))->toBe('2026-11-18');

        $page->set('platform', 'x')->assertSee('Xer tweet')->assertDontSee('Tube video');
        $page->set('platform', null)->set('creator', $tube->id)->assertSee('Tube video')->assertDontSee('Xer tweet');

        $collection = Collection::create(['user_id' => $this->user->id, 'name' => 'Pals']);
        $collection->influencers()->attach($xer);
        $page->set('creator', null)->set('collection', $collection->id)->assertSee('Xer tweet')->assertDontSee('Tube video');

        // Someone else's private collection is ignored.
        $other = Collection::create(['user_id' => User::factory()->create()->id, 'name' => 'Theirs']);
        $page->set('collection', $other->id)->assertSee('Tube video');
    });

    it('lists a clicked day and switches views', function () {
        $tube = calCreator('Tube');
        $this->user->follow($tube);
        calPost($tube, '2026-11-10 09:00', 'Older tube');

        Volt::test('calendar')
            ->assertDontSee('Older tube')
            ->call('selectDay', '2026-11-10')->assertSee('Older tube')
            ->set('view', 'week')->assertSee('1 post')
            ->call('move', 1)->assertSet('date', '2026-11-17')
            ->call('selectDay', 'nonsense')->assertSet('date', today()->toDateString());
    });

    it('shows upcoming YouTube streams only when the API gives a start time', function () {
        config(['services.youtube.key' => 'k', 'services.youtube.daily_quota' => 10000]);
        $tube = calCreator('Tube');
        $account = $tube->accounts->first();
        $account->update(['external_id' => 'UCX6OQ3DkcsbYNE6H8uQQuVA']);
        $this->user->follow($tube);

        $video = fn (string $id, array $extra = []) => array_replace_recursive([
            'id' => $id,
            'snippet' => ['publishedAt' => '2026-11-17T10:00:00Z', 'title' => "Video {$id}", 'liveBroadcastContent' => 'upcoming'],
        ], $extra);

        Http::fake([
            'www.googleapis.com/youtube/v3/playlistItems*' => Http::response(['items' => [
                ['contentDetails' => ['videoId' => 'live1']], ['contentDetails' => ['videoId' => 'nodate']],
            ]]),
            'www.googleapis.com/youtube/v3/videos*' => Http::response(['items' => [
                $video('live1', ['liveStreamingDetails' => ['scheduledStartTime' => '2026-11-20T18:00:00Z']]),
                $video('nodate'),
            ]]),
        ]);

        expect(app(AccountSyncer::class)->syncPosts($account))->toBeEmpty()
            ->and($account->fresh()->upcoming)->toHaveCount(1);

        Volt::test('calendar')->assertSee('Video live1')->assertDontSee('Video nodate')
            ->set('platform', 'x')->assertDontSee('Video live1');
    });
});

describe('compare', function () {
    it('shows Not available for missing metrics instead of 0', function () {
        $tube = calCreator('Tube');
        $face = calCreator('Face', Platform::Facebook);
        $tube->topics()->attach(Topic::factory()->create(['name' => 'Gaming']), ['weight' => 0.9]);

        calPost($tube, '2026-11-15 09:00', 'a', ['views' => 1000, 'likes' => 10, 'comments' => 2]);
        calPost($tube, '2026-11-16 09:00', 'b', ['views' => 500, 'likes' => 4, 'comments' => 0]);
        calPost($face, '2026-11-16 09:00', 'c');
        calPost($tube, '2026-09-01 09:00', 'too old', ['views' => 99999]);

        $page = Volt::test('compare', ['creators' => [$tube->id, $face->id], 'period' => 7]);
        $rows = $page->instance()->rows;

        expect($rows[0])->toMatchArray(['posts' => 2, 'per_week' => 2.0, 'views' => 1500, 'engagement' => 8, 'topics' => ['Gaming']])
            ->and($rows[1])->toMatchArray(['posts' => 1, 'views' => null, 'engagement' => null]);

        $page->assertSee('Not available')->assertSee('1.5K')->assertSee('Gaming');
    });

    it('adds by search, caps at 5 and ignores unknown ids', function () {
        $creators = collect(['Ann', 'Ben', 'Cat', 'Dan', 'Eve', 'Fay'])->map(fn ($n) => calCreator($n));

        $page = Volt::test('compare', ['creators' => [999999]])->assertSet('creators', []);
        $page->set('search', 'Ann')->assertSee('Ann')->call('add', $creators[0]->id)->assertSet('search', '');
        $creators->skip(1)->each(fn ($c) => $page->call('add', $c->id));

        expect($page->get('creators'))->toBe($creators->take(5)->pluck('id')->all());
    });

    it('caches the AI takeaway per creator set and period and hides it when AI is off', function () {
        config(['services.openai.key' => 'test-key', 'services.openai.models' => ['small' => 'gpt-6.1-terra', 'large' => 'gpt-6.2-sol'], 'services.openai.monthly_budget_usd' => 0]);
        Http::fake(['api.openai.com/*' => Http::response([
            'choices' => [['message' => ['content' => json_encode(['takeaway' => 'Tube posts twice as often.'])]]],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
        ])]);
        $ids = [calCreator('Tube')->id, calCreator('Face')->id];

        Volt::test('compare', ['creators' => $ids])->set('loadTakeaway', true)->assertSee('Tube posts twice as often.');
        Volt::test('compare', ['creators' => array_reverse($ids)])->set('loadTakeaway', true)->assertSee('Tube posts twice as often.');
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['model'] === 'gpt-6.2-sol');

        Volt::test('compare', ['creators' => $ids, 'period' => 90])->set('loadTakeaway', true);
        Http::assertSentCount(2);

        config(['services.openai.key' => null]);
        Volt::test('compare', ['creators' => $ids])->set('loadTakeaway', true)->assertDontSee('Key takeaway');
    });

    it('builds a share link that loads the same comparison', function () {
        $a = calCreator('Alpha');
        $b = calCreator('Bravo');
        calPost($a, '2026-11-15 09:00', 'a', ['views' => 1234]);

        $url = Volt::test('compare', ['creators' => [$b->id, $a->id], 'period' => 90])->instance()->shareUrl();

        expect($url)->toContain('period=90');

        $this->get($url)->assertOk()->assertSeeInOrder(['Bravo', 'Alpha'])->assertSee('Last 90 days')->assertSee('1.2K');
    });
});
