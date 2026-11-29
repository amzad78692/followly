<?php

use App\Enums\Platform;
use App\Models\Collection;
use App\Models\InfluencerAccount;
use App\Models\Post;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

new #[Layout('components.layouts.dashboard'), Title('Activity Calendar')] class extends Component {
    /** month, week or day */
    #[Url]
    public string $view = 'month';

    /** The selected day (Y-m-d); its posts are listed under the grid. */
    #[Url]
    public string $date = '';

    #[Url]
    public ?int $creator = null;

    #[Url]
    public ?string $platform = null;

    #[Url]
    public ?int $collection = null;

    public function mount(): void
    {
        $this->view = in_array($this->view, ['month', 'week', 'day'], true) ? $this->view : 'month';
        $this->date = $this->day()->toDateString();
    }

    protected function day(): CarbonImmutable
    {
        try {
            return CarbonImmutable::createFromFormat('!Y-m-d', $this->date) ?: today()->toImmutable();
        } catch (Throwable) {
            return today()->toImmutable();
        }
    }

    #[Computed]
    public function selected(): CarbonImmutable
    {
        return $this->day();
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} first and last day shown */
    #[Computed]
    public function range(): array
    {
        $day = $this->day();

        return match ($this->view) {
            'day' => [$day, $day],
            'week' => [$day->startOfWeek(), $day->endOfWeek()->startOfDay()],
            default => [$day->startOfMonth()->startOfWeek(), $day->endOfMonth()->endOfWeek()->startOfDay()],
        };
    }

    /** Followed creators' posts with the filters applied. */
    protected function posts(): Builder
    {
        return Post::feedFor(auth()->user())
            ->when($this->creator, fn (Builder $q) => $q->where('influencer_id', $this->creator))
            ->when(Platform::tryFrom((string) $this->platform), fn (Builder $q, Platform $p) => $q->where('platform', $p))
            ->when($this->collectionModel, fn (Builder $q, Collection $c) => $q->whereIn('influencer_id', $c->influencers()->select('influencers.id')));
    }

    /** @return \Illuminate\Support\Collection<string, \Illuminate\Support\Collection<string, int>> post counts per platform, keyed by day */
    #[Computed]
    public function counts()
    {
        [$from, $to] = $this->range;

        return $this->posts()->reorder()
            ->whereBetween('published_at', [$from->startOfDay(), $to->endOfDay()])
            ->get(['platform', 'published_at'])
            ->groupBy(fn (Post $post) => $post->published_at->toDateString())
            ->map(fn ($posts) => $posts->countBy(fn (Post $post) => $post->platform->value));
    }

    #[Computed]
    public function dayPosts()
    {
        $day = $this->day();

        return $this->posts()->whereBetween('published_at', [$day->startOfDay(), $day->endOfDay()])->with('influencer')->get();
    }

    /**
     * Scheduled YouTube premieres and streams from the last sync, soonest first.
     * Only start times the API gave are stored, so nothing here is guessed.
     */
    #[Computed]
    public function upcoming()
    {
        if ($this->platform && $this->platform !== Platform::YouTube->value) {
            return collect();
        }

        return InfluencerAccount::query()
            ->whereNotNull('upcoming')
            ->whereIn('id', auth()->user()->follows()->join('follow_accounts', 'follow_accounts.follow_id', '=', 'follows.id')->select('follow_accounts.influencer_account_id'))
            ->when($this->creator, fn (Builder $q) => $q->where('influencer_id', $this->creator))
            ->when($this->collectionModel, fn (Builder $q, Collection $c) => $q->whereIn('influencer_id', $c->influencers()->select('influencers.id')))
            ->with('influencer')
            ->get()
            ->flatMap(fn (InfluencerAccount $account) => collect($account->upcoming)->map(fn (array $item) => [
                ...$item, 'starts_at' => CarbonImmutable::parse($item['starts_at']), 'influencer' => $account->influencer,
            ]))
            ->filter(fn (array $item) => $item['starts_at']->isFuture())
            ->sortBy('starts_at')
            ->values();
    }

    #[Computed]
    public function creators()
    {
        return auth()->user()->followedInfluencers()->orderBy('name')->get(['influencers.id', 'influencers.name']);
    }

    #[Computed]
    public function collections()
    {
        $user = auth()->user();

        return $user->collections()->orderBy('name')->get(['id', 'name'])
            ->merge($user->followedCollections()->orderBy('name')->get(['collections.id', 'collections.name']));
    }

    /** Only the user's own or followed collections can filter. */
    #[Computed]
    public function collectionModel(): ?Collection
    {
        return $this->collection ? $this->collections->firstWhere('id', $this->collection) : null;
    }

    public function selectDay(string $date): void
    {
        $this->date = $date;
        $this->date = $this->day()->toDateString();
    }

    /** Move one month, week or day back (-1) or forward (1). */
    public function move(int $step): void
    {
        $unit = ['month' => 'month', 'week' => 'week', 'day' => 'day'][$this->view] ?? 'month';
        $this->date = $this->day()->{$unit === 'month' ? 'startOfMonth' : 'startOfDay'}()->add($unit, $step > 0 ? 1 : -1)->toDateString();
    }

    public function today(): void
    {
        $this->date = today()->toDateString();
    }

    public function resetFilters(): void
    {
        $this->reset('creator', 'platform', 'collection');
    }
}; ?>

@php
    // Dot colours follow the Platform enum's badge colours.
    $dot = fn (string $platform) => match (Platform::from($platform)->getColor()) {
        'danger' => 'bg-red-500',
        'warning' => 'bg-amber-500',
        'info' => 'bg-sky-500',
        'success' => 'bg-green-500',
        'primary' => 'bg-purple-500',
        default => 'bg-zinc-500',
    };
    [$from, $to] = $this->range;
    $selected = $this->selected;
    $upcomingByDay = $this->upcoming->groupBy(fn ($item) => $item['starts_at']->toDateString());
    $heading = match ($view) {
        'day' => $selected->isoFormat('dddd, D MMMM YYYY'),
        'week' => $from->isoFormat('D MMM').' – '.$to->isoFormat('D MMM YYYY'),
        default => $selected->isoFormat('MMMM YYYY'),
    };
@endphp

<div class="mx-auto max-w-6xl">
    <x-page-header icon="calendar-days" title="Activity Calendar" subtitle="When the creators you follow post, day by day." />

    <div class="mt-6 flex flex-wrap items-center gap-2">
        <flux:button.group>
            @foreach (['month' => 'Month', 'week' => 'Week', 'day' => 'Day'] as $key => $label)
                <flux:button size="sm" wire:click="$set('view', '{{ $key }}')" :variant="$view === $key ? 'primary' : 'outline'">{{ $label }}</flux:button>
            @endforeach
        </flux:button.group>
        <div class="w-44"><flux:select wire:model.live="creator" size="sm" aria-label="Creator">
            <flux:select.option value="">All creators</flux:select.option>
            @foreach ($this->creators as $item)
                <flux:select.option :value="$item->id">{{ $item->name }}</flux:select.option>
            @endforeach
        </flux:select></div>
        <div class="w-40"><flux:select wire:model.live="platform" size="sm" aria-label="Platform">
            <flux:select.option value="">All platforms</flux:select.option>
            @foreach (Platform::cases() as $item)
                <flux:select.option :value="$item->value">{{ $item->label() }}</flux:select.option>
            @endforeach
        </flux:select></div>
        @if ($this->collections->isNotEmpty())
            <div class="w-44"><flux:select wire:model.live="collection" size="sm" aria-label="Collection">
                <flux:select.option value="">All collections</flux:select.option>
                @foreach ($this->collections as $item)
                    <flux:select.option :value="$item->id">{{ $item->name }}</flux:select.option>
                @endforeach
            </flux:select></div>
        @endif
        @if ($creator || $platform || $collection)
            <flux:button size="sm" variant="ghost" wire:click="resetFilters">Reset</flux:button>
        @endif
    </div>

    <div class="mt-4 grid gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
            <section class="card p-4 sm:p-5" aria-labelledby="calendar-title">
                <div class="flex items-center gap-2">
                    <h2 id="calendar-title" class="min-w-0 flex-1 font-display text-lg font-semibold text-zinc-900">{{ $heading }}</h2>
                    <flux:button size="sm" variant="ghost" icon="chevron-left" wire:click="move(-1)" aria-label="Previous" />
                    <flux:button size="sm" variant="ghost" wire:click="today">Today</flux:button>
                    <flux:button size="sm" variant="ghost" icon="chevron-right" wire:click="move(1)" aria-label="Next" />
                </div>

                @if ($view !== 'day')
                    <div class="mt-4 grid grid-cols-7 gap-1 text-center text-xs font-medium text-zinc-500">
                        @foreach (range(0, 6) as $i)
                            <div>{{ $from->addDays($i)->isoFormat('ddd') }}</div>
                        @endforeach
                    </div>
                    <div class="mt-1 grid grid-cols-7 gap-1">
                        @for ($day = $from; $day->lte($to); $day = $day->addDay())
                            @php
                                $key = $day->toDateString();
                                $platforms = $this->counts->get($key, collect());
                                $total = $platforms->sum();
                                $scheduled = $upcomingByDay->get($key, collect())->count();
                            @endphp
                            <button type="button" wire:click="selectDay('{{ $key }}')" wire:key="day-{{ $key }}"
                                @class([
                                    'flex flex-col items-start gap-1 rounded-lg border p-1.5 text-start transition',
                                    $view === 'week' ? 'min-h-28' : 'min-h-16 sm:min-h-20',
                                    'border-accent bg-sand' => $day->eq($selected),
                                    'border-zinc-100 hover:border-zinc-300' => ! $day->eq($selected),
                                    'opacity-40' => $view === 'month' && $day->month !== $selected->month,
                                ])
                                aria-label="{{ $day->isoFormat('D MMMM') }}: {{ $total }} {{ Str::plural('post', $total) }}"
                                aria-pressed="{{ $day->eq($selected) ? 'true' : 'false' }}">
                                <span @class(['text-xs font-semibold', 'text-accent' => $day->isToday(), 'text-zinc-700' => ! $day->isToday()])>{{ $day->day }}</span>
                                <span class="flex flex-wrap gap-0.5">
                                    @foreach ($platforms as $value => $count)
                                        <span class="size-2 rounded-full {{ $dot($value) }}" title="{{ $count }} on {{ Platform::from($value)->label() }}"></span>
                                    @endforeach
                                    @if ($scheduled)
                                        <span class="size-2 rounded-full border border-red-500" title="{{ $scheduled }} scheduled on YouTube"></span>
                                    @endif
                                </span>
                                @if ($total)
                                    <span class="mt-auto hidden text-[11px] text-zinc-500 sm:block">{{ $total }} {{ Str::plural('post', $total) }}</span>
                                @endif
                            </button>
                        @endfor
                    </div>
                    <div class="mt-3 flex flex-wrap gap-x-3 gap-y-1 text-xs text-zinc-500">
                        @foreach (Platform::cases() as $item)
                            <span class="inline-flex items-center gap-1"><span class="size-2 rounded-full {{ $dot($item->value) }}"></span>{{ $item->label() }}</span>
                        @endforeach
                        <span class="inline-flex items-center gap-1"><span class="size-2 rounded-full border border-red-500"></span>Scheduled</span>
                    </div>
                @endif
            </section>

            <section aria-labelledby="day-title">
                <h2 id="day-title" class="font-display text-lg font-semibold text-zinc-900">{{ $selected->isToday() ? 'Today' : $selected->isoFormat('dddd, D MMMM') }}</h2>
                <div class="mt-3 space-y-4">
                    @forelse ($this->dayPosts as $post)
                        <x-post-card :post="$post" wire:key="calendar-post-{{ $post->id }}" />
                    @empty
                        <div class="card p-4"><flux:text>No posts from the creators you follow on this day.</flux:text></div>
                    @endforelse
                </div>
            </section>
        </div>

        <section class="card h-fit p-4 sm:p-5" aria-labelledby="upcoming-title">
            <h2 id="upcoming-title" class="font-display text-lg font-semibold text-zinc-900">Upcoming</h2>
            <p class="mt-0.5 text-xs text-zinc-500">Scheduled YouTube premieres and live streams.</p>
            <ul class="mt-3 space-y-3">
                @forelse ($this->upcoming as $item)
                    <li class="flex items-start gap-3" wire:key="upcoming-{{ $item['external_id'] }}">
                        <x-platform-icon platform="youtube" size="size-4" class="mt-0.5" />
                        <div class="min-w-0 flex-1 text-sm">
                            <a href="{{ $item['permalink'] }}" target="_blank" rel="noopener" class="font-medium text-zinc-900 hover:underline">{{ $item['title'] }}</a>
                            <p class="text-xs text-zinc-500">{{ $item['influencer']?->name }} · {{ $item['starts_at']->isoFormat('ddd D MMM, HH:mm') }}</p>
                        </div>
                    </li>
                @empty
                    <li><flux:text>Nothing scheduled. Premieres and live streams show here when YouTube gives a start time.</flux:text></li>
                @endforelse
            </ul>
        </section>
    </div>
</div>
