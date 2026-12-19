<?php

use App\Models\Collection;
use App\Models\Influencer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function collectionOf(User $user, array $attributes = []): Collection
{
    return $user->collections()->create(['name' => 'Tech', ...$attributes]);
}

it('creates, lists, renames and deletes the user\'s collections', function () {
    actingAsMobile();

    $id = $this->postJson('/api/v1/collections', ['name' => 'Tech', 'description' => 'Gadgets'])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Tech')
        ->assertJsonPath('data.mine', true)
        ->assertJsonPath('data.public', false)
        ->assertJsonPath('data.share_url', null)
        ->json('data.id');

    $this->postJson('/api/v1/collections', ['name' => 'Art']);
    $this->getJson('/api/v1/me/collections')->assertOk()->assertJsonPath('data.0.name', 'Art')->assertJsonPath('data.1.name', 'Tech');

    $this->patchJson("/api/v1/collections/{$id}", ['name' => 'Gadgets', 'description' => ''])
        ->assertOk()->assertJsonPath('data.name', 'Gadgets')->assertJsonPath('data.description', null);

    $this->deleteJson("/api/v1/collections/{$id}")->assertNoContent();
    expect(Collection::find($id))->toBeNull();
});

it('validates the name', function () {
    actingAsMobile();

    $this->postJson('/api/v1/collections', ['name' => str_repeat('a', 61)])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->postJson('/api/v1/collections', [])->assertUnprocessable()->assertJsonValidationErrors('name');
});

it('refuses changes to another user\'s collection and hides it unless public', function () {
    $other = collectionOf(User::factory()->create());
    actingAsMobile();

    $this->getJson("/api/v1/collections/{$other->id}")->assertNotFound();
    $this->patchJson("/api/v1/collections/{$other->id}", ['name' => 'Mine now'])->assertForbidden()->assertJsonPath('code', 'forbidden');
    $this->deleteJson("/api/v1/collections/{$other->id}")->assertForbidden();
    $this->postJson("/api/v1/collections/{$other->id}/share")->assertForbidden();
    $this->postJson("/api/v1/collections/{$other->id}/influencers", ['influencer_ids' => [Influencer::factory()->create()->id]])->assertForbidden();

    $other->update(['is_public' => true, 'share_token' => 'abc']);
    $this->getJson("/api/v1/collections/{$other->id}")->assertOk()->assertJsonPath('data.mine', false);
});

it('adds and removes creators, and says which collections hold a creator', function () {
    $user = actingAsMobile();
    $collection = collectionOf($user);
    collectionOf($user, ['name' => 'Other']);
    [$a, $b] = Influencer::factory()->count(2)->create();
    $user->follow($a);

    $this->postJson("/api/v1/collections/{$collection->id}/influencers", ['influencer_ids' => [$a->id, $b->id]])
        ->assertOk()
        ->assertJsonPath('data.influencers_count', 2)
        ->assertJsonPath('data.influencers.0.following', true);

    $this->getJson("/api/v1/me/collections?influencer_id={$a->id}")->assertOk()
        ->assertJsonPath('data.0.name', 'Other')->assertJsonPath('data.0.has_influencer', false)
        ->assertJsonPath('data.1.name', 'Tech')->assertJsonPath('data.1.has_influencer', true);

    $this->deleteJson("/api/v1/collections/{$collection->id}/influencers/{$a->slug}")->assertOk()->assertJsonPath('data.influencers_count', 1);

    $this->postJson("/api/v1/collections/{$collection->id}/influencers", ['influencer_ids' => [999999]])->assertUnprocessable();
});

it('shares, makes public and unshares a collection', function () {
    $user = actingAsMobile();
    $collection = collectionOf($user);

    $url = $this->postJson("/api/v1/collections/{$collection->id}/share")->assertOk()->json('data.share_url');
    expect($url)->toContain('/c/');

    $this->putJson("/api/v1/collections/{$collection->id}/public", ['public' => true])->assertOk()->assertJsonPath('data.public', true);

    $this->deleteJson("/api/v1/collections/{$collection->id}/share")->assertOk()
        ->assertJsonPath('data.share_url', null)->assertJsonPath('data.public', false);
});

it('opens a collection from its share link, even when it is not public', function () {
    $collection = collectionOf(User::factory()->create(), ['share_token' => 'secret-token']);
    actingAsMobile();

    $this->getJson('/api/v1/collections/shared/secret-token')->assertOk()->assertJsonPath('data.id', $collection->id);
    $this->getJson('/api/v1/collections/shared/wrong')->assertNotFound();
});

it('lists public collections in Explore with the featured ones', function () {
    $owner = User::factory()->create();
    $popular = collectionOf($owner, ['name' => 'Popular', 'is_public' => true, 'share_token' => 'a', 'followers_count' => 9, 'featured_at' => now()]);
    collectionOf($owner, ['name' => 'Quiet', 'is_public' => true, 'share_token' => 'b', 'followers_count' => 1]);
    collectionOf($owner, ['name' => 'Private', 'share_token' => 'c']);
    actingAsMobile();

    $response = $this->getJson('/api/v1/collections/explore')->assertOk()
        ->assertJsonPath('meta.featured.0.id', $popular->id)
        ->assertJsonPath('data.0.owner.name', $owner->name);

    expect(array_column($response->json('data'), 'name'))->toBe(['Popular', 'Quiet']);

    $this->getJson('/api/v1/collections/explore?sort=nope')->assertUnprocessable();
});

it('follows a public collection and all its creators', function () {
    $collection = collectionOf(User::factory()->create(), ['is_public' => true, 'share_token' => 'x']);
    $collection->influencers()->attach(Influencer::factory()->count(2)->create());
    $user = actingAsMobile();

    $this->postJson("/api/v1/collections/{$collection->id}/follow")->assertOk()
        ->assertJsonPath('data.following', true)->assertJsonPath('data.followers_count', 1);
    $this->getJson('/api/v1/me/collections/followed')->assertOk()->assertJsonPath('data.0.id', $collection->id);

    $this->postJson("/api/v1/collections/{$collection->id}/follow-all")->assertOk()->assertJsonPath('data.followed_count', 2);
    $this->postJson("/api/v1/collections/{$collection->id}/follow-all")->assertOk()->assertJsonPath('data.followed_count', 0);
    expect($user->follows()->count())->toBe(2);

    $this->deleteJson("/api/v1/collections/{$collection->id}/follow")->assertNoContent();
    expect($collection->fresh()->followers_count)->toBe(0);
});

it('does not follow a collection that is not public', function () {
    $collection = collectionOf(User::factory()->create(), ['share_token' => 'x']);
    actingAsMobile();

    $this->postJson("/api/v1/collections/{$collection->id}/follow")->assertNotFound();
    $this->postJson("/api/v1/collections/{$collection->id}/follow-all")->assertNotFound();
});

it('uploads and removes a cover', function () {
    Storage::fake('public');
    $collection = collectionOf($user = actingAsMobile());

    $this->post("/api/v1/collections/{$collection->id}/cover", ['cover' => UploadedFile::fake()->image('cover.jpg')])
        ->assertOk()->assertJsonPath('data.id', $collection->id);
    expect($collection->fresh()->getFirstMedia('cover'))->not->toBeNull();

    $this->deleteJson("/api/v1/collections/{$collection->id}/cover")->assertOk()->assertJsonPath('data.cover', null);

    $this->post("/api/v1/collections/{$collection->id}/cover", ['cover' => UploadedFile::fake()->create('notes.pdf', 10)])
        ->assertUnprocessable()->assertJsonValidationErrors('cover');
});
