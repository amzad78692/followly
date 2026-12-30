<?php

namespace App\Http\Resources\V1;

use App\Models\Collection;
use Illuminate\Http\Request;

/**
 * A user's collection of creators. `share_url` only appears once the owner has shared it.
 *
 * @mixin Collection
 */
class CollectionResource extends Resource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'public' => (bool) $this->is_public,
            'featured' => $this->featured_at !== null,
            // Taken down by a moderator after a report: it stays private and can't be shared.
            'hidden' => $this->hidden_at !== null,
            'cover' => $this->coverUrl(),
            'followers_count' => (int) $this->followers_count,
            'share_url' => $this->share_token ? route('collections.shared', $this->share_token) : null,
            'influencers_count' => $this->whenCounted('influencers'),
            'mine' => $request->user() !== null && $this->user_id === $request->user()->id,
            'following' => $this->whenHas('following', fn ($value) => (bool) $value),
            // Only with ?influencer_id on GET /me/collections: whether it holds that creator.
            'has_influencer' => $this->whenHas('has_influencer', fn ($value) => (bool) $value),
            'owner' => new PublicUserResource($this->whenLoaded('user')),
            'influencers' => InfluencerResource::collection($this->whenLoaded('influencers')),
            'created_at' => static::date($this->created_at),
            'updated_at' => static::date($this->updated_at),
        ];
    }
}
