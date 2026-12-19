<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\V1\CategoryResource;
use App\Models\Taxonomy;
use Illuminate\Http\Request;

class CategoryController extends Controller
{
    /**
     * Creator categories in the admin's order, with how many creators each has.
     */
    public function __invoke(Request $request): array
    {
        return ['data' => CategoryResource::collection(
            Taxonomy::where('type', 'category')->withCount('influencers')->orderBy('sort_order')->orderBy('name')->get()
        )->resolve($request)];
    }
}
