<?php

use App\Discovery\Pulse;
use App\Enums\Platform;
use App\Enums\RadarType;
use App\Models\Influencer;
use App\Models\Post;
use App\Models\Topic;
use App\Notifications\NotificationPreferences;
use Flux\Flux;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/**
 * Followly Radar: the creators, keywords and topics a user watches (per platform), on/off switches,
 * the posts that matched and Smart Notifications preferences. Matching happens in SendKeywordAlerts
 * after each sync. Takes over the old /alerts page.
 */
new #[Layout('components.layouts.dashboard')] #[Title('Radar')] class extends Component {
    use WithPagination;

    /** Most radars of each type. */
    public const MAX_PER_TYPE = 20;

    /** Tab => radar type it shows; null shows everything. */
    public const TABS = ['all' => null, 'creators' => 'creator', 'topics' => 'topic', 'keywords' => 'keyword'];

    #[Url]
    public string $tab = 'all';

    public bool $alertsEnabled = true;

    // Add Alert dialog
    public string $type = 'keyword';

    public string $keyword = '';

    public ?int $creatorId = null;

    public ?int $topicId = null;

    /** Platform values; empty watches every platform. */
    public array $platforms = [];

    /** Keyword being renamed; null when adding. */
    public ?int $editingId = null;

    // Smart Notifications preferences: type => channel => bool, and quiet hours.
    public array $channels = [];

    public string $quietStart = '';

    public string $quietEnd = '';

    public string $timezone = '';

    public function mount(): void
    {
        $user = auth()->user();
        $this->alertsEnabled = $user->alerts_enabled;

        $saved = $user->user_preferences['notifications'] ?? [];
        foreach (NotificationPreferences::TYPES as $type => $label) {
            foreach (NotificationPreferences::CHANNELS as $channel => $name) {
                $this->channels[$type][$channel] = (bool) ($saved['types'][$type][$channel] ?? true);
            }
        }
        $this->quietStart = $saved['quiet_hours']['start'] ?? '';
        $this->quietEnd = $saved['quiet_hours']['end'] ?? '';
        $this->timezone = $saved['quiet_hours']['timezone']
            ?? $user->deviceTokens()->whereNotNull('timezone')->latest('last_seen_at')->value('timezone')
            ?? config('app.timezone');
    }

    public function updatedAlertsEnabled(): void
    {
        auth()->user()->update(['alerts_enabled' => $this->alertsEnabled]);
    }

    public function updatedTab(): void
    {
        $this->resetPage();
    }

    /** The user's radars for the tab, oldest first, each with a `label`. */
    #[Computed]
    public function radars()
    {
        $radars = auth()->user()->radars()->when(self::TABS[$this->tab] ?? null, fn ($q, $type) => $q->where('type', $type))->oldest()->get();

        $creators = Influencer::whereKey($radars->where('type', RadarType::Creator)->pluck('target'))->pluck('name', 'id');
        $topics = Topic::whereKey($radars->where('type', RadarType::Topic)->pluck('target'))->pluck('name', 'id');

        return $radars->each(fn ($radar) => $radar->label = match ($radar->type) {
            RadarType::Keyword => $radar->target,
            RadarType::Creator => $creators[$radar->target] ?? 'Removed creator',
            RadarType::Topic => $topics[$radar->target] ?? 'Removed topic',
        });
    }

    /** Topic ids spiking right now, for the Breaking flag on topic radars. */
    #[Computed]
    public function spiking(): array
    {
        return Pulse::spikingTopicIds();
    }

    /**
     * Radar alert notifications for the tab, newest first, with their posts attached (missing when deleted).
     */
    #[Computed]
    public function alerts()
    {
        $kind = self::TABS[$this->tab] ?? null;

        $alerts = auth()->user()->notifications()->where('type', 'keyword-alert')
            ->when($kind, fn ($q) => $q->where(fn ($q) => $q->whereJsonContains('data->kinds', $kind)
                // Alerts from before Radar have no kinds and are keyword alerts.
                ->when($kind === 'keyword', fn ($q) => $q->orWhereNull('data->kinds'))))
            ->paginate(10);
        $posts = Post::with('influencer')->whereKey($alerts->pluck('data.post_id'))->get()->keyBy('id');

        $alerts->each(fn ($alert) => $alert->post = $posts[$alert->data['post_id'] ?? 0] ?? null);

        return $alerts;
    }

    /** Choices for the Add Alert dialog: followed creators and topics. */
    #[Computed]
    public function creatorOptions()
    {
        return auth()->user()->followedInfluencers()->orderBy('name')->pluck('name', 'influencers.id');
    }

    #[Computed]
    public function topicOptions()
    {
        return Topic::orderByDesc('is_featured')->orderBy('name')->limit(200)->pluck('name', 'id');
    }

    public function startAdd(string $type = 'keyword'): void
    {
        $this->reset('keyword', 'creatorId', 'topicId', 'platforms', 'editingId');
        $this->type = RadarType::tryFrom($type)?->value ?? 'keyword';
        $this->resetErrorBag();
        Flux::modal('radar')->show();
    }

    public function startRename(int $id): void
    {
        $radar = auth()->user()->keywordAlerts()->findOrFail($id);
        $this->editingId = $radar->id;
        $this->type = 'keyword';
        $this->keyword = $radar->target;
        $this->platforms = $radar->platforms?->map->value->all() ?? [];
        $this->resetErrorBag();
        Flux::modal('radar')->show();
    }

    public function save(): void
    {
        $this->keyword = Str::squish($this->keyword);
        $user = auth()->user();

        $this->validate([
            'type' => ['required', Rule::enum(RadarType::class)],
            'platforms' => ['array'],
            'platforms.*' => [Rule::enum(Platform::class)],
            ...match ($this->type) {
                'keyword' => ['keyword' => ['required', 'string', 'min:2', 'max:50']],
                'creator' => ['creatorId' => ['required', 'integer', Rule::exists('influencers', 'id')]],
                'topic' => ['topicId' => ['required', 'integer', Rule::exists('topics', 'id')]],
            },
        ], [], ['creatorId' => 'creator', 'topicId' => 'topic']);

        $target = (string) match ($this->type) {
            'keyword' => $this->keyword,
            'creator' => $this->creatorId,
            'topic' => $this->topicId,
        };

        $taken = $user->radars()->where('type', $this->type)->where('target', $target)->when($this->editingId, fn ($q, $id) => $q->whereKeyNot($id))->exists();

        if ($taken) {
            $this->addError(['keyword' => 'keyword', 'creator' => 'creatorId', 'topic' => 'topicId'][$this->type], 'You already watch this.');

            return;
        }

        $values = ['target' => $target, 'platforms' => $this->platforms ?: null];

        if ($this->editingId) {
            $user->keywordAlerts()->findOrFail($this->editingId)->update($values);
        } elseif ($user->radars()->where('type', $this->type)->count() >= self::MAX_PER_TYPE) {
            $this->addError(['keyword' => 'keyword', 'creator' => 'creatorId', 'topic' => 'topicId'][$this->type], 'You can have up to '.self::MAX_PER_TYPE.' of these. Remove one first.');

            return;
        } else {
            $user->radars()->create(['type' => $this->type, ...$values]);
        }

        $this->reset('keyword', 'creatorId', 'topicId', 'platforms', 'editingId');
        unset($this->radars);
        Flux::modal('radar')->close();
    }

    public function toggle(int $id): void
    {
        $radar = auth()->user()->radars()->findOrFail($id);
        $radar->update(['enabled' => ! $radar->enabled]);

        unset($this->radars);
    }

    public function remove(int $id): void
    {
        auth()->user()->radars()->whereKey($id)->delete();

        unset($this->radars);
    }

    public function savePreferences(): void
    {
        $this->validate([
            'channels.*.*' => ['boolean'],
            'quietStart' => ['nullable', 'date_format:H:i', 'required_with:quietEnd'],
            'quietEnd' => ['nullable', 'date_format:H:i', 'required_with:quietStart'],
            'timezone' => ['required', 'timezone:all'],
        ]);

        $user = auth()->user()->fresh();
        $prefs = $user->user_preferences ?? [];
        $prefs['notifications'] = [
            'types' => collect(NotificationPreferences::TYPES)->map(fn ($label, $type) => collect(NotificationPreferences::CHANNELS)
                ->map(fn ($name, $channel) => (bool) ($this->channels[$type][$channel] ?? true))->all())->all(),
            'quiet_hours' => $this->quietStart ? ['start' => $this->quietStart, 'end' => $this->quietEnd, 'timezone' => $this->timezone] : null,
        ];
        $user->update(['user_preferences' => $prefs]);

        Flux::modal('preferences')->close();
        $this->dispatch('preferences-saved');
    }
}; ?>

<div class="mx-auto max-w-5xl space-y-6">
    <div class="card flex flex-wrap items-center gap-4 p-5 sm:p-6">
        <x-page-header icon="signal" title="Followly Radar" subtitle="Watch creators, keywords and topics, and hear about breaking posts first." class="min-w-0 flex-1 basis-72" />
        <div class="flex shrink-0 flex-wrap items-center gap-3">
            <flux:switch wire:model.live="alertsEnabled" :label="$alertsEnabled ? 'Radar On' : 'Radar Off'" align="left" />
            <flux:button variant="primary" icon="plus" wire:click="startAdd('{{ $this::TABS[$tab] ?? 'keyword' }}')">Add Alert</flux:button>
        </div>
    </div>

    <nav class="flex gap-6 overflow-x-auto border-b border-zinc-200 text-sm font-medium" aria-label="Radar sections">
        @foreach (['all' => 'All Alerts', 'creators' => 'Creators', 'topics' => 'Topics', 'keywords' => 'Keywords'] as $key => $label)
            <button type="button" wire:click="$set('tab', '{{ $key }}')" @class([
                '-mb-px shrink-0 border-b-2 pb-3 transition',
                'border-accent text-zinc-900' => $tab === $key,
                'border-transparent text-zinc-500 hover:text-zinc-800' => $tab !== $key,
            ]) @if ($tab === $key) aria-current="page" @endif>{{ $label }}</button>
        @endforeach
    </nav>

    <div class="grid gap-6 lg:grid-cols-3">
        <section class="card min-w-0 p-5 sm:p-6 lg:col-span-2" aria-labelledby="my-radar">
            <h2 id="my-radar" class="font-display text-lg font-semibold text-zinc-900">My Radar</h2>

            @unless ($alertsEnabled)
                <flux:callout icon="bell-slash" color="amber" class="mt-4" text="Radar is off. Your alerts are kept, but you won't be notified until you switch Radar on." />
            @endunless

            <ul class="mt-4 space-y-2">
                @forelse ($this->radars as $radar)
                    <li wire:key="radar-{{ $radar->id }}" @class(['flex items-center gap-3 rounded-2xl border border-zinc-200/70 bg-white px-3 py-2.5', 'opacity-60' => ! $radar->enabled])>
                        <span class="flex size-9 shrink-0 items-center justify-center rounded-full bg-accent/15 text-accent">
                            <flux:icon :icon="['creator' => 'user', 'keyword' => 'hashtag', 'topic' => 'tag'][$radar->type->value]" class="size-5" />
                        </span>
                        <div class="min-w-0 flex-1">
                            <p class="flex items-center gap-2 truncate font-semibold text-zinc-900">
                                {{ $radar->label }}
                                @if ($radar->type === RadarType::Topic && in_array((int) $radar->target, $this->spiking, true))
                                    <flux:badge size="sm" color="red" icon="fire">Breaking</flux:badge>
                                @endif
                            </p>
                            <p class="truncate text-xs text-zinc-500">
                                {{ Str::ucfirst($radar->type->value) }} ·
                                {{ $radar->platforms?->isNotEmpty() ? $radar->platforms->map->label()->join(', ') : 'All platforms' }}
                            </p>
                        </div>
                        <flux:switch :checked="$radar->enabled" wire:click="toggle({{ $radar->id }})" aria-label="Alert for {{ $radar->label }}" />
                        <flux:dropdown align="end">
                            <flux:button variant="ghost" size="sm" icon="ellipsis-horizontal" aria-label="Options for {{ $radar->label }}" />
                            <flux:menu>
                                @if ($radar->type === RadarType::Keyword)
                                    <flux:menu.item icon="pencil-square" wire:click="startRename({{ $radar->id }})">Edit</flux:menu.item>
                                @endif
                                <flux:menu.item icon="trash" variant="danger" wire:click="remove({{ $radar->id }})" wire:confirm="Delete the alert for “{{ $radar->label }}”?">Delete</flux:menu.item>
                            </flux:menu>
                        </flux:dropdown>
                    </li>
                @empty
                    <li class="rounded-2xl border border-dashed border-zinc-300 px-4 py-6 text-center text-sm text-zinc-500">
                        Nothing on your radar yet. Add a creator, keyword or topic.
                    </li>
                @endforelse
            </ul>
        </section>

        <section class="card min-w-0 space-y-4 p-5 sm:p-6" aria-labelledby="smart-notifications">
            <h2 id="smart-notifications" class="font-display text-lg font-semibold text-zinc-900">Smart Notifications</h2>
            <p class="text-sm text-zinc-500">
                One alert per post, however many of your rules it matches. Posts far above a creator's usual engagement, and topics that suddenly spike, are flagged
                <flux:badge size="sm" color="red" icon="fire">Breaking</flux:badge>.
            </p>
            <p class="text-sm text-zinc-500">
                At most {{ config('notifications.push.max_per_hour') }} pushes an hour{{ $quietStart ? ", none from {$quietStart} to {$quietEnd}" : '' }}; the rest wait in your digest.
            </p>
            <div class="flex flex-wrap items-center gap-3">
                <flux:modal.trigger name="preferences">
                    <flux:button icon="adjustments-horizontal">Delivery preferences</flux:button>
                </flux:modal.trigger>
                <x-saved-message on="preferences-saved" />
            </div>
        </section>
    </div>

    <div class="space-y-4">
        @forelse ($this->alerts as $alert)
            @continue(! $alert->post)
            @php($post = $alert->post)
            <div wire:key="alert-{{ $alert->id }}" class="card p-4 sm:p-5">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span class="flex flex-wrap items-center gap-2">
                        @if ($alert->data['breaking'] ?? false)
                            <flux:badge color="red" icon="fire">Breaking</flux:badge>
                        @endif
                        <span class="rounded-full bg-accent px-3 py-1 text-xs font-semibold text-white">{{ $alert->data['keywords'][0] }}</span>
                    </span>
                    <span class="rounded-full bg-accent/15 px-3 py-1 text-xs font-medium text-accent">Matched: {{ implode(', ', $alert->data['keywords']) }}</span>
                </div>
                <x-post-card :post="$post" class="mt-1 border-0! bg-transparent! p-0! shadow-none!" />
                @if ($post->permalink)
                    <div class="mt-3 flex justify-end">
                        <flux:button size="sm" variant="primary" :href="$post->permalink" target="_blank" icon:trailing="arrow-top-right-on-square">
                            {{ $post->duration ? 'Watch' : 'View' }} on {{ $post->platform->label() }}
                        </flux:button>
                    </div>
                @endif
            </div>
        @empty
            <div class="card p-8 text-center">
                <flux:icon.signal class="mx-auto size-10 text-accent" />
                <p class="mt-3 font-semibold text-zinc-900">No alerts yet</p>
                <p class="mt-1 text-sm text-zinc-500">When a new post matches your radar, it shows up here.</p>
            </div>
        @endforelse

        <flux:pagination :paginator="$this->alerts" />
    </div>

    <flux:modal name="radar" class="w-full max-w-md">
        <form wire:submit="save" class="space-y-5">
            <div>
                <flux:heading size="lg">{{ $editingId ? 'Edit keyword alert' : 'Add Alert' }}</flux:heading>
                <flux:text class="mt-1">Get notified when a new post matches.</flux:text>
            </div>

            @unless ($editingId)
                <flux:radio.group wire:model.live="type" label="Watch" variant="segmented">
                    <flux:radio value="keyword" label="Keyword" />
                    <flux:radio value="creator" label="Creator" />
                    <flux:radio value="topic" label="Topic" />
                </flux:radio.group>
            @endunless

            @if ($type === 'creator')
                <flux:select wire:model="creatorId" label="Creator" placeholder="Choose a creator you follow">
                    @foreach ($this->creatorOptions as $id => $name)
                        <flux:select.option :value="$id">{{ $name }}</flux:select.option>
                    @endforeach
                </flux:select>
            @elseif ($type === 'topic')
                <flux:select wire:model="topicId" label="Topic" placeholder="Choose a topic">
                    @foreach ($this->topicOptions as $id => $name)
                        <flux:select.option :value="$id">{{ $name }}</flux:select.option>
                    @endforeach
                </flux:select>
            @else
                <flux:input wire:model="keyword" label="Keyword" description="Whole words, any capitalisation." placeholder="e.g. Bitcoin" maxlength="50" autocomplete="off" />
            @endif

            <flux:checkbox.group wire:model="platforms" label="Platforms" description="Leave empty to watch every platform.">
                <div class="grid grid-cols-2 gap-2">
                    @foreach (Platform::cases() as $platform)
                        <flux:checkbox :value="$platform->value" :label="$platform->label()" />
                    @endforeach
                </div>
            </flux:checkbox.group>

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">{{ $editingId ? 'Save' : 'Add alert' }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="preferences" class="w-full max-w-lg">
        <form wire:submit="savePreferences" class="space-y-5">
            <div>
                <flux:heading size="lg">Delivery preferences</flux:heading>
                <flux:text class="mt-1">Choose how each kind of notification reaches you. Switches in Settings still apply to everything.</flux:text>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="text-start text-xs text-zinc-500">
                            <th class="py-2 text-start font-medium">Type</th>
                            @foreach (NotificationPreferences::CHANNELS as $name)
                                <th class="px-2 py-2 text-center font-medium">{{ $name }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100">
                        @foreach (NotificationPreferences::TYPES as $prefType => $label)
                            <tr wire:key="pref-{{ $prefType }}">
                                <td class="py-2.5 text-zinc-700">{{ $label }}</td>
                                @foreach (NotificationPreferences::CHANNELS as $channel => $name)
                                    <td class="px-2 py-2.5 text-center">
                                        <flux:checkbox wire:model="channels.{{ $prefType }}.{{ $channel }}" aria-label="{{ $label }}: {{ $name }}" class="inline-flex" />
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <flux:fieldset legend="Quiet hours" description="No pushes in this window; they go to your digest instead.">
                <div class="grid grid-cols-2 gap-3">
                    <flux:input type="time" wire:model="quietStart" label="From" />
                    <flux:input type="time" wire:model="quietEnd" label="To" />
                </div>
                <flux:input wire:model="timezone" label="Timezone" class="mt-3" placeholder="e.g. Asia/Kuwait" />
            </flux:fieldset>

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">Save preferences</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
