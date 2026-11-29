<?php

use App\Discovery\Recommendations;
use App\Enums\Platform;
use App\Enums\PostType;
use App\Feed\SmartFeed;
use App\Livewire\Concerns\TogglesFollow;
use App\Models\Influencer;
use App\Models\Post;
use App\Models\Topic;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

new #[Layout('components.layouts.dashboard')] #[Title('For You')] class extends Component {
    use TogglesFollow;

    public const PER_PAGE = 15;

    public const MIXES = ['followed' => 'Mostly followed', 'balanced' => 'Balanced', 'discovery' => 'More discovery'];

    public const FRESHNESS = ['latest' => 'Latest first', 'relevant' => 'Most relevant'];

    #[Url]
    public string $filter = 'all';

    /** Topic id for the Topics filter; null means all followed topics. */
    #[Url]
    public ?int $topic = null;

    #[Url]
    public string $view = 'list';

    public int $limit = self::PER_PAGE;

    /** Onboarding picks: topic ids and influencer ids. */
    public array $pickedTopics = [];

    public array $pickedCreators = [];

    public string $newTopic = '';

    /** Recommendation Controls, loaded from and saved to users.user_preferences. */
    public string $contentMix = 'balanced';

    public string $freshness = 'relevant';

    public array $postTypes = [];

    public array $platforms = [];

    public function mount(): void
    {
        $prefs = auth()->user()->user_preferences ?? [];
        $this->contentMix = $prefs['content_mix'] ?? 'balanced';
        $this->freshness = $prefs['freshness'] ?? 'relevant';
        $this->postTypes = $prefs['post_types'] ?? [];
        $this->platforms = $prefs['platforms'] ?? [];
    }

    public function updated(): void
    {
        $this->limit = self::PER_PAGE;
    }

    public function setFilter(string $filter, ?int $topic = null): void
    {
        $this->filter = in_array($filter, SmartFeed::FILTERS) ? $filter : 'all';
        $this->topic = $this->filter === 'topics' ? $topic : null;
        $this->limit = self::PER_PAGE;
    }

    #[Computed]
    public function onboarding(): bool
    {
        $user = auth()->user();

        return empty($user->user_preferences['onboarded_at']) && ! $user->followedTopics()->exists();
    }

    #[Computed]
    public function topicChoices()
    {
        return Topic::withCount('followers')->orderByDesc('is_featured')->orderByDesc('followers_count')->orderBy('name')->limit(24)->get();
    }

    #[Computed]
    public function creatorChoices()
    {
        return Influencer::with('media')
            ->when($this->pickedTopics, fn ($q) => $q->whereHas('topics', fn ($q) => $q->whereKey($this->pickedTopics)))
            ->whereNotIn('id', $this->followedIds)
            ->mostTracked()
            ->limit(8)
            ->get();
    }

    public function completeOnboarding(): void
    {
        $this->validate([
            'pickedTopics.*' => ['integer', 'exists:topics,id'],
            'pickedCreators.*' => ['integer', 'exists:influencers,id'],
        ]);

        $user = auth()->user();
        $user->followedTopics()->syncWithoutDetaching($this->pickedTopics);
        Influencer::whereKey($this->pickedCreators)->get()->each(fn ($influencer) => $user->follow($influencer));
        $this->savePreferences(['onboarded_at' => now()->toIso8601String()]);

        $this->reset('pickedTopics', 'pickedCreators');
        unset($this->onboarding, $this->followedIds, $this->followedTopics, $this->batch, $this->posts);
    }

    public function skipOnboarding(): void
    {
        $this->savePreferences(['onboarded_at' => now()->toIso8601String()]);
        unset($this->onboarding);
    }

    /**
     * Merge keys into user_preferences, re-read first so other pages' keys (AI settings) survive.
     */
    protected function savePreferences(array $values): void
    {
        $user = auth()->user();
        $user->user_preferences = array_merge($user->fresh()->user_preferences ?? [], $values);
        $user->save();
    }

    public function saveControls(): void
    {
        $this->validate([
            'contentMix' => ['required', Rule::in(array_keys(self::MIXES))],
            'freshness' => ['required', Rule::in(array_keys(self::FRESHNESS))],
            'postTypes.*' => [Rule::enum(PostType::class)],
            'platforms.*' => [Rule::enum(Platform::class)],
        ]);

        $this->savePreferences([
            'content_mix' => $this->contentMix,
            'freshness' => $this->freshness,
            'post_types' => array_values($this->postTypes),
            'platforms' => array_values($this->platforms),
        ]);

        unset($this->batch, $this->posts, $this->hasMore);
        $this->dispatch('controls-saved');
    }

    #[Computed]
    public function followedTopics()
    {
        return auth()->user()->followedTopics()->orderBy('name')->get();
    }

    #[Computed]
    public function suggestedTopics()
    {
        return Topic::whereNotIn('id', $this->followedTopics->pluck('id'))->withCount('followers')
            ->orderByDesc('is_featured')->orderByDesc('followers_count')->limit(8)->get();
    }

    public function followTopic(int $topicId): void
    {
        auth()->user()->followedTopics()->syncWithoutDetaching([Topic::findOrFail($topicId)->id]);
        $this->topicsChanged();
    }

    public function unfollowTopic(int $topicId): void
    {
        auth()->user()->followedTopics()->detach($topicId);
        if ($this->topic === $topicId) {
            $this->topic = null;
        }
        $this->topicsChanged();
    }

    public function addTopic(): void
    {
        $this->validate(['newTopic' => ['required', 'string', 'min:2', 'max:50']]);

        $name = Str::title(trim($this->newTopic));
        $topic = Topic::firstOrCreate(['slug' => Str::slug($name)], ['name' => $name]);
        auth()->user()->followedTopics()->syncWithoutDetaching([$topic->id]);

        $this->reset('newTopic');
        $this->topicsChanged();
    }

    protected function topicsChanged(): void
    {
        unset($this->followedTopics, $this->suggestedTopics, $this->batch, $this->posts, $this->hasMore, $this->matchPercent, $this->recommended);
    }

    protected function followToggled(): void
    {
        unset($this->recommended, $this->batch, $this->posts, $this->hasMore, $this->matchPercent, $this->creatorChoices);
    }

    #[Computed]
    public function batch()
    {
        $posts = app(SmartFeed::class)->personalized(auth()->user(), $this->filter, $this->topic)
            ->with('influencer.media')->limit($this->limit + 1)->get();

        $versions = Post::visible()->whereIn('group_id', $posts->pluck('group_id')->filter())->get()->groupBy('group_id');
        $posts->each(fn (Post $post) => $post->setRelation('versions', $versions[$post->group_id] ?? collect()));

        return $posts;
    }

    #[Computed]
    public function posts()
    {
        return $this->batch->take($this->limit);
    }

    #[Computed]
    public function hasMore(): bool
    {
        return $this->batch->count() > $this->limit;
    }

    public function loadMore(): void
    {
        if ($this->hasMore) {
            $this->limit += self::PER_PAGE;
            unset($this->batch, $this->posts, $this->hasMore);
        }
    }

    #[Computed]
    public function matchPercent(): int
    {
        return app(SmartFeed::class)->matchPercent(auth()->user());
    }

    #[Computed]
    public function recommended()
    {
        return app(Recommendations::class)->for(auth()->user(), 5);
    }

    #[Computed]
    public function alerts()
    {
        return auth()->user()->keywordAlerts()->latest()->limit(5)->get();
    }
}; ?>

@php
    $filters = ['all' => 'All', 'following' => 'Following', 'recommended' => 'Recommended', 'topics' => 'Topics'];
    $tab = fn (bool $on) => [
        'inline-flex items-center gap-1.5 border-b-2 px-1 pb-3 text-sm font-medium whitespace-nowrap transition',
        'border-accent text-zinc-900' => $on,
        'border-transparent text-zinc-500 hover:text-zinc-800' => ! $on,
    ];
    $chip = fn (bool $on) => [
        'rounded-full border px-3 py-1.5 text-sm font-medium transition',
        'border-accent bg-accent text-white' => $on,
        'border-zinc-200 bg-white text-zinc-700 hover:bg-zinc-50' => ! $on,
    ];
@endphp

<div class="mx-auto max-w-6xl">
    <x-page-header icon="sparkles" title="For You" subtitle="A feed tuned to your topics and the creators you follow.">
        <flux:button.group>
            <flux:button size="sm" icon="list-bullet" wire:click="$set('view', 'list')" :variant="$view === 'list' ? 'primary' : 'outline'" aria-label="List view" />
            <flux:button size="sm" icon="squares-2x2" wire:click="$set('view', 'grid')" :variant="$view === 'grid' ? 'primary' : 'outline'" aria-label="Grid view" />
        </flux:button.group>
    </x-page-header>

    @if ($this->onboarding)
        <section class="card mt-6 p-5" aria-labelledby="onboarding-heading">
            <flux:heading id="onboarding-heading" size="lg" class="font-bold!">Welcome! What are you into?</flux:heading>
            <flux:text class="mt-1">Pick a few topics and creators so we can personalize your feed.</flux:text>

            @if ($this->topicChoices->isNotEmpty())
                <div class="mt-4 flex flex-wrap gap-2">
                    @foreach ($this->topicChoices as $item)
                        <label wire:key="pick-topic-{{ $item->id }}" @class([...$chip(in_array($item->id, $pickedTopics)), 'cursor-pointer'])>
                            <input type="checkbox" class="sr-only" wire:model.live="pickedTopics" value="{{ $item->id }}">
                            {{ $item->icon }} {{ $item->name }}
                        </label>
                    @endforeach
                </div>
            @endif

            @if ($this->creatorChoices->isNotEmpty())
                <flux:heading size="sm" class="mt-5">Creators to follow</flux:heading>
                <div class="mt-2 grid grid-cols-2 gap-2 sm:grid-cols-4">
                    @foreach ($this->creatorChoices as $item)
                        <label wire:key="pick-creator-{{ $item->id }}" @class(['flex cursor-pointer items-center gap-2 rounded-xl border p-2 text-sm transition', 'border-accent bg-accent/10' => in_array($item->id, $pickedCreators), 'border-zinc-200 bg-white hover:bg-zinc-50' => ! in_array($item->id, $pickedCreators)])>
                            <input type="checkbox" class="sr-only" wire:model.live="pickedCreators" value="{{ $item->id }}">
                            <flux:avatar circle size="sm" :src="image_url($item->avatar, 64, 64)" />
                            <span class="truncate font-medium">{{ $item->name }}</span>
                        </label>
                    @endforeach
                </div>
            @endif

            <div class="mt-5 flex gap-2">
                <flux:button variant="primary" size="sm" wire:click="completeOnboarding">Save and continue</flux:button>
                <flux:button variant="ghost" size="sm" wire:click="skipOnboarding">Skip for now</flux:button>
            </div>
        </section>
    @endif

    <div class="mt-6 grid grid-cols-1 gap-6 xl:grid-cols-[minmax(0,1fr)_20rem]">
        <div class="min-w-0">
            <nav class="flex gap-5 overflow-x-auto border-b border-zinc-200 [scrollbar-width:none]" aria-label="For You filter">
                @foreach ($filters as $key => $label)
                    <button type="button" wire:click="setFilter('{{ $key }}')" @class($tab($filter === $key)) aria-pressed="{{ $filter === $key ? 'true' : 'false' }}">{{ $label }}</button>
                @endforeach
            </nav>

            @if ($filter === 'topics' && $this->followedTopics->isNotEmpty())
                <div class="mt-4 flex flex-wrap gap-2">
                    <button type="button" wire:click="setFilter('topics')" @class($chip($topic === null))>All topics</button>
                    @foreach ($this->followedTopics as $item)
                        <button type="button" wire:click="setFilter('topics', {{ $item->id }})" wire:key="filter-topic-{{ $item->id }}" @class($chip($topic === $item->id))>{{ $item->name }}</button>
                    @endforeach
                </div>
            @endif

            <div wire:loading.class="opacity-50" wire:target="setFilter, saveControls, followTopic, unfollowTopic, addTopic" @class(['mt-4 transition-opacity', 'space-y-4' => $view === 'list', 'grid grid-cols-1 gap-4 md:grid-cols-2' => $view === 'grid'])>
                @forelse ($this->posts as $post)
                    @if ($view === 'grid')
                        <x-post-card :post="$post" compact wire:key="post-{{ $post->id }}" />
                    @else
                        <x-smartlink-card :post="$post" wire:key="post-{{ $post->id }}" />
                    @endif
                @empty
                    <div class="col-span-full rounded-2xl border border-dashed border-zinc-300 bg-white px-6 py-16 text-center">
                        <flux:icon.sparkles class="mx-auto size-10 text-zinc-300" />
                        <flux:heading class="mt-3">Nothing here yet</flux:heading>
                        <flux:text class="mt-1">Follow topics and creators and their posts show up here.</flux:text>
                        <flux:button variant="primary" size="sm" class="mt-4" :href="route('discover')" wire:navigate>Discover creators</flux:button>
                    </div>
                @endforelse
            </div>

            @if ($this->hasMore)
                <div wire:intersect="loadMore" wire:key="load-more" class="flex justify-center py-4">
                    <flux:button size="sm" wire:click="loadMore" wire:loading.attr="disabled" wire:target="loadMore">Load more</flux:button>
                </div>
            @endif
        </div>

        <aside class="space-y-6">
            <section class="card p-4" aria-labelledby="profile-heading">
                <flux:heading id="profile-heading" size="sm">Your Personalized Profile</flux:heading>
                <div class="mt-3 flex items-end gap-2">
                    <span class="font-display text-3xl font-bold text-accent">{{ $this->matchPercent }}%</span>
                    <span class="pb-1 text-xs text-zinc-500">of your recent feed matches your interests</span>
                </div>
                <div class="mt-2 h-2 rounded-full bg-zinc-100">
                    <div class="h-2 rounded-full bg-accent" style="width: {{ $this->matchPercent }}%"></div>
                </div>
            </section>

            <section class="card p-4" aria-labelledby="recommended-heading">
                <div class="flex items-center justify-between">
                    <flux:heading id="recommended-heading" size="sm">Recommended Creators</flux:heading>
                    <flux:link :href="route('discover')" wire:navigate class="text-xs">See All</flux:link>
                </div>
                @forelse ($this->recommended as $item)
                    <div class="mt-3 flex items-center gap-3" wire:key="rec-{{ $item->id }}">
                        <a href="{{ route('influencers.show', $item) }}" wire:navigate><flux:avatar circle size="sm" :src="image_url($item->avatar, 64, 64)" /></a>
                        <a href="{{ route('influencers.show', $item) }}" wire:navigate class="min-w-0 flex-1 truncate text-sm font-medium hover:underline">{{ $item->name }}</a>
                        <flux:button size="xs" :variant="in_array($item->id, $this->followedIds) ? 'outline' : 'primary'" wire:click="toggle({{ $item->id }})">
                            {{ in_array($item->id, $this->followedIds) ? 'Following' : 'Follow' }}
                        </flux:button>
                    </div>
                @empty
                    <flux:text class="mt-2 text-sm">Follow a few creators to get suggestions.</flux:text>
                @endforelse
            </section>

            <section class="card p-4" aria-labelledby="keyword-alerts-heading">
                <div class="flex items-center justify-between">
                    <flux:heading id="keyword-alerts-heading" size="sm">Keyword Alerts</flux:heading>
                    <flux:link :href="route('alerts')" wire:navigate class="text-xs">Manage</flux:link>
                </div>
                @forelse ($this->alerts as $alert)
                    <a href="{{ route('alerts') }}" wire:navigate wire:key="alert-{{ $alert->id }}" class="mt-2 flex items-center gap-2 rounded-lg px-1 py-1.5 text-sm hover:bg-zinc-50">
                        <flux:icon.bell class="size-4 text-accent" />
                        <span class="flex-1 truncate font-medium">{{ $alert->target }}</span>
                        @unless ($alert->enabled)
                            <span class="text-xs text-zinc-400">Paused</span>
                        @endunless
                    </a>
                @empty
                    <flux:text class="mt-2 text-sm">Get alerted when a creator you follow mentions a keyword.</flux:text>
                    <flux:button size="sm" class="mt-2" icon="plus" :href="route('alerts')" wire:navigate>Add keyword</flux:button>
                @endforelse
            </section>

            <section class="card p-4" aria-labelledby="topics-heading">
                <flux:heading id="topics-heading" size="sm">Topic Preferences</flux:heading>
                <div class="mt-3 flex flex-wrap gap-2">
                    @forelse ($this->followedTopics as $item)
                        <flux:badge wire:key="topic-{{ $item->id }}" color="amber">
                            {{ $item->name }}
                            <flux:badge.close wire:click="unfollowTopic({{ $item->id }})" aria-label="Unfollow {{ $item->name }}" />
                        </flux:badge>
                    @empty
                        <flux:text class="text-sm">You don't follow any topics yet.</flux:text>
                    @endforelse
                </div>
                @if ($this->suggestedTopics->isNotEmpty())
                    <div class="mt-3 flex flex-wrap gap-1.5">
                        @foreach ($this->suggestedTopics as $item)
                            <button type="button" wire:click="followTopic({{ $item->id }})" wire:key="suggest-topic-{{ $item->id }}" class="inline-flex items-center gap-1 rounded-full border border-dashed border-zinc-300 px-2.5 py-1 text-xs text-zinc-600 hover:border-accent hover:text-accent">
                                <flux:icon.plus variant="micro" class="size-3" /> {{ $item->name }}
                            </button>
                        @endforeach
                    </div>
                @endif
                <form wire:submit="addTopic" class="mt-3 flex gap-2">
                    <flux:input size="sm" wire:model="newTopic" placeholder="Add a topic" aria-label="New topic" />
                    <flux:button size="sm" type="submit" icon="plus" aria-label="Add topic" />
                </form>
                <flux:error name="newTopic" />
            </section>

            <section class="card p-4" aria-labelledby="controls-heading">
                <flux:heading id="controls-heading" size="sm">Recommendation Controls</flux:heading>
                <form wire:submit="saveControls" class="mt-3 space-y-4">
                    <flux:radio.group wire:model="contentMix" label="Content mix" size="sm">
                        @foreach ($this::MIXES as $value => $label)
                            <flux:radio :value="$value" :label="$label" />
                        @endforeach
                    </flux:radio.group>
                    <flux:radio.group wire:model="freshness" label="Freshness" size="sm">
                        @foreach ($this::FRESHNESS as $value => $label)
                            <flux:radio :value="$value" :label="$label" />
                        @endforeach
                    </flux:radio.group>
                    <flux:checkbox.group wire:model="postTypes" label="Post types" description="None checked shows every type.">
                        @foreach (PostType::cases() as $type)
                            <flux:checkbox :value="$type->value" :label="$type->getLabel()" />
                        @endforeach
                    </flux:checkbox.group>
                    <flux:checkbox.group wire:model="platforms" label="Platforms" description="None checked shows every platform.">
                        @foreach (Platform::cases() as $p)
                            <flux:checkbox :value="$p->value" :label="$p->label()" />
                        @endforeach
                    </flux:checkbox.group>
                    <div class="flex items-center gap-3">
                        <flux:button size="sm" variant="primary" type="submit">Save</flux:button>
                        <x-saved-message on="controls-saved" />
                    </div>
                </form>
            </section>
        </aside>
    </div>
</div>
