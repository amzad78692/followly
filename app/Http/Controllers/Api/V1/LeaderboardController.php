<?php

namespace App\Http\Controllers\Api\V1;

use App\Discovery\LeaderboardRanker;
use App\Enums\Platform;
use App\Http\Api\Marks;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\CollectionResource;
use App\Http\Resources\V1\InfluencerResource;
use App\Http\Resources\V1\TopicResource;
use App\Models\Collection;
use App\Models\Country;
use App\Models\Influencer;
use App\Models\Taxonomy;
use App\Models\Topic;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The Creator Leaderboard: the same lists as pages/leaderboard on the website. Creator ranks come
 * from creator_ranks, rebuilt every night by `influencers:rank --leaderboard` (LeaderboardRanker).
 */
#[Group('Pulse and Leaderboard', 'Followly Pulse and the Creator Leaderboard.', weight: 12)]
class LeaderboardController extends Controller
{
    public const TABS = ['creators' => 'Top Creators', 'collections' => 'Top Collections', 'topics' => 'Top Topics'];

    /** Sort key => [creator_ranks column, label], as on the website. */
    public const SORTS = [
        'followers' => ['followers', 'Combined followers'],
        'engagement' => ['engagement_rate', 'Engagement rate'],
        'growth7' => ['growth_7d', 'Growth (7 days)'],
        'growth30' => ['growth_30d', 'Growth (30 days)'],
    ];

    /** pages/leaderboard LIMIT: the top 50 of each list, not paginated. */
    public const LIMIT = 50;

    /**
     * The top 50 of one tab: creators (sorted by followers, engagement, growth7 or growth30, and
     * narrowed by platform, category slug and country ISO2), public collections by followers, or
     * topics by followers. Creators without a value for the sort are left out.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tab' => ['nullable', Rule::in(array_keys(LeaderboardController::TABS))],
            'sort' => ['nullable', Rule::in(array_keys(LeaderboardController::SORTS))],
            'platform' => ['nullable', Rule::enum(Platform::class)],
            'category' => ['nullable', 'string', Rule::exists('taxonomies', 'slug')->where('type', 'category')],
            'country' => ['nullable', 'string', 'size:2', Rule::exists('countries', 'iso2')],
        ]);

        $tab = $validated['tab'] ?? 'creators';
        $sort = $validated['sort'] ?? 'followers';

        $data = match ($tab) {
            'creators' => $this->creators($request, $validated, $sort),
            'collections' => $this->collections($request),
            'topics' => $this->topics($request),
        };

        return response()->json([
            'data' => $data,
            'meta' => [
                'tab' => $tab,
                'sort' => $sort,
                'tabs' => collect(self::TABS)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
                'sorts' => collect(self::SORTS)->map(fn ($sort, $key) => ['key' => $key, 'label' => $sort[1]])->values(),
                'ranked_at' => $tab === 'creators' ? $this->rankedAt() : null,
                'limit' => self::LIMIT,
            ],
        ]);
    }

    protected function creators(Request $request, array $validated, string $sort): array
    {
        $column = self::SORTS[$sort][0];
        $categoryId = filled($validated['category'] ?? null) ? Taxonomy::where('type', 'category')->where('slug', $validated['category'])->value('id') : null;
        $countryId = filled($validated['country'] ?? null) ? Country::where('iso2', $validated['country'])->value('id') : null;

        $ranks = DB::table('creator_ranks')
            ->where('platform', $validated['platform'] ?? LeaderboardRanker::ALL)
            ->when($categoryId, fn ($q, $id) => $q->where('category_id', $id))
            ->when($countryId, fn ($q, $id) => $q->where('country_id', $id))
            ->whereNotNull($column)
            ->orderByDesc($column)
            ->orderBy('influencer_id')
            ->limit(self::LIMIT)
            ->get();

        $influencers = Influencer::with(['country', 'category', 'media'])->whereIn('id', $ranks->pluck('influencer_id'))->get()->keyBy('id');
        Marks::influencers($influencers->values(), $request->user());

        return $ranks->filter(fn ($rank) => isset($influencers[$rank->influencer_id]))
            ->values()
            ->map(fn ($rank, $i) => [
                'position' => $i + 1,
                'followers' => $rank->followers === null ? null : (int) $rank->followers,
                'engagement_rate' => $rank->engagement_rate === null ? null : round((float) $rank->engagement_rate, 2),
                'growth_7d' => $rank->growth_7d === null ? null : round((float) $rank->growth_7d, 1),
                'growth_30d' => $rank->growth_30d === null ? null : round((float) $rank->growth_30d, 1),
                'influencer' => (new InfluencerResource($influencers[$rank->influencer_id]))->resolve($request),
            ])
            ->all();
    }

    protected function collections(Request $request): array
    {
        $user = $request->user();
        $collections = Collection::where('is_public', true)->visibleTo($user)
            ->with(['user', 'media'])
            ->withCount('influencers')
            ->orderByDesc('followers_count')
            ->orderByDesc('influencers_count')
            ->limit(self::LIMIT)
            ->get();

        $followed = $user->followedCollections()->whereIn('collections.id', $collections->modelKeys())->pluck('collections.id')->flip();
        $collections->each(fn (Collection $collection) => $collection->setAttribute('following', $followed->has($collection->id)));

        return $collections->values()->map(fn (Collection $collection, $i) => [
            'position' => $i + 1,
            'collection' => (new CollectionResource($collection))->resolve($request),
        ])->all();
    }

    protected function topics(Request $request): array
    {
        $topics = Topic::withCount(['followers', 'posts', 'influencers'])
            ->orderByDesc('followers_count')
            ->orderByDesc('posts_count')
            ->orderBy('name')
            ->limit(self::LIMIT)
            ->get();

        return Marks::topics($topics, $request->user())->values()->map(fn (Topic $topic, $i) => [
            'position' => $i + 1,
            'topic' => (new TopicResource($topic))->resolve($request),
        ])->all();
    }

    protected function rankedAt(): ?string
    {
        $at = DB::table('creator_ranks')->max('ranked_at');

        return $at ? Carbon::parse($at)->utc()->toIso8601ZuluString() : null;
    }
}
