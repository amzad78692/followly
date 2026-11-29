<?php

use App\Models\SmartFeed;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Volt\Component;

/**
 * A Smart Feed's link at /f/{token}. Guests can view public feeds; a private feed is 404 for all
 * but its owner.
 */
new class extends Component {
    public const PER_PAGE = 20;

    public SmartFeed $feed;

    public int $limit = self::PER_PAGE;

    public function mount(string $token): void
    {
        $this->feed = SmartFeed::where('share_token', $token)->with('user')->firstOrFail();

        abort_unless($this->feed->is_public || auth()->id() === $this->feed->user_id, 404);
    }

    #[Computed]
    public function batch()
    {
        return $this->feed->posts()->with('influencer.media')->limit($this->limit + 1)->get();
    }

    #[Computed]
    public function isFollowing(): bool
    {
        return (bool) auth()->user()?->followedSmartFeeds()->whereKey($this->feed->id)->exists();
    }

    public function loadMore(): void
    {
        $this->limit += self::PER_PAGE;
        unset($this->batch);
    }

    public function toggleFollow(): void
    {
        $user = auth()->user();

        if (! $user) {
            session()->put('url.intended', $this->feed->shareUrl());
            $this->redirectRoute('register', navigate: true);

            return;
        }

        if ($this->feed->user_id === $user->id || ! $this->feed->is_public) {
            return;
        }

        $user->followedSmartFeeds()->toggle($this->feed->id);
        $this->feed->refreshFollowersCount();
        unset($this->isFollowing);
    }

    public function rendering($view): void
    {
        $first = $this->batch->first()?->influencer;

        $view->layout(auth()->check() ? 'components.layouts.dashboard' : 'components.layouts.public')
            ->title($this->feed->name)
            ->layoutData([
                'description' => Str::limit(Str::squish((string) $this->feed->description), 160) ?: "A Smart Feed by {$this->feed->user->name} on ".config('app.name').'.',
                // WhatsApp and X previews: the newest post's creator, else the feed owner.
                'image' => $first ? url(image_url($first->avatar, 400, 400)) : $this->feed->user->image_url,
                'canonical' => $this->feed->shareUrl(),
            ]);
    }
}; ?>

@php
    $feed = $this->feed;
    $link = $feed->shareUrl();
    $text = rawurlencode($feed->name.' on '.config('app.name'));
@endphp

<div class="mx-auto max-w-3xl">
    <x-page-header icon="rss" :title="$feed->name" :subtitle="$feed->description ?: 'A Smart Feed on '.config('app.name').'.'">
        @if ($feed->user_id !== auth()->id())
            <flux:button :variant="$this->isFollowing ? 'filled' : 'primary'" wire:click="toggleFollow">{{ $this->isFollowing ? 'Following' : 'Follow feed' }}</flux:button>
        @else
            <flux:button icon="pencil" :href="route('feeds.index')" wire:navigate>Manage</flux:button>
        @endif
    </x-page-header>

    <div class="mt-3 flex flex-wrap items-center gap-3 text-sm text-zinc-500" x-data>
        @if ($feed->user->is_public)
            <a href="{{ $feed->user->profileUrl() }}" wire:navigate class="hover:underline">by {{ $feed->user->name }}</a>
        @else
            <span>by {{ $feed->user->name }}</span>
        @endif
        <span>· {{ trans_choice(':count follower|:count followers', $feed->followers_count) }}</span>
        @if ($feed->is_public)
            <flux:button size="xs" variant="ghost" icon="link" x-on:click="navigator.clipboard.writeText(@js($link)); $el.querySelector('span').textContent = 'Copied'"><span>Copy link</span></flux:button>
            <a href="https://wa.me/?text={{ $text }}%20{{ rawurlencode($link) }}" target="_blank" rel="noopener" class="text-xs font-medium text-[#128c7e] hover:underline">WhatsApp</a>
            <a href="https://twitter.com/intent/tweet?url={{ rawurlencode($link) }}&text={{ $text }}" target="_blank" rel="noopener" class="text-xs font-medium text-zinc-900 hover:underline">Share on X</a>
        @else
            <flux:badge size="sm">Private: only you can see this link</flux:badge>
        @endif
    </div>

    <div class="mt-6 space-y-4">
        @forelse ($this->batch->take($limit) as $post)
            <x-post-card :post="$post" wire:key="feed-post-{{ $post->id }}" />
        @empty
            <div class="rounded-2xl border border-dashed border-zinc-300 bg-white px-6 py-12 text-center">
                <flux:text>No posts match this feed yet.</flux:text>
            </div>
        @endforelse
    </div>

    @if ($this->batch->count() > $limit)
        <div class="mt-6 flex justify-center">
            <flux:button wire:click="loadMore">Load more</flux:button>
        </div>
    @endif
</div>
