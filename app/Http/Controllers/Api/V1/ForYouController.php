<?php

namespace App\Http\Controllers\Api\V1;

use App\Discovery\Recommendations;
use App\Enums\Platform;
use App\Enums\PostType;
use App\Feed\SmartFeed;
use App\Http\Api\Marks;
use App\Http\Api\Pagination;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\InfluencerResource;
use App\Http\Resources\V1\PostResource;
use App\Http\Resources\V1\TopicResource;
use App\Models\Influencer;
use App\Models\Topic;
use App\Models\User;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * For You, with the same rules as the website's /for-you: posts from followed creators and
 * followed topics, ranked by the user's Recommendation Controls; the onboarding that picks the
 * first topics and creators; and the controls themselves.
 */
#[Group('For You', 'The personal mix and its onboarding.', weight: 4)]
class ForYouController extends Controller
{
    public const MIXES = ['followed', 'balanced', 'discovery'];

    public const FRESHNESS = ['latest', 'relevant'];

    /**
     * The posts. filter: all (default), following, recommended or topics (with topic_id for one).
     */
    public function index(Request $request, SmartFeed $smartFeed): JsonResponse
    {
        $validated = $request->validate([
            'filter' => ['nullable', Rule::in(SmartFeed::FILTERS)],
            'topic_id' => ['nullable', 'integer'],
        ]);

        $filter = $validated['filter'] ?? 'all';
        $topicId = $filter === 'topics' ? ($validated['topic_id'] ?? null) : null;

        $page = Pagination::paginateRanked($smartFeed->personalized($request->user(), $filter, $topicId), $request);
        Marks::posts($page->getCollection(), $request->user());

        return Pagination::response($page, PostResource::class);
    }

    /**
     * Everything around the posts: whether to show onboarding, the match score, followed and
     * suggested topics, suggested creators and the Recommendation Controls.
     */
    public function overview(Request $request, SmartFeed $smartFeed, Recommendations $recommendations): array
    {
        $user = $request->user();
        $followed = $user->followedTopics()->orderBy('name')->get();

        $suggested = Topic::whereNotIn('id', $followed->pluck('id'))->withCount('followers')
            ->orderByDesc('is_featured')->orderByDesc('followers_count')->limit(8)->get();

        return ['data' => [
            'onboarding' => $this->needsOnboarding($user),
            'match_percent' => $smartFeed->matchPercent($user),
            'followed_topics' => TopicResource::collection(Marks::topics($followed, $user)),
            'suggested_topics' => TopicResource::collection(Marks::topics($suggested, $user)),
            'recommended_creators' => InfluencerResource::collection(Marks::influencers($recommendations->for($user, 5), $user)),
            'preferences' => $this->preferences($user),
        ]];
    }

    public function updatePreferences(Request $request): array
    {
        $validated = $request->validate([
            'content_mix' => ['sometimes', Rule::in(ForYouController::MIXES)],
            'freshness' => ['sometimes', Rule::in(ForYouController::FRESHNESS)],
            'post_types' => ['sometimes', 'array'],
            'post_types.*' => [Rule::enum(PostType::class)],
            'platforms' => ['sometimes', 'array'],
            'platforms.*' => [Rule::enum(Platform::class)],
        ]);

        $this->savePreferences($request->user(), collect($validated)->map(fn ($value) => is_array($value) ? array_values($value) : $value)->all());

        return ['data' => $this->preferences($request->user()->refresh())];
    }

    /**
     * Choices for the onboarding screen: popular topics, and creators in the picked topics.
     */
    public function onboardingChoices(Request $request): array
    {
        $validated = $request->validate(['topic_ids' => ['nullable', 'array'], 'topic_ids.*' => ['integer']]);
        $user = $request->user();
        $picked = $validated['topic_ids'] ?? [];

        $topics = Topic::withCount('followers')->orderByDesc('is_featured')->orderByDesc('followers_count')->orderBy('name')->limit(24)->get();

        $creators = Influencer::with('media')
            ->when($picked, fn ($q) => $q->whereHas('topics', fn ($q) => $q->whereKey($picked)))
            ->whereNotIn('id', $user->follows()->select('influencer_id'))
            ->mostTracked()
            ->limit(8)
            ->get();

        return ['data' => [
            'topics' => TopicResource::collection(Marks::topics($topics, $user)),
            'creators' => InfluencerResource::collection(Marks::influencers($creators, $user)),
        ]];
    }

    public function completeOnboarding(Request $request): array
    {
        $validated = $request->validate([
            'topic_ids' => ['present', 'array'],
            'topic_ids.*' => ['integer', 'exists:topics,id'],
            'influencer_ids' => ['present', 'array'],
            'influencer_ids.*' => ['integer', 'exists:influencers,id'],
        ]);

        $user = $request->user();
        $user->followedTopics()->syncWithoutDetaching($validated['topic_ids']);
        Influencer::whereKey($validated['influencer_ids'])->get()->each(fn (Influencer $influencer) => $user->follow($influencer));
        $this->savePreferences($user, ['onboarded_at' => now()->toIso8601String()]);

        return ['data' => ['onboarding' => false]];
    }

    public function skipOnboarding(Request $request): array
    {
        $this->savePreferences($request->user(), ['onboarded_at' => now()->toIso8601String()]);

        return ['data' => ['onboarding' => false]];
    }

    protected function needsOnboarding(User $user): bool
    {
        return empty($user->user_preferences['onboarded_at']) && ! $user->followedTopics()->exists();
    }

    protected function preferences(User $user): array
    {
        $prefs = $user->user_preferences ?? [];

        return [
            'content_mix' => $prefs['content_mix'] ?? 'balanced',
            'freshness' => $prefs['freshness'] ?? 'relevant',
            'post_types' => $prefs['post_types'] ?? [],
            'platforms' => $prefs['platforms'] ?? [],
        ];
    }

    /**
     * Merge keys into user_preferences, re-read first so other pages' keys (AI settings) survive.
     */
    protected function savePreferences(User $user, array $values): void
    {
        $user->user_preferences = array_merge($user->fresh()->user_preferences ?? [], $values);
        $user->save();
    }
}
