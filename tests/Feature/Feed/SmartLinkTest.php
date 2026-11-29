<?php

use App\Enums\Platform;
use App\Enums\PostType;
use App\Events\PostsSynced;
use App\Models\Influencer;
use App\Models\InfluencerAccount;
use App\Models\Post;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;

uses(RefreshDatabase::class);

/** A post on the creator's account for this platform, sent through the same event the syncer fires. */
function syncedPost(Influencer $influencer, Platform $platform, array $attributes = []): Post
{
    $account = InfluencerAccount::firstOrCreate(
        ['influencer_id' => $influencer->id, 'platform' => $platform],
        InfluencerAccount::factory()->make(['influencer_id' => $influencer->id, 'platform' => $platform])->toArray(),
    );
    $post = Post::factory()->create(['influencer_account_id' => $account->id, 'published_at' => now(), ...$attributes]);
    PostsSynced::dispatch($account, $post->newCollection([$post]));

    return $post->fresh();
}

it('groups the same story on the new platforms', function () {
    $influencer = Influencer::factory()->create();
    $caption = ['title' => null, 'body' => 'Our new studio tour is finally here, come and see every corner of it'];

    $facebook = syncedPost($influencer, Platform::Facebook, $caption);
    $threads = syncedPost($influencer, Platform::Threads, $caption);
    $linkedin = syncedPost($influencer, Platform::LinkedIn, ['title' => null, 'body' => 'Read it: https://example.com/studio-tour']);
    $x = syncedPost($influencer, Platform::X, ['title' => null, 'body' => 'Tour → https://www.example.com/studio-tour/']);

    expect($threads->group_id)->toBe($facebook->id)
        ->and($facebook->fresh()->group_id)->toBe($facebook->id)
        ->and($x->group_id)->toBe($linkedin->id);
});

it('groups one podcast episode on Spotify, Apple Podcasts and YouTube by title', function () {
    $influencer = Influencer::factory()->create();
    $title = 'Episode 42: How we built a company with no office';

    $spotify = syncedPost($influencer, Platform::Spotify, ['type' => PostType::Episode, 'title' => $title, 'body' => 'In this episode we talk remote work, hiring and the tools we use every day.']);
    $apple = syncedPost($influencer, Platform::ApplePodcasts, ['type' => PostType::Episode, 'title' => $title, 'body' => 'Sponsored by Acme. Show notes at our site.']);
    $youtube = syncedPost($influencer, Platform::YouTube, ['type' => PostType::Video, 'title' => "{$title} | Full Episode", 'body' => 'Subscribe for more! Timestamps: 00:00 intro']);

    expect($apple->group_id)->toBe($spotify->id)
        ->and($youtube->group_id)->toBe($spotify->id);
});

it('does not group videos by title alone', function () {
    $influencer = Influencer::factory()->create();

    $a = syncedPost($influencer, Platform::YouTube, ['title' => 'My morning routine', 'body' => 'Coffee, gym and emails before nine.']);
    $b = syncedPost($influencer, Platform::TikTok, ['title' => 'My morning routine', 'body' => 'A totally different clip about cats in the snow tonight.']);

    expect($a->fresh()->group_id)->toBeNull()->and($b->group_id)->toBeNull();
});

it('never groups posts from different creators', function () {
    $body = ['type' => PostType::Episode, 'title' => 'The same title on two shows', 'body' => 'Same words https://example.com/shared'];

    $a = syncedPost(Influencer::factory()->create(), Platform::Spotify, $body);
    $b = syncedPost(Influencer::factory()->create(), Platform::ApplePodcasts, $body);

    expect($a->fresh()->group_id)->toBeNull()->and($b->group_id)->toBeNull();
});

it('groups old posts with the backfill command', function () {
    $influencer = Influencer::factory()->create();
    $spotify = InfluencerAccount::factory()->create(['influencer_id' => $influencer->id, 'platform' => Platform::Spotify]);
    $apple = InfluencerAccount::factory()->create(['influencer_id' => $influencer->id, 'platform' => Platform::ApplePodcasts]);
    $attributes = ['type' => PostType::Episode, 'title' => 'Season finale with a special guest', 'published_at' => now()];
    $a = Post::factory()->create(['influencer_account_id' => $spotify->id, ...$attributes]);
    $b = Post::factory()->create(['influencer_account_id' => $apple->id, ...$attributes]);

    $this->artisan('posts:smartlink')->assertSuccessful();

    expect($a->fresh()->group_id)->toBe($a->id)->and($b->fresh()->group_id)->toBe($a->id);
});

describe('SmartLink page', function () {
    beforeEach(function () {
        $this->user = User::factory()->create();
        $this->actingAs($this->user);
        $this->creator = Influencer::factory()->create(['name' => 'Podcast Host']);
        $this->episode = ['type' => PostType::Episode, 'title' => 'Episode 7: Building in public'];
        $this->spotify = syncedPost($this->creator, Platform::Spotify, $this->episode + ['permalink' => 'https://open.spotify.com/episode/abc123']);
        $this->apple = syncedPost($this->creator, Platform::ApplePodcasts, $this->episode + ['permalink' => 'https://podcasts.apple.com/us/podcast/ep7/id1?i=99']);
        $this->other = Influencer::factory()->create(['name' => 'Other Creator']);
        $this->otherPost = syncedPost($this->other, Platform::X, ['title' => 'A lonely post about gardening', 'permalink' => 'https://x.com/other/status/555']);
        $this->user->follow($this->creator);
        $this->user->follow($this->other);
    });

    it('shows stats and grouped cards with every source', function () {
        $this->get('/smartlink')->assertOk()
            ->assertSee('Group similar posts')
            ->assertSee('Open on Spotify')
            ->assertSee('Open on Apple Podcasts')
            ->assertSee('A lonely post about gardening');

        Volt::test('smartlink')
            ->assertSet('stats', ['Total posts' => 3, 'Groups' => 1, 'Duplicates merged' => 1])
            ->assertCount('cards', 2)
            ->set('grouped', false)
            ->assertCount('cards', 3);
    });

    it('filters by creator, platform and topic in the URL', function () {
        $topic = Topic::factory()->create(['name' => 'Gardening', 'slug' => 'gardening']);
        $this->otherPost->topics()->attach($topic);

        $this->get('/smartlink?creator='.$this->other->id)->assertOk()->assertSee('A lonely post about gardening')->assertDontSee('Building in public');

        Volt::test('smartlink')->set('creator', $this->other->id)
            ->assertSet('creator', $this->other->id)
            ->assertSee('A lonely post about gardening')
            ->assertDontSee('Building in public');

        Volt::test('smartlink')->set('platform', 'spotify')
            ->assertSee('Building in public')->assertDontSee('A lonely post about gardening');

        Volt::test('smartlink')->set('topic', 'gardening')
            ->assertSee('A lonely post about gardening')->assertDontSee('Building in public');
    });

    it('finds a pasted post and its other platforms', function () {
        Volt::test('smartlink')->set('link', 'https://open.spotify.com/episode/abc123?si=tracking')->call('paste')
            ->assertHasNoErrors()
            ->assertSet('pastedId', $this->spotify->id)
            ->assertSee('Open on Apple Podcasts');
    });

    it('says when a known creator\'s post is not synced yet', function () {
        $handle = ltrim($this->otherPost->account->handle, '@');

        Volt::test('smartlink')->set('link', "https://x.com/{$handle}/status/999")->call('paste')
            ->assertSet('pastedId', null)
            ->assertSee('has not been synced yet');
    });

    it('sends links from unknown creators to the Add page', function () {
        Volt::test('smartlink')->set('link', 'https://x.com/somebody_new/status/1')->call('paste')
            ->assertRedirect(route('influencers.create', ['q' => 'https://x.com/somebody_new/status/1']));
    });

    it('rejects links from other sites', function () {
        Volt::test('smartlink')->set('link', 'https://example.com/post/1')->call('paste')->assertHasErrors('link');
    });
});
