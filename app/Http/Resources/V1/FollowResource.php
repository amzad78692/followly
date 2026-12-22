<?php

namespace App\Http\Resources\V1;

use App\Models\Follow;
use Illuminate\Http\Request;

/**
 * How the user follows a creator: the creator, the accounts they track, and the switches.
 *
 * @mixin Follow
 */
class FollowResource extends Resource
{
    protected bool $withInfluencer = true;

    /** On the creator's own profile, the creator is already in the response. */
    public function withoutInfluencer(): static
    {
        $this->withInfluencer = false;

        return $this;
    }

    public function toArray(Request $request): array
    {
        return [
            'influencer' => $this->when($this->withInfluencer, fn () => new InfluencerResource($this->influencer->setAttribute('following', true))),
            'account_ids' => $this->whenLoaded('accounts', fn () => $this->accounts->pluck('id')->values()),
            'platforms' => $this->whenLoaded('accounts', fn () => $this->accounts->map(fn ($account) => $account->platform->value)->unique()->values()),
            'notify' => (bool) $this->notify,
            'pinned' => $this->pinned_at !== null,
            'watchlisted' => $this->watchlisted_at !== null,
            'followed_at' => static::date($this->created_at),
        ];
    }
}
