<?php

namespace App\Jobs;

use App\AI\OpenAI;
use App\Models\Post;
use App\Models\Topic;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;

/**
 * Ask the small model for each post's topics, hashtags and a one-line summary. Topics are matched
 * to existing ones by slug or created. Posts without text, or already summarized, are skipped.
 */
class TagPost implements ShouldQueue
{
    use Queueable;

    const BATCH = 20;

    /** Characters of each post sent; the opening says what it is about. */
    const MAX_CHARS = 1500;

    /** @param  list<int>  $postIds */
    public function __construct(public array $postIds) {}

    public static function text(Post $post): string
    {
        return Str::limit(trim($post->title."\n".$post->body), self::MAX_CHARS, '');
    }

    public function handle(OpenAI $ai): void
    {
        $posts = Post::whereIn('id', $this->postIds)->whereNull('summarized_at')->get()
            ->filter(fn (Post $post) => self::text($post) !== '')
            ->keyBy('id');

        if ($posts->isEmpty()) {
            return;
        }

        $known = Topic::orderByDesc('is_featured')->orderBy('id')->limit(150)->pluck('name')->implode(', ');

        $answer = $ai->json('small',
            'You tag social media posts. For each post give 1 to 3 short topics (Title Case, broad, e.g. "Football", "AI", "Cooking"), '
            .'prefer these existing topics when they fit: '.($known ?: 'none yet').'. '
            .'Give up to 5 hashtags without "#", and a neutral one-line summary under 140 characters in the language of the post.',
            $posts->map(fn (Post $post) => ['id' => $post->id, 'text' => self::text($post)])->values()->toJson(JSON_UNESCAPED_UNICODE),
            'post_tags',
            [
                'type' => 'object',
                'additionalProperties' => false,
                'required' => ['posts'],
                'properties' => ['posts' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['id', 'topics', 'hashtags', 'summary'],
                    'properties' => [
                        'id' => ['type' => 'integer'],
                        'topics' => ['type' => 'array', 'items' => ['type' => 'string']],
                        'hashtags' => ['type' => 'array', 'items' => ['type' => 'string']],
                        'summary' => ['type' => 'string'],
                    ],
                ]]],
            ],
        );

        foreach ($answer['posts'] ?? [] as $tags) {
            $post = $posts->get($tags['id'] ?? null);

            if (! $post) {
                continue;
            }

            $topicIds = collect($tags['topics'])->take(3)
                ->map(fn ($name) => Str::limit(trim($name), 60, ''))
                ->filter(fn ($name) => Str::slug($name) !== '')
                ->map(fn ($name) => Topic::firstOrCreate(['slug' => Str::slug($name)], ['name' => $name])->id);

            $post->topics()->syncWithoutDetaching($topicIds->all());
            $post->update([
                'summary' => Str::limit(trim($tags['summary']), 300),
                'hashtags' => collect($tags['hashtags'])->map(fn ($tag) => ltrim(trim($tag), '#'))->filter()->unique()->take(5)->values()->all(),
                'summarized_at' => now(),
            ]);
        }
    }
}
