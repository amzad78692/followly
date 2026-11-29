<?php

use App\Models\Collection;
use App\Models\Post;
use App\Models\Topic;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

new #[Layout('components.layouts.dashboard')] class extends Component {
    public const TABS = [
        'feed' => 'Community Feed',
        'updates' => 'Creator Updates',
        'trending' => 'Trending',
        'collections' => 'Collections',
    ];

    public const PER_PAGE = 20;

    /** Trending and Trending Discussions look at this many recent days. */
    public const TRENDING_DAYS = 7;

    public Topic $topic;

    #[Url]
    public string $tab = 'feed';

    public int $limit = self::PER_PAGE;

    public function mount(Topic $topic): void
    {
        $this->topic = $topic;
    }

    public function rendering($view): void
    {
        $view->title($this->topic->name.' · Community');
    }

    /**
     * Creator posts tagged with this topic. Community Feeds never show user posts.
     */
    protected function topicPosts(): Builder
    {
        return Post::visible()
            ->whereHas('topics', fn (Builder $q) => $q->whereKey($this->topic->id))
            ->with('influencer.media');
    }

    /** Likes + comments, read from the metrics JSON (works on MySQL and SQLite). */
    protected function byEngagement(Builder $query): Builder
    {
        $sql = collect(['likes', 'comments'])
            ->map(fn ($metric) => "coalesce(cast(json_extract(posts.metrics, '$.{$metric}') as decimal(20)), 0)")
            ->implode(' + ');

        return $query->where('published_at', '>=', now()->subDays(self::TRENDING_DAYS))->orderByRaw("({$sql}) desc")->latest('published_at');
    }

    #[Computed]
    public function batch()
    {
        $query = $this->topicPosts();

        $query = match ($this->tab) {
            'updates' => $query->whereIn('influencer_id', auth()->user()->followedInfluencers()->select('influencers.id'))->latest('published_at'),
            'trending' => $this->byEngagement($query),
            default => $query->latest('published_at'),
        };

        return $query->limit($this->limit + 1)->get();
    }

    #[Computed]
    public function posts()
    {
        return $this->batch->take($this->limit);
    }

    #[Computed]
    public function hasMore(): bool
    {
        return $this->batch->count() > $this->limit;
    }

    public function loadMore(): void
    {
        if ($this->hasMore) {
            $this->limit += self::PER_PAGE;
            unset($this->batch, $this->posts, $this->hasMore);
        }
    }

    /**
     * Public collections holding creators from this topic, most followed first.
     */
    #[Computed]
    public function collections()
    {
        return Collection::where('is_public', true)
            ->whereHas('influencers.topics', fn (Builder $q) => $q->whereKey($this->topic->id))
            ->with(['influencers' => fn ($q) => $q->with('media')->limit(5)])
            ->withCount('influencers')
            ->orderByDesc('followers_count')
            ->limit(24)
            ->get();
    }

    #[Computed]
    public function stats(): array
    {
        return [
            'followers' => $this->topic->followers()->count(),
            'posts' => $this->topic->posts()->whereNull('hidden_at')->count(),
            'active' => $this->topic->posts()->whereNull('hidden_at')->where('published_at', '>=', now()->subDays(30))->distinct()->count('posts.influencer_id'),
        ];
    }

    #[Computed]
    public function topCreators()
    {
        return $this->topic->influencers()->with('media')->orderByDesc('influencer_topic.weight')->limit(6)->get();
    }

    #[Computed]
    public function discussions()
    {
        return $this->byEngagement($this->topicPosts())->limit(5)->get();
    }

    #[Computed]
    public function following(): bool
    {
        return auth()->user()->followedTopics()->whereKey($this->topic->id)->exists();
    }

    public function toggleFollow(): void
    {
        auth()->user()->followedTopics()->toggle([$this->topic->id]);

        unset($this->following, $this->stats);
    }

    public function setTab(string $tab): void
    {
        $this->tab = array_key_exists($tab, self::TABS) ? $tab : 'feed';
        $this->limit = self::PER_PAGE;
        unset($this->batch, $this->posts, $this->hasMore);
    }
}; ?>

<div class="mx-auto max-w-6xl">
    <flux:breadcrumbs>
        <flux:breadcrumbs.item :href="route('community')" wire:navigate>Community</flux:breadcrumbs.item>
        <flux:breadcrumbs.item>{{ $topic->name }}</flux:breadcrumbs.item>
    </flux:breadcrumbs>

    <x-page-header class="mt-3" :title="trim($topic->icon.' '.$topic->name)" subtitle="What creators are posting about {{ $topic->name }}.">
        <flux:button size="sm" :variant="$this->following ? 'outline' : 'primary'" :icon="$this->following ? 'check' : 'plus'" wire:click="toggleFollow">
            {{ $this->following ? 'Following' : 'Follow topic' }}
        </flux:button>
    </x-page-header>

    <div class="mt-5 flex flex-wrap gap-2">
        @foreach ($this::TABS as $key => $label)
            <button type="button" wire:click="setTab('{{ $key }}')" @class([
                'rounded-full border px-4 py-2.5 text-sm font-medium transition',
                'border-accent bg-accent text-white shadow-sm' => $tab === $key,
                'border-zinc-200 bg-white text-zinc-700 hover:bg-zinc-50' => $tab !== $key,
            ])>{{ $label }}</button>
        @endforeach
    </div>

    <div class="mt-6 grid grid-cols-1 gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
        <div wire:loading.class="opacity-50" wire:target="setTab" class="transition-opacity">
            @if ($tab === 'collections')
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    @forelse ($this->collections as $item)
                        <a href="{{ $item->shareUrl() }}" wire:key="collection-{{ $item->id }}">
                            <x-collection-card :collection="$item" small />
                        </a>
                    @empty
                        <flux:text class="col-span-full">No public collections feature creators from this topic yet.</flux:text>
                    @endforelse
                </div>
            @else
                <div class="space-y-4">
                    @forelse ($this->posts as $post)
                        <x-post-card :post="$post" wire:key="post-{{ $tab }}-{{ $post->id }}" />
                    @empty
                        <div class="rounded-2xl border border-dashed border-zinc-300 bg-white px-6 py-16 text-center">
                            <flux:icon.chat-bubble-left-right class="mx-auto size-10 text-zinc-300" />
                            <flux:heading class="mt-3">Nothing here yet</flux:heading>
                            <flux:text class="mt-1">
                                @if ($tab === 'updates')
                                    None of the creators you follow have posted about {{ $topic->name }} yet.
                                @elseif ($tab === 'trending')
                                    No posts about {{ $topic->name }} in the last {{ $this::TRENDING_DAYS }} days.
                                @else
                                    Posts appear here as creators' content gets tagged with {{ $topic->name }}.
                                @endif
                            </flux:text>
                        </div>
                    @endforelse
                </div>

                @if ($this->hasMore)
                    <div wire:intersect="loadMore" wire:key="load-more" class="flex justify-center py-4">
                        <flux:button size="sm" wire:click="loadMore" wire:loading.attr="disabled" wire:target="loadMore">Load more</flux:button>
                    </div>
                @endif
            @endif
        </div>

        <aside class="space-y-6">
            <section class="card p-4" aria-labelledby="overview-heading">
                <flux:heading id="overview-heading" size="sm">Topic overview</flux:heading>
                <dl class="mt-3 grid grid-cols-3 gap-2 text-center">
                    @foreach (['followers' => 'Followers', 'posts' => 'Posts', 'active' => 'Active creators'] as $key => $label)
                        <div>
                            <dt class="text-xs text-zinc-500">{{ $label }}</dt>
                            <dd class="font-display text-xl font-bold text-zinc-900">{{ number_format($this->stats[$key]) }}</dd>
                        </div>
                    @endforeach
                </dl>
            </section>

            <section class="card p-4" aria-labelledby="creators-heading">
                <flux:heading id="creators-heading" size="sm">Top creators in this topic</flux:heading>
                <ul class="mt-3 space-y-3">
                    @forelse ($this->topCreators as $creator)
                        <li wire:key="creator-{{ $creator->id }}">
                            <a href="{{ route('influencers.show', $creator) }}" wire:navigate class="flex items-center gap-3 hover:underline">
                                <flux:avatar circle size="sm" :src="image_url($creator->avatar, 64, 64)" :alt="$creator->name" />
                                <span class="min-w-0 flex-1 truncate text-sm font-medium text-zinc-800">{{ $creator->name }}</span>
                            </a>
                        </li>
                    @empty
                        <flux:text>No creators tagged yet.</flux:text>
                    @endforelse
                </ul>
            </section>

            <section class="card p-4" aria-labelledby="discussions-heading">
                <flux:heading id="discussions-heading" size="sm">Trending Discussions</flux:heading>
                <ol class="mt-3 space-y-3">
                    @forelse ($this->discussions as $post)
                        <li class="flex gap-2 text-sm" wire:key="discussion-{{ $post->id }}">
                            <span class="font-display font-bold text-accent">{{ $loop->iteration }}</span>
                            <div class="min-w-0">
                                <a href="{{ $post->permalink ?: route('influencers.show', $post->influencer) }}" @if ($post->permalink) target="_blank" rel="noopener" @else wire:navigate @endif class="line-clamp-2 font-medium text-zinc-800 hover:underline">{{ $post->title ?: Str::limit($post->body, 90) }}</a>
                                <p class="text-xs text-zinc-500">
                                    {{ $post->influencer->name }} · {{ number_format(($post->metrics['likes'] ?? 0) + ($post->metrics['comments'] ?? 0)) }} engagements
                                </p>
                            </div>
                        </li>
                    @empty
                        <flux:text>Nothing trending this week.</flux:text>
                    @endforelse
                </ol>
            </section>
        </aside>
    </div>
</div>
