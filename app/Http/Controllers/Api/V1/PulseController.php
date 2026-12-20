<?php

namespace App\Http\Controllers\Api\V1;

use App\Discovery\Pulse;
use App\Enums\Platform;
use App\Http\Api\Marks;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\InfluencerResource;
use App\Http\Resources\V1\PostResource;
use App\Http\Resources\V1\TopicResource;
use App\Models\Country;
use App\Models\Influencer;
use App\Models\Post;
use App\Models\Taxonomy;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

/**
 * Followly Pulse: what creators posted in a time range compared with the range before, the same
 * numbers as pages/pulse on the website (cached there for ten minutes per filter combination).
 */
#[Group('Pulse and Leaderboard', 'Followly Pulse and the Creator Leaderboard.', weight: 12)]
class PulseController extends Controller
{
    /**
     * The whole Pulse page: totals, busiest topics with a sparkline, posts doing far better than
     * their account's usual (`lift`, times usual), fastest-growing creators, countries and the
     * latest activity. Filters: range (24h, 7d, 30d), platform, category (slug), country (ISO2)
     * and language.
     */
    public function index(Request $request): JsonResponse
    {
        $pulse = $this->pulse($request);
        $user = $request->user();
        $stats = $pulse->stats();

        $popular = Marks::posts($pulse->popularPosts(), $user);
        $rising = $pulse->rising();
        Marks::influencers($rising, $user);

        return response()->json([
            'data' => [
                'stats' => [
                    'posts' => $stats['posts'],
                    'previous_posts' => $stats['previous_posts'],
                    'change' => $stats['change'],
                    'creators' => $stats['creators'],
                    'previous_creators' => $stats['previous_creators'],
                    'creators_change' => $stats['creators_change'],
                    'countries' => $stats['countries'],
                ],
                'topics' => $pulse->topics()->map(fn (array $row) => [
                    'topic' => (new TopicResource($row['topic']))->resolve($request),
                    'posts' => $row['posts'],
                    'previous' => $row['previous'],
                    'change' => $row['change'],
                    'spark' => array_values($row['spark']),
                ])->values(),
                'popular' => $popular->map(fn (Post $post) => [
                    'lift' => round((float) $post->lift, 1),
                    'post' => (new PostResource($post))->resolve($request),
                ])->values(),
                'rising' => $rising->map(fn (Influencer $influencer) => [
                    'growth' => (float) $influencer->growth,
                    'influencer' => (new InfluencerResource($influencer))->resolve($request),
                ])->values(),
                'countries' => $pulse->countries()->map(fn (array $row) => [
                    'country' => ['id' => $row['country']->id, 'name' => $row['country']->name, 'iso2' => $row['country']->iso2],
                    'posts' => $row['posts'],
                    'creators' => $row['creators'],
                ])->values(),
                'activity' => $this->activityOf($pulse, $request),
            ],
            'meta' => [
                'range' => $pulse->range,
                'ranges' => collect(Pulse::RANGES)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
                'languages' => $this->languages(),
                'cached_seconds' => Pulse::CACHE_SECONDS,
            ],
        ]);
    }

    /**
     * The latest synced posts with the same filters, newest first. Not cached: poll it while the
     * screen is open (the website does every 30 seconds).
     */
    public function activity(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->activityOf($this->pulse($request), $request)]);
    }

    protected function pulse(Request $request): Pulse
    {
        $validated = $request->validate([
            'range' => ['nullable', Rule::in(array_keys(Pulse::RANGES))],
            'platform' => ['nullable', Rule::enum(Platform::class)],
            'category' => ['nullable', 'string', Rule::exists('taxonomies', 'slug')->where('type', 'category')],
            'country' => ['nullable', 'string', 'size:2', Rule::exists('countries', 'iso2')],
            'language' => ['nullable', 'string', 'max:20'],
        ]);

        return new Pulse(
            platform: Platform::tryFrom((string) ($validated['platform'] ?? '')),
            categoryId: filled($validated['category'] ?? null) ? Taxonomy::where('type', 'category')->where('slug', $validated['category'])->value('id') : null,
            countryId: filled($validated['country'] ?? null) ? Country::where('iso2', $validated['country'])->value('id') : null,
            language: ($validated['language'] ?? null) ?: null,
            range: $validated['range'] ?? '24h',
        );
    }

    /**
     * @return Collection<int, array{action: string, post: array}>
     */
    protected function activityOf(Pulse $pulse, Request $request): Collection
    {
        return Marks::posts($pulse->activity(), $request->user())->map(fn (Post $post) => [
            'action' => Pulse::action($post),
            'post' => (new PostResource($post))->resolve($request),
        ])->values();
    }

    /**
     * @return list<string>
     */
    protected function languages(): array
    {
        return Cache::remember('api:v1:pulse:languages', now()->addHour(), fn () => Influencer::whereNotNull('language')->distinct()->orderBy('language')->pluck('language')->all());
    }
}
