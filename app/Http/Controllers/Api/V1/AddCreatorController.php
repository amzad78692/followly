<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Api\ApiError;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\FollowResource;
use App\Http\Resources\V1\InfluencerResource;
use App\Models\Influencer;
use App\Platforms\Data\AccountData;
use App\Platforms\Exceptions\PlatformException;
use App\Support\InfluencerImporter;
use App\Support\InfluencerLookup;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Add Creator, as on the website's /influencers/add, in two steps:
 *
 * 1. lookup: a link, handle or name → the creator if already on Followly, and accounts the
 *    platforms found that are not stored yet. The found accounts are kept on the server under a
 *    `lookup_id` for half an hour, so the app never sends account data back.
 * 2. track: the lookup_id and the chosen keys → the creator is stored (when new), followed with
 *    those accounts, and their first sync is queued.
 *
 * Keys are a stored account's id ("12") or "new:<platform>" for a found account.
 */
#[Group('Creators', weight: 6)]
class AddCreatorController extends Controller
{
    protected const TTL_MINUTES = 30;

    public function lookup(Request $request, InfluencerLookup $lookup): JsonResponse
    {
        $validated = $request->validate(['query' => ['required', 'string', 'max:255']]);
        $user = $request->user();

        try {
            $found = $lookup->lookup($validated['query']);
        } catch (PlatformException $e) {
            report($e);

            return ApiError::response(503, __("We couldn't reach :platform right now. Please try again in a minute.", ['platform' => $e->platform->label()]));
        }

        $influencer = $found->influencer?->load(['category', 'country', 'accounts', 'media']);
        $follow = $influencer ? $user->follows()->with('accounts')->where('influencer_id', $influencer->id)->first() : null;

        $lookupId = Str::random(40);
        Cache::put($this->cacheKey($user->id, $lookupId), [
            'influencer_id' => $influencer?->id,
            'candidates' => $found->candidates->map->toArray()->all(),
        ], now()->addMinutes(self::TTL_MINUTES));

        // Pre-ticked: what the user already tracks, or every account for a new follow; found
        // accounts too, except same-username guesses the user should confirm.
        $selected = collect($influencer ? ($follow?->accounts->pluck('id') ?? $influencer->accounts->pluck('id')) : [])
            ->map(fn ($id) => (string) $id)
            ->merge($found->candidates->reject(fn (AccountData $account) => $account->source === 'handle')->keys()->map(fn ($platform) => "new:{$platform}"))
            ->values();

        return new JsonResponse(['data' => [
            'lookup_id' => $lookupId,
            'found' => ! $found->isEmpty(),
            'influencer' => $influencer ? (new InfluencerResource($influencer->setAttribute('following', (bool) $follow)))->resolve($request) : null,
            'candidates' => $found->candidates->map(fn (AccountData $account, string $platform) => [
                'key' => "new:{$platform}",
                'platform' => $account->platform->value,
                'platform_label' => $account->platform->label(),
                'handle' => $account->handle,
                'name' => $account->name,
                'url' => $account->url,
                'avatar' => $account->avatarUrl ? image_url($account->avatarUrl, InfluencerResource::AVATAR_SIZE, InfluencerResource::AVATAR_SIZE) : null,
                'bio' => $account->bio,
                'followers' => $account->followers,
                'verified' => $account->isVerified,
                // Matched only by having the same username: likely, but the user should confirm.
                'guessed' => $account->source === 'handle',
            ])->values(),
            'selected' => $selected,
        ]]);
    }

    public function track(Request $request, InfluencerImporter $importer): JsonResponse
    {
        $validated = $request->validate([
            'lookup_id' => ['required', 'string', 'size:40'],
            'selected' => ['required', 'array', 'min:1'],
            'selected.*' => ['string', 'max:40'],
        ], ['selected.required' => __('Select at least one account to track.')]);

        $user = $request->user();
        $stored = Cache::get($this->cacheKey($user->id, $validated['lookup_id']));

        if (! $stored) {
            return ApiError::response(410, __('This search has expired. Please search again.'));
        }

        $influencer = $stored['influencer_id'] ? Influencer::find($stored['influencer_id']) : null;
        $found = collect($stored['candidates'])->map(fn (array $account) => AccountData::fromArray($account));

        [$new, $ids] = collect($validated['selected'])->partition(fn (string $key) => str_starts_with($key, 'new:'));
        $new = $found->only($new->map(fn (string $key) => substr($key, 4))->all());

        if (! $influencer && $new->isEmpty()) {
            throw ValidationException::withMessages(['selected' => __('Select at least one account to track.')]);
        }

        $influencer = $new->isNotEmpty() ? $importer->import($new, $influencer, $user) : $influencer;

        $accountIds = $influencer->accounts()
            ->where(fn ($q) => $q
                ->whereKey($ids->map('intval')->all())
                ->orWhereIn('platform', $new->keys()->all()))
            ->pluck('id');

        if ($accountIds->isEmpty()) {
            throw ValidationException::withMessages(['selected' => __('Select at least one account to track.')]);
        }

        $follow = $user->follow($influencer, $accountIds->all());
        Cache::forget($this->cacheKey($user->id, $validated['lookup_id']));

        return (new FollowResource($follow->fresh(['influencer.category', 'influencer.media', 'accounts'])))->response()->setStatusCode(201);
    }

    protected function cacheKey(int $userId, string $lookupId): string
    {
        return "api:add-creator:{$userId}:{$lookupId}";
    }
}
