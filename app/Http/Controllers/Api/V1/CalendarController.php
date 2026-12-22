<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Platform;
use App\Http\Api\Marks;
use App\Http\Api\Pagination;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\InfluencerResource;
use App\Http\Resources\V1\PostResource;
use App\Models\Collection;
use App\Models\InfluencerAccount;
use App\Models\Post;
use App\Models\User;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The Activity Calendar: how many posts the user's creators made each day, by platform, the
 * posts of one day, and scheduled YouTube premieres and streams. The same rules as
 * pages/calendar: posts from followed creators, filtered by creator, platform or one of the
 * user's own or followed collections. Days are in the app's time zone, as on the website.
 */
#[Group('Calendar', 'Post counts per day, a day\'s posts and upcoming premieres.', weight: 20)]
class CalendarController extends Controller
{
    /** A month view with its leading and trailing weeks fits in 42 days. */
    public const MAX_DAYS = 42;

    /**
     * Post counts per day from `from` to `to` (at most 42 days; this month by default), only
     * days with posts, plus upcoming premieres and streams and the filter choices in `meta`.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            ...$this->filterRules(),
        ]);
        $user = $request->user();

        $from = isset($validated['from']) ? CarbonImmutable::parse($validated['from']) : today()->toImmutable()->startOfMonth();
        $to = isset($validated['to']) ? CarbonImmutable::parse($validated['to']) : $from->endOfMonth()->startOfDay();
        if ($to->lt($from) || $from->diffInDays($to) >= self::MAX_DAYS) {
            throw ValidationException::withMessages(['to' => 'Ask for at most '.self::MAX_DAYS.' days at a time, ending after the start.']);
        }

        $collection = $this->collection($user, $validated['collection'] ?? null);

        $days = $this->postsQuery($user, $validated, $collection)->reorder()
            ->whereBetween('published_at', [$from->startOfDay(), $to->endOfDay()])
            ->get(['platform', 'published_at'])
            ->groupBy(fn (Post $post) => $post->published_at->toDateString())
            ->sortKeys()
            ->map(fn ($posts, $date) => [
                'date' => $date,
                'total' => $posts->count(),
                'platforms' => $posts->countBy(fn (Post $post) => $post->platform->value)->sortDesc()->all(),
            ])
            ->values();

        return response()->json([
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'days' => $days,
                'upcoming' => $this->upcoming($request, $user, $validated, $collection),
            ],
            'meta' => [
                'today' => today()->toDateString(),
                'creators' => $user->followedInfluencers()->orderBy('name')->get(['influencers.id', 'influencers.name'])
                    ->map(fn ($i) => ['id' => $i->id, 'name' => $i->name])->values(),
                'collections' => $this->collections($user)->map(fn (Collection $c) => ['id' => $c->id, 'name' => $c->name])->values(),
                'platforms' => collect(Platform::cases())->map(fn (Platform $p) => $p->value)->values(),
            ],
        ]);
    }

    /**
     * One day's posts with the same filters, newest first.
     */
    public function posts(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            ...$this->filterRules(),
        ]);
        $user = $request->user();
        $day = CarbonImmutable::parse($validated['date']);

        $page = Pagination::paginate(
            $this->postsQuery($user, $validated, $this->collection($user, $validated['collection'] ?? null))->reorder()
                ->whereBetween('published_at', [$day->startOfDay(), $day->endOfDay()])
                ->orderByDesc('published_at')->orderByDesc('id'),
            $request,
        );

        Marks::posts($page->getCollection(), $user);

        return Pagination::response($page, PostResource::class);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    protected function filterRules(): array
    {
        return [
            'creator' => ['nullable', 'integer'],
            'platform' => ['nullable', Rule::enum(Platform::class)],
            'collection' => ['nullable', 'integer'],
        ];
    }

    /**
     * Followed creators' posts with the filters applied.
     *
     * @param  array<string, mixed>  $filters
     */
    protected function postsQuery(User $user, array $filters, ?Collection $collection): Builder
    {
        return Post::feedFor($user)
            ->when($filters['creator'] ?? null, fn (Builder $q, $creator) => $q->where('influencer_id', $creator))
            ->when($filters['platform'] ?? null, fn (Builder $q, $platform) => $q->where('platform', $platform))
            ->when($collection, fn (Builder $q, Collection $c) => $q->whereIn('influencer_id', $c->influencers()->select('influencers.id')));
    }

    /**
     * Scheduled YouTube premieres and streams from the last sync, soonest first. Only start times
     * the platform gave are stored, so nothing here is guessed.
     *
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    protected function upcoming(Request $request, User $user, array $filters, ?Collection $collection): array
    {
        if (($filters['platform'] ?? null) && $filters['platform'] !== Platform::YouTube->value) {
            return [];
        }

        return InfluencerAccount::query()
            ->whereNotNull('upcoming')
            ->whereIn('id', $user->follows()->join('follow_accounts', 'follow_accounts.follow_id', '=', 'follows.id')->select('follow_accounts.influencer_account_id'))
            ->when($filters['creator'] ?? null, fn (Builder $q, $creator) => $q->where('influencer_id', $creator))
            ->when($collection, fn (Builder $q, Collection $c) => $q->whereIn('influencer_id', $c->influencers()->select('influencers.id')))
            ->with('influencer.media')
            ->get()
            ->flatMap(fn (InfluencerAccount $account) => collect($account->upcoming)->map(fn (array $item) => [
                'external_id' => $item['external_id'],
                'title' => $item['title'],
                'url' => $item['permalink'],
                'starts_at' => CarbonImmutable::parse($item['starts_at']),
                'influencer' => $account->influencer,
            ]))
            ->filter(fn (array $item) => $item['starts_at']->isFuture())
            ->sortBy('starts_at')
            ->values()
            ->map(fn (array $item) => [
                ...$item,
                'starts_at' => $item['starts_at']->toIso8601ZuluString(),
                'influencer' => $item['influencer'] ? (new InfluencerResource($item['influencer']))->resolve($request) : null,
            ])
            ->all();
    }

    /**
     * @return \Illuminate\Support\Collection<int, Collection>
     */
    protected function collections(User $user)
    {
        return $user->collections()->orderBy('name')->get(['id', 'name'])
            ->merge($user->followedCollections()->orderBy('name')->get(['collections.id', 'collections.name']));
    }

    /** Only the user's own or followed collections can filter. */
    protected function collection(User $user, ?int $id): ?Collection
    {
        return $id ? $this->collections($user)->firstWhere('id', $id) : null;
    }
}
