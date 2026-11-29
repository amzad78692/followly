<?php

use App\Models\Collection;
use App\Models\Topic;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Public collections from every user: admin-featured ones on top, then a sortable list that
 * can be narrowed to one topic. Following a collection is also how it is saved.
 */
new #[Layout('components.layouts.dashboard'), Title('Explore Collections')] class extends Component {
    public const SORTS = [
        'popular' => 'Most followed',
        'trending' => 'Trending',
        'recent' => 'Recently shared',
        'updated' => 'Recently updated',
    ];

    #[Url]
    public string $sort = 'popular';

    #[Url]
    public ?int $topic = null;

    #[Computed]
    public function featured()
    {
        return $this->base()->whereNotNull('featured_at')->latest('featured_at')->limit(6)->get();
    }

    #[Computed]
    public function collections()
    {
        $query = $this->base()
            ->when($this->topic, fn (Builder $q, $topic) => $q->whereIn('collections.id', DB::table('collection_influencer')
                ->whereIn('influencer_id', DB::table('influencer_topic')->where('topic_id', $topic)->select('influencer_id'))
                ->select('collection_id')));

        // shortcut: top 30 only, add pagination when there are many public collections.
        return (match ($this->sort) {
            'trending' => $query->withCount(['followers as recent_follows' => fn ($q) => $q->where('collection_follows.created_at', '>=', now()->subWeek())])
                ->orderByDesc('recent_follows')->orderByDesc('followers_count'),
            'recent' => $query->latest(),
            'updated' => $query->latest('updated_at'),
            default => $query->orderByDesc('followers_count')->latest(),
        })->limit(30)->get();
    }

    #[Computed]
    public function topics()
    {
        return Topic::where('is_featured', true)->orderBy('name')->get(['id', 'name', 'icon']);
    }

    #[Computed]
    public function followedIds(): array
    {
        return auth()->user()->followedCollections()->pluck('collections.id')->all();
    }

    public function toggleFollow(int $id): void
    {
        $collection = Collection::where('is_public', true)->findOrFail($id);
        auth()->user()->followedCollections()->toggle($collection->id);
        $collection->update(['followers_count' => $collection->followers()->count()]);

        unset($this->followedIds, $this->collections, $this->featured);
    }

    protected function base(): Builder
    {
        return Collection::where('is_public', true)->whereNotNull('share_token')
            ->with(['user:id,name,username,is_public', 'influencers.media', 'media'])->withCount('influencers');
    }
}; ?>

@php
    $chip = fn (bool $on) => ['rounded-full px-3 py-1 text-sm font-medium transition', 'bg-accent text-white' => $on, 'bg-white text-zinc-600 ring-1 ring-zinc-200 hover:text-zinc-900' => ! $on];
@endphp

<div class="mx-auto max-w-6xl">
    <x-page-header icon="globe-alt" title="Explore Collections" subtitle="Collections people share: follow one to save it and add it to your feed filters.">
        <flux:button icon="folder" :href="route('collections.index')" wire:navigate>My Collections</flux:button>
    </x-page-header>

    @if ($this->featured->isNotEmpty())
        <h2 class="mt-8 font-display text-lg font-bold text-zinc-900">Featured</h2>
        <div class="mt-3 grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ($this->featured as $collection)
                <x-collection-card :collection="$collection" owner wire:key="featured-{{ $collection->id }}">
                    <flux:button size="sm" :variant="in_array($collection->id, $this->followedIds) ? 'filled' : 'primary'" :icon="in_array($collection->id, $this->followedIds) ? 'check' : 'bookmark'" wire:click="toggleFollow({{ $collection->id }})">
                        {{ in_array($collection->id, $this->followedIds) ? 'Following' : 'Follow' }}
                    </flux:button>
                    <flux:button size="sm" icon="eye" :href="route('collections.shared', $collection->share_token)" wire:navigate>View</flux:button>
                    <span class="ms-auto text-xs text-zinc-500">{{ trans_choice(':count follower|:count followers', $collection->followers_count) }}</span>
                </x-collection-card>
            @endforeach
        </div>
    @endif

    <div class="mt-8 flex flex-wrap items-center gap-2" role="group" aria-label="Sort">
        @foreach (self::SORTS as $key => $label)
            <button type="button" wire:click="$set('sort', '{{ $key }}')" @class($chip($sort === $key)) aria-pressed="{{ $sort === $key ? 'true' : 'false' }}">{{ $label }}</button>
        @endforeach
    </div>

    @if ($this->topics->isNotEmpty())
        <div class="mt-3 flex flex-wrap gap-2" role="group" aria-label="Topic">
            <button type="button" wire:click="$set('topic', null)" @class($chip($topic === null))>All topics</button>
            @foreach ($this->topics as $item)
                <button type="button" wire:click="$set('topic', {{ $item->id }})" wire:key="topic-{{ $item->id }}" @class($chip($topic === $item->id))>{{ $item->icon }} {{ $item->name }}</button>
            @endforeach
        </div>
    @endif

    <div class="mt-6 grid gap-5 sm:grid-cols-2 lg:grid-cols-3" wire:loading.class="opacity-50">
        @forelse ($this->collections as $collection)
            <x-collection-card :collection="$collection" owner wire:key="list-{{ $collection->id }}">
                    <flux:button size="sm" :variant="in_array($collection->id, $this->followedIds) ? 'filled' : 'primary'" :icon="in_array($collection->id, $this->followedIds) ? 'check' : 'bookmark'" wire:click="toggleFollow({{ $collection->id }})">
                        {{ in_array($collection->id, $this->followedIds) ? 'Following' : 'Follow' }}
                    </flux:button>
                    <flux:button size="sm" icon="eye" :href="route('collections.shared', $collection->share_token)" wire:navigate>View</flux:button>
                    <span class="ms-auto text-xs text-zinc-500">{{ trans_choice(':count follower|:count followers', $collection->followers_count) }}</span>
                </x-collection-card>
        @empty
            <div class="col-span-full rounded-2xl border border-dashed border-zinc-300 bg-white px-6 py-12 text-center">
                <flux:text>No public collections here yet.</flux:text>
            </div>
        @endforelse
    </div>
</div>
