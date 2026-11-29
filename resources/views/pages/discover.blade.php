<?php

use App\Discovery\GlobalSearch;
use App\Discovery\Recommendations;
use App\Discovery\TrendingRanker;
use App\Livewire\Concerns\TogglesFollow;
use App\Models\Country;
use App\Models\Influencer;
use App\Models\Taxonomy;
use App\Models\Topic;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

new #[Layout('components.layouts.dashboard')] #[Title('Discover')] class extends Component {
    use TogglesFollow;

    public const TABS = [
        'suggested' => 'Suggested Creators',
        'topics' => 'Popular Topics',
        'trending' => 'Trending Now',
    ];

    public const CATEGORY_COLORS = ['bg-sand', 'bg-zinc-100', 'bg-khaki/30', 'bg-gold/15', 'bg-terracotta/10', 'bg-cream'];

    #[Url]
    public string $tab = 'suggested';

    #[Url]
    public string $q = '';

    /** Category slug, narrows the creator tabs. */
    #[Url]
    public ?string $category = null;

    /** Country ISO2 code, narrows the creator tabs. */
    #[Url]
    public ?string $country = null;

    public bool $showAll = false;

    #[Computed]
    public function categories()
    {
        return Taxonomy::where('type', 'category')->orderBy('sort_order')->orderBy('name')->get();
    }

    /**
     * Countries that have creators, most creators first.
     */
    #[Computed]
    public function countries()
    {
        return Country::whereHas('influencers')->withCount('influencers')->orderByDesc('influencers_count')->limit(12)->get();
    }

    #[Computed]
    public function activeCategory(): ?Taxonomy
    {
        return $this->category ? $this->categories->firstWhere('slug', $this->category) : null;
    }

    #[Computed]
    public function activeCountry(): ?Country
    {
        return $this->country ? Country::where('iso2', $this->country)->first() : null;
    }

    /**
     * Search results: creators (GlobalSearch), topics and interests (categories), or null when idle.
     */
    #[Computed]
    public function results(): ?array
    {
        if (! GlobalSearch::searchable($this->q)) {
            return null;
        }

        $search = app(GlobalSearch::class);

        return [
            'influencers' => $search->influencers($this->q, 12),
            'topics' => Topic::where('name', 'like', '%'.trim($this->q).'%')->withCount('followers')->orderByDesc('followers_count')->limit(12)->get(),
            'categories' => $search->categories($this->q, 6),
        ];
    }

    /**
     * Sections of influencers for the creator tabs: [heading => influencers].
     */
    #[Computed]
    public function sections()
    {
        $query = fn () => Influencer::query()
            ->with(['category', 'country', 'accounts', 'media'])
            ->when($this->activeCategory, fn (Builder $q, Taxonomy $category) => $q->where('category_id', $category->id))
            ->when($this->activeCountry, fn (Builder $q, Country $country) => $q->where('country_id', $country->id))
            ->mostTracked();

        return match ($this->tab) {
            'topics' => collect(),
            'trending' => collect([
                'Trending Now' => $query()->reorder()->trending()->limit($this->showAll ? 24 : 8)->get(),
                'Rising This Week' => $this->rising($query()),
            ]),
            default => collect(['Suggested for you' => $this->suggested()]),
        };
    }

    protected function suggested()
    {
        $picks = app(Recommendations::class)->for(auth()->user(), 24);

        return $picks
            ->when($this->activeCategory, fn ($c, $category) => $c->where('category_id', $category->id))
            ->when($this->activeCountry, fn ($c, $country) => $c->where('country_id', $country->id))
            ->values();
    }

    /**
     * Fastest platform follower growth over the last 7 days, from account snapshots.
     */
    protected function rising(Builder $query)
    {
        $growth = app(TrendingRanker::class)->growth(7)->filter(fn ($percent) => $percent > 0)->sortDesc()->take(8);

        return $query->whereIn('id', $growth->keys())->get()->sortBy(fn ($influencer) => -$growth[$influencer->id])->values();
    }

    /**
     * Topics with the most followers, then the most creators, each with a few of its top creators.
     */
    #[Computed]
    public function popularTopics()
    {
        return Topic::withCount(['followers', 'influencers'])
            ->with(['influencers' => fn ($q) => $q->with('media')->orderByDesc('weight')])
            ->orderByDesc('followers_count')
            ->orderByDesc('influencers_count')
            ->orderBy('name')
            ->limit(24)
            ->get();
    }

    #[Computed]
    public function followedTopicIds(): array
    {
        return auth()->user()->followedTopics()->pluck('topics.id')->all();
    }

    public function toggleTopic(int $topicId): void
    {
        $topic = Topic::findOrFail($topicId);
        auth()->user()->followedTopics()->toggle([$topic->id]);

        unset($this->followedTopicIds, $this->popularTopics, $this->results);
    }

    public function setTab(string $tab): void
    {
        $this->tab = array_key_exists($tab, self::TABS) ? $tab : 'suggested';
    }

    public function browse(string $slug): void
    {
        $this->tab = 'trending';
        $this->category = $slug;
    }

    public function browseCountry(string $iso2): void
    {
        $this->tab = 'trending';
        $this->country = $iso2;
    }

    protected function followToggled(): void
    {
        unset($this->sections, $this->results);
    }
}; ?>

<div class="mx-auto max-w-6xl">
    <x-page-header icon="globe-alt" title="Followly Discover" subtitle="Find creators, topics and interests worth following." />

    <div class="mt-5">
        <flux:input wire:model.live.debounce.300ms="q" icon="magnifying-glass" placeholder="Search creators, topics and interests" aria-label="Search Discover" clearable />
    </div>

    @if ($this->results)
        <div wire:loading.class="opacity-50" wire:target="q" class="transition-opacity">
            @if ($this->results['topics']->isNotEmpty() || $this->results['categories']->isNotEmpty())
                <section class="mt-6">
                    <flux:heading size="lg" class="font-bold!">Topics and interests</flux:heading>
                    <div class="mt-3 flex flex-wrap gap-2">
                        @foreach ($this->results['topics'] as $item)
                            <button type="button" wire:click="toggleTopic({{ $item->id }})" wire:key="search-topic-{{ $item->id }}" @class([
                                'inline-flex items-center gap-1.5 rounded-full border px-3 py-1.5 text-sm font-medium transition',
                                'border-accent bg-accent text-white' => in_array($item->id, $this->followedTopicIds),
                                'border-zinc-200 bg-white text-zinc-700 hover:bg-zinc-50' => ! in_array($item->id, $this->followedTopicIds),
                            ])>
                                {{ $item->icon }} {{ $item->name }}
                                <flux:icon :icon="in_array($item->id, $this->followedTopicIds) ? 'check' : 'plus'" variant="micro" class="size-3.5" />
                            </button>
                        @endforeach
                        @foreach ($this->results['categories'] as $item)
                            <button type="button" wire:click="browse('{{ $item->slug }}')" wire:key="search-category-{{ $item->id }}" class="inline-flex items-center gap-1.5 rounded-full border border-zinc-200 bg-white px-3 py-1.5 text-sm font-medium text-zinc-700 hover:bg-zinc-50">
                                {{ $item->meta['emoji'] ?? '🏷️' }} {{ $item->name }} <span class="text-xs text-zinc-400">{{ $item->influencers_count }}</span>
                            </button>
                        @endforeach
                    </div>
                </section>
            @endif

            <section class="mt-6">
                <flux:heading size="lg" class="font-bold!">Creators</flux:heading>
                <div class="mt-4 grid grid-cols-2 gap-4 md:grid-cols-3 xl:grid-cols-4">
                    @forelse ($this->results['influencers'] as $influencer)
                        <x-influencer-card :influencer="$influencer" :followed="in_array($influencer->id, $this->followedIds)" wire:key="search-card-{{ $influencer->id }}" />
                    @empty
                        <flux:text class="col-span-full">No creators match “{{ $q }}”.</flux:text>
                    @endforelse
                </div>
            </section>
        </div>
    @else
        <div class="mt-5 flex flex-wrap gap-2">
            @foreach ($this::TABS as $key => $label)
                <button type="button" wire:click="setTab('{{ $key }}')" @class([
                    'rounded-full border px-4 py-2.5 text-sm font-medium transition',
                    'border-accent bg-accent text-white shadow-sm' => $tab === $key,
                    'border-zinc-200 bg-white text-zinc-700 hover:bg-zinc-50' => $tab !== $key,
                ])>{{ $label }}</button>
            @endforeach
        </div>

        @if ($this->activeCategory || $this->activeCountry)
            <div class="mt-4 flex flex-wrap gap-2">
                @if ($this->activeCategory)
                    <flux:badge>
                        {{ $this->activeCategory->name }}
                        <flux:badge.close wire:click="$set('category', null)" />
                    </flux:badge>
                @endif
                @if ($this->activeCountry)
                    <flux:badge>
                        {{ $this->activeCountry->name }}
                        <flux:badge.close wire:click="$set('country', null)" />
                    </flux:badge>
                @endif
            </div>
        @endif

        <div wire:loading.class="opacity-50" wire:target="setTab, browse, browseCountry, category, country, showAll, toggleTopic" class="transition-opacity">
            @if ($tab === 'topics')
                <div class="mt-6 grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
                    @forelse ($this->popularTopics as $item)
                        @php($following = in_array($item->id, $this->followedTopicIds))
                        <div class="card flex flex-col p-4" wire:key="topic-{{ $item->id }}">
                            <div class="flex items-start gap-3">
                                <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-sand text-xl">{{ $item->icon ?: '#' }}</span>
                                <div class="min-w-0 flex-1">
                                    <p class="truncate font-display font-semibold text-zinc-900">{{ $item->name }}</p>
                                    <p class="text-xs text-zinc-500">{{ $item->followers_count }} {{ Str::plural('follower', $item->followers_count) }} · {{ $item->influencers_count }} {{ Str::plural('creator', $item->influencers_count) }}</p>
                                </div>
                                <flux:button size="xs" :variant="$following ? 'outline' : 'primary'" wire:click="toggleTopic({{ $item->id }})">{{ $following ? 'Following' : 'Follow' }}</flux:button>
                            </div>
                            @if ($item->influencers->isNotEmpty())
                                <div class="mt-3 flex -space-x-2">
                                    @foreach ($item->influencers->take(5) as $creator)
                                        <a href="{{ route('influencers.show', $creator) }}" wire:navigate title="{{ $creator->name }}" class="rounded-full ring-2 ring-ivory" wire:key="topic-{{ $item->id }}-creator-{{ $creator->id }}">
                                            <flux:avatar circle size="sm" :src="image_url($creator->avatar, 64, 64)" :alt="$creator->name" />
                                        </a>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    @empty
                        <flux:text class="col-span-full">No topics yet. They appear as posts get tagged.</flux:text>
                    @endforelse
                </div>
            @else
                @foreach ($this->sections as $heading => $influencers)
                    <section class="mt-8" wire:key="section-{{ $tab }}-{{ $heading }}">
                        <div class="flex items-center justify-between">
                            <flux:heading size="lg" class="font-bold!">{{ $heading }}</flux:heading>
                            @if ($tab === 'trending' && $loop->first)
                                <button type="button" wire:click="$toggle('showAll')" class="text-sm font-medium text-accent hover:underline">
                                    {{ $showAll ? 'Show Less' : 'See All' }}
                                </button>
                            @endif
                        </div>

                        <div class="mt-4 grid grid-cols-2 gap-4 md:grid-cols-3 xl:grid-cols-4">
                            @forelse ($influencers as $influencer)
                                <x-influencer-card :influencer="$influencer" :followed="in_array($influencer->id, $this->followedIds)" wire:key="card-{{ $tab }}-{{ $heading }}-{{ $influencer->id }}" />
                            @empty
                                <flux:text class="col-span-full">
                                    @if ($tab === 'suggested')
                                        You already follow everyone we would suggest. 🎉
                                    @elseif ($heading === 'Rising This Week')
                                        No follower growth recorded this week yet.
                                    @else
                                        No creators here yet.
                                    @endif
                                </flux:text>
                            @endforelse
                        </div>
                    </section>
                @endforeach
            @endif
        </div>

        @if ($this->categories->isNotEmpty())
            <section class="mt-10">
                <flux:heading size="lg" class="font-bold!">Browse by Category</flux:heading>

                <div class="mt-4 grid grid-cols-3 gap-4 sm:grid-cols-6">
                    @foreach ($this->categories as $item)
                        <button type="button" wire:click="browse('{{ $item->slug }}')" class="group text-center" wire:key="cat-{{ $item->id }}">
                            <span class="mx-auto flex size-20 items-center justify-center rounded-2xl border border-zinc-200 text-4xl transition group-hover:-translate-y-0.5 group-hover:shadow-md {{ $this::CATEGORY_COLORS[$loop->index % count($this::CATEGORY_COLORS)] }}">
                                {{ $item->meta['emoji'] ?? '🏷️' }}
                            </span>
                            <span class="mt-2 block text-sm font-medium text-zinc-700">{{ $item->name }}</span>
                        </button>
                    @endforeach
                </div>
            </section>
        @endif

        @if ($this->countries->isNotEmpty())
            <section class="mt-10">
                <flux:heading size="lg" class="font-bold!">Browse by Country</flux:heading>

                <div class="mt-4 flex flex-wrap gap-2">
                    @foreach ($this->countries as $item)
                        <button type="button" wire:click="browseCountry('{{ $item->iso2 }}')" wire:key="country-{{ $item->id }}"
                            class="inline-flex items-center gap-1.5 rounded-full border border-zinc-200 bg-white px-3 py-1.5 text-sm font-medium text-zinc-700 hover:bg-zinc-50">
                            <flux:icon.globe-alt class="size-4 text-zinc-400" /> {{ $item->name }}
                            <span class="text-xs text-zinc-400">{{ $item->influencers_count }}</span>
                        </button>
                    @endforeach
                </div>
            </section>
        @endif
    @endif
</div>
