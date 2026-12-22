<?php

namespace App\Http\Resources\V1;

use App\Models\Taxonomy;
use Illuminate\Http\Request;

/**
 * A creator category (a taxonomy of type "category").
 *
 * @mixin Taxonomy
 */
class CategoryResource extends Resource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->name,
            'emoji' => $this->meta['emoji'] ?? null,
            'influencers_count' => $this->whenCounted('influencers'),
        ];
    }
}
