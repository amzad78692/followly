<?php

namespace App\Http\Resources\V1;

use App\Models\Topic;
use Illuminate\Http\Request;

/**
 * @mixin Topic
 */
class TopicResource extends Resource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->name,
            'icon' => $this->icon,
            'featured' => (bool) $this->is_featured,
            // How much of a creator's content is about this topic, on a creator's topic list.
            'weight' => $this->whenPivotLoaded('influencer_topic', fn () => (float) $this->pivot->weight),
            'following' => $this->whenHas('following', fn ($value) => (bool) $value),
            'followers_count' => $this->whenCounted('followers'),
            'influencers_count' => $this->whenCounted('influencers'),
            'posts_count' => $this->whenCounted('posts'),
            'influencers' => InfluencerResource::collection($this->whenLoaded('influencers')),
        ];
    }
}
