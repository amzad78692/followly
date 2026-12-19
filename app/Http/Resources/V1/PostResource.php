<?php

namespace App\Http\Resources\V1;

use App\Models\Post;
use Illuminate\Http\Request;

/**
 * A creator's post. `influencer`, `account`, `topics` and `versions` appear when loaded; `saved`
 * when it was set (App\\Http\\Api\\Marks::posts()).
 *
 * @mixin Post
 */
class PostResource extends Resource
{
    public const IMAGE_WIDTH = 1080;

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'platform' => $this->platform->value,
            'type' => $this->type?->value,
            'title' => $this->title ?: null,
            'body' => $this->body ?: null,
            'images' => collect($this->images)->map(fn (string $url) => image_url($url, self::IMAGE_WIDTH))->values()->all(),
            'duration_seconds' => $this->duration_seconds,
            'permalink' => $this->permalink,
            'embed' => $this->embed,
            'metrics' => collect($this->metrics ?? [])->map(fn ($value) => is_numeric($value) ? (int) $value : $value)->all() ?: (object) [],
            'summary' => $this->summary ?: null,
            'group_id' => $this->group_id,
            'published_at' => static::date($this->published_at),
            'saved' => $this->whenHas('saved', fn ($value) => (bool) $value),
            'influencer' => new InfluencerResource($this->whenLoaded('influencer')),
            'account' => new InfluencerAccountResource($this->whenLoaded('account')),
            'topics' => TopicResource::collection($this->whenLoaded('topics')),
            // The same post on the creator's other platforms (a SmartLink group), this one included.
            'versions' => $this->whenLoaded('versions', fn () => $this->versions->map(fn ($version) => [
                'id' => $version->id,
                'platform' => $version->platform->value,
                'permalink' => $version->permalink,
            ])->values()),
        ];
    }
}
