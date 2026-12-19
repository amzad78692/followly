<?php

namespace App\Http\Controllers\Api\V1;

use App\Discovery\GlobalSearch;
use App\Http\Api\Marks;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\CategoryResource;
use App\Http\Resources\V1\InfluencerResource;
use App\Http\Resources\V1\PostResource;
use App\Http\Resources\V1\TopicResource;
use App\Models\Country;
use App\Models\Topic;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Search, as on the website's /search and the Discover search: creators, posts, topics,
 * categories and countries. type narrows it to one group; limit is per group.
 */
#[Group('Search and Discover', weight: 7)]
class SearchController extends Controller
{
    public const TYPES = ['all', 'influencers', 'posts', 'topics', 'places'];

    public function __invoke(Request $request, GlobalSearch $search): array
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', Rule::in(SearchController::TYPES)],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $q = trim($validated['q'] ?? '');
        $type = $validated['type'] ?? 'all';
        $limit = $validated['limit'] ?? 24;
        $user = $request->user();
        $searchable = GlobalSearch::searchable($q);
        $shows = fn (string $group) => $searchable && in_array($type, ['all', $group], true);

        return [
            'data' => [
                'influencers' => $shows('influencers') ? InfluencerResource::collection(Marks::influencers($search->influencers($q, $limit), $user))->resolve($request) : [],
                'posts' => $shows('posts') ? PostResource::collection(Marks::posts($search->posts($q, $limit), $user))->resolve($request) : [],
                'topics' => $shows('topics') ? TopicResource::collection(Marks::topics(
                    Topic::where('name', 'like', '%'.$q.'%')->withCount('followers')->orderByDesc('followers_count')->limit($limit)->get(),
                    $user,
                ))->resolve($request) : [],
                'categories' => $shows('places') ? CategoryResource::collection($search->categories($q, min($limit, 12)))->resolve($request) : [],
                'countries' => $shows('places') ? $search->countries($q, min($limit, 12))->map(fn (Country $country) => CountryController::format($country))->values() : [],
            ],
            'meta' => [
                'searchable' => $searchable,
                'min_length' => config('discovery.search.min_length'),
            ],
        ];
    }
}
