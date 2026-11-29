<?php

use App\Models\Topic;
use App\Models\TopicSuggestion;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

new #[Layout('components.layouts.dashboard')] #[Title('Community')] class extends Component {
    #[Url]
    public string $q = '';

    /** "My Followed Topics" in manage mode: each chip gets an unfollow button. */
    public bool $managing = false;

    public string $suggestName = '';

    public string $suggestReason = '';

    public bool $suggested = false;

    #[Computed]
    public function topics()
    {
        // Post counts from the pivot alone, cached: counting through posts took ~3 s at 600k posts.
        $posts = Cache::remember('community:topic-posts', 600, fn () => DB::table('post_topic')
            ->groupBy('topic_id')->selectRaw('topic_id, count(*) as total')->pluck('total', 'topic_id'));

        return Topic::withCount(['followers', 'influencers'])
            ->when(trim($this->q) !== '', fn ($query) => $query->where('name', 'like', '%'.trim($this->q).'%'))
            ->get()
            ->each(fn (Topic $topic) => $topic->posts_count = (int) ($posts[$topic->id] ?? 0))
            ->sortBy([['is_featured', 'desc'], ['followers_count', 'desc'], ['posts_count', 'desc'], ['name', 'asc']])
            ->values();
    }

    #[Computed]
    public function followedTopics()
    {
        return auth()->user()->followedTopics()->withCount('followers')->orderBy('name')->get();
    }

    #[Computed]
    public function followedTopicIds(): array
    {
        return $this->followedTopics->pluck('id')->all();
    }

    public function toggleTopic(int $topicId): void
    {
        auth()->user()->followedTopics()->toggle([Topic::findOrFail($topicId)->id]);

        unset($this->followedTopics, $this->followedTopicIds, $this->topics);
    }

    public function suggest(): void
    {
        $data = $this->validate([
            'suggestName' => ['required', 'string', 'min:2', 'max:60'],
            'suggestReason' => ['nullable', 'string', 'max:500'],
        ]);

        TopicSuggestion::create([
            'user_id' => auth()->id(),
            'name' => trim($data['suggestName']),
            'reason' => $data['suggestReason'] ?: null,
        ]);

        $this->reset('suggestName', 'suggestReason');
        $this->modal('suggest-topic')->close();
        $this->suggested = true;
    }
}; ?>

<div class="mx-auto max-w-6xl">
    <x-page-header icon="user-group" title="Community" subtitle="Follow topics to see what creators are posting about them.">
        <flux:modal.trigger name="suggest-topic">
            <flux:button icon="light-bulb" size="sm">Suggest a topic</flux:button>
        </flux:modal.trigger>
    </x-page-header>

    @if ($suggested)
        <flux:callout icon="check-circle" color="emerald" class="mt-4" heading="Thanks! An admin will review your topic." />
    @endif

    <section class="card mt-5 p-4" aria-labelledby="my-topics-heading">
        <div class="flex items-center justify-between">
            <flux:heading id="my-topics-heading" size="sm">My Followed Topics</flux:heading>
            @if ($this->followedTopics->isNotEmpty())
                <flux:button size="xs" variant="ghost" wire:click="$toggle('managing')">{{ $managing ? 'Done' : 'Manage' }}</flux:button>
            @endif
        </div>
        <div class="mt-3 flex flex-wrap gap-2">
            @forelse ($this->followedTopics as $item)
                <span class="inline-flex items-center gap-1.5 rounded-full border border-zinc-200 bg-white py-1.5 ps-3 pe-2 text-sm font-medium text-zinc-700" wire:key="mine-{{ $item->id }}">
                    <a href="{{ route('community.show', $item) }}" wire:navigate class="hover:underline">{{ $item->icon }} {{ $item->name }}</a>
                    @if ($managing)
                        <button type="button" wire:click="toggleTopic({{ $item->id }})" aria-label="Unfollow {{ $item->name }}" class="rounded-full p-0.5 text-zinc-400 hover:bg-zinc-100 hover:text-zinc-700">
                            <flux:icon.x-mark variant="micro" class="size-3.5" />
                        </button>
                    @else
                        <span class="text-xs text-zinc-400">{{ $item->followers_count }}</span>
                    @endif
                </span>
            @empty
                <flux:text>You don't follow any topics yet. Pick some below.</flux:text>
            @endforelse
        </div>
    </section>

    <div class="mt-6">
        <flux:input wire:model.live.debounce.300ms="q" icon="magnifying-glass" placeholder="Search topics" aria-label="Search topics" clearable />
    </div>

    <div wire:loading.class="opacity-50" wire:target="q, toggleTopic" class="mt-4 grid grid-cols-1 gap-4 transition-opacity sm:grid-cols-2 xl:grid-cols-3">
        @forelse ($this->topics as $item)
            @php($following = in_array($item->id, $this->followedTopicIds))
            <div class="card flex items-start gap-3 p-4" wire:key="topic-{{ $item->id }}">
                <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-sand text-xl">{{ $item->icon ?: '#' }}</span>
                <a href="{{ route('community.show', $item) }}" wire:navigate class="min-w-0 flex-1">
                    <p class="truncate font-display font-semibold text-zinc-900 hover:underline">{{ $item->name }}</p>
                    <p class="text-xs text-zinc-500">
                        {{ number_format($item->followers_count) }} {{ Str::plural('follower', $item->followers_count) }}
                        · {{ number_format($item->posts_count) }} {{ Str::plural('post', $item->posts_count) }}
                        · {{ $item->influencers_count }} {{ Str::plural('creator', $item->influencers_count) }}
                    </p>
                </a>
                <flux:button size="xs" :variant="$following ? 'outline' : 'primary'" wire:click="toggleTopic({{ $item->id }})">{{ $following ? 'Following' : 'Follow' }}</flux:button>
            </div>
        @empty
            <flux:text class="col-span-full">
                {{ trim($q) !== '' ? "No topics match “{$q}”." : 'No topics yet. They appear as posts get tagged.' }}
            </flux:text>
        @endforelse
    </div>

    <flux:modal name="suggest-topic" class="md:w-md">
        <form wire:submit="suggest" class="space-y-4">
            <div>
                <flux:heading size="lg">Suggest a topic</flux:heading>
                <flux:text class="mt-1">Missing a topic? Tell us and an admin will review it.</flux:text>
            </div>
            <flux:input wire:model="suggestName" label="Topic name" placeholder="e.g. Home Workouts" required />
            <flux:textarea wire:model="suggestReason" label="Why? (optional)" rows="3" />
            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">Send suggestion</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
