<?php

namespace App\Http\Controllers\Api\V1;

use App\Discovery\Pulse;
use App\Enums\Platform;
use App\Enums\RadarType;
use App\Http\Api\Marks;
use App\Http\Api\Pagination;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\InfluencerResource;
use App\Http\Resources\V1\NotificationResource;
use App\Http\Resources\V1\RadarResource;
use App\Http\Resources\V1\TopicResource;
use App\Models\Influencer;
use App\Models\Post;
use App\Models\Radar;
use App\Models\Topic;
use App\Models\User;
use App\Notifications\NotificationPreferences;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Radar: alerts about creators, topics and keywords, the alerts they raised, and the Smart
 * Notifications preferences. The same rules as pages/radar on the website.
 */
#[Group('Radar', 'Alerts about creators, topics and keywords, and Smart Notifications preferences.', weight: 9)]
class RadarController extends Controller
{
    /** pages/radar MAX_PER_TYPE: most radars of each type. */
    public const MAX_PER_TYPE = 20;

    /** Radar types, as the website's tabs (creators, topics, keywords) filter them. */
    public const TYPES = ['creator', 'topic', 'keyword'];

    /** Topics offered when adding a topic radar, as on the website. */
    public const TOPIC_OPTIONS = 200;

    /**
     * The user's radars, oldest first, optionally of one type. Not paginated: at most 20 a type.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate(['type' => ['nullable', Rule::in(RadarController::TYPES)]]);
        $user = $request->user();

        $radars = $user->radars()->when($validated['type'] ?? null, fn (Builder $q, $type) => $q->where('type', $type))->oldest()->orderBy('id')->get();

        return response()->json([
            'data' => RadarResource::collection($this->labelled($radars, $user))->resolve($request),
            'meta' => [
                'alerts_enabled' => (bool) $user->alerts_enabled,
                'max_per_type' => self::MAX_PER_TYPE,
                'counts' => collect(self::TYPES)->mapWithKeys(fn ($type) => [$type => $user->radars()->where('type', $type)->count()]),
            ],
        ]);
    }

    /**
     * Add a radar: a keyword (2–50 characters), a creator (influencer_id) or a topic (topic_id),
     * optionally on some platforms only (none means every platform).
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $validated = $this->validated($request, $request->input('type'));
        $type = $validated['type'];
        $field = $this->field($type);
        $target = $this->target($type, $validated);

        if ($this->taken($user, $type, $target)) {
            throw ValidationException::withMessages([$field => 'You already watch this.']);
        }

        if ($user->radars()->where('type', $type)->count() >= self::MAX_PER_TYPE) {
            throw ValidationException::withMessages([$field => 'You can have up to '.self::MAX_PER_TYPE.' of these. Remove one first.']);
        }

        $radar = $user->radars()->create(['type' => $type, 'target' => $target, 'platforms' => ($validated['platforms'] ?? null) ?: null]);

        return (new RadarResource($this->labelled(collect([$radar->refresh()]), $user)->first()))->response()->setStatusCode(201);
    }

    /**
     * Switch a radar on or off, change its platforms, or rename a keyword radar.
     */
    public function update(Request $request, int $radar): RadarResource
    {
        $user = $request->user();
        $radar = Radar::whereBelongsTo($user)->findOrFail($radar);

        $validated = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'platforms' => ['sometimes', 'nullable', 'array'],
            'platforms.*' => [Rule::enum(Platform::class)],
            // Keyword radars only: the others are named after their creator or topic.
            'keyword' => ['sometimes', 'string', 'min:2', 'max:50'],
        ]);

        if (isset($validated['keyword']) && $radar->type !== RadarType::Keyword) {
            throw ValidationException::withMessages(['keyword' => 'Only keyword alerts can be renamed.']);
        }

        if (isset($validated['keyword'])) {
            $keyword = Str::squish($validated['keyword']);

            if ($this->taken($user, 'keyword', $keyword, except: $radar->id)) {
                throw ValidationException::withMessages(['keyword' => 'You already watch this.']);
            }

            $radar->target = $keyword;
        }

        if (array_key_exists('platforms', $validated)) {
            $radar->platforms = $validated['platforms'] ?: null;
        }

        if (array_key_exists('enabled', $validated)) {
            $radar->enabled = $validated['enabled'];
        }

        $radar->save();

        return new RadarResource($this->labelled(collect([$radar]), $user)->first());
    }

    public function destroy(Request $request, int $radar): Response
    {
        $request->user()->radars()->findOrFail($radar)->delete();

        return response()->noContent();
    }

    /**
     * Radar alerts, newest first, each with the post it matched. type keeps alerts raised by one
     * kind of radar; alerts from before Radar count as keyword alerts.
     */
    public function alerts(Request $request): JsonResponse
    {
        $validated = $request->validate(['type' => ['nullable', Rule::in([...RadarController::TYPES, 'breaking'])]]);
        $kind = $validated['type'] ?? null;

        $page = Pagination::paginate(
            $request->user()->notifications()->getQuery()->reorder()
                ->where('type', 'keyword-alert')
                ->when($kind, fn ($q) => $q->where(fn ($q) => match ($kind) {
                    'breaking' => $q->where('data->breaking', true),
                    'keyword' => $q->whereJsonContains('data->kinds', $kind)->orWhereNull('data->kinds'),
                    default => $q->whereJsonContains('data->kinds', $kind),
                }))
                ->orderByDesc('created_at')->orderByDesc('id'),
            $request,
        );

        $alerts = $page->getCollection();
        $posts = Post::visible()->with(['influencer.media', 'account'])->whereKey($alerts->pluck('data.post_id')->filter())->get()->keyBy('id');
        Marks::posts($posts->values(), $request->user());

        $alerts->each(fn ($alert) => $alert->setRelation('post', $posts[$alert->data['post_id'] ?? 0] ?? null));

        return Pagination::response($page, NotificationResource::class);
    }

    /**
     * Topics spiking right now: a topic radar on one of these alerts as Breaking.
     */
    public function spiking(Request $request): JsonResponse
    {
        $ids = Pulse::spikingTopicIds();
        $topics = Topic::whereKey($ids)->get()->sortBy(fn (Topic $topic) => array_search($topic->id, $ids))->values();

        return response()->json(['data' => TopicResource::collection(Marks::topics($topics, $request->user()))->resolve($request)]);
    }

    /**
     * Choices when adding a radar: the creators the user follows and topics (featured first).
     */
    public function options(Request $request): JsonResponse
    {
        $creators = $request->user()->followedInfluencers()->with('media')->orderBy('name')->get()
            ->each->setAttribute('following', true);

        $topics = Topic::orderByDesc('is_featured')->orderBy('name')->limit(self::TOPIC_OPTIONS)->get(['id', 'name', 'slug', 'icon', 'is_featured']);

        return response()->json(['data' => [
            'creators' => InfluencerResource::collection($creators)->resolve($request),
            'topics' => $topics->map(fn (Topic $topic) => ['id' => $topic->id, 'name' => $topic->name, 'slug' => $topic->slug, 'icon' => $topic->icon])->values(),
        ]]);
    }

    /**
     * Smart Notifications: alerts on or off, which types reach which channels, and quiet hours.
     */
    public function preferences(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->preferencesOf($request->user())]);
    }

    /**
     * Change any of alerts_enabled, types (type => channel => bool, only the ones sent change)
     * and quiet_hours ({start, end, timezone} in H:i, or null to turn them off).
     */
    public function updatePreferences(Request $request): JsonResponse
    {
        $types = array_keys(NotificationPreferences::TYPES);
        $channels = array_keys(NotificationPreferences::CHANNELS);

        $validated = $request->validate([
            'alerts_enabled' => ['sometimes', 'boolean'],
            'types' => ['sometimes', 'array:'.implode(',', $types)],
            ...collect($types)->mapWithKeys(fn ($type) => ["types.{$type}" => ['sometimes', 'array:'.implode(',', $channels)]])->all(),
            'types.*.*' => ['boolean'],
            'quiet_hours' => ['sometimes', 'nullable', 'array'],
            'quiet_hours.start' => ['required_with:quiet_hours', 'date_format:H:i'],
            'quiet_hours.end' => ['required_with:quiet_hours', 'date_format:H:i'],
            'quiet_hours.timezone' => ['required_with:quiet_hours', 'timezone:all'],
        ]);

        $user = $request->user()->fresh();
        $current = $this->preferencesOf($user);

        $prefs = $user->user_preferences ?? [];
        $prefs['notifications'] = [
            'types' => collect($current['types'])->map(fn ($byChannel, $type) => collect($byChannel)
                ->map(fn ($on, $channel) => (bool) ($validated['types'][$type][$channel] ?? $on))->all())->all(),
            'quiet_hours' => array_key_exists('quiet_hours', $validated)
                ? ($validated['quiet_hours'] ? collect($validated['quiet_hours'])->only(['start', 'end', 'timezone'])->all() : null)
                : $current['quiet_hours'],
        ];

        $user->user_preferences = $prefs;

        if (array_key_exists('alerts_enabled', $validated)) {
            $user->alerts_enabled = $validated['alerts_enabled'];
        }

        $user->save();

        return response()->json(['data' => $this->preferencesOf($user)]);
    }

    /**
     * @return array{alerts_enabled: bool, types: array<string, array<string, bool>>, quiet_hours: ?array}
     */
    protected function preferencesOf(User $user): array
    {
        $saved = $user->user_preferences['notifications'] ?? [];

        return [
            'alerts_enabled' => (bool) $user->alerts_enabled,
            'types' => collect(NotificationPreferences::TYPES)->map(fn ($label, $type) => collect(NotificationPreferences::CHANNELS)
                ->map(fn ($name, $channel) => (bool) ($saved['types'][$type][$channel] ?? true))->all())->all(),
            'quiet_hours' => ($saved['quiet_hours'] ?? null) ?: null,
            // Where quiet hours start from when none are saved: the phone's last known time zone.
            'default_timezone' => $user->deviceTokens()->whereNotNull('timezone')->latest('last_seen_at')->value('timezone') ?? config('app.timezone'),
            'labels' => [
                'types' => NotificationPreferences::TYPES,
                'channels' => NotificationPreferences::CHANNELS,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function validated(Request $request, mixed $type): array
    {
        $request->merge(['keyword' => is_string($request->input('keyword')) ? Str::squish($request->input('keyword')) : $request->input('keyword')]);

        return $request->validate([
            'type' => ['required', Rule::enum(RadarType::class)],
            'platforms' => ['nullable', 'array'],
            'platforms.*' => [Rule::enum(Platform::class)],
            ...match ($type) {
                'keyword' => ['keyword' => ['required', 'string', 'min:2', 'max:50']],
                'creator' => ['influencer_id' => ['required', 'integer', Rule::exists('influencers', 'id')]],
                'topic' => ['topic_id' => ['required', 'integer', Rule::exists('topics', 'id')]],
                default => [],
            },
        ]);
    }

    protected function field(string $type): string
    {
        return ['keyword' => 'keyword', 'creator' => 'influencer_id', 'topic' => 'topic_id'][$type];
    }

    protected function target(string $type, array $validated): string
    {
        return (string) $validated[$this->field($type)];
    }

    protected function taken(User $user, string $type, string $target, ?int $except = null): bool
    {
        return $user->radars()->where('type', $type)->where('target', $target)
            ->when($except, fn ($q, $id) => $q->whereKeyNot($id))->exists();
    }

    /**
     * Give each radar its label, its creator (creator radars) and the Breaking flag (topic radars).
     *
     * @param  Collection<int, Radar>  $radars
     * @return Collection<int, Radar>
     */
    protected function labelled(Collection $radars, User $user): Collection
    {
        $creators = Influencer::with('media')->whereKey($radars->where('type', RadarType::Creator)->pluck('target'))->get()->keyBy('id');
        $topics = Topic::whereKey($radars->where('type', RadarType::Topic)->pluck('target'))->pluck('name', 'id');
        $spiking = $radars->contains('type', RadarType::Topic) ? array_flip(Pulse::spikingTopicIds()) : [];

        Marks::influencers($creators->values(), $user);

        return $radars->each(function (Radar $radar) use ($creators, $topics, $spiking) {
            $influencer = $radar->type === RadarType::Creator ? ($creators[(int) $radar->target] ?? null) : null;

            $radar->label = match ($radar->type) {
                RadarType::Keyword => $radar->target,
                RadarType::Creator => $influencer?->name ?? 'Removed creator',
                RadarType::Topic => $topics[(int) $radar->target] ?? 'Removed topic',
            };
            $radar->influencer = $influencer;
            $radar->breaking = $radar->type === RadarType::Topic && isset($spiking[(int) $radar->target]);
        });
    }
}
