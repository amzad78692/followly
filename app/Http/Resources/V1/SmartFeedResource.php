<?php

namespace App\Http\Resources\V1;

use App\Models\SmartFeed;
use Illuminate\Http\Request;

/**
 * A Smart Feed: a user's rules for picking creators' posts. `rules` gives its creators and topics
 * with their names.
 *
 * @mixin SmartFeed
 */
class SmartFeedResource extends Resource
{
    public function toArray(Request $request): array
    {
        $names = $this->resource->getAttribute('rule_names');

        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'public' => (bool) $this->is_public,
            'featured' => $this->featured_at !== null,
            'followers_count' => (int) $this->followers_count,
            'share_url' => $this->shareUrl(),
            'token' => $this->share_token,
            'mine' => $request->user() !== null && $this->user_id === $request->user()->id,
            'following' => $this->whenHas('following', fn ($value) => (bool) $value),
            'owner' => new PublicUserResource($this->whenLoaded('user')),
            'rules' => [
                // Creators and topics that were deleted since are left out.
                'creators' => $names['creators'] ?? [],
                'topics' => $names['topics'] ?? [],
                'platforms' => $this->rule('platforms'),
                'keywords' => $this->rule('keywords'),
            ],
            'created_at' => static::date($this->created_at),
            'updated_at' => static::date($this->updated_at),
        ];
    }
}
