<?php

use App\Filament\Resources\TopicSuggestions\Pages\ManageTopicSuggestions;
use App\Models\Influencer;
use App\Models\InfluencerAccount;
use App\Models\Post;
use App\Models\Topic;
use App\Models\TopicSuggestion;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Livewire\Volt\Volt;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
});

function communityPost(string $title, ?Topic $topic = null, array $metrics = []): Post
{
    $influencer = Influencer::factory()->create();
    $account = InfluencerAccount::factory()->for($influencer)->create(['platform' => 'youtube']);
    $post = Post::factory()->for($account, 'account')->create(['title' => $title, 'published_at' => now()->subHour(), 'metrics' => $metrics]);
    $topic?->posts()->attach($post);

    return $post;
}

it('lists topics with follower counts and follows and unfollows them', function () {
    $topic = Topic::factory()->create(['name' => 'Street Food']);

    $page = Volt::test('community.index')->assertSee('Street Food')->assertSee('0 followers');

    $page->call('toggleTopic', $topic->id)->assertSee('1 follower');
    expect($this->user->followedTopics()->pluck('topics.id')->all())->toBe([$topic->id]);

    $page->set('managing', true)->call('toggleTopic', $topic->id);
    expect($this->user->followedTopics()->count())->toBe(0);
});

it('opens a topic by slug', function () {
    $topic = Topic::factory()->create(['name' => 'Street Food', 'slug' => 'street-food']);

    $this->get('/community/street-food')->assertOk()->assertSee('Street Food');
    $this->get('/community')->assertOk();
});

it('shows only creator posts tagged with the topic', function () {
    $topic = Topic::factory()->create();
    $other = Topic::factory()->create();
    communityPost('On topic post', $topic);
    communityPost('Other topic post', $other);
    communityPost('Untagged post');
    communityPost('Hidden topic post', $topic)->update(['hidden_at' => now()]);

    Volt::test('community.show', ['topic' => $topic])
        ->assertSee('On topic post')
        ->assertDontSee('Other topic post')
        ->assertDontSee('Untagged post')
        ->assertDontSee('Hidden topic post');
});

it('ranks trending by engagement and limits creator updates to followed creators', function () {
    $topic = Topic::factory()->create();
    $quiet = communityPost('Quiet post', $topic, ['likes' => 1]);
    $loud = communityPost('Loud post', $topic, ['likes' => 500, 'comments' => 50]);
    $this->user->follow($quiet->influencer);

    $page = Volt::test('community.show', ['topic' => $topic])->call('setTab', 'trending');
    expect($page->instance()->posts->pluck('title')->all())->toBe(['Loud post', 'Quiet post']);

    $page->call('setTab', 'updates');
    expect($page->instance()->posts->pluck('title')->all())->toBe(['Quiet post']);
});

it('follows a topic from its page', function () {
    $topic = Topic::factory()->create();

    Volt::test('community.show', ['topic' => $topic])->call('toggleFollow')->assertSee('Following');
    expect($this->user->followedTopics()->whereKey($topic->id)->exists())->toBeTrue();
});

it('sends a suggestion to admin review where it can be approved', function () {
    Volt::test('community.index')
        ->set('suggestName', 'Home Workouts')
        ->set('suggestReason', 'Lots of fitness creators')
        ->call('suggest')
        ->assertHasNoErrors();

    $suggestion = TopicSuggestion::sole();
    expect($suggestion->status)->toBe(TopicSuggestion::PENDING)->and($suggestion->user_id)->toBe($this->user->id);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(superAdmin(), 'admin');

    $this->get('/admin/topic-suggestions')->assertOk()->assertSee('Home Workouts');

    Livewire::test(ManageTopicSuggestions::class)
        ->callAction(TestAction::make('approve')->table($suggestion));

    $topic = Topic::where('slug', 'home-workouts')->sole();
    expect($suggestion->fresh())->status->toBe(TopicSuggestion::APPROVED)->topic_id->toBe($topic->id);
});

it('rejects a suggestion without creating a topic', function () {
    $suggestion = TopicSuggestion::create(['user_id' => $this->user->id, 'name' => 'Spam']);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(superAdmin(), 'admin');

    Livewire::test(ManageTopicSuggestions::class)
        ->callAction(TestAction::make('reject')->table($suggestion));

    expect($suggestion->fresh()->status)->toBe(TopicSuggestion::REJECTED)->and(Topic::count())->toBe(0);
});

it('requires a topic name', function () {
    Volt::test('community.index')->call('suggest')->assertHasErrors('suggestName');
    expect(TopicSuggestion::count())->toBe(0);
});
