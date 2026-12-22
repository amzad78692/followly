<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Platform;
use App\Feed\SmartFeed;
use App\Http\Api\Marks;
use App\Http\Api\Pagination;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\PostResource;
use App\Models\Collection;
use App\Models\Post;
use App\Models\User;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * My Feed, with the same rules as the website's /dashboard.
 *
 * - scope: all (default), watchlist, collection (with collection_id) or saved
 * - platform: one platform, or all when left out
 * - sort: smart (default, the SmartFeed ranking) or latest; saved posts are always newest save first
 */
#[Group('My Feed', 'Posts from followed creators, and saving posts.', weight: 3)]
class FeedController extends Controller
{
    public function index(Request $request, SmartFeed $smartFeed): JsonResponse
    {
        $validated = $request->validate([
            'scope' => ['nullable', 'in:all,watchlist,collection,saved'],
            'collection_id' => ['required_if:scope,collection', 'nullable', 'integer'],
            'platform' => ['nullable', Rule::enum(Platform::class)],
            'sort' => ['nullable', 'in:smart,latest'],
        ]);

        $user = $request->user();
        $scope = $validated['scope'] ?? 'all';
        $platform = Platform::tryFrom($validated['platform'] ?? '');
        $sort = $validated['sort'] ?? 'smart';

        if ($scope === 'saved') {
            $page = Pagination::paginate(
                $user->savedPosts()->visible()->platform($platform)
                    ->select('posts.*', 'saved_posts.id as saved_order')
                    // By alias: the cursor would otherwise read the post's own id.
                    ->orderByDesc('saved_order'),
                $request,
            );
        } else {
            $collection = $scope === 'collection' ? $this->collection($user, (int) $validated['collection_id']) : null;
            $query = $smartFeed->query($user, $platform, $scope === 'watchlist', $collection);

            $page = $sort === 'latest'
                ? Pagination::paginate($query->reorder()->orderByDesc('posts.published_at')->orderByDesc('posts.id'), $request)
                : Pagination::paginateRanked($query, $request);
        }

        Marks::posts($page->getCollection(), $user);

        return Pagination::response($page, PostResource::class, [
            'following_anyone' => $user->follows()->exists(),
        ]);
    }

    /**
     * How many posts reached the feed after a time, for the "new posts" pill. The app sends the
     * time it loaded the feed.
     */
    public function newCount(Request $request): array
    {
        $validated = $request->validate(['since' => ['required', 'date']]);

        return ['data' => [
            'count' => Post::query()->feedFor($request->user())->reorder()
                ->where('posts.created_at', '>', Carbon::parse($validated['since'])->utc())
                ->count(),
        ]];
    }

    /**
     * The user's own collection, or a public one they follow; anything else is not found.
     */
    protected function collection(User $user, int $id): Collection
    {
        return $user->collections()->find($id)
            ?? $user->followedCollections()->where('is_public', true)->findOrFail($id);
    }
}
