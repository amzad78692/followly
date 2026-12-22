<?php

namespace App\Http\Controllers\Api\V1;

use App\AI\Intelligence;
use App\AI\OpenAI;
use App\Enums\DigestFrequency;
use App\Http\Api\Marks;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\PostResource;
use App\Http\Resources\V1\TopicResource;
use App\Models\AiBriefing;
use App\Models\Post;
use App\Models\Topic;
use App\Models\User;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * AI Intelligence and the Daily Briefing: the same content as pages/intelligence on the website.
 * Nothing here calls the AI: briefings are written each morning by GenerateBriefing and summaries
 * by TagPost, both of which stop while AI is paused or over its monthly budget. `meta.ai_available`
 * says whether they are being written now.
 */
#[Group('AI Intelligence', 'The Daily Briefing, catch-up, topic highlights and AI preferences.', weight: 13)]
class IntelligenceController extends Controller
{
    /** Summarized posts shown under "Latest summaries", as on the website. */
    public const SUMMARIZED = 10;

    /**
     * Everything on the AI Intelligence screen but the briefing: what happened since the last
     * visit, the week's topics (Hot, Rising, Trending), a compare of what creators said about one
     * topic, the latest summarized posts and the user's AI preferences.
     */
    public function index(Request $request, Intelligence $intelligence): JsonResponse
    {
        $user = $request->user();
        $catchUp = $intelligence->catchUp($user);
        $highlights = $intelligence->topicHighlights($user);
        $summarized = Post::feedFor($user)->visible()->whereNotNull('summary')->with('influencer', 'topics')->limit(self::SUMMARIZED)->get();

        return response()->json([
            'data' => [
                'catch_up' => [
                    'since' => Carbon::instance($catchUp['since'])->utc()->toIso8601ZuluString(),
                    'posts' => $catchUp['posts'],
                    'alerts' => $catchUp['alerts'],
                    'creators' => $catchUp['creators']->map(fn ($row) => ['name' => $row->name, 'posts' => (int) $row->posts])->values(),
                    'latest' => $this->posts($catchUp['latest'], $request),
                ],
                'highlights' => $highlights->map(fn (array $item) => [
                    'topic' => (new TopicResource($item['topic']))->resolve($request),
                    'posts' => $item['posts'],
                    'label' => $item['label'],
                ])->values(),
                'compare' => $this->compare($user, $this->latestBriefing($user), $intelligence, $request),
                'summarized' => $this->posts($summarized, $request),
                'preferences' => $this->preferencesOf($user),
            ],
            'meta' => $this->meta($user, $highlights),
        ]);
    }

    /**
     * Today's Daily Briefing, or yesterday's until today's is written; null when there is none
     * (no followed creators posted, or AI is off). Each section lists the posts it is based on.
     */
    public function briefing(Request $request, Intelligence $intelligence): JsonResponse
    {
        $user = $request->user();
        $briefing = $this->latestBriefing($user);

        if (! $briefing) {
            return response()->json(['data' => null, 'meta' => ['ai_available' => app(OpenAI::class)->available()]]);
        }

        $content = $briefing->content ?? [];
        $posts = $this->briefingPosts($briefing, $user);

        return response()->json([
            'data' => [
                'date' => $briefing->date->toDateString(),
                'today' => $briefing->date->isToday(),
                'headline' => $content['headline'] ?? null,
                'sections' => collect($content['sections'] ?? [])->map(fn (array $section) => [
                    'topic' => $section['topic'],
                    'summary' => $section['summary'],
                    'posts' => $this->posts(collect($section['post_ids'] ?? [])->map(fn ($id) => $posts->get($id))->filter()->values(), $request),
                ])->values(),
                'compare' => $this->compare($user, $briefing, $intelligence, $request),
                'created_at' => $briefing->created_at?->utc()->toIso8601ZuluString(),
            ],
            'meta' => ['ai_available' => app(OpenAI::class)->available()],
        ]);
    }

    /**
     * Change the AI preferences: the topics the user follows (replaces them), summary style
     * (short or detailed), the email digest (daily, weekly or off) and briefing_push: push the
     * Daily Briefing each morning (local time, needs push on and a registered device).
     */
    public function updatePreferences(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'topics' => ['sometimes', 'array', 'max:100'],
            'topics.*' => ['integer', Rule::exists('topics', 'id')],
            'style' => ['sometimes', Rule::in(array_keys(Intelligence::STYLES))],
            'digest' => ['sometimes', Rule::in(['off', ...array_column(DigestFrequency::cases(), 'value')])],
            'briefing_push' => ['sometimes', 'boolean'],
        ]);

        $user = $request->user();

        if (array_key_exists('topics', $validated)) {
            $user->followedTopics()->sync($validated['topics']);
        }

        $changes = [];

        $ai = array_filter([
            'summary_style' => $validated['style'] ?? null,
            'briefing_push' => isset($validated['briefing_push']) ? (bool) $validated['briefing_push'] : null,
        ], fn ($value) => $value !== null);

        if ($ai) {
            $changes['user_preferences'] = array_replace_recursive($user->user_preferences ?? [], ['ai' => $ai]);
        }

        if (array_key_exists('digest', $validated)) {
            $changes['email_digest'] = DigestFrequency::tryFrom($validated['digest']);
        }

        if ($changes) {
            $user->update($changes);
        }

        return response()->json(['data' => $this->preferencesOf($user->refresh())]);
    }

    protected function latestBriefing(User $user): ?AiBriefing
    {
        return $user->aiBriefings()->where('date', '>=', today()->subDay()->toDateString())->latest('date')->first();
    }

    /**
     * @return Collection<int, Post> visible posts the briefing links to, by id
     */
    protected function briefingPosts(?AiBriefing $briefing, User $user): Collection
    {
        $content = $briefing?->content ?? [];
        $ids = collect($content['sections'] ?? [])->pluck('post_ids')->flatten()->merge($content['compare']['post_ids'] ?? []);

        return $ids->isEmpty() ? collect() : Post::whereIn('id', $ids)->visible()->with('influencer', 'topics')->get()->keyBy('id');
    }

    /**
     * The briefing's compare with its AI takeaway when there is one, else the live compare without.
     */
    protected function compare(User $user, ?AiBriefing $briefing, Intelligence $intelligence, Request $request): ?array
    {
        $saved = $briefing?->content['compare'] ?? null;
        $topic = $saved ? Topic::find($saved['topic_id']) : null;
        $compare = null;

        if ($topic) {
            $posts = $this->briefingPosts($briefing, $user);
            $chosen = collect($saved['post_ids'])->map(fn ($id) => $posts->get($id))->filter()->values();

            if ($chosen->count() >= 2) {
                $compare = ['topic' => $topic, 'posts' => $chosen, 'takeaway' => $saved['takeaway']];
            }
        }

        $compare ??= $intelligence->compare($user);

        return $compare ? [
            'topic' => (new TopicResource($compare['topic']))->resolve($request),
            'takeaway' => $compare['takeaway'] ?? null,
            'posts' => $this->posts($compare['posts'], $request),
        ] : null;
    }

    protected function posts(Collection $posts, Request $request): array
    {
        return PostResource::collection(Marks::posts($posts, $request->user()))->resolve($request);
    }

    protected function preferencesOf(User $user): array
    {
        return [
            'topics' => $user->followedTopics()->pluck('topics.id')->map(fn ($id) => (int) $id)->values(),
            'style' => Intelligence::style($user),
            'digest' => $user->email_digest?->value ?? 'off',
            'briefing_push' => (bool) ($user->user_preferences['ai']['briefing_push'] ?? false),
        ];
    }

    protected function meta(User $user, Collection $highlights): array
    {
        $followed = $user->followedTopics()->pluck('topics.id');

        $choices = Topic::where('is_featured', true)
            ->orWhereIn('id', $followed)
            ->orWhereIn('id', $highlights->pluck('topic.id'))
            ->orderBy('name')->limit(30)->get();

        return [
            'ai_available' => app(OpenAI::class)->available(),
            'styles' => collect(Intelligence::STYLES)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
            'topic_choices' => TopicResource::collection(Marks::topics($choices, $user))->resolve(),
        ];
    }
}
