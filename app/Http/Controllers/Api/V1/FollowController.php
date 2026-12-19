<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Platform;
use App\Http\Api\Pagination;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\FollowResource;
use App\Models\Influencer;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Following creators: My Creators (the website's /influencers), follow, unfollow, and how a
 * creator is followed (which accounts, notifications, pinned).
 */
#[Group('Creators', weight: 6)]
class FollowController extends Controller
{
    /**
     * My Creators, newest follow first. search matches name, real name or handle; category is a
     * category id; platform keeps creators the user tracks on that platform.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'integer'],
            'platform' => ['nullable', Rule::enum(Platform::class)],
        ]);

        $page = Pagination::paginate(
            $request->user()->follows()
                ->with(['influencer.category', 'influencer.media', 'accounts'])
                ->whereHas('influencer', fn (Builder $q) => $q
                    ->search($validated['search'] ?? null)
                    ->when($validated['category'] ?? null, fn (Builder $q, $category) => $q->where('category_id', $category)))
                ->when(Platform::tryFrom($validated['platform'] ?? ''), fn (Builder $q, Platform $platform) => $q
                    ->whereHas('accounts', fn (Builder $q) => $q->where('platform', $platform)))
                ->orderByDesc('id'),
            $request,
        );

        return Pagination::response($page, FollowResource::class);
    }

    /**
     * Follow a creator, tracking the given account ids or all their accounts. Following again
     * changes which accounts are tracked.
     */
    public function store(Request $request, Influencer $influencer): JsonResponse
    {
        $validated = $request->validate(['account_ids' => ['nullable', 'array', 'min:1'], 'account_ids.*' => ['integer']]);
        $accountIds = $this->ownAccountIds($influencer, $validated['account_ids'] ?? null);

        $follow = $request->user()->follow($influencer, $accountIds);
        $created = $follow->wasRecentlyCreated;

        // Fresh, so column defaults (notify) are read back from the database.
        return (new FollowResource($follow->fresh(['influencer.category', 'influencer.media', 'accounts'])))
            ->response()
            ->setStatusCode($created ? 201 : 200);
    }

    /**
     * Change how a followed creator is followed: notify, pinned and the tracked accounts.
     */
    public function update(Request $request, Influencer $influencer): FollowResource
    {
        $validated = $request->validate([
            'notify' => ['sometimes', 'boolean'],
            'pinned' => ['sometimes', 'boolean'],
            'account_ids' => ['sometimes', 'array', 'min:1'],
            'account_ids.*' => ['integer'],
        ]);

        $follow = $request->user()->follows()->where('influencer_id', $influencer->id)->firstOrFail();

        if (array_key_exists('notify', $validated)) {
            $follow->notify = $validated['notify'];
        }

        if (array_key_exists('pinned', $validated)) {
            $follow->pinned_at = $validated['pinned'] ? ($follow->pinned_at ?? now()) : null;
        }

        $follow->save();

        if (array_key_exists('account_ids', $validated)) {
            $request->user()->follow($influencer, $this->ownAccountIds($influencer, $validated['account_ids']));
        }

        return new FollowResource($follow->fresh(['influencer.category', 'influencer.media', 'accounts']));
    }

    public function destroy(Request $request, Influencer $influencer): Response
    {
        $request->user()->unfollow($influencer);

        return response()->noContent();
    }

    /**
     * The given ids that are the creator's accounts; null (all accounts) when none were given.
     *
     * @throws ValidationException when ids were given but none belong to the creator
     */
    protected function ownAccountIds(Influencer $influencer, ?array $ids): ?array
    {
        if ($ids === null) {
            return null;
        }

        $own = $influencer->accounts()->whereKey($ids)->pluck('id')->all();

        if ($own === []) {
            throw ValidationException::withMessages(['account_ids' => __('Select at least one of this creator\'s accounts.')]);
        }

        return $own;
    }
}
