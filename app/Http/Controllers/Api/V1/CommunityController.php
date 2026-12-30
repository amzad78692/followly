<?php

namespace App\Http\Controllers\Api\V1;

use App\Feed\SmartFeed;
use App\Http\Api\Marks;
use App\Http\Api\Pagination;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\CollectionResource;
use App\Http\Resources\V1\InfluencerResource;
use App\Http\Resources\V1\PostResource;
use App\Http\Resources\V1\TopicResource;
use App\Models\Collection;
use App\Models\Post;
use App\Models\Topic;
use App\Models\TopicSuggestion;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Community: topics as hubs of creator posts, the same as pages/community on the website.
 * Community feeds show creator posts only. Follow a topic with POST /topics/{id}/follow.
 */
#[Group('Community', 'Topic hubs: their feeds, top creators, trending posts and collections.', weight: 14)]
class CommunityController extends Controller
{
    public const TABS = ['feed' => 'Community Feed', 'updates' => 'Creator Updates', 'trending' => 'Trending'];

    /** Trending and Trending Discussions look at this many recent days, as on the website. */
    public const TRENDING_DAYS = 7;

    /**
     * Every topic (featured, then most followed, then busiest), optionally matching q, and the
     * topics the user follows.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        $q = trim($validated['q'] ?? '');
        $user = $request->user();

        // Post counts from the pivot alone, cached as on the website: counting through posts is slow.
        $posts = Cache::remember('community:topic-posts', 600, fn () => DB::table('post_topic')
            ->groupBy('topic_id')->selectRaw('topic_id, count(*) as total')->pluck('total', 'topic_id'));

        $topics = Topic::withCount(['followers', 'influencers'])
            ->when($q !== '', fn (Builder $query) => $query->where('name', 'like', '%'.$q.'%'))
            ->get()
            ->each(fn (Topic $topic) => $topic->posts_count = (int) ($posts[$topic->id] ?? 0))
            ->sortBy([['is_featured', 'desc'], ['followers_count', 'desc'], ['posts_count', 'desc'], ['name', 'asc']])
            ->values();

        $followed = $user->followedTopics()->withCount('followers')->orderBy('name')->get()->each->setAttribute('following', true);

        return response()->json(['data' => [
            'followed' => TopicResource::collection($followed)->resolve($request),
            'topics' => TopicResource::collection(Marks::topics($topics, $user))->resolve($request),
        ]]);
    }

    /**
     * Suggest a topic for the admins to add (2–60 characters, with an optional reason).
     */
    public function suggest(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:60'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        TopicSuggestion::create([
            'user_id' => $request->user()->id,
            'name' => trim($validated['name']),
            'reason' => ($validated['reason'] ?? null) ?: null,
        ]);

        return response()->json(['data' => ['suggested' => true]], 201);
    }

    /**
     * One topic's hub: the topic, its numbers (followers, posts, creators active in 30 days), top
     * creators by how much they post about it and the week's most engaging posts.
     */
    public function show(Request $request, Topic $topic): JsonResponse
    {
        $user = $request->user();
        $topCreators = $topic->influencers()->with('media')->orderByDesc('influencer_topic.weight')->limit(6)->get();
        $discussions = $this->byEngagement($this->topicPosts($topic))->limit(5)->get();
        $topic->setAttribute('following', $user->followedTopics()->whereKey($topic->id)->exists());

        return response()->json([
            'data' => [
                'topic' => (new TopicResource($topic))->resolve($request),
                'stats' => [
                    'followers' => $topic->followers()->count(),
                    'posts' => $topic->posts()->whereNull('hidden_at')->count(),
                    'active_creators' => $topic->posts()->whereNull('hidden_at')->where('published_at', '>=', now()->subDays(30))->distinct()->count('posts.influencer_id'),
                ],
                'top_creators' => InfluencerResource::collection(Marks::influencers($topCreators, $user))->resolve($request),
                'discussions' => PostResource::collection(Marks::posts($discussions, $user))->resolve($request),
            ],
            'meta' => ['tabs' => collect(self::TABS)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values()],
        ]);
    }

    /**
     * The topic's creator posts, a cursor page: feed (newest), updates (only creators the user
     * follows) or trending (the last 7 days by likes + comments).
     */
    public function posts(Request $request, Topic $topic): JsonResponse
    {
        $validated = $request->validate(['tab' => ['nullable', Rule::in(array_keys(CommunityController::TABS))]]);
        $user = $request->user();
        $query = $this->topicPosts($topic);

        $page = match ($validated['tab'] ?? 'feed') {
            'trending' => Pagination::paginateRanked(
                $query->where('published_at', '>=', now()->subDays(self::TRENDING_DAYS))->select('posts.*')->selectRaw('('.SmartFeed::engagement('posts').') as score'),
                $request,
            ),
            'updates' => Pagination::paginate(
                $query->whereIn('influencer_id', $user->followedInfluencers()->select('influencers.id'))->orderByDesc('published_at')->orderByDesc('id'),
                $request,
            ),
            default => Pagination::paginate($query->orderByDesc('published_at')->orderByDesc('id'), $request),
        };

        Marks::posts($page->getCollection(), $user);

        return Pagination::response($page, PostResource::class);
    }

    /**
     * Public collections holding creators from this topic, most followed first (up to 24).
     */
    public function collections(Request $request, Topic $topic): JsonResponse
    {
        $user = $request->user();
        $collections = Collection::where('is_public', true)->visibleTo($user)
            ->whereHas('influencers.topics', fn (Builder $q) => $q->whereKey($topic->id))
            ->with(['user', 'media', 'influencers' => fn ($q) => $q->with('media')->limit(5)])
            ->withCount('influencers')
            ->orderByDesc('followers_count')
            ->orderBy('id')
            ->limit(24)
            ->get();

        $followed = $user->followedCollections()->whereIn('collections.id', $collections->modelKeys())->pluck('collections.id')->flip();
        $collections->each(fn (Collection $collection) => $collection->setAttribute('following', $followed->has($collection->id)));

        return response()->json(['data' => CollectionResource::collection($collections)->resolve($request)]);
    }

    protected function topicPosts(Topic $topic): Builder
    {
        return Post::visible()->whereHas('topics', fn (Builder $q) => $q->whereKey($topic->id))->with('influencer.media');
    }

    protected function byEngagement(Builder $query): Builder
    {
        return $query->where('published_at', '>=', now()->subDays(self::TRENDING_DAYS))
            ->orderByRaw('('.SmartFeed::engagement('posts').') desc')
            ->latest('published_at');
    }
}
