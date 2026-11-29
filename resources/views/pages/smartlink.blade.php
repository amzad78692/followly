<?php

use App\Enums\Platform;
use App\Models\Post;
use App\Models\Topic;
use App\Support\InfluencerLookup;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

new #[Layout('components.layouts.dashboard'), Title('SmartLink')] class extends Component {
    public const PER_PAGE = 20;

    /** Influencer id. */
    #[Url]
    public ?int $creator = null;

    /** Topic slug. */
    #[Url]
    public ?string $topic = null;

    #[Url]
    public ?string $platform = null;

    #[Url]
    public bool $grouped = true;

    public int $limit = self::PER_PAGE;

    public string $link = '';

    /** The post found from a pasted link. */
    #[Locked]
    public ?int $pastedId = null;

    public ?string $pasteMessage = null;

    public function updated(string $property): void
    {
        if (in_array($property, ['creator', 'topic', 'platform', 'grouped'], true)) {
            $this->limit = self::PER_PAGE;
        }
    }

    #[Computed]
    public function creators()
    {
        return auth()->user()->followedInfluencers()->orderBy('name')->get(['influencers.id', 'influencers.name']);
    }

    #[Computed]
    public function topics()
    {
        return Topic::orderByDesc('is_featured')->orderBy('name')->get(['id', 'name', 'slug']);
    }

    /**
     * The user's feed with the filters applied, before grouping.
     */
    protected function base(): Builder
    {
        return Post::feedFor(auth()->user())->reorder()
            ->when($this->creator, fn (Builder $q, int $id) => $q->where('influencer_id', $id))
            ->platform(Platform::tryFrom((string) $this->platform))
            ->when($this->topic, fn (Builder $q, string $slug) => $q->whereHas('topics', fn (Builder $t) => $t->where('slug', $slug)));
    }

    #[Computed]
    public function stats(): array
    {
        $grouped = $this->base()->whereNotNull('group_id');
        $groups = (clone $grouped)->distinct()->count('group_id');

        return [
            'Total posts' => $this->base()->count(),
            'Groups' => $groups,
            'Duplicates merged' => $grouped->count() - $groups,
        ];
    }

    /**
     * Cards: one per SmartLink group (its first post) when grouping is on, else one per post.
     * One extra row is fetched to know whether more exist.
     */
    #[Computed]
    public function cards()
    {
        $posts = $this->base()
            ->when($this->grouped, fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->whereNull('group_id')
                ->orWhereIn('id', $this->base()->whereNotNull('group_id')->groupBy('group_id')->selectRaw('min(id)'))))
            ->with('influencer.media')
            ->latest('published_at')->orderByDesc('id')
            ->limit($this->limit + 1)
            ->get();

        return $this->withVersions($posts);
    }

    #[Computed]
    public function pasted(): ?Post
    {
        $post = $this->pastedId ? Post::visible()->with('influencer.media')->find($this->pastedId) : null;

        return $post ? $this->withVersions(collect([$post]))->first() : null;
    }

    /**
     * Every visible version of each card's story, for its "Open on …" links.
     */
    protected function withVersions($posts)
    {
        $versions = $this->grouped
            ? Post::visible()->whereIn('group_id', $posts->pluck('group_id')->filter())->get()->groupBy('group_id')
            : collect();

        return $posts->each(fn (Post $post) => $post->setRelation('versions', ($versions[$post->group_id] ?? collect([$post]))
            ->filter->permalink->unique('platform')->sortBy(fn (Post $p) => array_search($p->platform, Platform::cases(), true))->values()));
    }

    public function loadMore(): void
    {
        if ($this->cards->count() > $this->limit) {
            $this->limit += self::PER_PAGE;
        }
    }

    /**
     * Find the post behind a pasted link. When its creator is not here yet, hand the link to the Add page.
     */
    public function paste(InfluencerLookup $lookup)
    {
        $this->validate(['link' => 'required|url|max:2048'], attributes: ['link' => 'post link']);
        $this->reset('pastedId', 'pasteMessage');
        unset($this->pasted);

        $platform = Platform::fromUrl($this->link);

        if (! $platform) {
            return $this->addError('link', 'This link is not from a platform we track.');
        }

        if ($post = $this->findPost($platform, $this->link)) {
            $this->pastedId = $post->id;

            return;
        }

        if ($influencer = $lookup->find($this->link)) {
            $this->pasteMessage = "{$influencer->name} is on ".config('app.name').", but this post has not been synced yet. It will appear after the next sync.";

            return;
        }

        return $this->redirectRoute('influencers.create', ['q' => $this->link], navigate: true);
    }

    /**
     * A stored post whose permalink holds the link's video id or path (tracking query strings ignored).
     * shortcut: matches the stored permalink form only (e.g. youtu.be links work, youtube.com/shorts/… do not
     * match a watch?v= permalink); compare external ids per platform if users paste other forms.
     */
    protected function findPost(Platform $platform, string $url): ?Post
    {
        $path = trim((string) parse_url($url, PHP_URL_PATH), '/');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $needle = match (true) {
            isset($query['v']) => 'v='.$query['v'],
            parse_url($url, PHP_URL_HOST) === 'youtu.be' => "v={$path}",
            default => $path,
        };

        if (mb_strlen($needle) < 3) {
            return null;
        }

        return Post::visible()->where('platform', $platform)->where('permalink', 'like', '%'.$needle.'%')->first();
    }

    public function clearFilters(): void
    {
        $this->reset('creator', 'topic', 'platform', 'limit');
    }
}; ?>

<div class="mx-auto max-w-5xl">
    <x-page-header icon="link" title="SmartLink" subtitle="The same story posted on several platforms, shown once with every source." />

    <div class="mt-6 grid gap-4 sm:grid-cols-3">
        @foreach ($this->stats as $label => $value)
            <div class="card p-4">
                <p class="text-sm text-zinc-500">{{ $label }}</p>
                <p class="mt-1 font-display text-2xl font-bold text-zinc-900">{{ \Illuminate\Support\Number::format($value) }}</p>
            </div>
        @endforeach
    </div>

    <form wire:submit="paste" class="mt-6 card p-4">
        <flux:heading class="font-semibold!">Paste a post link</flux:heading>
        <flux:text class="mt-0.5">Find a post and every platform it was shared on. New creators can be added on the way.</flux:text>
        <div class="mt-3 flex gap-3">
            <div class="flex-1">
                <flux:input wire:model="link" icon="link" placeholder="https://www.youtube.com/watch?v=…" aria-label="Post link" />
                <flux:error name="link" />
            </div>
            <flux:button type="submit" variant="primary">Find</flux:button>
        </div>
        @if ($pasteMessage)
            <flux:callout icon="information-circle" class="mt-3" :heading="$pasteMessage" />
        @endif
    </form>

    @if ($this->pasted)
        <div class="mt-4">
            <x-smartlink-story :post="$this->pasted" />
        </div>
    @endif

    <div class="mt-6 flex flex-wrap items-center gap-3">
        <div class="w-48"><flux:select wire:model.live="creator" size="sm" aria-label="Creator">
            <flux:select.option value="">All creators</flux:select.option>
            @foreach ($this->creators as $item)
                <flux:select.option :value="$item->id">{{ $item->name }}</flux:select.option>
            @endforeach
        </flux:select></div>
        <div class="w-44"><flux:select wire:model.live="topic" size="sm" aria-label="Topic">
            <flux:select.option value="">All topics</flux:select.option>
            @foreach ($this->topics as $item)
                <flux:select.option :value="$item->slug">{{ $item->name }}</flux:select.option>
            @endforeach
        </flux:select></div>
        <flux:switch wire:model.live="grouped" label="Group similar posts" align="left" class="ms-auto" />
    </div>

    <div class="mt-3 flex flex-wrap gap-2">
        <button type="button" wire:click="$set('platform', null)" @class([
            'rounded-full border px-3 py-1.5 text-sm font-medium transition',
            'border-accent bg-accent text-white shadow-sm' => ! $platform,
            'border-zinc-200 bg-white text-zinc-700 hover:bg-zinc-50' => $platform,
        ])>All platforms</button>
        @foreach (\App\Enums\Platform::cases() as $p)
            <button type="button" wire:click="$set('platform', '{{ $p->value }}')" @class([
                'inline-flex items-center gap-1.5 rounded-full border px-3 py-1.5 text-sm font-medium transition',
                'border-accent bg-accent text-white shadow-sm' => $platform === $p->value,
                'border-zinc-200 bg-white text-zinc-700 hover:bg-zinc-50' => $platform !== $p->value,
            ])><x-platform-icon :platform="$p" size="size-4" /> {{ $p->label() }}</button>
        @endforeach
    </div>

    <div class="mt-6 space-y-4">
        @forelse ($this->cards->take($limit) as $post)
            <x-smartlink-story :post="$post" wire:key="story-{{ $post->id }}" />
        @empty
            <div class="rounded-2xl border border-dashed border-zinc-300 bg-white px-6 py-12 text-center">
                <flux:text>No posts match these filters.</flux:text>
                @if ($creator || $topic || $platform)
                    <flux:button class="mt-4" wire:click="clearFilters">Clear filters</flux:button>
                @endif
            </div>
        @endforelse

        @if ($this->cards->count() > $limit)
            <div wire:intersect="loadMore" wire:key="load-more" class="flex justify-center py-4">
                <flux:button size="sm" wire:click="loadMore" wire:loading.attr="disabled" wire:target="loadMore">Load more</flux:button>
            </div>
        @endif
    </div>
</div>
