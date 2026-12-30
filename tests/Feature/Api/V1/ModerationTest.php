<?php

use App\Models\Collection;
use App\Models\Influencer;
use App\Models\Report;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = actingAsMobile(User::factory()->create(['username' => 'me', 'is_public' => true]));
    $this->sara = User::factory()->create(['name' => 'Sara', 'username' => 'sara', 'is_public' => true, 'bio' => 'Rude words']);
    $this->kitchen = Collection::create(['user_id' => $this->sara->id, 'name' => 'Kitchen', 'is_public' => true, 'share_token' => 'kitchen-token']);
});

describe('reporting', function () {
    it('reports a profile for an admin to review', function () {
        $this->postJson('/api/v1/users/sara/report', ['reason' => 'harassment', 'details' => 'Insults in the bio'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending');

        expect(Report::sole())
            ->reporter_id->toBe($this->user->id)
            ->reportable->toBeInstanceOf(User::class)
            ->reportable_id->toBe($this->sara->id)
            ->reason->value->toBe('harassment')
            ->details->toBe('Insults in the bio')
            ->status->toBe(Report::PENDING);
    });

    it('reports a collection by its share token or, when public, its id', function () {
        $this->postJson('/api/v1/collections/kitchen-token/report', ['reason' => 'spam'])->assertCreated();

        $other = Collection::create(['user_id' => $this->sara->id, 'name' => 'Ads', 'is_public' => true, 'share_token' => 'ads']);
        $this->postJson("/api/v1/collections/{$other->id}/report", ['reason' => 'sexual'])->assertCreated();

        expect(Report::orderBy('id')->get())
            ->toHaveCount(2)
            ->sequence(
                fn ($r) => $r->reportable_id->toBe($this->kitchen->id),
                fn ($r) => $r->reportable_id->toBe($other->id),
            );
    });

    it('updates an open report instead of adding another one', function () {
        $this->postJson('/api/v1/users/sara/report', ['reason' => 'spam'])->assertCreated();
        $this->postJson('/api/v1/users/sara/report', ['reason' => 'hate'])->assertOk();

        expect(Report::sole()->reason->value)->toBe('hate');
    });

    it('checks the reason and asks for details when it is other', function () {
        $this->postJson('/api/v1/users/sara/report', ['reason' => 'boring'])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson('/api/v1/users/sara/report', ['reason' => 'other'])->assertUnprocessable()->assertJsonValidationErrors('details');
        $this->postJson('/api/v1/users/sara/report', ['reason' => 'other', 'details' => 'Fake giveaway'])->assertCreated();
    });

    it('refuses reports of yourself, your own collection, and what you cannot see', function () {
        $mine = Collection::create(['user_id' => $this->user->id, 'name' => 'Mine', 'is_public' => true, 'share_token' => 'mine']);
        User::factory()->create(['username' => 'hidden', 'is_public' => false]);
        $private = Collection::create(['user_id' => $this->sara->id, 'name' => 'Private', 'is_public' => false]);

        $this->postJson('/api/v1/users/me/report', ['reason' => 'spam'])->assertUnprocessable();
        $this->postJson('/api/v1/collections/mine/report', ['reason' => 'spam'])->assertUnprocessable();
        $this->postJson('/api/v1/users/hidden/report', ['reason' => 'spam'])->assertNotFound();
        $this->postJson("/api/v1/collections/{$private->id}/report", ['reason' => 'spam'])->assertNotFound();
        $this->postJson('/api/v1/collections/no-such-token/report', ['reason' => 'spam'])->assertNotFound();

        expect(Report::count())->toBe(0);
    });

    it('limits how many reports a user can send', function () {
        foreach (range(1, 5) as $i) {
            User::factory()->create(['username' => "spam{$i}", 'is_public' => true]);
            $this->postJson("/api/v1/users/spam{$i}/report", ['reason' => 'spam'])->assertCreated();
        }

        $this->postJson('/api/v1/users/sara/report', ['reason' => 'spam'])->assertTooManyRequests()->assertJsonPath('code', 'too_many_requests');
    });
});

describe('blocking', function () {
    it('blocks and unblocks a user, listing them under me/blocks', function () {
        $this->postJson('/api/v1/users/sara/block')->assertOk()->assertJsonPath('data.blocked', true);

        expect($this->user->hasBlocked($this->sara))->toBeTrue();
        $this->getJson('/api/v1/me/blocks')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.username', 'sara');

        $this->deleteJson('/api/v1/users/sara/block')->assertNoContent();

        expect($this->user->hasBlocked($this->sara))->toBeFalse();
        $this->getJson('/api/v1/me/blocks')->assertOk()->assertJsonCount(0, 'data');
    });

    it('lists blocked users who have since gone private, so they can be unblocked', function () {
        $this->user->block($this->sara);
        $this->sara->update(['is_public' => false]);

        $this->getJson('/api/v1/me/blocks')->assertJsonPath('data.0.username', 'sara');
        $this->deleteJson('/api/v1/users/sara/block')->assertNoContent();
    });

    it('refuses to block yourself', function () {
        $this->postJson('/api/v1/users/me/block')->assertUnprocessable();
    });

    it('ends follows between the two both ways', function () {
        $this->user->following()->attach($this->sara);
        $this->sara->following()->attach($this->user);

        $this->postJson('/api/v1/users/sara/block')->assertOk();

        expect($this->user->following()->count())->toBe(0)
            ->and($this->user->followers()->count())->toBe(0);
    });

    it('hides the blocked user\'s profile and collections from the blocker', function () {
        $this->user->followedCollections()->attach($this->kitchen);
        $this->user->block($this->sara);

        $this->getJson('/api/v1/users/sara')->assertNotFound();
        $this->getJson("/api/v1/collections/{$this->kitchen->id}")->assertNotFound();
        $this->getJson('/api/v1/collections/shared/kitchen-token')->assertNotFound();
        $this->postJson("/api/v1/collections/{$this->kitchen->id}/follow")->assertNotFound();
        $this->getJson('/api/v1/me/collections/followed')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/collections/explore')->assertOk()->assertJsonCount(0, 'data');
    });

    it('hides blocked users from followers, following and similar curators', function () {
        $dan = User::factory()->create(['username' => 'dan', 'is_public' => true]);
        $this->sara->following()->attach($dan);
        $dan->following()->attach($this->sara);
        $creator = Influencer::factory()->create();
        $dan->follow($creator);
        $this->sara->follow($creator);

        $this->getJson('/api/v1/users/dan/followers')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/users/dan')->assertJsonCount(1, 'data.similar');

        $this->user->block($this->sara);

        $this->getJson('/api/v1/users/dan/followers')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/users/dan/following')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/users/dan')->assertOk()->assertJsonCount(0, 'data.similar');
    });

    it('hides the blocked user\'s collections from Community and the Leaderboard', function () {
        $topic = Topic::factory()->create(['slug' => 'cooking']);
        $creator = Influencer::factory()->create();
        $creator->topics()->attach($topic);
        $this->kitchen->influencers()->attach($creator);

        $this->getJson('/api/v1/community/cooking/collections')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/leaderboard?tab=collections')->assertJsonPath('data.0.collection.id', $this->kitchen->id);

        $this->user->block($this->sara);

        $this->getJson('/api/v1/community/cooking/collections')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/leaderboard?tab=collections')->assertOk()->assertJsonCount(0, 'data');
    });

    it('stops a blocked user from following the blocker', function () {
        $this->sara->block($this->user);

        $this->postJson('/api/v1/users/sara/follow')->assertForbidden()->assertJsonPath('code', 'forbidden');

        expect($this->user->following()->count())->toBe(0);
    });
});

describe('moderation', function () {
    it('keeps a hidden collection private and unshareable', function () {
        $this->kitchen->hide();

        expect($this->kitchen->refresh())->is_public->toBeFalse()->share_token->toBeNull();

        actingAsMobile($this->sara);
        $this->putJson("/api/v1/collections/{$this->kitchen->id}/public", ['public' => true])->assertForbidden();
        $this->postJson("/api/v1/collections/{$this->kitchen->id}/share")->assertForbidden();
        $this->getJson("/api/v1/collections/{$this->kitchen->id}")->assertOk()->assertJsonPath('data.hidden', true);

        $this->kitchen->unhide();
        $this->putJson("/api/v1/collections/{$this->kitchen->id}/public", ['public' => true])->assertOk()->assertJsonPath('data.public', true);
    });

    it('signs a suspended user out and refuses to sign them in', function () {
        $sara = User::factory()->create(['email' => 'sara@example.com', 'password' => 'secret-password']);
        actingAsMobile($sara);
        $this->getJson('/api/v1/me')->assertOk();

        $sara->suspend();
        app('auth')->forgetGuards();

        $this->getJson('/api/v1/me')->assertUnauthorized();
        $this->withToken('')->postJson('/api/v1/auth/login', ['email' => 'sara@example.com', 'password' => 'secret-password', 'device_name' => 'Pixel'])
            ->assertForbidden();

        expect($sara->tokens()->count())->toBe(0);
    });

    it('refuses a token made for a suspended user', function () {
        $sara = User::factory()->create();
        $sara->forceFill(['suspended_at' => now()])->save();
        actingAsMobile($sara);

        $this->getJson('/api/v1/me')->assertUnauthorized();
    });

    it('hides a suspended user\'s profile and collections from everyone else', function () {
        $this->sara->suspend();

        $this->getJson('/api/v1/users/sara')->assertNotFound();
        $this->getJson("/api/v1/collections/{$this->kitchen->id}")->assertNotFound();
        $this->getJson('/api/v1/collections/explore')->assertJsonCount(0, 'data');
        $this->postJson('/api/v1/users/sara/report', ['reason' => 'spam'])->assertNotFound();
    });

    it('signs a suspended user out of the website', function () {
        $this->sara->suspend();

        $this->actingAs($this->sara)->get('/dashboard')->assertRedirect(route('login'));
        $this->assertGuest('user');
        $this->get('/u/sara')->assertNotFound();
    });
});
