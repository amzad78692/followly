<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Api\ApiError;
use App\Http\Api\Marks;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\InfluencerResource;
use App\Http\Resources\V1\PostResource;
use App\Models\Follow;
use App\Models\Influencer;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * The Watchlist: up to ten followed creators the user starred, in the user's order. The same
 * rules as the star on the website (livewire/influencer-actions and pages/watchlist).
 */
#[Group('Creators', weight: 6)]
class WatchlistController extends Controller
{
    /** The website's influencer-actions WATCHLIST_LIMIT. */
    public const LIMIT = 10;

    /** Latest posts shown under each starred creator. */
    public const LATEST_POSTS = 3;

    /**
     * Starred creators in the user's order, each with its latest posts. Not paginated: at most ten.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $influencers = $user->watchlist()->with('media')->orderByPivot('watchlisted_at')->orderBy('influencers.id')->get();

        // One posts query per starred creator, as on the website (at most ten).
        $posts = $influencers->flatMap(fn (Influencer $influencer) => $influencer->posts()->visible()
            ->with('account')->latest('published_at')->limit(self::LATEST_POSTS)->get()
            ->each->setRelation('influencer', $influencer));

        Marks::posts($posts, $user);
        $byInfluencer = $posts->groupBy('influencer_id');

        return response()->json([
            'data' => $influencers->map(fn (Influencer $influencer) => [
                'influencer' => new InfluencerResource($influencer->setAttribute('following', true)),
                'latest_posts' => PostResource::collection($byInfluencer[$influencer->id] ?? collect()),
                'watchlisted_at' => $influencer->pivot->watchlisted_at
                    ? Carbon::parse($influencer->pivot->watchlisted_at)->utc()->toIso8601ZuluString()
                    : null,
            ])->values(),
            'meta' => ['limit' => self::LIMIT],
        ]);
    }

    /**
     * Star a followed creator. 422 when the creator isn't followed or the Watchlist is full.
     */
    public function store(Request $request, Influencer $influencer): JsonResponse
    {
        $follow = $this->follow($request, $influencer);

        if (! $follow) {
            throw ValidationException::withMessages(['influencer' => 'Follow this creator to add them to your Watchlist.']);
        }

        if (! $follow->watchlisted_at) {
            if ($request->user()->watchlist()->count() >= self::LIMIT) {
                throw ValidationException::withMessages(['influencer' => 'Your Watchlist is full ('.self::LIMIT.'). Remove a star to add another.']);
            }

            $follow->update(['watchlisted_at' => now()]);
        }

        return response()->json(['data' => ['watchlisted' => true]]);
    }

    public function destroy(Request $request, Influencer $influencer): JsonResponse
    {
        $this->follow($request, $influencer)?->update(['watchlisted_at' => null]);

        return response()->json(['data' => ['watchlisted' => false]]);
    }

    /**
     * Put the Watchlist in a new order: influencer_ids lists every starred creator once. The order
     * is kept in watchlisted_at, rewritten one second apart, as the website's move buttons do.
     */
    public function reorder(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'influencer_ids' => ['required', 'array', 'max:'.self::LIMIT],
            'influencer_ids.*' => ['integer', 'distinct'],
        ]);

        $follows = $request->user()->follows()->whereNotNull('watchlisted_at')->get()->keyBy('influencer_id');
        $ids = array_map('intval', $validated['influencer_ids']);

        if (count($ids) !== $follows->count() || $follows->keys()->diff($ids)->isNotEmpty()) {
            return ApiError::response(422, 'List every creator on your Watchlist once.', [
                'influencer_ids' => ['List every creator on your Watchlist once.'],
            ]);
        }

        $start = now()->subSeconds(count($ids));
        foreach ($ids as $i => $id) {
            $follows[$id]->update(['watchlisted_at' => $start->copy()->addSeconds($i)]);
        }

        return $this->index($request);
    }

    protected function follow(Request $request, Influencer $influencer): ?Follow
    {
        return $request->user()->follows()->where('influencer_id', $influencer->id)->first();
    }
}
