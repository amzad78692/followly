<?php

namespace App\Http\Resources\V1;

use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;

/**
 * An in-app notification: new posts from a followed creator ("new-post") or a Radar alert
 * ("keyword-alert"). The stored data is turned into a fixed shape, so older rows still read.
 *
 * @mixin DatabaseNotification
 */
class NotificationResource extends Resource
{
    public function toArray(Request $request): array
    {
        $data = $this->data;

        return [
            'id' => $this->id,
            'type' => $this->type,
            'read' => $this->read_at !== null,
            'creator' => isset($data['influencer_slug']) ? [
                'id' => $data['influencer_id'] ?? null,
                'slug' => $data['influencer_slug'],
                'name' => $data['influencer_name'] ?? null,
                'avatar' => image_url($data['avatar'] ?? null, InfluencerResource::AVATAR_SIZE, InfluencerResource::AVATAR_SIZE),
            ] : null,
            'platform' => $data['platform'] ?? null,
            // Radar alerts store the one post they matched as post_id.
            'post_ids' => array_values($data['post_ids'] ?? (isset($data['post_id']) ? [$data['post_id']] : [])),
            'count' => (int) ($data['count'] ?? 1),
            'title' => ($data['title'] ?? '') ?: null,
            'image' => image_url($data['image'] ?? null, 640, 360),
            'permalink' => $data['permalink'] ?? null,
            'published_at' => $data['published_at'] ?? null,
            'created_at' => static::date($this->created_at),
            // Radar alerts only: the rules the post matched, and whether it is Breaking.
            'matched' => $this->when($this->type === 'keyword-alert', fn () => array_values($data['keywords'] ?? [])),
            'breaking' => $this->when($this->type === 'keyword-alert', fn () => (bool) ($data['breaking'] ?? false)),
            'kinds' => $this->when($this->type === 'keyword-alert', fn () => array_values($data['kinds'] ?? ['keyword'])),
            // GET /radar/alerts only: the matched post, null once it is deleted or hidden.
            'post' => $this->when($this->relationLoaded('post'), fn () => $this->getRelation('post') ? new PostResource($this->getRelation('post')) : null),
        ];
    }
}
