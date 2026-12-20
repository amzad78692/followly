<?php

use App\Analytics\CreatorComparison;
use App\Models\Influencer;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

new #[Layout('components.layouts.dashboard'), Title('Creator Compare')] class extends Component
{
    public const PERIODS = CreatorComparison::PERIODS;

    public const MAX = CreatorComparison::MAX;

    /** @var list<int> influencer ids, in the order they were added */
    #[Url]
    public array $creators = [];

    #[Url]
    public int $period = 30;

    public string $search = '';

    /** Set by wire:init so the page renders before the AI call. */
    public bool $loadTakeaway = false;

    public function mount(): void
    {
        $this->period = in_array($this->period, self::PERIODS, true) ? $this->period : 30;
        $this->creators = CreatorComparison::creators($this->creators);
    }

    public function updatedPeriod(): void
    {
        $this->period = in_array((int) $this->period, self::PERIODS, true) ? (int) $this->period : 30;
    }

    #[Computed]
    public function results()
    {
        if (strlen(trim($this->search)) < 2 || count($this->creators) >= self::MAX) {
            return collect();
        }

        return Influencer::search(trim($this->search))->whereNotIn('id', $this->creators)->orderByDesc('followers_count')->limit(6)->get();
    }

    public function add(int $id): void
    {
        if (count($this->creators) < self::MAX && ! in_array($id, $this->creators, true) && Influencer::whereKey($id)->exists()) {
            $this->creators[] = $id;
        }

        $this->search = '';
    }

    public function remove(int $id): void
    {
        $this->creators = array_values(array_diff($this->creators, [$id]));
    }

    /** One row of numbers per creator (see CreatorComparison::rows). */
    #[Computed]
    public function rows()
    {
        return app(CreatorComparison::class)->rows($this->creators, $this->period);
    }

    public function shareUrl(): string
    {
        return route('compare', ['creators' => $this->creators, 'period' => $this->period]);
    }

    /** The AI key takeaway, once wire:init has asked for it; null when AI is off or the call failed. */
    #[Computed]
    public function takeaway(): ?string
    {
        return $this->loadTakeaway ? app(CreatorComparison::class)->takeaway($this->creators, $this->period) : null;
    }
}; ?>

@php
    $na = '<span class="text-zinc-400">Not available</span>';
    $rows = $this->rows;
@endphp

<div class="mx-auto max-w-6xl">
    <x-page-header icon="scale" title="Creator Compare" subtitle="Put 2 to 5 creators side by side.">
        @if (count($creators) >= 2)
            <div x-data="{ copied: false }">
                <flux:button size="sm" icon="link" x-on:click="navigator.clipboard.writeText(@js($this->shareUrl())); copied = true; setTimeout(() => copied = false, 2000)">
                    <span x-show="! copied">Copy share link</span><span x-show="copied" x-cloak>Copied</span>
                </flux:button>
            </div>
        @endif
    </x-page-header>

    <div class="mt-6 flex flex-wrap items-start gap-3">
        <div class="relative w-full sm:w-72">
            <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" size="sm" placeholder="{{ count($creators) >= 5 ? 'Up to 5 creators' : 'Search creators to add' }}" :disabled="count($creators) >= 5" aria-label="Search creators" />
            @if ($this->results->isNotEmpty())
                <ul class="card absolute inset-x-0 top-full z-10 mt-1 divide-y divide-zinc-100 p-1">
                    @foreach ($this->results as $item)
                        <li wire:key="result-{{ $item->id }}">
                            <button type="button" wire:click="add({{ $item->id }})" class="flex w-full items-center gap-2 rounded-md px-2 py-1.5 text-start text-sm hover:bg-zinc-50">
                                <img src="{{ $item->avatar }}" alt="" class="size-6 rounded-full object-cover" />
                                <span class="min-w-0 flex-1 truncate">{{ $item->name }}</span>
                                <flux:icon.plus class="size-4 text-zinc-400" />
                            </button>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
        <div class="w-36"><flux:select wire:model.live="period" size="sm" aria-label="Period">
            @foreach ([7, 30, 90] as $days)
                <flux:select.option :value="$days">Last {{ $days }} days</flux:select.option>
            @endforeach
        </flux:select></div>
    </div>

    @if (count($creators) < 2)
        <div class="card mt-6 p-4 sm:p-5"><flux:text>Add {{ 2 - count($creators) }} more {{ Str::plural('creator', 2 - count($creators)) }} to compare.</flux:text></div>
    @endif

    @if ($rows->isNotEmpty())
        @if (count($creators) >= 2)
            <div wire:init="$set('loadTakeaway', true)">
                @if ($takeaway = $this->takeaway)
                    <p class="mt-6 rounded-lg bg-sand p-3 text-sm text-zinc-800"><strong>Key takeaway:</strong> {{ $takeaway }}</p>
                @endif
            </div>
        @endif

        <div class="card mt-6 overflow-x-auto">
            <table class="w-full min-w-[36rem] text-sm">
                <thead>
                    <tr class="border-b border-zinc-100">
                        <th class="p-3 text-start text-xs font-medium text-zinc-500" scope="col">Last {{ $period }} days</th>
                        @foreach ($rows as $row)
                            <th class="p-3 text-start" scope="col" wire:key="head-{{ $row['influencer']->id }}">
                                <div class="flex items-center gap-2">
                                    <img src="{{ $row['influencer']->avatar }}" alt="" class="size-8 rounded-full object-cover" />
                                    <a href="{{ route('influencers.show', $row['influencer']) }}" wire:navigate class="min-w-0 flex-1 truncate font-semibold text-zinc-900 hover:underline">{{ $row['influencer']->name }}</a>
                                    <flux:button size="xs" variant="ghost" icon="x-mark" wire:click="remove({{ $row['influencer']->id }})" aria-label="Remove {{ $row['influencer']->name }}" />
                                </div>
                            </th>
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-100">
                    <tr>
                        <th class="p-3 text-start font-medium text-zinc-600" scope="row">Total posts</th>
                        @foreach ($rows as $row)<td class="p-3 text-zinc-900">{{ Number::format($row['posts']) }}</td>@endforeach
                    </tr>
                    <tr>
                        <th class="p-3 text-start font-medium text-zinc-600" scope="row">Posting frequency</th>
                        @foreach ($rows as $row)<td class="p-3 text-zinc-900">{{ $row['per_week'] }} / week</td>@endforeach
                    </tr>
                    <tr>
                        <th class="p-3 text-start font-medium text-zinc-600" scope="row">Total views</th>
                        @foreach ($rows as $row)<td class="p-3 text-zinc-900">{!! $row['views'] === null ? $na : e(Number::abbreviate($row['views'], maxPrecision: 1)) !!}</td>@endforeach
                    </tr>
                    <tr>
                        <th class="p-3 text-start font-medium text-zinc-600" scope="row">Average engagement</th>
                        @foreach ($rows as $row)<td class="p-3 text-zinc-900">{!! $row['engagement'] === null ? $na : e(Number::abbreviate($row['engagement'], maxPrecision: 1)).' <span class="text-xs text-zinc-500">per post</span>' !!}</td>@endforeach
                    </tr>
                    <tr>
                        <th class="p-3 text-start font-medium text-zinc-600" scope="row">Top topics</th>
                        @foreach ($rows as $row)
                            <td class="p-3">
                                <div class="flex flex-wrap gap-1">
                                    @forelse ($row['topics'] as $topic)
                                        <flux:badge size="sm">{{ $topic }}</flux:badge>
                                    @empty
                                        {!! $na !!}
                                    @endforelse
                                </div>
                            </td>
                        @endforeach
                    </tr>
                    <tr>
                        <th class="p-3 text-start font-medium text-zinc-600" scope="row">Platforms</th>
                        @foreach ($rows as $row)
                            <td class="p-3">
                                <div class="flex flex-wrap gap-1">
                                    @foreach ($row['platforms'] as $platform)
                                        <x-platform-icon :platform="$platform" size="size-5" />
                                    @endforeach
                                </div>
                            </td>
                        @endforeach
                    </tr>
                </tbody>
            </table>
        </div>
    @endif
</div>
