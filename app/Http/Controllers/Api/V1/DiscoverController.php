<?php

namespace App\Http\Controllers\Api\V1;

use App\Discovery\Recommendations;
use App\Discovery\TrendingRanker;
use App\Http\Api\Marks;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\InfluencerResource;
use App\Http\Resources\V1\TopicResource;
use App\Models\Country;
use App\Models\Influencer;
use App\Models\Taxonomy;
use App\Models\Topic;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Followly Discover, as on the website's /discover. The creator tabs come as sections:
 * suggested (Suggested for you) and trending (Trending Now and Rising This Week). category is a
 * category slug and country an ISO2 code; both narrow the creators.
 */
#[Group('Search and Discover', weight: 7)]
class DiscoverController extends Controller
{
    public function index(Request $request, Recommendations $recommendations, TrendingRanker $ranker): array
    {
        $validated = $request->validate([
            'tab' => ['nullable', 'in:suggested,trending'],
            'category' => ['nullable', 'string', 'max:100'],
            'country' => ['nullable', 'string', 'size:2'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:24'],
        ]);

        $user = $request->user();
        $category = isset($validated['category']) ? Taxonomy::where('type', 'category')->where('slug', $validated['category'])->first() : null;
        $country = isset($validated['country']) ? Country::where('iso2', strtoupper($validated['country']))->first() : null;
        $limit = $validated['limit'] ?? 8;

        $query = fn () => Influencer::query()
            ->with(['category', 'media'])
            ->when($category, fn (Builder $q) => $q->where('category_id', $category->id))
            ->when($country, fn (Builder $q) => $q->where('country_id', $country->id))
            ->mostTracked();

        $sections = ($validated['tab'] ?? 'suggested') === 'trending'
            ? [
                'trending' => [__('Trending Now'), $query()->reorder()->trending()->limit($limit)->get()],
                'rising' => [__('Rising This Week'), $this->rising($query(), $ranker)],
            ]
            : [
                'suggested' => [__('Suggested for you'), $recommendations->for($user, 24)
                    ->when($category, fn ($c) => $c->where('category_id', $category->id))
                    ->when($country, fn ($c) => $c->where('country_id', $country->id))
                    ->values()],
            ];

        return ['data' => [
            'sections' => collect($sections)->map(fn (array $section, string $key) => [
                'key' => $key,
                'title' => $section[0],
                'influencers' => InfluencerResource::collection(Marks::influencers($section[1], $user))->resolve($request),
            ])->values(),
            'filters' => [
                'category' => $category ? ['slug' => $category->slug, 'name' => $category->name] : null,
                'country' => $country ? CountryController::format($country) : null,
            ],
        ]];
    }

    /**
     * Popular Topics: most followed, then most creators, each with its top creators.
     */
    public function topics(Request $request): array
    {
        $topics = Topic::withCount(['followers', 'influencers'])
            ->orderByDesc('followers_count')
            ->orderByDesc('influencers_count')
            ->orderBy('name')
            ->limit(24)
            ->get();

        // A few top creators per topic, without loading every creator of every topic.
        $top = $topics->mapWithKeys(fn (Topic $topic) => [$topic->id => $topic->influencers()->with('media')->orderByDesc('weight')->limit(3)->get()]);
        $topics->each(fn (Topic $topic) => $topic->setRelation('influencers', $top[$topic->id]));

        return ['data' => TopicResource::collection(Marks::topics($topics, $request->user()))->resolve($request)];
    }

    /**
     * Fastest platform follower growth over the last 7 days, from account snapshots.
     */
    protected function rising(Builder $query, TrendingRanker $ranker)
    {
        $growth = $ranker->growth(7)->filter(fn ($percent) => $percent > 0)->sortDesc()->take(8);

        return $query->whereIn('id', $growth->keys())->get()->sortBy(fn ($influencer) => -$growth[$influencer->id])->values();
    }
}
