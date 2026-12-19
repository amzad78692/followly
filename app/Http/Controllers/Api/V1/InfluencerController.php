<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Platform;
use App\Enums\SyncStatus;
use App\Http\Api\Marks;
use App\Http\Api\Pagination;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\FollowResource;
use App\Http\Resources\V1\InfluencerResource;
use App\Http\Resources\V1\PostResource;
use App\Models\Influencer;
use App\Models\InfluencerAccount;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * A creator's profile, as on the website's /influencers/{slug}. Creators are addressed by slug.
 */
#[Group('Creators', 'Creator profiles, following, adding a creator and the Watchlist.', weight: 6)]
class InfluencerController extends Controller
{
    public function show(Request $request, Influencer $influencer): InfluencerResource
    {
        $influencer->load(['category', 'country', 'topics', 'media', 'accounts' => fn ($q) => $q->withMax('posts', 'published_at')]);
        Marks::influencers(collect([$influencer]), $request->user());

        $follow = $request->user()->follows()->with('accounts')->where('influencer_id', $influencer->id)->first();

        return (new InfluencerResource($influencer))->additional(['meta' => [
            // How the user follows them: tracked accounts, notifications, watchlist. Null when not following.
            'follow' => $follow ? (new FollowResource($follow))->withoutInfluencer()->resolve($request) : null,
            'latest_post_at' => ($latest = $influencer->accounts->max('posts_max_published_at'))
                ? Carbon::parse($latest)->utc()->toIso8601ZuluString()
                : null,
        ]]);
    }

    /**
     * Newest first, optionally on one platform.
     */
    public function posts(Request $request, Influencer $influencer): JsonResponse
    {
        $validated = $request->validate(['platform' => ['nullable', Rule::enum(Platform::class)]]);

        $page = Pagination::paginate(
            $influencer->posts()->visible()->platform(Platform::tryFrom($validated['platform'] ?? ''))
                ->orderByDesc('published_at')->orderByDesc('id'),
            $request,
            default: 10,
        );

        Marks::posts($page->getCollection(), $request->user());

        return Pagination::response($page, PostResource::class);
    }

    /**
     * Other creators in the same category, most tracked first.
     */
    public function related(Request $request, Influencer $influencer): array
    {
        $related = Influencer::query()
            ->with(['category', 'media'])
            ->whereKeyNot($influencer->id)
            ->when($influencer->category_id, fn ($q, $categoryId) => $q->where('category_id', $categoryId))
            ->mostTracked()
            ->limit(min($request->integer('limit', 4), 24))
            ->get();

        return ['data' => InfluencerResource::collection(Marks::influencers($related, $request->user()))->resolve($request)];
    }

    /**
     * After Add Creator: whether the first sync has finished, so the app can show "syncing…".
     */
    public function syncStatus(Influencer $influencer): array
    {
        $accounts = $influencer->accounts()->get();
        $postsCount = $influencer->posts()->visible()->count();

        return ['data' => [
            'ready' => $postsCount > 0 || $accounts->every(fn (InfluencerAccount $account) => in_array($account->sync_status, [SyncStatus::Synced, SyncStatus::Failed], true)),
            'posts_count' => $postsCount,
            'accounts' => $accounts->map(fn (InfluencerAccount $account) => [
                'id' => $account->id,
                'platform' => $account->platform->value,
                'sync_status' => $account->sync_status?->value,
                'last_synced_at' => $account->last_synced_at?->utc()->toIso8601ZuluString(),
            ])->values(),
        ]];
    }
}
