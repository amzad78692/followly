<?php

namespace App\Http\Resources\V1;

use App\Models\InfluencerAccount;
use Illuminate\Http\Request;

/**
 * One platform account of a creator.
 *
 * @mixin InfluencerAccount
 */
class InfluencerAccountResource extends Resource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'platform' => $this->platform->value,
            'platform_label' => $this->platform->label(),
            'handle' => $this->handle,
            'url' => $this->url,
            'followers' => $this->followers === null ? null : (int) $this->followers,
            'followers_unit' => $this->platform->unit(),
            'verified' => (bool) $this->is_verified,
            'sync_status' => $this->sync_status?->value,
            'last_synced_at' => static::date($this->last_synced_at),
        ];
    }
}
