<?php

namespace App\Http\Resources\V1;

use App\Enums\RadarType;
use App\Models\Radar;
use Illuminate\Http\Request;

/**
 * A Radar rule: a creator, topic or keyword the user is alerted about. `label` is the keyword or
 * the creator's or topic's name; `target` is the keyword or the creator's or topic's id.
 * Topic radars say whether the topic is spiking right now (`breaking`).
 *
 * @mixin Radar
 */
class RadarResource extends Resource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type->value,
            'target' => $this->type === RadarType::Keyword ? $this->target : (int) $this->target,
            'label' => $this->label ?? $this->target,
            'platforms' => $this->platforms?->map->value->values()->all() ?? [],
            'enabled' => (bool) $this->enabled,
            'breaking' => $this->type === RadarType::Topic ? (bool) $this->breaking : false,
            'influencer' => $this->when($this->type === RadarType::Creator && $this->influencer, fn () => new InfluencerResource($this->influencer)),
            'created_at' => static::date($this->created_at),
        ];
    }
}
