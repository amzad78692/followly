<?php

namespace App\Feed;

use App\AI\OpenAI;
use App\Enums\Platform;
use App\Enums\PostType;
use App\Models\Post;
use Illuminate\Support\Str;

/**
 * Groups posts that tell the same story across platforms: same influencer, a different
 * account, published within 24 hours, and either a shared link, captions at least 80% similar after
 * cleanup (60–80% asks the AI), or (for podcast and video episodes) titles at least 80% similar. Grouped posts share
 * posts.group_id (the first grouped post's id). Works for every platform: all drivers store posts
 * through AccountSyncer, which fires PostsSynced for GroupNewPosts.
 */
class SmartLink
{
    public const WINDOW_HOURS = 24;

    public const SIMILARITY = 80;

    /** Captions this similar are a close call that the AI check may settle (Phase 5). */
    public const CLOSE_CALL = 60;

    /** Long YouTube descriptions would make similar_text() slow; the opening is enough to compare. */
    protected const COMPARE_CHARS = 300;

    public function __construct(protected OpenAI $ai) {}

    /**
     * Put the post in the group of the first matching post. Returns the group id, or null.
     */
    public function group(Post $post): ?int
    {
        if (! $post->published_at || $post->group_id) {
            return $post->group_id;
        }

        $match = Post::query()
            ->where('influencer_id', $post->influencer_id)
            ->where('influencer_account_id', '!=', $post->influencer_account_id)
            ->whereBetween('published_at', [
                $post->published_at->copy()->subHours(self::WINDOW_HOURS),
                $post->published_at->copy()->addHours(self::WINDOW_HOURS),
            ])
            ->orderBy('published_at')
            ->get()
            ->first(fn (Post $other) => $this->sameStory($post, $other));

        if (! $match) {
            return null;
        }

        $groupId = $match->group_id ?? min($match->id, $post->id);
        $match->group_id ??= $groupId;
        $match->saveQuietly();
        $post->group_id = $groupId;
        $post->saveQuietly();

        return $groupId;
    }

    /**
     * A stored visible post whose permalink holds the link's video id or path (tracking query
     * strings ignored). Used by the SmartLink page and API to open a pasted link.
     * shortcut: matches the stored permalink form only (e.g. youtu.be links work, youtube.com/shorts/… do not
     * match a watch?v= permalink); compare external ids per platform if users paste other forms.
     */
    public static function postForLink(Platform $platform, string $url): ?Post
    {
        $path = trim((string) parse_url($url, PHP_URL_PATH), '/');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $needle = match (true) {
            isset($query['v']) => 'v='.$query['v'],
            parse_url($url, PHP_URL_HOST) === 'youtu.be' => "v={$path}",
            default => $path,
        };

        if (mb_strlen($needle) < 3) {
            return null;
        }

        return Post::visible()->where('platform', $platform)->where('permalink', 'like', '%'.$needle.'%')->first();
    }

    public function sameStory(Post $a, Post $b): bool
    {
        if (array_intersect($this->links($a), $this->links($b))) {
            return true;
        }

        // Spotify, Apple and YouTube describe one episode differently, but keep its title.
        if (($a->type === PostType::Episode || $b->type === PostType::Episode)
            && $this->similarity($this->clean((string) $a->title), $this->clean((string) $b->title)) >= self::SIMILARITY) {
            return true;
        }

        $percent = $this->similarity($this->caption($a), $this->caption($b));

        return $percent >= self::SIMILARITY
            || ($percent >= self::CLOSE_CALL && $this->aiSaysSameStory($a, $b));
    }

    /**
     * Percent similarity of two cleaned texts; 0 when either is too short to say anything.
     */
    protected function similarity(string $x, string $y): float
    {
        // Very short captions ("🔥", "New video!") say too little to call it the same story.
        if (mb_strlen($x) < 10 || mb_strlen($y) < 10) {
            return 0;
        }

        similar_text($x, $y, $percent);

        return $percent;
    }

    /**
     * AI check on close calls (captions 60–80% similar), small model. False when AI is off.
     */
    protected function aiSaysSameStory(Post $a, Post $b): bool
    {
        $answer = $this->ai->json('small',
            'Two posts by the same creator on different platforms. Answer whether they announce or share the same story, video, episode or news.',
            json_encode(['a' => Str::limit("{$a->title} {$a->body}", 600), 'b' => Str::limit("{$b->title} {$b->body}", 600)], JSON_UNESCAPED_UNICODE),
            'same_story',
            ['type' => 'object', 'additionalProperties' => false, 'required' => ['same'], 'properties' => ['same' => ['type' => 'boolean']]],
        );

        return (bool) ($answer['same'] ?? false);
    }

    /**
     * Links in the caption plus the post's own address, without scheme, www and trailing slash.
     *
     * @return array<int, string>
     */
    public function links(Post $post): array
    {
        preg_match_all('~https?://\S+~i', "{$post->title} {$post->body}", $found);

        return collect([...$found[0], $post->permalink])
            ->filter()
            ->map(fn (string $url) => rtrim(preg_replace('~^https?://(www\.)?~i', '', Str::lower(rtrim($url, '.,!?)'))), '/'))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Title and body in lower case without links, mentions, hashtags' # sign, emoji and punctuation.
     */
    public function caption(Post $post): string
    {
        return $this->clean("{$post->title} {$post->body}");
    }

    protected function clean(string $text): string
    {
        $text = preg_replace(['~https?://\S+~u', '~@\w+~u', '~[^\p{L}\p{N}\s]+~u', '~\s+~u'], ['', '', ' ', ' '], Str::lower($text));

        return mb_substr(trim($text), 0, self::COMPARE_CHARS);
    }
}
