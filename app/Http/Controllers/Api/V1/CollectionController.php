<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Api\Marks;
use App\Http\Api\Pagination;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\CollectionResource;
use App\Models\Collection;
use App\Models\Influencer;
use App\Models\User;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Collections: the user's own lists of creators, sharing them, and other users' public ones
 * (Explore, shared links, following). The same rules as pages/collections/* on the website:
 * only the owner changes a collection (CollectionPolicy), a shared link can be private, and
 * only public collections can be followed.
 */
#[Group('Collections', 'The user\'s collections, sharing, Explore and following collections.', weight: 8)]
class CollectionController extends Controller
{
    /** pages/collections/explore SORTS. */
    public const SORTS = ['popular', 'trending', 'recent', 'updated'];

    /** Explore shows this many, as the website does. */
    public const EXPLORE_LIMIT = 30;

    public const FEATURED_LIMIT = 6;

    /**
     * The user's collections by name. With influencer_id, each says whether it holds that creator
     * (`has_influencer`), for an "Add to collection" menu.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate(['influencer_id' => ['nullable', 'integer']]);
        $influencerId = $validated['influencer_id'] ?? null;

        $page = Pagination::paginate(
            $request->user()->collections()->with(['influencers.media', 'media'])->withCount('influencers')
                ->when($influencerId, fn (Builder $q, $id) => $q->withExists(['influencers as has_influencer' => fn ($q) => $q->whereKey($id)]))
                ->orderBy('name')->orderBy('id'),
            $request,
        );

        if ($influencerId) {
            $page->getCollection()->each(fn (Collection $c) => $c->setAttribute('has_influencer', (bool) $c->has_influencer));
        }

        return Pagination::response($page, CollectionResource::class);
    }

    /**
     * Public collections the user follows, newest follow first.
     */
    public function followed(Request $request): JsonResponse
    {
        $page = Pagination::paginate(
            $request->user()->followedCollections()->where('is_public', true)->visibleTo($request->user())
                ->with(['user', 'influencers.media', 'media'])->withCount('influencers')
                // By alias: the cursor would otherwise read the collection's own dates.
                ->select('collections.*', 'collection_follows.created_at as followed_at')
                ->orderByDesc('followed_at')->orderByDesc('collections.id'),
            $request,
        );

        $page->getCollection()->each(fn (Collection $c) => $c->setAttribute('following', true));

        return Pagination::response($page, CollectionResource::class);
    }

    public function store(Request $request): JsonResponse
    {
        $collection = $request->user()->collections()->create($this->fields($request));

        return (new CollectionResource($this->full($collection, $request->user())))->response()->setStatusCode(201);
    }

    /**
     * One collection with its creators: the user's own, or anyone's public one.
     */
    public function show(Request $request, Collection $collection): CollectionResource
    {
        abort_unless($collection->user_id === $request->user()->id || ($collection->is_public && $this->ownerVisible($collection, $request->user())), 404);

        return new CollectionResource($this->full($collection, $request->user()));
    }

    /**
     * A collection opened from its share link (/c/{token}), public or not.
     */
    public function shared(Request $request, string $token): CollectionResource
    {
        $collection = Collection::where('share_token', $token)->firstOrFail();
        abort_unless($this->ownerVisible($collection, $request->user()), 404);

        return new CollectionResource($this->full($collection, $request->user()));
    }

    public function update(Request $request, Collection $collection): CollectionResource
    {
        Gate::authorize('update', $collection);

        $collection->update($this->fields($request, partial: true));

        return new CollectionResource($this->full($collection, $request->user()));
    }

    public function destroy(Collection $collection): Response
    {
        Gate::authorize('delete', $collection);

        $collection->delete();

        return response()->noContent();
    }

    /**
     * Upload the cover picture (multipart, field `cover`).
     */
    public function uploadCover(Request $request, Collection $collection): CollectionResource
    {
        Gate::authorize('update', $collection);

        $request->validate(['cover' => ['required', 'image', 'max:4096']]);

        $collection->addMedia($request->file('cover')->getRealPath())
            ->usingFileName($request->file('cover')->hashName())
            ->toMediaCollection('cover');

        return new CollectionResource($this->full($collection->refresh(), $request->user()));
    }

    public function deleteCover(Request $request, Collection $collection): CollectionResource
    {
        Gate::authorize('update', $collection);

        $collection->clearMediaCollection('cover');

        return new CollectionResource($this->full($collection->refresh(), $request->user()));
    }

    /**
     * Add creators to the collection. Ones already in it are left as they are.
     */
    public function addInfluencers(Request $request, Collection $collection): CollectionResource
    {
        Gate::authorize('update', $collection);

        $validated = $request->validate([
            'influencer_ids' => ['required', 'array', 'min:1', 'max:50'],
            'influencer_ids.*' => ['integer', Rule::exists('influencers', 'id')],
        ]);

        $collection->influencers()->syncWithoutDetaching($validated['influencer_ids']);
        $collection->touch();

        return new CollectionResource($this->full($collection, $request->user()));
    }

    public function removeInfluencer(Request $request, Collection $collection, Influencer $influencer): CollectionResource
    {
        Gate::authorize('update', $collection);

        $collection->influencers()->detach($influencer->id);
        $collection->touch();

        return new CollectionResource($this->full($collection, $request->user()));
    }

    /**
     * Turn the share link on (it is created on first use) and return it in `share_url`.
     */
    public function share(Request $request, Collection $collection): CollectionResource
    {
        Gate::authorize('update', $collection);

        $collection->shareUrl();

        return new CollectionResource($this->full($collection, $request->user()));
    }

    /**
     * Turn the link off. A collection without a link cannot stay public.
     */
    public function unshare(Request $request, Collection $collection): CollectionResource
    {
        Gate::authorize('update', $collection);

        $collection->update(['share_token' => null, 'is_public' => false]);

        return new CollectionResource($this->full($collection, $request->user()));
    }

    /**
     * Show or hide the collection in Explore. Making it public also turns its link on.
     */
    public function setPublic(Request $request, Collection $collection): CollectionResource
    {
        Gate::authorize('update', $collection);

        $validated = $request->validate(['public' => ['required', 'boolean']]);

        $collection->shareUrl();
        $collection->update(['is_public' => $validated['public']]);

        return new CollectionResource($this->full($collection, $request->user()));
    }

    /**
     * Explore: public collections from every user, by sort and optionally a topic. The top 30, as
     * on the website; `meta.featured` holds the featured ones.
     */
    public function explore(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sort' => ['nullable', Rule::in(CollectionController::SORTS)],
            'topic' => ['nullable', 'integer'],
        ]);

        $query = $this->explorable($request->user())
            ->when($validated['topic'] ?? null, fn (Builder $q, $topic) => $q->whereIn('collections.id', DB::table('collection_influencer')
                ->whereIn('influencer_id', DB::table('influencer_topic')->where('topic_id', $topic)->select('influencer_id'))
                ->select('collection_id')));

        $collections = (match ($validated['sort'] ?? 'popular') {
            'trending' => $query->withCount(['followers as recent_follows' => fn ($q) => $q->where('collection_follows.created_at', '>=', now()->subWeek())])
                ->orderByDesc('recent_follows')->orderByDesc('followers_count'),
            'recent' => $query->latest(),
            'updated' => $query->latest('updated_at'),
            default => $query->orderByDesc('followers_count')->latest(),
        })->orderByDesc('id')->limit(self::EXPLORE_LIMIT)->get();

        $featured = $this->explorable($request->user())->whereNotNull('featured_at')->latest('featured_at')->limit(self::FEATURED_LIMIT)->get();

        $this->markFollowing($collections->concat($featured), $request->user());

        return response()->json([
            'data' => CollectionResource::collection($collections)->resolve($request),
            'meta' => [
                'featured' => CollectionResource::collection($featured)->resolve($request),
                'sorts' => self::SORTS,
            ],
        ]);
    }

    /**
     * Follow a public collection.
     */
    public function follow(Request $request, Collection $collection): CollectionResource
    {
        abort_unless($collection->is_public && $this->ownerVisible($collection, $request->user()), 404);

        $request->user()->followedCollections()->syncWithoutDetaching([$collection->id]);
        $collection->update(['followers_count' => $collection->followers()->count()]);

        return new CollectionResource($this->full($collection, $request->user()));
    }

    public function unfollow(Request $request, Collection $collection): Response
    {
        $request->user()->followedCollections()->detach($collection->id);
        $collection->update(['followers_count' => $collection->followers()->count()]);

        return response()->noContent();
    }

    /**
     * Follow every creator in a public collection; ones already followed keep their settings.
     */
    public function followAll(Request $request, Collection $collection): JsonResponse
    {
        abort_unless($collection->is_public && $this->ownerVisible($collection, $request->user()), 404);

        $user = $request->user();
        $new = $collection->influencers()->whereNotIn('influencers.id', $user->follows()->select('influencer_id'))->get();
        $new->each(fn (Influencer $influencer) => $user->follow($influencer));

        return response()->json(['data' => ['followed_count' => $new->count()]]);
    }

    /**
     * @return array{name?: string, description?: ?string}
     */
    protected function fields(Request $request, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        $validated = $request->validate([
            'name' => [$required, 'string', 'max:60'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        if (array_key_exists('description', $validated)) {
            $validated['description'] = $validated['description'] ?: null;
        }

        return $validated;
    }

    /**
     * Another user's collection is not found once its owner is suspended, or for a user who
     * blocked the owner.
     */
    protected function ownerVisible(Collection $collection, User $viewer): bool
    {
        if ($collection->user_id === $viewer->id) {
            return true;
        }

        $owner = $collection->user()->first();

        return $owner !== null && ! $owner->isSuspended() && ! $viewer->hasBlocked($owner);
    }

    protected function explorable(User $viewer): Builder
    {
        return Collection::where('is_public', true)->whereNotNull('share_token')->visibleTo($viewer)
            ->with(['user', 'influencers.media', 'media'])->withCount('influencers');
    }

    /**
     * The collection with its owner, creators (with the user's follow state) and following flag.
     */
    protected function full(Collection $collection, User $user): Collection
    {
        $collection->load(['user', 'influencers.media', 'influencers.category', 'media'])->loadCount('influencers');

        Marks::influencers($collection->influencers, $user);
        $this->markFollowing(collect([$collection]), $user);

        return $collection;
    }

    /**
     * @param  SupportCollection<int, Collection>  $collections
     */
    protected function markFollowing(SupportCollection $collections, User $user): void
    {
        $followed = $user->followedCollections()->whereIn('collections.id', $collections->pluck('id'))->pluck('collections.id')->flip();

        $collections->each(fn (Collection $c) => $c->setAttribute('following', $followed->has($c->id)));
    }
}
