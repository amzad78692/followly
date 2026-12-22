<?php

use App\Enums\Platform;
use App\Enums\SyncStatus;
use App\Jobs\SyncAccountPosts;
use App\Models\Influencer;
use App\Models\InfluencerAccount;
use App\Models\Post;
use App\Models\Taxonomy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

function creatorWith(string $name, array $platforms = ['youtube'], array $attributes = []): Influencer
{
    $influencer = Influencer::factory()->create(['name' => $name] + $attributes);

    foreach ($platforms as $platform) {
        InfluencerAccount::factory()->for($influencer)->create(['platform' => $platform, 'handle' => str($name)->slug('').$platform]);
    }

    return $influencer->fresh('accounts');
}

beforeEach(function () {
    $this->user = actingAsMobile();
});

describe('profile', function () {
    it('shows the full profile with how the user follows them', function () {
        $influencer = creatorWith('Chef', ['youtube', 'instagram']);
        $this->user->follow($influencer, [$influencer->accounts->first()->id]);
        Post::factory()->for($influencer->accounts->first(), 'account')->create(['published_at' => '2026-12-10 08:00:00']);

        $this->getJson("/api/v1/influencers/{$influencer->slug}")
            ->assertOk()
            ->assertJsonPath('data.name', 'Chef')
            ->assertJsonPath('data.following', true)
            ->assertJsonCount(2, 'data.accounts')
            ->assertJsonPath('meta.follow.account_ids', [$influencer->accounts->first()->id])
            ->assertJsonPath('meta.follow.notify', true)
            ->assertJsonMissingPath('meta.follow.influencer')
            ->assertJsonPath('meta.latest_post_at', '2026-12-10T08:00:00Z');
    });

    it('shows no follow details for a creator the user does not follow', function () {
        $influencer = creatorWith('Chef');

        $this->getJson("/api/v1/influencers/{$influencer->slug}")->assertJsonPath('data.following', false)->assertJsonPath('meta.follow', null);
    });

    it('does not find a deleted creator', function () {
        $influencer = creatorWith('Gone');
        $influencer->delete();

        $this->getJson("/api/v1/influencers/{$influencer->slug}")->assertNotFound();
    });

    it('pages a creator\'s visible posts, optionally on one platform', function () {
        $influencer = creatorWith('Chef', ['youtube', 'x']);
        $youtube = $influencer->accounts->firstWhere('platform', Platform::YouTube);
        $x = $influencer->accounts->firstWhere('platform', Platform::X);
        Post::factory()->count(3)->for($youtube, 'account')->create();
        Post::factory()->for($x, 'account')->create();
        Post::factory()->for($x, 'account')->create(['hidden_at' => now()]);

        $this->getJson("/api/v1/influencers/{$influencer->slug}/posts")->assertJsonCount(4, 'data');
        $this->getJson("/api/v1/influencers/{$influencer->slug}/posts?platform=x")->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/influencers/{$influencer->slug}/posts?per_page=2")->assertJsonCount(2, 'data')->assertJsonPath('meta.has_more', true);
    });

    it('lists related creators in the same category', function () {
        $category = Taxonomy::create(['type' => 'category', 'name' => 'Food', 'slug' => 'food']);
        $influencer = creatorWith('Chef', attributes: ['category_id' => $category->id]);
        $sibling = creatorWith('Baker', attributes: ['category_id' => $category->id]);
        creatorWith('Gamer');

        $this->getJson("/api/v1/influencers/{$influencer->slug}/related")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $sibling->id)
            ->assertJsonPath('data.0.following', false);
    });

    it('reports when the first sync is done', function () {
        $influencer = creatorWith('New');
        $account = $influencer->accounts->first();
        $account->update(['sync_status' => SyncStatus::Syncing]);

        $this->getJson("/api/v1/influencers/{$influencer->slug}/sync-status")->assertJsonPath('data.ready', false)->assertJsonPath('data.accounts.0.sync_status', 'syncing');

        $account->update(['sync_status' => SyncStatus::Synced]);

        $this->getJson("/api/v1/influencers/{$influencer->slug}/sync-status")->assertJsonPath('data.ready', true);
    });
});

describe('following', function () {
    it('follows every account by default, then unfollows', function () {
        $influencer = creatorWith('Chef', ['youtube', 'instagram']);

        $this->postJson("/api/v1/influencers/{$influencer->slug}/follow")
            ->assertCreated()
            ->assertJsonPath('data.influencer.following', true)
            ->assertJsonPath('data.notify', true)
            ->assertJsonCount(2, 'data.account_ids');

        expect($influencer->fresh()->followers_count)->toBe(1);

        $this->deleteJson("/api/v1/influencers/{$influencer->slug}/follow")->assertNoContent();

        expect($this->user->isFollowing($influencer))->toBeFalse()
            ->and($influencer->fresh()->followers_count)->toBe(0);
    });

    it('follows chosen accounts only, and ignores other creators\' accounts', function () {
        $influencer = creatorWith('Chef', ['youtube', 'instagram']);
        $other = creatorWith('Other');
        $instagram = $influencer->accounts->firstWhere('platform', Platform::Instagram);

        $this->postJson("/api/v1/influencers/{$influencer->slug}/follow", ['account_ids' => [$instagram->id, $other->accounts->first()->id]])
            ->assertCreated()
            ->assertJsonPath('data.account_ids', [$instagram->id])
            ->assertJsonPath('data.platforms', ['instagram']);

        $this->postJson("/api/v1/influencers/{$influencer->slug}/follow", ['account_ids' => [$other->accounts->first()->id]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('account_ids');
    });

    it('changes notifications, pinning and tracked accounts', function () {
        $influencer = creatorWith('Chef', ['youtube', 'instagram']);
        $this->user->follow($influencer);
        $youtube = $influencer->accounts->firstWhere('platform', Platform::YouTube);

        $this->patchJson("/api/v1/influencers/{$influencer->slug}/follow", ['notify' => false, 'pinned' => true, 'account_ids' => [$youtube->id]])
            ->assertOk()
            ->assertJsonPath('data.notify', false)
            ->assertJsonPath('data.pinned', true)
            ->assertJsonPath('data.account_ids', [$youtube->id]);
    });

    it('cannot change a creator the user does not follow', function () {
        $influencer = creatorWith('Chef');

        $this->patchJson("/api/v1/influencers/{$influencer->slug}/follow", ['notify' => false])->assertNotFound();
    });

    it('lists My Creators with search, category and platform filters', function () {
        $category = Taxonomy::create(['type' => 'category', 'name' => 'Food', 'slug' => 'food']);
        $chef = creatorWith('Chef', ['youtube'], ['category_id' => $category->id]);
        $gamer = creatorWith('Gamer', ['x']);
        creatorWith('Not Followed');
        $this->user->follow($chef);
        $this->user->follow($gamer);

        $this->getJson('/api/v1/me/influencers')->assertJsonCount(2, 'data')->assertJsonPath('data.0.influencer.id', $gamer->id);
        $this->getJson('/api/v1/me/influencers?search=che')->assertJsonCount(1, 'data')->assertJsonPath('data.0.influencer.id', $chef->id);
        $this->getJson("/api/v1/me/influencers?category={$category->id}")->assertJsonCount(1, 'data')->assertJsonPath('data.0.influencer.category.slug', 'food');
        $this->getJson('/api/v1/me/influencers?platform=x')->assertJsonCount(1, 'data')->assertJsonPath('data.0.platforms', ['x']);
    });
});

describe('Add Creator', function () {
    it('finds a creator already on Followly and tracks the chosen accounts', function () {
        $influencer = creatorWith('Track Me', ['youtube', 'instagram']);
        $instagram = $influencer->accounts->firstWhere('platform', Platform::Instagram);
        fakePlatforms();

        $lookup = $this->postJson('/api/v1/influencers/lookup', ['query' => '@trackmeyoutube'])
            ->assertOk()
            ->assertJsonPath('data.found', true)
            ->assertJsonPath('data.influencer.id', $influencer->id)
            ->assertJsonPath('data.influencer.following', false)
            ->assertJsonCount(2, 'data.selected')
            ->json('data');

        $this->postJson('/api/v1/influencers/track', ['lookup_id' => $lookup['lookup_id'], 'selected' => [(string) $instagram->id]])
            ->assertCreated()
            ->assertJsonPath('data.influencer.id', $influencer->id)
            ->assertJsonPath('data.account_ids', [$instagram->id]);
    });

    it('stores a new creator from the platforms and queues their first sync', function () {
        Queue::fake();
        fakePlatforms(
            profile(Platform::YouTube, 'chef', ['links' => ['https://www.instagram.com/chef']]),
            profile(Platform::Instagram, 'chef'),
        );

        $lookup = $this->postJson('/api/v1/influencers/lookup', ['query' => 'https://www.youtube.com/@chef'])
            ->assertOk()
            ->assertJsonPath('data.influencer', null)
            ->assertJsonPath('data.candidates.0.key', 'new:youtube')
            ->assertJsonPath('data.selected', ['new:youtube', 'new:instagram'])
            ->json('data');

        $this->postJson('/api/v1/influencers/track', ['lookup_id' => $lookup['lookup_id'], 'selected' => ['new:youtube']])
            ->assertCreated()
            ->assertJsonPath('data.influencer.name', 'Chef')
            ->assertJsonPath('data.platforms', ['youtube']);

        $influencer = Influencer::where('name', 'Chef')->firstOrFail();
        expect($influencer->accounts()->count())->toBe(1)
            ->and($this->user->isFollowing($influencer))->toBeTrue();
        Queue::assertPushed(SyncAccountPosts::class);
    });

    it('does not let the app make up accounts', function () {
        fakePlatforms(profile(Platform::YouTube, 'chef'));

        $lookup = $this->postJson('/api/v1/influencers/lookup', ['query' => 'https://www.youtube.com/@chef'])->json('data');

        $this->postJson('/api/v1/influencers/track', ['lookup_id' => $lookup['lookup_id'], 'selected' => ['new:tiktok']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('selected');

        expect(Influencer::count())->toBe(0);
    });

    it('refuses an expired search or another user\'s', function () {
        fakePlatforms(profile(Platform::YouTube, 'chef'));
        $lookup = $this->postJson('/api/v1/influencers/lookup', ['query' => 'https://www.youtube.com/@chef'])->json('data');

        actingAsMobile();
        $this->postJson('/api/v1/influencers/track', ['lookup_id' => $lookup['lookup_id'], 'selected' => ['new:youtube']])
            ->assertStatus(410)
            ->assertJsonPath('code', 'gone');
    });

    it('says when nothing was found', function () {
        fakePlatforms();

        $this->postJson('/api/v1/influencers/lookup', ['query' => '@nobody'])
            ->assertOk()
            ->assertJsonPath('data.found', false)
            ->assertJsonPath('data.candidates', []);
    });

    it('answers 503 when a platform cannot be reached', function () {
        $drivers = fakePlatforms(profile(Platform::YouTube, 'chef'));
        $drivers['youtube']->fails = true;

        $this->postJson('/api/v1/influencers/lookup', ['query' => 'https://www.youtube.com/@chef'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'service_unavailable');
    });
});
