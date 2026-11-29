<?php

use App\AI\Intelligence;
use App\Enums\DigestFrequency;
use App\Models\Post;
use App\Models\Topic;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

new #[Layout('components.layouts.dashboard'), Title('AI Intelligence')] class extends Component {
    /** @var list<int> */
    public array $topics = [];

    public string $style = 'short';

    public string $digest = 'off';

    public function mount(): void
    {
        $user = auth()->user();
        $this->topics = $user->followedTopics()->pluck('topics.id')->all();
        $this->style = Intelligence::style($user);
        $this->digest = $user->email_digest?->value ?? 'off';
    }

    /** Today's briefing, or yesterday's until today's is written. */
    #[Computed]
    public function briefing()
    {
        return auth()->user()->aiBriefings()->where('date', '>=', today()->subDay()->toDateString())->latest('date')->first();
    }

    /** Posts the briefing and the compare preview link to, by id. */
    #[Computed]
    public function briefingPosts()
    {
        $content = $this->briefing?->content ?? [];
        $ids = collect($content['sections'] ?? [])->pluck('post_ids')->flatten()->merge($content['compare']['post_ids'] ?? []);

        return Post::whereIn('id', $ids)->visible()->with('influencer')->get()->keyBy('id');
    }

    #[Computed]
    public function catchUp(): array
    {
        return app(Intelligence::class)->catchUp(auth()->user());
    }

    #[Computed]
    public function summarized()
    {
        return Post::feedFor(auth()->user())->visible()->whereNotNull('summary')->with('influencer', 'topics')->limit(10)->get();
    }

    #[Computed]
    public function highlights()
    {
        return app(Intelligence::class)->topicHighlights(auth()->user());
    }

    /** The briefing's compare (with the AI takeaway) when there is one, else the live preview without it. */
    #[Computed]
    public function compare(): ?array
    {
        $saved = $this->briefing?->content['compare'] ?? null;
        $topic = $saved ? Topic::find($saved['topic_id']) : null;

        if ($topic) {
            $posts = collect($saved['post_ids'])->map(fn ($id) => $this->briefingPosts->get($id))->filter()->values();

            if ($posts->count() >= 2) {
                return ['topic' => $topic, 'posts' => $posts, 'takeaway' => $saved['takeaway']];
            }
        }

        return app(Intelligence::class)->compare(auth()->user());
    }

    #[Computed]
    public function topicChoices()
    {
        return Topic::where('is_featured', true)
            ->orWhereIn('id', $this->topics)
            ->orWhereIn('id', $this->highlights->pluck('topic.id'))
            ->orderBy('name')->limit(30)->get();
    }

    public function save(): void
    {
        $this->validate([
            'topics' => ['array'],
            'topics.*' => ['integer', Rule::exists('topics', 'id')],
            'style' => [Rule::in(array_keys(Intelligence::STYLES))],
            'digest' => [Rule::in(['off', ...array_column(DigestFrequency::cases(), 'value')])],
        ]);

        $user = auth()->user();
        $user->followedTopics()->sync($this->topics);
        $user->update([
            'user_preferences' => array_replace_recursive($user->user_preferences ?? [], ['ai' => ['summary_style' => $this->style]]),
            'email_digest' => DigestFrequency::tryFrom($this->digest),
        ]);

        $this->dispatch('ai-preferences-saved');
    }
}; ?>

@php
    $labelColor = ['Hot' => 'red', 'Rising' => 'green', 'Trending' => 'amber'];
@endphp

<div class="mx-auto max-w-6xl">
    <x-page-header icon="sparkles" title="AI Intelligence" subtitle="Your daily briefing, what you missed and what the creators you follow are talking about." />

    <div class="mt-6 grid gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
            {{-- AI Daily Briefing --}}
            <section class="card p-4 sm:p-5" aria-labelledby="briefing-title">
                <div class="flex items-center gap-2">
                    <flux:icon.sun class="size-5 text-accent" />
                    <h2 id="briefing-title" class="font-display text-lg font-semibold text-zinc-900">Daily Briefing</h2>
                    @if ($this->briefing)
                        <span class="ms-auto text-xs text-zinc-500">{{ $this->briefing->date->isToday() ? 'This morning' : 'Yesterday' }}</span>
                    @endif
                </div>

                @if ($this->briefing)
                    <p class="mt-3 font-display text-xl font-bold text-zinc-900">{{ $this->briefing->content['headline'] }}</p>
                    <div class="mt-4 space-y-4">
                        @foreach ($this->briefing->content['sections'] as $section)
                            <div wire:key="briefing-{{ $loop->index }}">
                                <flux:badge size="sm" color="amber">{{ $section['topic'] }}</flux:badge>
                                <p class="mt-1.5 text-sm text-zinc-700">{{ $section['summary'] }}</p>
                                <ul class="mt-1.5 flex flex-wrap gap-x-3 gap-y-1 text-xs">
                                    @foreach ($section['post_ids'] as $id)
                                        @if ($post = $this->briefingPosts->get($id))
                                            <li><a href="{{ $post->permalink }}" target="_blank" rel="noopener" class="text-zinc-500 underline hover:text-zinc-900">{{ $post->influencer->name }} on {{ $post->platform->label() }}</a></li>
                                        @endif
                                    @endforeach
                                </ul>
                            </div>
                        @endforeach
                    </div>
                @else
                    <flux:text class="mt-3">Your briefing is written each morning from what the creators you follow posted in the last day. Check back tomorrow.</flux:text>
                @endif
            </section>

            {{-- Summarized posts --}}
            <section class="card p-4 sm:p-5" aria-labelledby="summaries-title">
                <h2 id="summaries-title" class="font-display text-lg font-semibold text-zinc-900">Summarized posts</h2>
                <ul class="mt-3 divide-y divide-zinc-100">
                    @forelse ($this->summarized as $post)
                        <li class="flex items-start gap-3 py-3" wire:key="summary-{{ $post->id }}">
                            <x-platform-icon :platform="$post->platform" size="size-4" class="mt-0.5" />
                            <div class="min-w-0 flex-1">
                                <p class="text-sm text-zinc-800"><a href="{{ $post->permalink }}" target="_blank" rel="noopener" class="hover:underline">{{ $post->summary }}</a></p>
                                <p class="mt-1 flex flex-wrap items-center gap-1.5 text-xs text-zinc-500">
                                    <a href="{{ route('influencers.show', $post->influencer) }}" wire:navigate class="font-medium hover:underline">{{ $post->influencer->name }}</a>
                                    <span class="text-zinc-300">·</span>
                                    {{ $post->published_at->diffForHumans() }}
                                    @foreach ($post->topics->take(2) as $topic)
                                        <flux:badge size="sm">{{ $topic->name }}</flux:badge>
                                    @endforeach
                                </p>
                            </div>
                        </li>
                    @empty
                        <li class="py-3"><flux:text>No summaries yet. New posts from creators you follow get a one-line summary shortly after they sync.</flux:text></li>
                    @endforelse
                </ul>
            </section>
        </div>

        <div class="space-y-6">
            {{-- Smart Catch-Up --}}
            @php($catchUp = $this->catchUp)
            <section class="card p-4 sm:p-5" aria-labelledby="catchup-title">
                <h2 id="catchup-title" class="font-display text-lg font-semibold text-zinc-900">Smart Catch-Up</h2>
                <p class="mt-0.5 text-xs text-zinc-500">Since your last visit, {{ $catchUp['since']->diffForHumans() }}</p>
                @if ($catchUp['posts'])
                    <p class="mt-3 text-sm text-zinc-700">
                        <strong>{{ $catchUp['posts'] }} new {{ Str::plural('post', $catchUp['posts']) }}</strong>
                        from {{ $catchUp['creators']->pluck('name')->take(3)->join(', ', ' and ') }}{{ $catchUp['creators']->count() > 3 ? ' and others' : '' }}.
                        @if ($catchUp['alerts'])
                            <a href="{{ route('alerts') }}" wire:navigate class="font-medium text-accent hover:underline">{{ $catchUp['alerts'] }} {{ Str::plural('alert', $catchUp['alerts']) }}</a> matched your keywords.
                        @endif
                    </p>
                    @if ($catchUp['latest']->isNotEmpty())
                        <ul class="mt-3 space-y-2 text-sm">
                            @foreach ($catchUp['latest'] as $post)
                                <li wire:key="catchup-{{ $post->id }}"><span class="font-medium text-zinc-900">{{ $post->influencer->name }}:</span> <span class="text-zinc-700">{{ $post->summary }}</span></li>
                            @endforeach
                        </ul>
                    @endif
                @else
                    <flux:text class="mt-3">You're all caught up.</flux:text>
                @endif
            </section>

            {{-- Topic Highlights --}}
            <section class="card p-4 sm:p-5" aria-labelledby="topics-title">
                <h2 id="topics-title" class="font-display text-lg font-semibold text-zinc-900">Topic Highlights</h2>
                <ul class="mt-3 space-y-2">
                    @forelse ($this->highlights as $item)
                        <li class="flex items-center gap-2 text-sm" wire:key="topic-{{ $item['topic']->id }}">
                            <span class="min-w-0 flex-1 truncate font-medium text-zinc-900">{{ $item['topic']->name }}</span>
                            <span class="text-xs text-zinc-500">{{ $item['posts'] }} {{ Str::plural('post', $item['posts']) }}</span>
                            <flux:badge size="sm" :color="$labelColor[$item['label']]">{{ $item['label'] }}</flux:badge>
                        </li>
                    @empty
                        <li><flux:text>Topics show up here once posts from creators you follow are tagged.</flux:text></li>
                    @endforelse
                </ul>
            </section>

            {{-- Creator Compare preview --}}
            @if ($compare = $this->compare)
                <section class="card p-4 sm:p-5" aria-labelledby="compare-title">
                    <h2 id="compare-title" class="font-display text-lg font-semibold text-zinc-900">Creator Compare</h2>
                    <p class="mt-0.5 text-xs text-zinc-500">What creators said about <flux:badge size="sm">{{ $compare['topic']->name }}</flux:badge></p>
                    <ul class="mt-3 space-y-2 text-sm">
                        @foreach ($compare['posts'] as $post)
                            <li wire:key="compare-{{ $post->id }}"><span class="font-medium text-zinc-900">{{ $post->influencer->name }}:</span> <span class="text-zinc-700">{{ $post->summary }}</span></li>
                        @endforeach
                    </ul>
                    @if ($compare['takeaway'] ?? null)
                        <p class="mt-3 rounded-lg bg-sand p-3 text-sm text-zinc-800"><strong>Key takeaway:</strong> {{ $compare['takeaway'] }}</p>
                    @endif
                </section>
            @endif

            {{-- Personalize AI --}}
            <section class="card p-4 sm:p-5" aria-labelledby="personalize-title">
                <h2 id="personalize-title" class="font-display text-lg font-semibold text-zinc-900">Personalize AI</h2>
                <form wire:submit="save" class="mt-3 space-y-5">
                    @if ($this->topicChoices->isNotEmpty())
                        <flux:checkbox.group wire:model="topics" label="My topics" description="Your briefing puts these first.">
                            @foreach ($this->topicChoices as $topic)
                                <flux:checkbox :value="$topic->id" :label="$topic->name" />
                            @endforeach
                        </flux:checkbox.group>
                    @endif

                    <flux:radio.group wire:model="style" label="Summary style">
                        @foreach (Intelligence::STYLES as $value => $label)
                            <flux:radio :value="$value" :label="$label" />
                        @endforeach
                    </flux:radio.group>

                    <flux:radio.group wire:model="digest" label="Email digest" description="The daily digest includes your briefing.">
                        <flux:radio value="off" label="Off" />
                        @foreach (DigestFrequency::cases() as $frequency)
                            <flux:radio :value="$frequency->value" :label="$frequency->label()" />
                        @endforeach
                    </flux:radio.group>

                    <p class="text-xs text-zinc-500">Choose which creators to follow on <a href="{{ route('influencers.index') }}" wire:navigate class="underline">Creators</a>.</p>

                    <div class="flex items-center gap-3">
                        <flux:button type="submit" variant="primary">Save</flux:button>
                        <x-saved-message on="ai-preferences-saved" />
                    </div>
                </form>
            </section>
        </div>
    </div>
</div>
