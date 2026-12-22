<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Platform;
use App\Feed\SmartLink;
use App\Http\Api\Marks;
use App\Http\Api\Pagination;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\InfluencerResource;
use App\Http\Resources\V1\PostResource;
use App\Models\Post;
use App\Models\Topic;
use App\Support\InfluencerLookup;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * SmartLink: the user's feed with one card per story, however many platforms it was posted on
 * (each post's `versions` link to the others), and opening a pasted post link. As on
 * pages/smartlink.
 */
#[Group('SmartLink', 'One card per story across platforms, and opening a pasted link.', weight: 24)]
class SmartLinkController extends Controller
{
    /**
     * Followed creators' posts, newest first, filtered by creator, topic (slug) and platform.
     * With `grouped` (the default) a story posted on several platforms is one post. `meta.stats`
     * counts the posts, the groups and the duplicates merged.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'creator' => ['nullable', 'integer'],
            'topic' => ['nullable', 'string', 'max:100'],
            'platform' => ['nullable', Rule::enum(Platform::class)],
            'grouped' => ['nullable', 'boolean'],
        ]);
        $user = $request->user();
        $grouped = $request->boolean('grouped', true);

        $base = fn () => Post::feedFor($user)->reorder()
            ->when($validated['creator'] ?? null, fn (Builder $q, $id) => $q->where('influencer_id', $id))
            ->platform($validated['platform'] ?? null)
            ->when($validated['topic'] ?? null, fn (Builder $q, string $slug) => $q->whereHas('topics', fn (Builder $t) => $t->where('slug', $slug)));

        $page = Pagination::paginate(
            $base()
                ->when($grouped, fn (Builder $q) => $q->where(fn (Builder $q) => $q
                    ->whereNull('group_id')
                    ->orWhereIn('id', $base()->whereNotNull('group_id')->groupBy('group_id')->selectRaw('min(id)'))))
                ->orderByDesc('published_at')->orderByDesc('id'),
            $request,
        );

        Marks::posts($page->getCollection(), $user);

        $groups = $base()->whereNotNull('group_id')->distinct()->count('group_id');

        return Pagination::response($page, PostResource::class, [
            'grouped' => $grouped,
            'stats' => [
                'posts' => $base()->count(),
                'groups' => $groups,
                'merged' => $base()->whereNotNull('group_id')->count() - $groups,
            ],
            'creators' => $user->followedInfluencers()->orderBy('name')->get(['influencers.id', 'influencers.name'])
                ->map(fn ($i) => ['id' => $i->id, 'name' => $i->name])->values(),
            'topics' => Topic::orderByDesc('is_featured')->orderBy('name')->get(['id', 'name', 'slug'])
                ->map(fn (Topic $t) => ['slug' => $t->slug, 'name' => $t->name])->values(),
        ]);
    }

    /**
     * Open a pasted post link. `status` is `found` (with `post` and its versions), `not_synced`
     * (the creator is on Followly but the post is not here yet; `influencer` is set) or
     * `unknown_creator` (add the creator with the link first).
     */
    public function lookup(Request $request, InfluencerLookup $lookup): JsonResponse
    {
        $validated = $request->validate(['link' => ['required', 'url', 'max:2048']]);
        $platform = Platform::fromUrl($validated['link']);

        if (! $platform) {
            throw ValidationException::withMessages(['link' => 'This link is not from a platform we track.']);
        }

        if ($post = SmartLink::postForLink($platform, $validated['link'])) {
            Marks::posts(collect([$post]), $request->user());

            return response()->json(['data' => ['status' => 'found', 'post' => (new PostResource($post))->resolve($request), 'influencer' => null]]);
        }

        $influencer = $lookup->find($validated['link']);

        return response()->json(['data' => [
            'status' => $influencer ? 'not_synced' : 'unknown_creator',
            'post' => null,
            'influencer' => $influencer ? (new InfluencerResource($influencer))->resolve($request) : null,
        ]]);
    }
}
