<?php

use App\Discovery\Pulse;
use App\Enums\Platform;
use App\Models\Country;
use App\Models\Influencer;
use App\Models\Taxonomy;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

new #[Layout('components.layouts.dashboard')] #[Title('Followly Pulse')] class extends Component
{
    #[Url]
    public ?string $platform = null;

    /** Category slug. */
    #[Url]
    public ?string $category = null;

    /** Country ISO2 code. */
    #[Url]
    public ?string $country = null;

    #[Url]
    public ?string $language = null;

    #[Url]
    public string $range = '24h';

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

    #[Computed]
    public function languages()
    {
        return Influencer::whereNotNull('language')->distinct()->orderBy('language')->pluck('language');
    }

    #[Computed]
    public function pulse(): Pulse
    {
        return new Pulse(
            platform: Platform::tryFrom((string) $this->platform),
            categoryId: $this->category ? $this->categories->firstWhere('slug', $this->category)?->id : null,
            countryId: $this->country ? $this->countryOptions->firstWhere('iso2', $this->country)?->id : null,
            language: $this->language ?: null,
            range: $this->range,
        );
    }

    public function resetFilters(): void
    {
        $this->reset('platform', 'category', 'country', 'language', 'range');
    }
}; ?>

@php($pulse = $this->pulse)
@php($stats = $pulse->stats())

<div class="mx-auto max-w-6xl">
    <x-page-header icon="bolt" title="Followly Pulse" subtitle="What creators are posting right now, and what is taking off." />

    <div class="mt-5 flex flex-wrap items-center gap-2">
        <div class="w-40"><flux:select wire:model.live="range" size="sm" aria-label="Time range">
            @foreach (Pulse::RANGES as $key => $label)
                <flux:select.option :value="$key">{{ $label }}</flux:select.option>
            @endforeach
        </flux:select></div>
        <div class="w-40"><flux:select wire:model.live="platform" size="sm" aria-label="Platform">
            <flux:select.option value="">All platforms</flux:select.option>
            @foreach (Platform::cases() as $item)
                <flux:select.option :value="$item->value">{{ $item->label() }}</flux:select.option>
            @endforeach
        </flux:select></div>
        <div class="w-40"><flux:select wire:model.live="category" size="sm" aria-label="Category">
            <flux:select.option value="">All categories</flux:select.option>
            @foreach ($this->categories as $item)
                <flux:select.option :value="$item->slug">{{ $item->name }}</flux:select.option>
            @endforeach
        </flux:select></div>
        <div class="w-40"><flux:select wire:model.live="country" size="sm" aria-label="Country">
            <flux:select.option value="">Worldwide</flux:select.option>
            @foreach ($this->countryOptions as $item)
                <flux:select.option :value="$item->iso2">{{ Pulse::flag($item->iso2) }} {{ $item->name }}</flux:select.option>
            @endforeach
        </flux:select></div>
        @if ($this->languages->isNotEmpty())
            <div class="w-36"><flux:select wire:model.live="language" size="sm" aria-label="Language">
                <flux:select.option value="">All languages</flux:select.option>
                @foreach ($this->languages as $item)
                    <flux:select.option :value="$item">{{ $item }}</flux:select.option>
                @endforeach
            </flux:select></div>
        @endif
        @if ($platform || $category || $country || $language || $range !== '24h')
            <flux:button size="sm" variant="ghost" wire:click="resetFilters">Reset</flux:button>
        @endif
    </div>

    <div wire:loading.class="opacity-50" wire:target="range, platform, category, country, language, resetFilters" class="transition-opacity">
        <div class="mt-6 grid grid-cols-2 gap-4 lg:grid-cols-4">
            @foreach ([
                ['New posts', number_format($stats['posts']), $stats['change']],
                ['Active creators', number_format($stats['creators']), $stats['creators_change']],
                ['Previous period', number_format($stats['previous_posts']).' posts', null],
                ['Countries', number_format($stats['countries']), null],
            ] as [$label, $value, $change])
                <div class="card p-4">
                    <p class="text-xs font-medium uppercase tracking-wide text-zinc-500">{{ $label }}</p>
                    <p class="mt-1 font-display text-2xl font-bold text-zinc-900">{{ $value }}</p>
                    @if ($change !== null)
                        <p @class(['mt-0.5 text-xs font-medium', 'text-emerald-600' => $change >= 0, 'text-red-600' => $change < 0])>
                            {{ $change >= 0 ? '▲' : '▼' }} {{ abs($change) }}% vs. previous period
                        </p>
                    @endif
                </div>
            @endforeach
        </div>

        <div class="mt-8 grid gap-6 lg:grid-cols-3">
            <section class="lg:col-span-2">
                <flux:heading size="lg" class="font-bold!">Trending Topics</flux:heading>
                <div class="card mt-3 divide-y divide-zinc-100">
                    @forelse ($pulse->topics() as $row)
                        <div class="flex items-center gap-3 px-4 py-3" wire:key="topic-{{ $row['topic']->id }}">
                            <span class="w-5 text-sm font-semibold text-zinc-400">{{ $loop->iteration }}</span>
                            <span class="flex size-8 shrink-0 items-center justify-center rounded-lg bg-sand">{{ $row['topic']->icon ?: '#' }}</span>
                            <div class="min-w-0 flex-1">
                                <p class="truncate font-medium text-zinc-900">{{ $row['topic']->name }}</p>
                                <p class="text-xs text-zinc-500">{{ $row['posts'] }} {{ Str::plural('post', $row['posts']) }}</p>
                            </div>
                            <svg viewBox="0 0 80 24" class="h-6 w-20 text-accent" aria-hidden="true">
                                <polyline points="{{ Pulse::sparkline($row['spark']) }}" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" />
                            </svg>
                            <span @class(['w-16 text-right text-sm font-semibold', 'text-emerald-600' => ($row['change'] ?? 1) >= 0, 'text-red-600' => ($row['change'] ?? 1) < 0])>
                                {{ $row['change'] === null ? 'New' : ($row['change'] >= 0 ? '+' : '').$row['change'].'%' }}
                            </span>
                        </div>
                    @empty
                        <flux:text class="p-4">No tagged posts in this period yet.</flux:text>
                    @endforelse
                </div>
            </section>

            <section>
                <div class="flex items-center gap-2">
                    <flux:heading size="lg" class="font-bold!">Real-Time Activity</flux:heading>
                    <span class="relative flex size-2"><span class="absolute inline-flex size-full animate-ping rounded-full bg-emerald-400 opacity-75"></span><span class="relative inline-flex size-2 rounded-full bg-emerald-500"></span></span>
                </div>
                <div class="card mt-3 divide-y divide-zinc-100" wire:poll.20s>
                    @forelse ($pulse->activity() as $post)
                        <a href="{{ $post->permalink ?: route('influencers.show', $post->influencer) }}" @if ($post->permalink) target="_blank" rel="noopener" @endif class="flex items-center gap-3 px-4 py-2.5 hover:bg-zinc-50" wire:key="activity-{{ $post->id }}">
                            <flux:avatar circle size="xs" :src="image_url($post->influencer->avatar, 48, 48)" :alt="$post->influencer->name" />
                            <p class="min-w-0 flex-1 text-sm text-zinc-700">
                                <span class="font-semibold text-zinc-900">{{ '@'.ltrim($post->account?->handle ?? $post->influencer->name, '@') }}</span>
                                {{ Pulse::action($post) }}
                                <span class="block text-xs text-zinc-400">{{ $post->created_at->diffForHumans() }}</span>
                            </p>
                        </a>
                    @empty
                        <flux:text class="p-4">Nothing synced yet.</flux:text>
                    @endforelse
                </div>
            </section>
        </div>

        <section class="mt-8">
            <flux:heading size="lg" class="font-bold!">Popular Posts</flux:heading>
            <flux:text class="text-sm">Last 24 hours, compared with each creator’s usual likes and comments.</flux:text>
            <div class="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
                @forelse ($pulse->popularPosts() as $post)
                    <a href="{{ $post->permalink ?: route('influencers.show', $post->influencer) }}" @if ($post->permalink) target="_blank" rel="noopener" @endif class="card flex flex-col overflow-hidden hover:shadow-md" wire:key="popular-{{ $post->id }}">
                        @if ($post->images)
                            <img src="{{ image_url($post->images[0], 480, 270) }}" alt="" class="aspect-video w-full object-cover" loading="lazy">
                        @endif
                        <div class="flex flex-1 flex-col p-4">
                            <div class="flex items-center gap-2 text-xs text-zinc-500">
                                <flux:avatar circle size="xs" :src="image_url($post->influencer->avatar, 48, 48)" :alt="$post->influencer->name" />
                                <span class="truncate font-medium text-zinc-700">{{ $post->influencer->name }}</span>
                                <span>· {{ $post->platform->label() }}</span>
                            </div>
                            <p class="mt-2 line-clamp-2 text-sm font-medium text-zinc-900">{{ $post->title ?: Str::limit($post->body, 120) }}</p>
                            <div class="mt-auto flex items-center justify-between pt-3 text-xs">
                                <span class="text-zinc-500">{{ Number::abbreviate(($post->metrics['likes'] ?? 0) + ($post->metrics['comments'] ?? 0), maxPrecision: 1) }} likes + comments</span>
                                <flux:badge size="sm" color="emerald">{{ number_format($post->lift, 1) }}× usual</flux:badge>
                            </div>
                        </div>
                    </a>
                @empty
                    <flux:text class="col-span-full">No engagement data from the last 24 hours yet.</flux:text>
                @endforelse
            </div>
        </section>

        <div class="mt-8 grid gap-6 lg:grid-cols-3">
            <section class="lg:col-span-2">
                <flux:heading size="lg" class="font-bold!">Rising Creators</flux:heading>
                <div class="mt-3 grid grid-cols-2 gap-4 md:grid-cols-3">
                    @forelse ($pulse->rising() as $influencer)
                        <a href="{{ route('influencers.show', $influencer) }}" wire:navigate class="card flex items-center gap-3 p-3 hover:shadow-md" wire:key="rising-{{ $influencer->id }}">
                            <flux:avatar circle :src="image_url($influencer->avatar, 64, 64)" :alt="$influencer->name" />
                            <div class="min-w-0">
                                <p class="truncate text-sm font-semibold text-zinc-900">{{ $influencer->name }}</p>
                                <p class="text-xs font-medium text-emerald-600">▲ {{ $influencer->growth }}% in 7 days</p>
                            </div>
                        </a>
                    @empty
                        <flux:text class="col-span-full">No follower growth recorded this week yet.</flux:text>
                    @endforelse
                </div>
            </section>

            <section>
                <flux:heading size="lg" class="font-bold!">Global Trend Map</flux:heading>
                <div class="card mt-3 divide-y divide-zinc-100">
                    @php($countries = $pulse->countries())
                    @forelse ($countries as $row)
                        <button type="button" wire:click="$set('country', '{{ $row['country']->iso2 }}')" class="flex w-full items-center gap-3 px-4 py-2.5 text-left hover:bg-zinc-50" wire:key="country-{{ $row['country']->id }}">
                            <span class="text-xl" aria-hidden="true">{{ Pulse::flag($row['country']->iso2) }}</span>
                            <div class="min-w-0 flex-1">
                                <p class="truncate text-sm font-medium text-zinc-900">{{ $row['country']->name }}</p>
                                <div class="mt-1 h-1.5 rounded-full bg-zinc-100">
                                    <div class="h-1.5 rounded-full bg-accent" style="width: {{ round($row['posts'] / max(1, $countries->max('posts')) * 100) }}%"></div>
                                </div>
                            </div>
                            <span class="text-xs text-zinc-500">{{ $row['posts'] }} {{ Str::plural('post', $row['posts']) }}</span>
                        </button>
                    @empty
                        <flux:text class="p-4">No posts from creators with a country yet.</flux:text>
                    @endforelse
                </div>
            </section>
        </div>
    </div>
</div>
