<?php

namespace App\Http\Controllers\Api\V1;

use App\AI\OpenAI;
use App\Analytics\CreatorComparison;
use App\Http\Api\Marks;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\InfluencerResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Creator Compare: up to five creators side by side over 7, 30 or 90 days, and an AI takeaway.
 * The same numbers as pages/compare (CreatorComparison).
 */
#[Group('Compare', 'Creators side by side, and an AI takeaway.', weight: 21)]
class CompareController extends Controller
{
    /**
     * One row per creator, in the order given. Unknown ids are left out. `views` and
     * `engagement` are null when no post in the period reports them.
     */
    public function index(Request $request, CreatorComparison $comparison): JsonResponse
    {
        [$creators, $period] = $this->input($request);

        $rows = $comparison->rows($creators, $period);
        Marks::influencers($rows->pluck('influencer'), $request->user());

        return response()->json([
            'data' => $rows->map(fn (array $row) => [
                'influencer' => (new InfluencerResource($row['influencer']))->resolve($request),
                'posts' => $row['posts'],
                'per_week' => $row['per_week'],
                'views' => $row['views'],
                'engagement' => $row['engagement'],
                'topics' => $row['topics'],
                'platforms' => $row['platforms']->map(fn ($p) => $p->value)->values(),
            ])->values(),
            'meta' => [
                'period' => $period,
                'periods' => CreatorComparison::PERIODS,
                'max' => CreatorComparison::MAX,
                'share_url' => route('compare', ['creators' => $creators, 'period' => $period]),
            ],
        ]);
    }

    /**
     * The AI's one or two sentence takeaway, cached for a day per creator set and period. Null
     * with fewer than two creators, when AI is off (`meta.ai_available`) or the call failed.
     */
    public function takeaway(Request $request, CreatorComparison $comparison): JsonResponse
    {
        [$creators, $period] = $this->input($request);

        return response()->json([
            'data' => ['takeaway' => $comparison->takeaway($creators, $period)],
            'meta' => ['ai_available' => app(OpenAI::class)->available()],
        ]);
    }

    /**
     * @return array{0: list<int>, 1: int}
     */
    protected function input(Request $request): array
    {
        $validated = $request->validate([
            'influencers' => ['required', 'array', 'min:1', 'max:'.CreatorComparison::MAX],
            'influencers.*' => ['integer'],
            'period' => ['nullable', 'integer', Rule::in(CreatorComparison::PERIODS)],
        ]);

        return [CreatorComparison::creators($validated['influencers']), (int) ($validated['period'] ?? 30)];
    }
}
