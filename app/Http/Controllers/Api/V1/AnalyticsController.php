<?php

namespace App\Http\Controllers\Api\V1;

use App\Analytics\CreatorReport;
use App\Http\Api\Marks;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\InfluencerResource;
use App\Http\Resources\V1\PostResource;
use App\Models\Influencer;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Creator Analytics: post statistics for the creators the user follows, against the period
 * before (CreatorReport, as on pages/analytics). Only followed creators can be reported on.
 */
#[Group('Analytics', 'Post statistics for followed creators.', weight: 23)]
class AnalyticsController extends Controller
{
    /**
     * Every followed creator together: KPIs, daily views, likes and comments, the posting
     * heatmap, platforms, formats, and one row per creator ranked by views (Top Performers).
     */
    public function index(Request $request): JsonResponse
    {
        $days = $this->days($request);
        $followed = $request->user()->followedInfluencers()->with('media')->orderBy('name')->get();
        Marks::influencers($followed, $request->user());
        $report = new CreatorReport($followed->modelKeys(), $days);
        $byId = $followed->keyBy('id');

        return response()->json([
            'data' => [
                ...$this->report($report),
                'creators_count' => $followed->count(),
                'top' => $report->perCreator()->map(fn (array $row) => [
                    'influencer' => (new InfluencerResource($byId[$row['influencer_id']]))->resolve($request),
                    'posts' => $row['posts'],
                    'views' => $row['views'],
                    'engagement' => $row['engagement'],
                    'change' => $row['change'],
                ])->values(),
            ],
            'meta' => $this->meta($days),
        ]);
    }

    /**
     * One followed creator: the same numbers plus their best posts, posting habits and
     * follower growth per account.
     */
    public function show(Request $request, Influencer $influencer): JsonResponse
    {
        abort_unless($request->user()->follows()->where('influencer_id', $influencer->id)->exists(), 404);

        $days = $this->days($request);
        $report = new CreatorReport([$influencer->id], $days);
        $best = $report->best();

        $growth = $influencer->accounts()
            ->with(['snapshots' => fn ($q) => $q->whereDate('captured_on', '>=', today()->subDays($days))->orderBy('captured_on')])
            ->get()
            ->filter(fn ($account) => $account->snapshots->isNotEmpty())
            ->map(fn ($account) => [
                'platform' => $account->platform->value,
                'first' => $first = (int) $account->snapshots->first()->followers,
                'last' => $last = (int) $account->snapshots->last()->followers,
                'change' => $first ? round(($last - $first) / $first * 100, 1) : null,
                'points' => $account->snapshots->map(fn ($s) => ['date' => $s->captured_on->toDateString(), 'followers' => (int) $s->followers])->values(),
            ])
            ->values();

        return response()->json([
            'data' => [
                'influencer' => (new InfluencerResource(Marks::influencers(collect([$influencer->load('media')]), $request->user())->first()))->resolve($request),
                ...$this->report($report),
                'posts_per_week' => $report->postsPerWeek(),
                'most_active_day' => $report->mostActiveDay(),
                'primary_format' => $report->primaryFormat(),
                'best' => PostResource::collection(Marks::posts($best, $request->user()))->resolve($request),
                'growth' => $growth,
            ],
            'meta' => $this->meta($days),
        ]);
    }

    protected function days(Request $request): int
    {
        $validated = $request->validate(['days' => ['nullable', 'integer', Rule::in(CreatorReport::RANGES)]]);

        return (int) ($validated['days'] ?? 30);
    }

    /**
     * @return array<string, mixed>
     */
    protected function report(CreatorReport $report): array
    {
        return [
            'from' => $report->start->toDateString(),
            'to' => $report->end->toDateString(),
            // value and change against the period before (null with nothing to compare with).
            'kpis' => collect($report->kpis())->map(fn (array $tile, string $key) => [
                'key' => $key,
                'value' => $tile['value'],
                'change' => $tile['change'],
            ])->values(),
            'daily' => collect(CreatorReport::METRICS)->mapWithKeys(fn (string $metric) => [
                $metric => collect($report->daily($metric))->map(fn ($value, $date) => ['date' => $date, 'value' => $value])->values(),
            ]),
            // One row per week (its Monday), seven counts Monday to Sunday.
            'heatmap' => collect($report->heatmap())->map(fn (array $days, string $week) => ['week' => $week, 'days' => array_values($days)])->values(),
            'platforms' => $report->platforms()->map(fn (array $row) => [...$row, 'platform' => $row['platform']->value])->values(),
            'formats' => collect($report->breakdown())->map(fn ($count, $format) => ['format' => $format, 'count' => $count])->values(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function meta(int $days): array
    {
        return ['days' => $days, 'ranges' => CreatorReport::RANGES, 'metrics' => CreatorReport::METRICS];
    }
}
