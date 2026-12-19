<?php

namespace App\Http\Resources\V1;

use App\Models\Influencer;
use Illuminate\Http\Request;

/**
 * A creator. Lists send the compact fields; profile screens load `accounts`, `topics` and the
 * category, which then appear too. `following` appears when the query added it
 * (withExists(['follows as following' => …])).
 *
 * @mixin Influencer
 */
class InfluencerResource extends Resource
{
    public const AVATAR_SIZE = 160;

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->name,
            'avatar' => image_url($this->avatar, self::AVATAR_SIZE, self::AVATAR_SIZE),
            'verified' => (bool) $this->is_verified,
            'followers_count' => (int) $this->followers_count,
            'combined_reach' => (int) $this->combined_reach,
            'following' => $this->whenHas('following', fn ($value) => (bool) $value),
            'web_url' => route('influencers.show', $this->resource),
            'real_name' => $this->whenLoaded('accounts', fn () => $this->real_name),
            'bio' => $this->whenLoaded('accounts', fn () => $this->bio),
            'cover' => $this->whenLoaded('accounts', fn () => image_url($this->cover, 1200, 400)),
            'language' => $this->whenLoaded('accounts', fn () => $this->language),
            'category' => $this->whenLoaded('category', fn () => $this->category ? new CategoryResource($this->category) : null),
            'country' => $this->whenLoaded('country', fn () => $this->country ? ['id' => $this->country->id, 'name' => $this->country->name, 'iso2' => $this->country->iso2] : null),
            'accounts' => InfluencerAccountResource::collection($this->whenLoaded('accounts')),
            'topics' => TopicResource::collection($this->whenLoaded('topics')),
        ];
    }
}
