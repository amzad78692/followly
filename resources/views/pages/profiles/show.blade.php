<?php

use App\Models\Follow;
use App\Models\User;
use chillerlan\QRCode\QRCode;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Volt\Component;

/**
 * A user's public profile at /u/{username}. Private profiles are 404 for everyone but the owner.
 */
new class extends Component {
    public User $profile;

    public function mount(string $username): void
    {
        $this->profile = User::where('username', $username)->firstOrFail();

        abort_unless(($this->profile->is_public && ! $this->profile->isSuspended()) || auth()->id() === $this->profile->id, 404);
    }

    #[Computed]
    public function isFollowing(): bool
    {
        return (bool) auth()->user()?->following()->whereKey($this->profile->id)->exists();
    }

    public function toggleFollow(): void
    {
        $user = auth()->user();

        if (! $user) {
            session()->put('url.intended', $this->profile->profileUrl());
            $this->redirectRoute('register', navigate: true);

            return;
        }

        if ($user->is($this->profile)) {
            return;
        }

        $user->following()->toggle($this->profile->id);
        unset($this->isFollowing);
    }

    #[Computed]
    public function collections()
    {
        return $this->profile->collections()->where('is_public', true)
            ->with(['influencers.media', 'media'])->withCount('influencers')->latest()->get();
    }

    #[Computed]
    public function feeds()
    {
        return $this->profile->smartFeeds()->where('is_public', true)->latest()->get();
    }

    /** Public users who follow the most of the same creators. */
    #[Computed]
    public function similar()
    {
        $influencers = $this->profile->follows()->select('influencer_id');

        return User::where('is_public', true)
            ->whereKeyNot(array_filter([$this->profile->id, auth()->id()]))
            ->whereIn('id', Follow::whereIn('influencer_id', $influencers)->select('user_id'))
            ->withCount(['follows as shared_count' => fn ($q) => $q->whereIn('influencer_id', $influencers)])
            ->with('media')
            ->orderByDesc('shared_count')
            ->limit(4)
            ->get();
    }

    #[Computed]
    public function qrCode(): string
    {
        return (new QRCode)->render($this->profile->profileUrl());
    }

    public function rendering($view): void
    {
        $view->layout(auth()->check() ? 'components.layouts.dashboard' : 'components.layouts.public')
            ->title($this->profile->name)
            ->layoutData([
                'description' => Str::limit(Str::squish((string) $this->profile->bio), 160) ?: "{$this->profile->name}'s collections and feeds on ".config('app.name').'.',
                'image' => $this->profile->image_url,
                'canonical' => $this->profile->profileUrl(),
                'ogType' => 'profile',
            ]);
    }
}; ?>

@php
    $profile = $this->profile;
    $link = $profile->profileUrl();
    $isOwner = auth()->id() === $profile->id;
@endphp

<div class="mx-auto max-w-5xl">
    @if (! $profile->is_public)
        <flux:callout class="mb-4" icon="lock-closed" heading="Your profile is private. Only you can see this page." >
            <x-slot name="actions"><flux:button size="sm" :href="route('settings')" wire:navigate>Make it public</flux:button></x-slot>
        </flux:callout>
    @endif

    <div class="overflow-hidden card p-0!">
        <div class="relative h-36 bg-linear-to-r from-gold via-khaki to-terracotta sm:h-48">
            @if ($profile->bannerUrl())
                <img src="{{ $profile->bannerUrl() }}" alt="" class="size-full object-cover">
            @endif
        </div>

        <div class="px-5 pb-5 sm:px-8">
            <div class="-mt-12 flex flex-wrap items-end gap-4">
                <flux:avatar circle class="relative size-24! ring-4 ring-white sm:size-28!" :src="$profile->avatarUrl()" :name="$profile->name" />

                <div class="min-w-0 flex-1 pt-14 pb-1">
                    <h1 class="text-2xl font-bold text-zinc-900">{{ $profile->name }}</h1>
                    <p class="text-sm text-zinc-500">{{ '@'.$profile->username }}</p>
                </div>

                <div class="flex items-center gap-2 pb-1">
                    @unless ($isOwner)
                        @if ($this->isFollowing)
                            <flux:button icon="check" wire:click="toggleFollow">Following</flux:button>
                        @else
                            <flux:button variant="primary" class="px-6!" wire:click="toggleFollow">Follow</flux:button>
                        @endif
                    @endunless
                    <flux:modal.trigger name="share-profile">
                        <flux:button icon="share">Share</flux:button>
                    </flux:modal.trigger>
                </div>
            </div>

            @if ($profile->bio)
                <p class="mt-3 max-w-2xl text-sm text-zinc-700">{{ $profile->bio }}</p>
            @endif

            <div class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-zinc-500">
                @if ($profile->location)
                    <span class="inline-flex items-center gap-1"><flux:icon.map-pin class="size-4" /> {{ $profile->location }}</span>
                @endif
                <span class="inline-flex items-center gap-1"><flux:icon.calendar class="size-4" /> Joined {{ $profile->created_at->format('F Y') }}</span>
                <span><strong class="text-zinc-900">{{ number_format($profile->followers()->count()) }}</strong> followers</span>
                <span><strong class="text-zinc-900">{{ number_format($profile->following()->count()) }}</strong> following</span>
            </div>

            @if (($topics = $profile->followedTopics()->limit(12)->get())->isNotEmpty())
                <div class="mt-3 flex flex-wrap gap-1.5" aria-label="Interests">
                    @foreach ($topics as $topic)
                        <flux:badge size="sm">{{ $topic->icon }} {{ $topic->name }}</flux:badge>
                    @endforeach
                </div>
            @endif
        </div>
    </div>

    <h2 class="mt-8 font-display text-lg font-bold text-zinc-900">Collections</h2>
    <div class="mt-3 grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
        @forelse ($this->collections as $collection)
            <a href="{{ route('collections.shared', $collection->share_token) }}" wire:navigate wire:key="profile-collection-{{ $collection->id }}">
                <x-collection-card :collection="$collection" class="h-full" />
            </a>
        @empty
            <flux:text class="col-span-full">No public collections yet.</flux:text>
        @endforelse
    </div>

    <h2 class="mt-8 font-display text-lg font-bold text-zinc-900">Shared Feeds</h2>
    <div class="mt-3 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
        @forelse ($this->feeds as $feed)
            <a href="{{ $feed->shareUrl() }}" wire:navigate class="card block p-4 hover:ring-1 hover:ring-accent" wire:key="profile-feed-{{ $feed->id }}">
                <p class="font-display font-bold text-zinc-900">{{ $feed->name }}</p>
                @if ($feed->description)
                    <p class="mt-1 line-clamp-2 text-sm text-zinc-600">{{ $feed->description }}</p>
                @endif
                <p class="mt-2 text-xs text-zinc-500">{{ trans_choice(':count follower|:count followers', $feed->followers_count) }}</p>
            </a>
        @empty
            <flux:text class="col-span-full">No shared feeds yet.</flux:text>
        @endforelse
    </div>

    @if ($this->similar->isNotEmpty())
        <h2 class="mt-8 font-display text-lg font-bold text-zinc-900">Similar Curators</h2>
        <div class="mt-3 grid grid-cols-2 gap-4 sm:grid-cols-4">
            @foreach ($this->similar as $curator)
                <a href="{{ $curator->profileUrl() }}" wire:navigate class="card flex flex-col items-center p-4 text-center" wire:key="similar-{{ $curator->id }}">
                    <flux:avatar circle size="lg" :src="$curator->avatarUrl()" :name="$curator->name" />
                    <p class="mt-2 truncate font-medium text-zinc-900">{{ $curator->name }}</p>
                    <p class="text-xs text-zinc-500">{{ trans_choice(':count creator in common|:count creators in common', $curator->shared_count) }}</p>
                </a>
            @endforeach
        </div>
    @endif

    <flux:modal name="share-profile" class="w-full max-w-sm">
        <flux:heading size="lg">Share profile</flux:heading>
        <flux:input class="mt-4" readonly copyable :value="$link" aria-label="Profile link" />
        <div class="mt-4 flex justify-center rounded-xl bg-white p-3">
            <img src="{{ $this->qrCode }}" alt="QR code for {{ $profile->name }}'s profile" class="size-40">
        </div>
    </flux:modal>
</div>
