<?php

namespace App\Analytics;

use App\AI\OpenAI;
use App\Models\Influencer;
use App\Models\Post;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Creator Compare: one row of numbers per creator over a period, and an AI takeaway. Used by
 * pages/compare and the API, so both show the same numbers.
 */
class CreatorComparison
{
    public const PERIODS = [7, 30, 90];

    public const MAX = 5;

    /**
     * Known creator ids from $ids, in their order, without repeats, at most MAX.
     *
     * @param  array<int|string>  $ids
     * @return list<int>
     */
    public static function creators(array $ids): array
    {
        $ids = collect($ids)->map(fn ($id) => (int) $id)->filter()->unique()->take(self::MAX)->values();

        return Influencer::whereIn('id', $ids)->pluck('id')->sortBy(fn ($id) => $ids->search($id))->values()->all();
    }

    /**
     * One row of numbers per creator. Views and engagement are null ("Not available") when none of
     * the creator's posts in the period report them, so a missing metric never reads as 0.
     *
     * @param  list<int>  $creators
     * @return Collection<int, array{influencer: Influencer, posts: int, per_week: float, views: ?int, engagement: ?int, topics: list<string>, platforms: Collection}>
     */
    public function rows(array $creators, int $period): Collection
    {
        $posts = Post::visible()
            ->whereIn('influencer_id', $creators)
            ->where('published_at', '>=', now()->subDays($period))
            ->get(['influencer_id', 'metrics'])
            ->groupBy('influencer_id');

        return Influencer::whereIn('id', $creators)
            ->with(['accounts:id,influencer_id,platform', 'topics' => fn ($q) => $q->orderByDesc('influencer_topic.weight')])
            ->get()
            ->sortBy(fn (Influencer $i) => array_search($i->id, $creators, true))
            ->map(function (Influencer $influencer) use ($posts, $period) {
                $own = $posts->get($influencer->id, collect());
                $views = $own->pluck('metrics.views')->filter(fn ($v) => $v !== null);
                $engaged = $own->filter(fn (Post $p) => isset($p->metrics['likes']) || isset($p->metrics['comments']));

                return [
                    'influencer' => $influencer,
                    'posts' => $own->count(),
                    'per_week' => round($own->count() / ($period / 7), 1),
                    'views' => $views->isEmpty() ? null : (int) $views->sum(),
                    'engagement' => $engaged->isEmpty() ? null : (int) round($engaged->avg(fn (Post $p) => ($p->metrics['likes'] ?? 0) + ($p->metrics['comments'] ?? 0))),
                    'topics' => $influencer->topics->take(3)->pluck('name')->all(),
                    'platforms' => $influencer->accounts->pluck('platform')->unique()->values(),
                ];
            })
            ->values();
    }

    /**
     * The AI key takeaway, cached per creator set and period; null when AI is off, there are
     * fewer than two creators, or the call failed.
     *
     * @param  list<int>  $creators
     */
    public function takeaway(array $creators, int $period): ?string
    {
        if (count($creators) < 2 || ! app(OpenAI::class)->available()) {
            return null;
        }

        $key = 'compare-takeaway:'.collect($creators)->sort()->join(',').":{$period}";

        return Cache::remember($key, now()->addDay(), function () use ($creators, $period) {
            $input = $this->rows($creators, $period)->map(fn (array $row) => [
                'creator' => $row['influencer']->name,
                'posts' => $row['posts'],
                'posts_per_week' => $row['per_week'],
                'total_views' => $row['views'] ?? 'not available',
                'average_engagement_per_post' => $row['engagement'] ?? 'not available',
                'top_topics' => $row['topics'],
                'platforms' => $row['platforms']->map->label()->all(),
            ]);

            return app(OpenAI::class)->json(
                'large',
                'You compare social media creators for a fan. In one or two plain sentences, give the single most useful takeaway from these numbers over the last '.$period.' days. Do not invent numbers; ignore metrics marked not available.',
                json_encode($input),
                'compare_takeaway',
                ['type' => 'object', 'additionalProperties' => false, 'required' => ['takeaway'], 'properties' => ['takeaway' => ['type' => 'string']]],
            )['takeaway'] ?? null;
        });
    }
}
