<?php

namespace App\Jobs;

use App\AI\Intelligence;
use App\AI\OpenAI;
use App\Models\Post;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;

/**
 * Today's AI Daily Briefing for one user: the main stories from followed creators in the last
 * 24 hours, grouped by topic with the posts they come from, plus the Creator Compare takeaway.
 * Stored in ai_briefings; nothing is written when there are no posts or AI is off.
 */
class GenerateBriefing implements ShouldQueue
{
    use Queueable;

    /** Most posts sent to the model. */
    const MAX_POSTS = 40;

    public function __construct(public int $userId) {}

    public function handle(OpenAI $ai, Intelligence $intelligence): void
    {
        $user = User::find($this->userId);

        if (! $user || $user->aiBriefings()->whereDate('date', today())->exists()) {
            return;
        }

        $posts = Post::feedFor($user)->visible()->where('published_at', '>=', now()->subDay())
            ->with('influencer', 'topics')->limit(self::MAX_POSTS)->get();

        if ($posts->isEmpty()) {
            return;
        }

        $compare = $intelligence->compare($user);
        $detailed = Intelligence::style($user) === 'detailed';

        $answer = $ai->json('large',
            'You write a morning briefing of what creators the user follows posted in the last 24 hours. '
            .'Group the main stories into 2 to 5 sections by topic, most important first. Each section: a topic name, '
            .($detailed ? 'a 3 to 4 sentence summary' : 'a one or two sentence summary').' naming the creators, and the ids of the posts it is based on. '
            .'Also a one-line headline for the whole briefing. '
            .'"takeaway": if compare_posts is not empty, one sentence on what those creators agree or differ on about compare_topic; otherwise an empty string. '
            .'Only use the posts given; do not invent facts.'
            .($user->followedTopics()->exists() ? ' The user cares most about: '.$user->followedTopics()->pluck('name')->implode(', ').'.' : ''),
            json_encode([
                'posts' => $posts->map(fn (Post $post) => [
                    'id' => $post->id,
                    'creator' => $post->influencer?->name,
                    'platform' => $post->platform->label(),
                    'topics' => $post->topics->pluck('name'),
                    'text' => $post->summary ?: Str::limit(TagPost::text($post), 400),
                ]),
                'compare_topic' => $compare['topic']->name ?? null,
                'compare_posts' => $compare ? $compare['posts']->map(fn (Post $post) => [
                    'creator' => $post->influencer?->name,
                    'summary' => $post->summary,
                ]) : [],
            ], JSON_UNESCAPED_UNICODE),
            'daily_briefing',
            [
                'type' => 'object',
                'additionalProperties' => false,
                'required' => ['headline', 'sections', 'takeaway'],
                'properties' => [
                    'headline' => ['type' => 'string'],
                    'takeaway' => ['type' => 'string'],
                    'sections' => ['type' => 'array', 'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['topic', 'summary', 'post_ids'],
                        'properties' => [
                            'topic' => ['type' => 'string'],
                            'summary' => ['type' => 'string'],
                            'post_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
                        ],
                    ]],
                ],
            ],
        );

        if (! $answer || empty($answer['sections'])) {
            return;
        }

        $ids = $posts->modelKeys();

        $user->aiBriefings()->create([
            'date' => today(),
            'content' => [
                'headline' => $answer['headline'],
                'sections' => collect($answer['sections'])->map(fn ($section) => [
                    'topic' => $section['topic'],
                    'summary' => $section['summary'],
                    'post_ids' => array_values(array_intersect($section['post_ids'], $ids)),
                ])->all(),
                'compare' => $compare && filled($answer['takeaway']) ? [
                    'topic_id' => $compare['topic']->id,
                    'post_ids' => $compare['posts']->modelKeys(),
                    'takeaway' => $answer['takeaway'],
                ] : null,
            ],
        ]);
    }
}
