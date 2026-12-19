<?php

use App\Enums\Platform;
use App\Models\Influencer;
use App\Models\InfluencerAccount;
use App\Models\Post;
use App\Models\Topic;
use App\Models\User;
use App\Notifications\KeywordAlertNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function radarPost(): Post
{
    $influencer = Influencer::factory()->create();
    $account = InfluencerAccount::factory()->for($influencer)->create(['platform' => Platform::YouTube]);

    return Post::factory()->for($account, 'account')->create();
}

function storeNotification(User $user, string $type, array $data = [], bool $read = false, ?string $at = null): string
{
    $id = (string) Str::uuid();
    $user->notifications()->create(['id' => $id, 'type' => $type, 'data' => $data, 'read_at' => $read ? now() : null, 'created_at' => $at ?? now()]);

    return $id;
}

describe('radars', function () {
    it('adds keyword, creator and topic radars with their labels', function () {
        $user = actingAsMobile();
        $influencer = Influencer::factory()->create(['name' => 'Noura']);
        $topic = Topic::factory()->create(['name' => 'Football']);

        $this->postJson('/api/v1/radars', ['type' => 'keyword', 'keyword' => '  iPhone   18 ', 'platforms' => ['youtube']])
            ->assertCreated()->assertJsonPath('data.label', 'iPhone 18')->assertJsonPath('data.platforms', ['youtube'])->assertJsonPath('data.enabled', true);
        $this->postJson('/api/v1/radars', ['type' => 'creator', 'influencer_id' => $influencer->id])
            ->assertCreated()->assertJsonPath('data.label', 'Noura')->assertJsonPath('data.target', $influencer->id)->assertJsonPath('data.influencer.slug', $influencer->slug);
        $this->postJson('/api/v1/radars', ['type' => 'topic', 'topic_id' => $topic->id])
            ->assertCreated()->assertJsonPath('data.label', 'Football')->assertJsonPath('data.breaking', false);

        $this->getJson('/api/v1/radars')->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('meta.max_per_type', 20)->assertJsonPath('meta.counts.keyword', 1);
        $this->getJson('/api/v1/radars?type=creator')->assertOk()->assertJsonCount(1, 'data');
    });

    it('refuses a duplicate, a bad target and more than twenty of a type', function () {
        $user = actingAsMobile();
        $user->radars()->create(['type' => 'keyword', 'target' => 'Messi']);

        $this->postJson('/api/v1/radars', ['type' => 'keyword', 'keyword' => 'Messi'])->assertUnprocessable()->assertJsonValidationErrors('keyword');
        $this->postJson('/api/v1/radars', ['type' => 'keyword', 'keyword' => 'a'])->assertUnprocessable()->assertJsonValidationErrors('keyword');
        $this->postJson('/api/v1/radars', ['type' => 'creator', 'influencer_id' => 999])->assertUnprocessable()->assertJsonValidationErrors('influencer_id');
        $this->postJson('/api/v1/radars', ['type' => 'nope'])->assertUnprocessable()->assertJsonValidationErrors('type');

        foreach (range(2, 20) as $i) {
            $user->radars()->create(['type' => 'keyword', 'target' => "word {$i}"]);
        }

        $this->postJson('/api/v1/radars', ['type' => 'keyword', 'keyword' => 'one more'])->assertUnprocessable()->assertJsonValidationErrors('keyword');
    });

    it('renames, switches off and removes the user\'s own radars only', function () {
        $user = actingAsMobile();
        $radar = $user->radars()->create(['type' => 'keyword', 'target' => 'Messi']);
        $topicRadar = $user->radars()->create(['type' => 'topic', 'target' => (string) Topic::factory()->create()->id]);
        $others = User::factory()->create()->radars()->create(['type' => 'keyword', 'target' => 'Ronaldo']);

        $this->patchJson("/api/v1/radars/{$radar->id}", ['keyword' => 'Lionel Messi', 'enabled' => false, 'platforms' => []])
            ->assertOk()->assertJsonPath('data.label', 'Lionel Messi')->assertJsonPath('data.enabled', false)->assertJsonPath('data.platforms', []);
        $this->patchJson("/api/v1/radars/{$topicRadar->id}", ['keyword' => 'Renamed'])->assertUnprocessable()->assertJsonValidationErrors('keyword');

        $this->patchJson("/api/v1/radars/{$others->id}", ['enabled' => false])->assertNotFound();
        $this->deleteJson("/api/v1/radars/{$others->id}")->assertNotFound();
        $this->deleteJson("/api/v1/radars/{$radar->id}")->assertNoContent();

        expect($user->radars()->count())->toBe(1)->and($others->fresh()->enabled)->toBeTrue();
    });

    it('lists alerts with their posts, filtered by kind', function () {
        $user = actingAsMobile();
        $post = radarPost();
        $user->notify(new KeywordAlertNotification($post, ['Messi'], ['keyword']));
        $user->notify(new KeywordAlertNotification(radarPost(), ['Noura'], ['creator']));
        storeNotification($user, 'new-post', ['influencer_slug' => 'x']);

        $this->getJson('/api/v1/radar/alerts')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/radar/alerts?type=keyword')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.matched', ['Messi'])
            ->assertJsonPath('data.0.post.id', $post->id);
        $this->getJson('/api/v1/radar/alerts?type=creator')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.kinds', ['creator']);
    });

    it('offers followed creators and topics, and lists spiking topics', function () {
        $user = actingAsMobile();
        $user->follow($followed = Influencer::factory()->create());
        Influencer::factory()->create();
        Topic::factory()->create();

        $this->getJson('/api/v1/radar/options')->assertOk()
            ->assertJsonCount(1, 'data.creators')->assertJsonPath('data.creators.0.id', $followed->id)
            ->assertJsonCount(1, 'data.topics');

        $this->getJson('/api/v1/radar/spiking')->assertOk()->assertJsonPath('data', []);
    });

    it('reads and changes the Smart Notifications preferences', function () {
        $user = actingAsMobile();

        $this->getJson('/api/v1/radar/preferences')->assertOk()
            ->assertJsonPath('data.alerts_enabled', true)
            ->assertJsonPath('data.types.post.push', true)
            ->assertJsonPath('data.quiet_hours', null);

        $this->patchJson('/api/v1/radar/preferences', [
            'alerts_enabled' => false,
            'types' => ['keyword' => ['push' => false]],
            'quiet_hours' => ['start' => '22:00', 'end' => '07:00', 'timezone' => 'Asia/Kuwait'],
        ])->assertOk()
            ->assertJsonPath('data.alerts_enabled', false)
            ->assertJsonPath('data.types.keyword.push', false)
            ->assertJsonPath('data.types.keyword.in_app', true)
            ->assertJsonPath('data.quiet_hours.start', '22:00');

        expect($user->fresh()->alerts_enabled)->toBeFalse()
            ->and($user->fresh()->user_preferences['notifications']['types']['keyword']['push'])->toBeFalse();

        // Only what is sent changes.
        $this->patchJson('/api/v1/radar/preferences', ['types' => ['post' => ['email' => false]]])->assertOk()
            ->assertJsonPath('data.types.keyword.push', false)
            ->assertJsonPath('data.quiet_hours.timezone', 'Asia/Kuwait');

        $this->patchJson('/api/v1/radar/preferences', ['quiet_hours' => null])->assertOk()->assertJsonPath('data.quiet_hours', null);

        $this->patchJson('/api/v1/radar/preferences', ['types' => ['nope' => ['push' => true]]])->assertUnprocessable();
        $this->patchJson('/api/v1/radar/preferences', ['quiet_hours' => ['start' => '25:00', 'end' => '07:00', 'timezone' => 'Mars/Base']])
            ->assertUnprocessable()->assertJsonValidationErrors(['quiet_hours.start', 'quiet_hours.timezone']);
    });
});

describe('notifications', function () {
    it('lists notifications newest first with filters and the unread count', function () {
        $user = actingAsMobile();
        $old = storeNotification($user, 'new-post', ['influencer_slug' => 'a'], read: true, at: now()->subDay());
        $new = storeNotification($user, 'new-post', ['influencer_slug' => 'b']);
        $user->notify(new KeywordAlertNotification(radarPost(), ['Messi'], [], breaking: true));
        storeNotification(User::factory()->create(), 'new-post');

        $this->getJson('/api/v1/notifications')->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('meta.unread_count', 2);
        expect(allPages($this, '/api/v1/notifications', 1))->toHaveCount(3);

        $this->getJson('/api/v1/notifications?filter=unread')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/notifications?filter=posts')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/notifications?filter=breaking')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.breaking', true);
        $this->getJson('/api/v1/notifications?filter=system')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/notifications?filter=nope')->assertUnprocessable();
    });

    it('marks one or all notifications read', function () {
        $user = actingAsMobile();
        $id = storeNotification($user, 'new-post');
        storeNotification($user, 'new-post');
        $theirs = storeNotification(User::factory()->create(), 'new-post');

        $this->getJson('/api/v1/notifications/unread-count')->assertOk()->assertJsonPath('data.unread_count', 2);
        $this->postJson("/api/v1/notifications/{$id}/read")->assertOk()->assertJsonPath('data.unread_count', 1);
        $this->postJson("/api/v1/notifications/{$theirs}/read")->assertNotFound();
        $this->postJson('/api/v1/notifications/read-all')->assertOk()->assertJsonPath('data.unread_count', 0);
    });
});
