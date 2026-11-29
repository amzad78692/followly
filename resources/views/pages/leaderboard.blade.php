<?php

use App\Discovery\LeaderboardRanker;
use App\Discovery\Pulse;
use App\Enums\Platform;
use App\Models\Collection;
use App\Models\Country;
use App\Models\Influencer;
use App\Models\Taxonomy;
use App\Models\Topic;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

new #[Layout('components.layouts.dashboard')] #[Title('Creator Leaderboard')] class extends Component
{
    public const TABS = ['creators' => 'Top Creators', 'collections' => 'Top Collections', 'topics' => 'Top Topics'];

    /** Sort key => creator_ranks column. */
    public const SORTS = [
        'followers' => ['followers', 'Combined followers'],
        'engagement' => ['engagement_rate', 'Engagement rate'],
        'growth7' => ['growth_7d', 'Growth (7 days)'],
        'growth30' => ['growth_30d', 'Growth (30 days)'],
    ];

    public const LIMIT = 50;

    #[Url]
    public string $tab = 'creators';

    #[Url]
    public string $sort = 'followers';

    #[Url]
    public ?string $platform = null;

    /** Category slug. */
    #[Url]
    public ?string $category = null;

    /** Country ISO2 code, empty for worldwide. */
    #[Url]
    public ?string $country = null;

    #[Computed]
    public function categories()
    {
        return Taxonomy::where('type', 'category')->orderBy('sort_order')->orderBy('name')->get();
    }

    #[Computed]
    public function countryOptions()
    {
        return Country::whereHas('influencers')->orderBy('name')->get(['id', 'iso2', 'name']);
    }

    /**
     * Ranked creators from creator_ranks (written nightly by `influencers:rank --leaderboard`),
     * each with its `rank` row. Rows without a value for the sort (no follower count) are left out.
     */
    #[Computed]
    public function creators()
    {
        $column = (self::SORTS[$this->sort] ?? self::SORTS['followers'])[0];
        $categoryId = $this->category ? $this->categories->firstWhere('slug', $this->category)?->id : null;
        $countryId = $this->country ? $this->countryOptions->firstWhere('iso2', $this->country)?->id : null;

        $ranks = DB::table('creator_ranks')
            ->where('platform', Platform::tryFrom((string) $this->platform)?->value ?? LeaderboardRanker::ALL)
            ->when($categoryId, fn ($q, $id) => $q->where('category_id', $id))
            ->when($countryId, fn ($q, $id) => $q->where('country_id', $id))
            ->whereNotNull($column)
            ->orderByDesc($column)
            ->orderBy('influencer_id')
            ->limit(self::LIMIT)
            ->get();

        $influencers = Influencer::with(['country', 'category', 'media'])->whereIn('id', $ranks->pluck('influencer_id'))->get()->keyBy('id');

        return $ranks->filter(fn ($rank) => isset($influencers[$rank->influencer_id]))
            ->map(fn ($rank) => $influencers[$rank->influencer_id]->setAttribute('rank', $rank))
            ->values();
    }

    #[Computed]
    public function collections()
    {
        return Collection::where('is_public', true)
            ->with(['user', 'media'])
            ->withCount('influencers')
            ->orderByDesc('followers_count')
            ->orderByDesc('influencers_count')
            ->limit(self::LIMIT)
            ->get();
    }

    #[Computed]
    public function topics()
    {
        return Topic::withCount(['followers', 'posts', 'influencers'])
            ->orderByDesc('followers_count')
            ->orderByDesc('posts_count')
            ->orderBy('name')
            ->limit(self::LIMIT)
            ->get();
    }

    public function setTab(string $tab): void
    {
        $this->tab = array_key_exists($tab, self::TABS) ? $tab : 'creators';
    }
}; ?>

<div class="mx-auto max-w-5xl">
    <x-page-header icon="trophy" title="Creator Leaderboard" subtitle="The biggest and fastest-growing creators, collections and topics on Followly." />

    <div class="mt-5 flex flex-wrap gap-2">
        @foreach ($this::TABS as $key => $label)
            <button type="button" wire:click="setTab('{{ $key }}')" @class([
                'rounded-full border px-4 py-2.5 text-sm font-medium transition',
                'border-accent bg-accent text-white shadow-sm' => $tab === $key,
                'border-zinc-200 bg-white text-zinc-700 hover:bg-zinc-50' => $tab !== $key,
            ])>{{ $label }}</button>
        @endforeach
    </div>

    @if ($tab === 'creators')
        <div class="mt-4 flex flex-wrap items-center gap-2">
            <div class="w-44"><flux:select wire:model.live="sort" size="sm" aria-label="Sort">
                @foreach ($this::SORTS as $key => [, $label])
                    <flux:select.option :value="$key">{{ $label }}</flux:select.option>
                @endforeach
            </flux:select></div>
            <div class="w-40"><flux:select wire:model.live="country" size="sm" aria-label="Country">
                <flux:select.option value="">Worldwide</flux:select.option>
                @foreach ($this->countryOptions as $item)
                    <flux:select.option :value="$item->iso2">{{ Pulse::flag($item->iso2) }} {{ $item->name }}</flux:select.option>
                @endforeach
            </flux:select></div>
            <div class="w-40"><flux:select wire:model.live="category" size="sm" aria-label="Category">
                <flux:select.option value="">All categories</flux:select.option>
                @foreach ($this->categories as $item)
                    <flux:select.option :value="$item->slug">{{ $item->name }}</flux:select.option>
                @endforeach
            </flux:select></div>
            <div class="w-40"><flux:select wire:model.live="platform" size="sm" aria-label="Platform">
                <flux:select.option value="">All platforms</flux:select.option>
                @foreach (Platform::cases() as $item)
                    <flux:select.option :value="$item->value">{{ $item->label() }}</flux:select.option>
                @endforeach
            </flux:select></div>
        </div>
    @endif

    <div class="card mt-5 divide-y divide-zinc-100" wire:loading.class="opacity-50" wire:target="setTab, sort, country, category, platform">
        @if ($tab === 'creators')
            @forelse ($this->creators as $influencer)
                @php($rank = $influencer->rank)
                <a href="{{ route('influencers.show', $influencer) }}" wire:navigate class="flex items-center gap-3 px-4 py-3 hover:bg-zinc-50 sm:gap-4" wire:key="creator-{{ $influencer->id }}">
                    <span @class(['w-6 shrink-0 text-center sm:w-8 font-display text-lg font-bold', 'text-accent' => $loop->iteration <= 3, 'text-zinc-400' => $loop->iteration > 3])>{{ $loop->iteration }}</span>
                    <flux:avatar circle :src="image_url($influencer->avatar, 64, 64)" :alt="$influencer->name" />
                    <div class="min-w-0 flex-1">
                        <p class="truncate font-semibold text-zinc-900">{{ $influencer->name }}</p>
                        <p class="truncate text-xs text-zinc-500">
                            {{ $influencer->country ? Pulse::flag($influencer->country->iso2).' '.$influencer->country->name : 'Worldwide' }}
                            @if ($influencer->category) · {{ $influencer->category->name }} @endif
                        </p>
                    </div>
                    {{-- Phones show only the column the list is sorted by. --}}
                    <div @class(['w-20 shrink-0 text-right sm:block sm:w-24', 'hidden' => $sort !== 'followers'])>
                        <p class="text-sm font-semibold text-zinc-900">{{ $rank->followers === null ? '—' : Number::abbreviate($rank->followers, maxPrecision: 1) }}</p>
                        <p class="text-xs text-zinc-400">followers</p>
                    </div>
                    <div @class(['w-20 shrink-0 text-right sm:block sm:w-24', 'hidden' => $sort !== 'engagement'])>
                        <p class="text-sm font-semibold text-zinc-900">{{ $rank->engagement_rate === null ? '—' : number_format($rank->engagement_rate, 2).'%' }}</p>
                        <p class="text-xs text-zinc-400">engagement</p>
                    </div>
                    @php($growth = $sort === 'growth30' ? $rank->growth_30d : $rank->growth_7d)
                    <div @class(['w-16 shrink-0 text-right sm:block sm:w-20', 'hidden' => ! str_starts_with($sort, 'growth')])>
                        <p @class(['text-sm font-semibold', 'text-emerald-600' => $growth > 0, 'text-red-600' => $growth < 0, 'text-zinc-900' => ! $growth])>{{ $growth === null ? '—' : ($growth > 0 ? '+' : '').number_format($growth, 1).'%' }}</p>
                        <p class="text-xs text-zinc-400">{{ $sort === 'growth30' ? '30 days' : '7 days' }}</p>
                    </div>
                </a>
            @empty
                <flux:text class="p-4">No ranked creators match these filters yet. Ranks are rebuilt every night.</flux:text>
            @endforelse
        @elseif ($tab === 'collections')
            @forelse ($this->collections as $item)
                <a href="{{ $item->shareUrl() }}" class="flex items-center gap-4 px-4 py-3 hover:bg-zinc-50" wire:key="collection-{{ $item->id }}">
                    <span @class(['w-8 text-center font-display text-lg font-bold', 'text-accent' => $loop->iteration <= 3, 'text-zinc-400' => $loop->iteration > 3])>{{ $loop->iteration }}</span>
                    <span class="flex size-10 shrink-0 items-center justify-center overflow-hidden rounded-xl bg-sand">
                        @if ($item->coverUrl())
                            <img src="{{ $item->coverUrl() }}" alt="" class="size-full object-cover">
                        @else
                            <flux:icon.rectangle-stack class="size-5 text-accent" />
                        @endif
                    </span>
                    <div class="min-w-0 flex-1">
                        <p class="truncate font-semibold text-zinc-900">{{ $item->name }}</p>
                        <p class="truncate text-xs text-zinc-500">by {{ $item->user?->name }} · {{ $item->influencers_count }} {{ Str::plural('creator', $item->influencers_count) }}</p>
                    </div>
                    <p class="text-sm font-semibold text-zinc-900">{{ number_format($item->followers_count) }} <span class="text-xs font-normal text-zinc-400">{{ Str::plural('follower', $item->followers_count) }}</span></p>
                </a>
            @empty
                <flux:text class="p-4">No public collections yet.</flux:text>
            @endforelse
        @else
            @forelse ($this->topics as $item)
                <div class="flex items-center gap-4 px-4 py-3" wire:key="topic-{{ $item->id }}">
                    <span @class(['w-8 text-center font-display text-lg font-bold', 'text-accent' => $loop->iteration <= 3, 'text-zinc-400' => $loop->iteration > 3])>{{ $loop->iteration }}</span>
                    <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-sand text-xl">{{ $item->icon ?: '#' }}</span>
                    <div class="min-w-0 flex-1">
                        <p class="truncate font-semibold text-zinc-900">{{ $item->name }}</p>
                        <p class="text-xs text-zinc-500">{{ $item->posts_count }} {{ Str::plural('post', $item->posts_count) }} · {{ $item->influencers_count }} {{ Str::plural('creator', $item->influencers_count) }}</p>
                    </div>
                    <p class="text-sm font-semibold text-zinc-900">{{ number_format($item->followers_count) }} <span class="text-xs font-normal text-zinc-400">{{ Str::plural('follower', $item->followers_count) }}</span></p>
                </div>
            @empty
                <flux:text class="p-4">No topics yet. They appear as posts get tagged.</flux:text>
            @endforelse
        @endif
    </div>
</div>
