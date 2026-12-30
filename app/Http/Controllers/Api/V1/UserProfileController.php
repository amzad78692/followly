<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Api\Marks;
use App\Http\Api\Pagination;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\CollectionResource;
use App\Http\Resources\V1\PublicUserResource;
use App\Http\Resources\V1\SmartFeedResource;
use App\Http\Resources\V1\TopicResource;
use App\Models\Follow;
use App\Models\User;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * Users' public profiles (/u/{username} on the website), following users, and who follows whom.
 * The same rules as pages/profiles/show: a private profile is only found by its owner, and the
 * lists only show public users.
 */
#[Group('Profiles', 'Users\' public profiles and following users.', weight: 22)]
class UserProfileController extends Controller
{
    public const TOPICS_LIMIT = 12;

    public const SIMILAR_LIMIT = 4;

    /**
     * A profile with its public collections and feeds, followed topics, and up to four public
     * users who follow the most of the same creators (`similar`).
     */
    public function show(Request $request, User $user): JsonResponse
    {
        $viewer = $request->user();
        $this->visible($viewer, $user);

        $collections = $user->collections()->where('is_public', true)
            ->with(['user', 'influencers.media', 'media'])->withCount('influencers')->latest()->get();
        $followedCollections = $viewer->followedCollections()->whereIn('collections.id', $collections->pluck('id'))->pluck('collections.id')->flip();
        $collections->each(fn ($c) => $c->setAttribute('following', $followedCollections->has($c->id)));

        $feeds = $user->smartFeeds()->where('is_public', true)->with('user')->latest()->get();
        $followedFeeds = $viewer->followedSmartFeeds()->whereIn('smart_feeds.id', $feeds->pluck('id'))->pluck('smart_feeds.id')->flip();
        $feeds->each(fn ($f) => $f->setAttribute('following', $followedFeeds->has($f->id)));

        $influencers = $user->follows()->select('influencer_id');
        $similar = User::where('is_public', true)->visibleTo($viewer)
            ->whereKeyNot([$user->id, $viewer->id])
            ->whereIn('id', Follow::whereIn('influencer_id', $influencers)->select('user_id'))
            ->withCount(['follows as shared_count' => fn ($q) => $q->whereIn('influencer_id', $influencers)])
            ->with('media')
            ->orderByDesc('shared_count')->orderBy('id')
            ->limit(self::SIMILAR_LIMIT)
            ->get();

        return response()->json(['data' => [
            ...(new PublicUserResource($user))->resolve($request),
            'bio' => $user->bio,
            'location' => $user->location,
            'banner' => $user->bannerUrl(),
            'public' => (bool) $user->is_public,
            'me' => $user->is($viewer),
            'following' => $viewer->following()->whereKey($user->id)->exists(),
            'followers_count' => $user->followers()->count(),
            'following_count' => $user->following()->count(),
            'creators_count' => $user->follows()->count(),
            'share_url' => $user->username ? $user->profileUrl() : null,
            'joined_at' => $user->created_at?->utc()->toIso8601ZuluString(),
            'topics' => TopicResource::collection(Marks::topics($user->followedTopics()->orderBy('name')->limit(self::TOPICS_LIMIT)->get(), $viewer))->resolve($request),
            'collections' => CollectionResource::collection($collections)->resolve($request),
            'feeds' => SmartFeedResource::collection($feeds)->resolve($request),
            'similar' => $similar->map(fn (User $u) => [
                ...(new PublicUserResource($u))->resolve($request),
                'shared_creators' => (int) $u->shared_count,
            ])->values(),
        ]]);
    }

    public function follow(Request $request, User $user): JsonResponse
    {
        $viewer = $request->user();
        $this->visible($viewer, $user);

        if ($user->is($viewer)) {
            throw ValidationException::withMessages(['user' => 'You cannot follow yourself.']);
        }

        abort_if($user->hasBlocked($viewer), 403, __('You can\'t follow this user.'));

        $viewer->following()->syncWithoutDetaching([$user->id]);

        return response()->json(['data' => ['following' => true, 'followers_count' => $user->followers()->count()]]);
    }

    public function unfollow(Request $request, User $user): Response
    {
        $request->user()->following()->detach($user->id);

        return response()->noContent();
    }

    /**
     * Public users who follow this profile, newest first.
     */
    public function followers(Request $request, User $user): JsonResponse
    {
        $this->visible($request->user(), $user);

        return $this->people($request, $user->followers());
    }

    /**
     * Public users this profile follows, newest first.
     */
    public function following(Request $request, User $user): JsonResponse
    {
        $this->visible($request->user(), $user);

        return $this->people($request, $user->following());
    }

    protected function people(Request $request, BelongsToMany $relation): JsonResponse
    {
        $page = Pagination::paginate(
            $relation->where('users.is_public', true)->visibleTo($request->user())->with('media')
                // By alias: the cursor would otherwise read the user's own dates.
                ->select('users.*', 'user_follows.created_at as followed_at')
                ->orderByDesc('followed_at')->orderByDesc('users.id'),
            $request,
        );

        $followed = $request->user()->following()->whereIn('users.id', $page->getCollection()->pluck('id'))->pluck('users.id')->flip();
        $page->getCollection()->each(fn (User $u) => $u->setAttribute('viewer_follows', $followed->has($u->id)));

        return Pagination::response($page, PublicUserResource::class);
    }

    /**
     * A private or suspended profile is not found for anyone but its owner, and a blocked user's
     * profile is not found for the user who blocked them.
     */
    protected function visible(User $viewer, User $user): void
    {
        abort_unless(static::canSee($viewer, $user), 404);
    }

    public static function canSee(User $viewer, User $user): bool
    {
        if ($user->is($viewer)) {
            return true;
        }

        return $user->is_public && ! $user->isSuspended() && ! $viewer->hasBlocked($user);
    }
}
