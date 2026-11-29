<?php

namespace App\Discovery;

use App\Enums\Platform;
use App\Enums\PostType;
use App\Feed\SmartFeed;
use App\Models\Country;
use App\Models\Influencer;
use App\Models\Post;
use App\Models\Topic;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Numbers for Followly Pulse (/pulse): what creators posted in a time range compared with the range
 * before it, narrowed by platform, category, country and language. Everything but the live
 * activity list is cached for CACHE_SECONDS per filter combination; warm() keeps the unfiltered ones fresh.
 */
class Pulse
{
    public const RANGES = ['24h' => 'Last 24 hours', '7d' => 'Last 7 days', '30d' => 'Last 30 days'];

    public const CACHE_SECONDS = 600;

    public const SPARK_POINTS = 7;

    protected Carbon $from;

    protected Carbon $previousFrom;

    public function __construct(
        public ?Platform $platform = null,
        public ?int $categoryId = null,
        public ?int $countryId = null,
        public ?string $language = null,
        public string $range = '24h',
    ) {
        $this->range = array_key_exists($range, self::RANGES) ? $range : '24h';
        $days = ['24h' => 1, '7d' => 7, '30d' => 30][$this->range];
        $this->from = now()->subDays($days);
        $this->previousFrom = now()->subDays($days * 2);
    }

    /**
     * Visible posts of live creators matching the filters, published from $from (until $to).
     */
    public function posts(?Carbon $from = null, ?Carbon $to = null): Builder
    {
        return Post::query()
            ->visible()
            ->join('influencers', 'influencers.id', '=', 'posts.influencer_id')
            ->whereNull('influencers.deleted_at')
            ->when($this->platform, fn (Builder $q, Platform $p) => $q->where('posts.platform', $p->value))
            ->when($this->categoryId, fn (Builder $q, int $id) => $q->where('influencers.category_id', $id))
            ->when($this->countryId, fn (Builder $q, int $id) => $q->where('influencers.country_id', $id))
            ->when($this->language, fn (Builder $q, string $language) => $q->where('influencers.language', $language))
            ->when($from, fn (Builder $q, Carbon $from) => $q->where('posts.published_at', '>=', $from))
            ->when($to, fn (Builder $q, Carbon $to) => $q->where('posts.published_at', '<', $to));
    }

    /**
     * @return array{posts: int, previous_posts: int, change: ?float, creators: int, previous_creators: int, creators_change: ?float, countries: int}
     */
    public function stats(): array
    {
        return $this->cached('stats', function () {
            // One scan per range: count(distinct) skips creators without a country.
            $count = fn (Builder $posts) => $posts->toBase()
                ->selectRaw('count(*) as posts, count(distinct posts.influencer_id) as creators, count(distinct influencers.country_id) as countries')
                ->first();
            $current = $count($this->posts($this->from));
            $previous = $count($this->posts($this->previousFrom, $this->from));

            $stats = [
                'posts' => (int) $current->posts,
                'previous_posts' => (int) $previous->posts,
                'creators' => (int) $current->creators,
                'previous_creators' => (int) $previous->creators,
                'countries' => (int) $current->countries,
            ];

            return $stats + [
                'change' => self::change($stats['posts'], $stats['previous_posts']),
                'creators_change' => self::change($stats['creators'], $stats['previous_creators']),
            ];
        });
    }

    /**
     * Topics with the most posts in the range, with the previous range's count, % change and
     * SPARK_POINTS post counts across the range for a sparkline.
     *
     * @return Collection<int, array{topic: Topic, posts: int, previous: int, change: ?float, spark: array<int, int>}>
     */
    public function topics(int $limit = 8): Collection
    {
        return $this->cached("topics:{$limit}", function () use ($limit) {
            $counts = $this->posts($this->from)
                ->join('post_topic', 'post_topic.post_id', '=', 'posts.id')
                ->groupBy('post_topic.topic_id')
                ->orderByRaw('count(*) desc')
                ->limit($limit)
                ->selectRaw('post_topic.topic_id, count(*) as total')
                ->pluck('total', 'topic_id');

            if ($counts->isEmpty()) {
                return collect();
            }

            $previous = $this->posts($this->previousFrom, $this->from)
                ->join('post_topic', 'post_topic.post_id', '=', 'posts.id')
                ->whereIn('post_topic.topic_id', $counts->keys())
                ->groupBy('post_topic.topic_id')
                ->selectRaw('post_topic.topic_id, count(*) as total')
                ->pluck('total', 'topic_id');

            // shortcut: buckets in PHP from every matching publish time (one pass, no models), move to SQL if topics get very busy.
            $from = $this->from->getTimestamp();
            $span = max(1, now()->getTimestamp() - $from);
            $spark = [];
            $rows = $this->posts($this->from)
                ->join('post_topic', 'post_topic.post_id', '=', 'posts.id')
                ->whereIn('post_topic.topic_id', $counts->keys())
                ->toBase()
                ->get(['post_topic.topic_id', 'posts.published_at']);

            foreach ($rows as $row) {
                $bucket = max(0, min(self::SPARK_POINTS - 1, intdiv((Carbon::parse($row->published_at)->getTimestamp() - $from) * self::SPARK_POINTS, $span)));
                $spark[$row->topic_id] ??= array_fill(0, self::SPARK_POINTS, 0);
                $spark[$row->topic_id][$bucket]++;
            }

            $topics = Topic::whereIn('id', $counts->keys())->get()->keyBy('id');

            return $counts->map(fn ($total, $id) => [
                'topic' => $topics[$id],
                'posts' => (int) $total,
                'previous' => (int) ($previous[$id] ?? 0),
                'change' => self::change((int) $total, (int) ($previous[$id] ?? 0)),
                'spark' => $spark[$id] ?? array_fill(0, self::SPARK_POINTS, 0),
            ])->values();
        });
    }

    /**
     * Posts from the last 24 hours with the most likes + comments compared with their account's
     * usual (average over the last 30 days), best first. Each post gets a `lift` (times usual).
     */
    public function popularPosts(int $limit = 6): Collection
    {
        return $this->cached("popular:{$limit}", function () use ($limit) {
            $engagement = SmartFeed::engagement('posts');

            $usual = DB::table('posts')
                ->where('published_at', '>=', now()->subDays(30))
                ->whereNull('hidden_at')
                ->groupBy('influencer_account_id')
                ->selectRaw("influencer_account_id as usual_account_id, avg({$engagement}) as usual_engagement");

            return $this->posts(now()->subDay())
                ->joinSub($usual, 'usual', 'usual.usual_account_id', '=', 'posts.influencer_account_id')
                ->where('usual.usual_engagement', '>', 0)
                ->whereRaw("{$engagement} > 0")
                ->select('posts.*')
                ->selectRaw("({$engagement}) / usual.usual_engagement as lift")
                ->orderByDesc('lift')
                ->orderByDesc('posts.id')
                ->with(['influencer.media', 'account'])
                ->limit($limit)
                ->get();
        });
    }

    /**
     * How many times its account's usual (30-day average likes + comments) this post gets, or null
     * without a usual to compare with. Radar calls a post Breaking at notifications.breaking.lift.
     */
    public static function lift(Post $post): ?float
    {
        $engagement = SmartFeed::engagement('posts');

        $usual = (float) DB::table('posts')
            ->where('influencer_account_id', $post->influencer_account_id)
            ->where('published_at', '>=', now()->subDays(30))
            ->whereNull('hidden_at')
            ->selectRaw("avg({$engagement}) as usual")
            ->value('usual');

        $now = (int) ($post->metrics['likes'] ?? 0) + (int) ($post->metrics['comments'] ?? 0);

        return $usual > 0 ? round($now / $usual, 1) : null;
    }

    /**
     * Topic ids among the busiest in the last 24 hours whose posts grew by at least
     * notifications.breaking.topic_change % on the day before: a topic suddenly spiking.
     *
     * @return list<int>
     */
    public static function spikingTopicIds(): array
    {
        return (new self(range: '24h'))->topics(50)
            ->filter(fn ($row) => $row['change'] !== null && $row['change'] >= config('notifications.breaking.topic_change'))
            ->map(fn ($row) => $row['topic']->id)
            ->values()
            ->all();
    }

    /**
     * Creators with the fastest platform follower growth over 7 days (TrendingRanker), with `growth` in %.
     */
    public function rising(int $limit = 6): Collection
    {
        return $this->cached("rising:{$limit}", function () use ($limit) {
            $growth = app(TrendingRanker::class)->growth(7, $this->platform)->filter(fn ($percent) => $percent > 0);

            // Filter ids first, then load only the top $limit with their relations.
            $ids = Influencer::query()
                ->whereIn('id', $growth->keys())
                ->when($this->categoryId, fn (Builder $q, int $id) => $q->where('category_id', $id))
                ->when($this->countryId, fn (Builder $q, int $id) => $q->where('country_id', $id))
                ->when($this->language, fn (Builder $q, string $language) => $q->where('language', $language))
                ->pluck('id');
            $top = $growth->only($ids->all())->sortDesc()->take($limit);

            return Influencer::query()
                ->with(['category', 'country', 'accounts', 'media'])
                ->whereIn('id', $top->keys())
                ->get()
                ->each(fn (Influencer $influencer) => $influencer->growth = round($top[$influencer->id], 1))
                ->sortByDesc('growth')
                ->values();
        });
    }

    /**
     * Countries by posts in the range (from the creators' country), with `posts` and `creators` counts.
     */
    public function countries(int $limit = 12): Collection
    {
        return $this->cached("countries:{$limit}", function () use ($limit) {
            $rows = $this->posts($this->from)
                ->whereNotNull('influencers.country_id')
                ->groupBy('influencers.country_id')
                ->orderByRaw('count(*) desc')
                ->limit($limit)
                ->selectRaw('influencers.country_id, count(*) as posts, count(distinct posts.influencer_id) as creators')
                ->toBase()
                ->get();

            $countries = Country::whereIn('id', $rows->pluck('country_id'))->get()->keyBy('id');

            return $rows->map(fn ($row) => [
                'country' => $countries[$row->country_id],
                'posts' => (int) $row->posts,
                'creators' => (int) $row->creators,
            ]);
        });
    }

    /**
     * The latest synced posts, newest first. Not cached: the page polls it.
     */
    public function activity(int $limit = 10): Collection
    {
        return $this->posts()
            ->select('posts.*')
            ->with(['influencer.media', 'account'])
            ->orderByDesc('posts.id')
            ->limit($limit)
            ->get();
    }

    /**
     * "uploaded a video on YouTube" for an activity line.
     */
    public static function action(Post $post): string
    {
        $verb = match ($post->type) {
            PostType::Video => 'uploaded a video',
            PostType::Image => 'posted a photo',
            PostType::Carousel => 'posted a carousel',
            PostType::Episode => 'released an episode',
            default => 'posted',
        };

        return "{$verb} on {$post->platform->label()}";
    }

    /**
     * Percent change, or null when there is nothing to compare with.
     */
    public static function change(int $now, int $before): ?float
    {
        return $before === 0 ? null : round(($now - $before) / $before * 100, 1);
    }

    /**
     * Flag emoji for an ISO 3166 alpha-2 code ("KW" → 🇰🇼).
     */
    public static function flag(?string $iso2): string
    {
        $iso2 = strtoupper((string) $iso2);

        return preg_match('/^[A-Z]{2}$/', $iso2)
            ? mb_chr(0x1F1E6 + ord($iso2[0]) - 65).mb_chr(0x1F1E6 + ord($iso2[1]) - 65)
            : '🌐';
    }

    /**
     * Inline SVG polyline points for a sparkline of $values in a $width × $height box.
     */
    public static function sparkline(array $values, int $width = 80, int $height = 24): string
    {
        $max = max(1, ...$values);
        $step = count($values) > 1 ? $width / (count($values) - 1) : 0;

        return collect($values)
            ->map(fn ($v, $i) => round($i * $step, 1).','.round($height - 2 - ($v / $max) * ($height - 4), 1))
            ->implode(' ');
    }

    /**
     * Recompute the unfiltered ranges (and Radar's spiking topics) into the cache, so most visitors
     * never wait for a cold 30-day count. Scheduled every five minutes; CACHE_SECONDS outlives that.
     */
    public static function warm(): void
    {
        foreach (array_keys(self::RANGES) as $range) {
            $pulse = new self(range: $range);
            $pulse->refresh = true;
            $pulse->stats();
            $pulse->topics();
            $pulse->popularPosts();
            $pulse->rising();
            $pulse->countries();

            if ($range === '24h') {
                $pulse->topics(50);
            }
        }
    }

    /** Recompute and overwrite instead of reading the cache. */
    protected bool $refresh = false;

    protected function cached(string $what, \Closure $callback): mixed
    {
        $key = 'pulse:'.md5(json_encode([$this->platform?->value, $this->categoryId, $this->countryId, $this->language, $this->range])).":{$what}";

        if ($this->refresh) {
            Cache::put($key, $value = $callback(), self::CACHE_SECONDS);

            return $value;
        }

        return Cache::remember($key, self::CACHE_SECONDS, $callback);
    }
}
