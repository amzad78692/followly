<?php

use App\Enums\Platform;
use App\Models\SmartFeed;
use App\Models\Topic;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

new #[Layout('components.layouts.dashboard'), Title('Smart Feeds')] class extends Component {
    #[Url]
    public string $tab = 'mine';

    public bool $showForm = false;

    public ?int $editingId = null;

    public string $name = '';

    public string $description = '';

    public array $creators = [];

    public array $topics = [];

    public array $platforms = [];

    /** Comma-separated in the form, stored as a list. */
    public string $keywords = '';

    public bool $isPublic = true;

    #[Computed]
    public function mine()
    {
        return auth()->user()->smartFeeds()->latest()->get();
    }

    #[Computed]
    public function popular()
    {
        // shortcut: top 24 only, add pagination when there are many public feeds.
        return SmartFeed::where('is_public', true)->with('user:id,name,username')
            ->orderByRaw('featured_at is null')->orderByDesc('featured_at')
            ->orderByDesc('followers_count')->latest()->limit(24)->get();
    }

    #[Computed]
    public function followedIds(): array
    {
        return auth()->user()->followedSmartFeeds()->pluck('smart_feeds.id')->all();
    }

    /** Creators the rules can pick from: the ones the user follows. */
    #[Computed]
    public function creatorOptions()
    {
        return auth()->user()->followedInfluencers()->orderBy('name')->get(['influencers.id', 'influencers.name']);
    }

    #[Computed]
    public function topicOptions()
    {
        return Topic::where('is_featured', true)
            ->orWhereIn('id', auth()->user()->followedTopics()->select('topics.id'))
            ->orderBy('name')->get(['id', 'name']);
    }

    public function create(): void
    {
        $this->resetForm();
        $this->showForm = true;
    }

    public function edit(int $id): void
    {
        $feed = $this->owned($id);
        $this->resetForm();
        $this->editingId = $feed->id;
        $this->name = $feed->name;
        $this->description = (string) $feed->description;
        $this->creators = array_map('strval', $feed->rule('creators'));
        $this->topics = array_map('strval', $feed->rule('topics'));
        $this->platforms = $feed->rule('platforms');
        $this->keywords = implode(', ', $feed->rule('keywords'));
        $this->isPublic = $feed->is_public;
        $this->showForm = true;
    }

    public function save(): void
    {
        $data = $this->validate([
            'name' => 'required|string|max:60',
            'description' => 'nullable|string|max:500',
            'creators' => 'array',
            'creators.*' => 'integer|exists:influencers,id',
            'topics' => 'array',
            'topics.*' => 'integer|exists:topics,id',
            'platforms' => 'array',
            'platforms.*' => [Rule::enum(Platform::class)],
            'keywords' => 'nullable|string|max:300',
            'isPublic' => 'boolean',
        ]);

        $keywords = collect(explode(',', $data['keywords'] ?? ''))->map(fn ($k) => trim($k))->filter()->unique()->take(10)->values()->all();

        if (! $data['creators'] && ! $data['topics'] && ! $data['platforms'] && ! $keywords) {
            $this->addError('creators', 'Add at least one rule: a creator, topic, platform or keyword.');

            return;
        }

        $fields = [
            'name' => $data['name'],
            'description' => $data['description'] ?: null,
            'is_public' => $data['isPublic'],
            'rules' => [
                'creators' => array_map('intval', $data['creators']),
                'topics' => array_map('intval', $data['topics']),
                'platforms' => array_values($data['platforms']),
                'keywords' => $keywords,
            ],
        ];

        $this->editingId
            ? $this->owned($this->editingId)->update($fields)
            : auth()->user()->smartFeeds()->create($fields);

        $this->resetForm();
        $this->showForm = false;
        unset($this->mine, $this->popular);
    }

    public function togglePublic(int $id): void
    {
        $feed = $this->owned($id);
        $feed->update(['is_public' => ! $feed->is_public]);
        unset($this->mine, $this->popular);
    }

    public function delete(int $id): void
    {
        $feed = SmartFeed::findOrFail($id);
        $this->authorize('delete', $feed);
        $feed->delete();
        unset($this->mine, $this->popular);
    }

    public function toggleFollow(int $id): void
    {
        $feed = SmartFeed::where('is_public', true)->findOrFail($id);
        auth()->user()->followedSmartFeeds()->toggle($feed->id);
        $feed->refreshFollowersCount();
        unset($this->followedIds, $this->popular);
    }

    protected function resetForm(): void
    {
        $this->reset('editingId', 'name', 'description', 'creators', 'topics', 'platforms', 'keywords', 'isPublic');
        $this->resetValidation();
    }

    protected function owned(int $id): SmartFeed
    {
        $feed = SmartFeed::findOrFail($id);
        $this->authorize('update', $feed);

        return $feed;
    }
}; ?>

@php
    $tabs = ['mine' => 'My Feeds', 'popular' => 'Popular Feeds'];
@endphp

<div class="mx-auto max-w-6xl">
    <x-page-header icon="rss" title="Smart Feeds" subtitle="Build a feed from creators, topics, platforms and keywords, then share it.">
        <flux:button variant="primary" icon="plus" wire:click="create">Create Feed</flux:button>
    </x-page-header>

    <nav class="mt-6 flex gap-1 overflow-x-auto [scrollbar-width:none] border-b border-zinc-200" aria-label="Feed lists">
        @foreach ($tabs as $key => $label)
            <button type="button" wire:click="$set('tab', '{{ $key }}')" aria-current="{{ $tab === $key ? 'page' : 'false' }}"
                @class(['shrink-0 border-b-2 px-3 py-2 text-sm font-medium', 'border-accent text-accent' => $tab === $key, 'border-transparent text-zinc-500 hover:text-zinc-800' => $tab !== $key])>
                {{ $label }}
            </button>
        @endforeach
    </nav>

    <div class="mt-6 grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
        @forelse ($tab === 'mine' ? $this->mine : $this->popular as $feed)
            @php
                $link = $feed->shareUrl();
                $text = rawurlencode($feed->name.' on '.config('app.name'));
            @endphp
            <article class="card flex flex-col p-4 sm:p-5" wire:key="feed-{{ $tab }}-{{ $feed->id }}">
                <div class="flex flex-wrap items-center gap-2">
                    <h3 class="font-display text-lg font-bold text-zinc-900">{{ $feed->name }}</h3>
                    @if ($feed->is_public)
                        <span class="rounded-full bg-accent/10 px-2 py-0.5 text-xs font-medium text-accent">🌐 Public</span>
                    @else
                        <span class="rounded-full bg-zinc-100 px-2 py-0.5 text-xs font-medium text-zinc-500">Private</span>
                    @endif
                </div>
                @if ($tab === 'popular')
                    <p class="mt-0.5 text-xs text-zinc-500">by {{ $feed->user->name }}</p>
                @endif
                @if ($feed->description)
                    <p class="mt-1 line-clamp-2 text-sm text-zinc-600">{{ $feed->description }}</p>
                @endif
                <p class="mt-2 text-xs text-zinc-500">{{ trans_choice(':count follower|:count followers', $feed->followers_count) }}</p>

                <div class="mt-4 flex flex-wrap items-center gap-2">
                    @if ($feed->is_public || $feed->user_id === auth()->id())
                        <flux:button size="sm" icon="eye" :href="$link" wire:navigate>Open</flux:button>
                    @endif
                    @if ($feed->user_id === auth()->id())
                        <flux:button size="sm" icon="pencil" wire:click="edit({{ $feed->id }})">Edit</flux:button>
                        <flux:dropdown align="end">
                            <flux:button size="sm" variant="ghost" icon="ellipsis-horizontal" aria-label="More for {{ $feed->name }}" />
                            <flux:menu>
                                <flux:menu.item :icon="$feed->is_public ? 'eye-slash' : 'globe-alt'" wire:click="togglePublic({{ $feed->id }})">{{ $feed->is_public ? 'Unpublish' : 'Publish' }}</flux:menu.item>
                                <flux:menu.item icon="trash" variant="danger" wire:click="delete({{ $feed->id }})" wire:confirm="Delete this feed?">Delete</flux:menu.item>
                            </flux:menu>
                        </flux:dropdown>
                    @else
                        <flux:button size="sm" :variant="in_array($feed->id, $this->followedIds) ? 'filled' : 'primary'" wire:click="toggleFollow({{ $feed->id }})">
                            {{ in_array($feed->id, $this->followedIds) ? 'Following' : 'Follow' }}
                        </flux:button>
                    @endif
                </div>

                @if ($feed->is_public)
                    <div class="mt-4 flex items-center gap-2 border-t border-zinc-200 pt-3" x-data>
                        <flux:button size="xs" variant="ghost" icon="link" x-on:click="navigator.clipboard.writeText(@js($link)); $el.querySelector('span').textContent = 'Copied'"><span>Copy link</span></flux:button>
                        <a href="https://wa.me/?text={{ $text }}%20{{ rawurlencode($link) }}" target="_blank" rel="noopener" class="text-xs font-medium text-[#128c7e] hover:underline">WhatsApp</a>
                        <a href="https://twitter.com/intent/tweet?url={{ rawurlencode($link) }}&text={{ $text }}" target="_blank" rel="noopener" class="text-xs font-medium text-zinc-900 hover:underline">Share on X</a>
                    </div>
                @endif
            </article>
        @empty
            <div class="col-span-full rounded-2xl border border-dashed border-zinc-300 bg-white px-6 py-12 text-center">
                <flux:text>{{ $tab === 'mine' ? 'No feeds yet. Create one from the creators and topics you care about.' : 'No public feeds yet.' }}</flux:text>
            </div>
        @endforelse
    </div>

    <flux:modal wire:model.self="showForm" class="w-full max-w-lg">
        {{-- Only rendered while open: the creator and topic pickers are dozens of checkboxes. --}}
        @if ($showForm)
        <form wire:submit="save" class="space-y-4">
            <flux:heading size="lg">{{ $editingId ? 'Edit feed' : 'Create feed' }}</flux:heading>
            <flux:input wire:model="name" label="Name" maxlength="60" required />
            <flux:textarea wire:model="description" label="Description" rows="2" maxlength="500" />

            <flux:checkbox.group wire:model="creators" label="Creators" description="From the creators you follow.">
                <div class="grid max-h-40 grid-cols-2 gap-1 overflow-y-auto">
                    @forelse ($this->creatorOptions as $creator)
                        <flux:checkbox :value="(string) $creator->id" :label="$creator->name" wire:key="opt-creator-{{ $creator->id }}" />
                    @empty
                        <flux:text class="col-span-full text-xs">Follow creators to pick them here.</flux:text>
                    @endforelse
                </div>
            </flux:checkbox.group>

            @if ($this->topicOptions->isNotEmpty())
                <flux:checkbox.group wire:model="topics" label="Topics">
                    <div class="grid max-h-32 grid-cols-2 gap-1 overflow-y-auto">
                        @foreach ($this->topicOptions as $topic)
                            <flux:checkbox :value="(string) $topic->id" :label="$topic->name" wire:key="opt-topic-{{ $topic->id }}" />
                        @endforeach
                    </div>
                </flux:checkbox.group>
            @endif

            <flux:checkbox.group wire:model="platforms" label="Platforms" description="None checked means every platform.">
                <div class="grid grid-cols-3 gap-1">
                    @foreach (Platform::cases() as $platform)
                        <flux:checkbox :value="$platform->value" :label="$platform->label()" />
                    @endforeach
                </div>
            </flux:checkbox.group>

            <flux:input wire:model="keywords" label="Keywords" description="Comma-separated. A post needs one of them." maxlength="300" />
            <flux:switch wire:model="isPublic" label="Public" description="Anyone with the link can view it, and it can show in Popular Feeds." />

            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">Cancel</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary">Save</flux:button>
            </div>
        </form>
        @endif
    </flux:modal>
</div>
