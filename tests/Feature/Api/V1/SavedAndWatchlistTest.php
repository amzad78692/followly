<?php

use App\Enums\Platform;
use App\Models\Influencer;
use App\Models\InfluencerAccount;
use App\Models\Post;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function personalCreator(string $name): Influencer
{
    $influencer = Influencer::factory()->create(['name' => $name]);
    InfluencerAccount::factory()->for($influencer)->create(['platform' => Platform::YouTube, 'handle' => '@'.str($name)->slug()]);

    return $influencer->fresh('accounts');
}

function personalPost(Influencer $influencer, array $attributes = []): Post
{
    return Post::factory()->for($influencer->accounts->first(), 'account')->create($attributes);
}

describe('saved posts', function () {
    it('saves and unsaves a post, and lists it in the saved feed', function () {
        $user = actingAsMobile();
        $post = personalPost(personalCreator('Ali'));

        $this->postJson("/api/v1/posts/{$post->id}/save")->assertOk()->assertJsonPath('data.saved', true);
        $this->postJson("/api/v1/posts/{$post->id}/save")->assertOk();
        expect($user->savedPosts()->count())->toBe(1);

        $this->getJson('/api/v1/feed?scope=saved')->assertOk()->assertJsonPath('data.0.id', $post->id)->assertJsonPath('data.0.saved', true);

        $this->deleteJson("/api/v1/posts/{$post->id}/save")->assertOk()->assertJsonPath('data.saved', false);
        expect($user->savedPosts()->count())->toBe(0);
    });

    it('does not save a hidden or missing post', function () {
        actingAsMobile();
        $post = personalPost(personalCreator('Ali'), ['hidden_at' => now()]);

        $this->postJson("/api/v1/posts/{$post->id}/save")->assertNotFound();
        $this->postJson('/api/v1/posts/999999/save')->assertNotFound()->assertJsonPath('code', 'not_found');
    });
});

describe('watchlist', function () {
    it('stars a followed creator and lists them with their latest posts', function () {
        $user = actingAsMobile();
        $influencer = personalCreator('Noura');
        personalPost($influencer, ['published_at' => now()->subHour()]);
        $user->follow($influencer);

        $this->postJson("/api/v1/influencers/{$influencer->slug}/watchlist")->assertOk()->assertJsonPath('data.watchlisted', true);

        $this->getJson('/api/v1/me/watchlist')->assertOk()
            ->assertJsonPath('meta.limit', 10)
            ->assertJsonPath('data.0.influencer.slug', $influencer->slug)
            ->assertJsonPath('data.0.influencer.following', true)
            ->assertJsonCount(1, 'data.0.latest_posts');

        $this->deleteJson("/api/v1/influencers/{$influencer->slug}/watchlist")->assertOk()->assertJsonPath('data.watchlisted', false);
        $this->getJson('/api/v1/me/watchlist')->assertOk()->assertJsonCount(0, 'data');
    });

    it('needs the creator to be followed first', function () {
        actingAsMobile();
        $influencer = personalCreator('Noura');

        $this->postJson("/api/v1/influencers/{$influencer->slug}/watchlist")
            ->assertUnprocessable()->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('influencer');
    });

    it('holds at most ten creators', function () {
        $user = actingAsMobile();

        foreach (range(1, 10) as $i) {
            $user->follow($creator = personalCreator("Creator {$i}"));
            $user->follows()->where('influencer_id', $creator->id)->update(['watchlisted_at' => now()]);
        }

        $user->follow($eleventh = personalCreator('Eleventh'));

        $this->postJson("/api/v1/influencers/{$eleventh->slug}/watchlist")->assertUnprocessable()->assertJsonValidationErrors('influencer');
    });

    it('reorders the watchlist and refuses a list that does not match it', function () {
        $user = actingAsMobile();
        $creators = collect(['A', 'B', 'C'])->map(function ($name, $i) use ($user) {
            $user->follow($creator = personalCreator($name));
            $user->follows()->where('influencer_id', $creator->id)->update(['watchlisted_at' => now()->subMinutes(10 - $i)]);

            return $creator;
        });

        $order = [$creators[2]->id, $creators[0]->id, $creators[1]->id];

        $response = $this->putJson('/api/v1/me/watchlist', ['influencer_ids' => $order])->assertOk();
        expect(array_column(array_column($response->json('data'), 'influencer'), 'id'))->toBe($order);

        $this->putJson('/api/v1/me/watchlist', ['influencer_ids' => [$creators[0]->id]])->assertUnprocessable()->assertJsonPath('code', 'validation_failed');
    });
});
