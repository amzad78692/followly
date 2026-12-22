<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\V1\CategoryResource;
use App\Models\Taxonomy;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

#[Group('Search and Discover', weight: 7)]
class CategoryController extends Controller
{
    /**
     * Creator categories in the admin's order, with how many creators each has. Kept for ten
     * minutes: the same for every user, and changed only in the admin.
     */
    public function __invoke(Request $request): array
    {
        return ['data' => Cache::remember('api:v1:categories', now()->addMinutes(10), fn () => CategoryResource::collection(
            Taxonomy::where('type', 'category')->withCount('influencers')->orderBy('sort_order')->orderBy('name')->get()
        )->resolve($request))];
    }
}
