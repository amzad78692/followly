<?php

use App\Filament\Resources\SmartFeeds\Pages\ManageSmartFeeds;
use App\Filament\Resources\Topics\Pages\ManageTopics;
use App\Models\AiUsage;
use App\Models\SmartFeed;
use App\Models\Topic;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Livewire\Volt\Volt;

uses(RefreshDatabase::class);

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(superAdmin(), 'admin');
});

it('opens the Phase 3 admin pages', function (string $uri) {
    $this->get($uri)->assertOk();
})->with([
    'topics' => '/admin/topics',
    'topic suggestions' => '/admin/topic-suggestions',
    'collections' => '/admin/collections',
    'smart feeds' => '/admin/smart-feeds',
    'ai usage' => '/admin/ai-usage',
    'ai controls' => '/admin/ai-controls',
]);

it('creates and features a topic', function () {
    Livewire::test(ManageTopics::class)
        ->callAction('create', ['name' => 'Cooking', 'slug' => 'cooking', 'icon' => '🍳', 'is_featured' => true])
        ->assertHasNoActionErrors();

    expect(Topic::sole())->name->toBe('Cooking')->is_featured->toBeTrue();
});

it('features a public smart feed and lists it first on /feeds', function () {
    $owner = User::factory()->create();
    $popular = SmartFeed::create(['user_id' => $owner->id, 'name' => 'Popular', 'is_public' => true, 'followers_count' => 50]);
    $picked = SmartFeed::create(['user_id' => $owner->id, 'name' => 'Picked', 'is_public' => true]);

    Livewire::test(ManageSmartFeeds::class)
        ->callAction(TestAction::make('feature')->table($picked));

    expect($picked->fresh()->featured_at)->not->toBeNull();

    $this->actingAs(User::factory()->create());
    Volt::test('feeds.index')->set('tab', 'popular')->assertSeeInOrder(['Picked', 'Popular']);
});

it('shows AI spend per day and model', function () {
    AiUsage::create(['date' => today(), 'model' => 'gpt-test-mini', 'input_tokens' => 1200, 'output_tokens' => 300, 'cost_usd' => 0.0123]);

    $this->get('/admin/ai-usage')->assertOk()->assertSee('gpt-test-mini')->assertSee('1,200');
});
