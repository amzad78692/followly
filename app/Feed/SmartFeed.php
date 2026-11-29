<?php

namespace App\Feed;

use App\Enums\Platform;
use App\Models\Collection;
use App\Models\Post;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The Dashboard's Smart Feed (Phase 0 ranking, no AI). A post's score is its publish time,
 * moved later by a boost for Watchlist influencers and a smaller one when its likes and comments
 * are well above the account's average. A SmartLink group shows once, as its first post.
 */
class SmartFeed
{
    public const WATCHLIST_BOOST_HOURS = 12;

    public const ENGAGEMENT_BOOST_HOURS = 6;

    /** Engagement counts as high from this many times the account's average. */
    public const ENGAGEMENT_FACTOR = 2;

    /**
     * Posts from the accounts the user tracks, or from a collection's influencers, best first.
     */
    public function query(User $user, ?Platform $platform = null, bool $watchlist = false, ?Collection $collection = null): Builder
    {
        $watchlistIds = $user->follows()->whereNotNull('watchlisted_at')->pluck('influencer_id');

        $base = fn () => Post::query()
            ->visible()
            ->when($collection,
                fn (Builder $q) => $q->whereIn('influencer_id', DB::table('collection_influencer')->where('collection_id', $collection->id)->select('influencer_id')),
                fn (Builder $q) => $q->feedFor($user)->reorder())
            ->when($watchlist, fn (Builder $q) => $q->whereIn('influencer_id', $watchlistIds))
            ->platform($platform);

        // The accounts in play, straight from follows or the collection: going through their posts
        // made MySQL weed out duplicates across every post pair (20x slower at 600k posts).
        $accounts = $collection
            ? DB::table('influencer_accounts')->whereIn('influencer_id', DB::table('collection_influencer')->where('collection_id', $collection->id)->select('influencer_id'))->select('id')
            : DB::table('follow_accounts')->join('follows', 'follows.id', '=', 'follow_accounts.follow_id')->where('follows.user_id', $user->id)->select('follow_accounts.influencer_account_id');

        $usual = DB::table('posts')
            ->whereIn('influencer_account_id', $accounts)
            ->groupBy('influencer_account_id')
            ->selectRaw('influencer_account_id as usual_account_id, avg('.$this->engagement('posts').') as usual_engagement');

        $watchlistBoost = $watchlistIds->isEmpty() ? '0' : sprintf(
            'case when posts.influencer_id in (%s) then %d else 0 end',
            $watchlistIds->map(fn ($id) => (int) $id)->implode(','),
            self::WATCHLIST_BOOST_HOURS * 3600,
        );

        $engagementBoost = sprintf(
            'case when usual.usual_engagement > 0 and %s >= usual.usual_engagement * %d then %d else 0 end',
            $this->engagement('posts'), self::ENGAGEMENT_FACTOR, self::ENGAGEMENT_BOOST_HOURS * 3600,
        );

        return $base()
            ->leftJoinSub($usual, 'usual', 'usual.usual_account_id', '=', 'posts.influencer_account_id')
            ->where(fn (Builder $q) => $q
                ->whereNull('posts.group_id')
                ->orWhereIn('posts.id', $base()->whereNotNull('group_id')->groupBy('group_id')->selectRaw('min(id)')))
            ->select('posts.*')
            ->selectRaw("{$this->epoch('posts.published_at')} + {$watchlistBoost} + {$engagementBoost} as score")
            ->orderByDesc('score')
            ->orderByDesc('posts.id');
    }

    /** For You: a post in one of the user's topics moves this much later, by freshness setting. */
    public const TOPIC_BOOST_HOURS = ['latest' => 6, 'relevant' => 48];

    /** For You: content mix "followed" lifts followed creators' posts, "discovery" the others. */
    public const MIX_BOOST_HOURS = 24;

    public const FILTERS = ['all', 'following', 'recommended', 'topics'];

    /**
     * The For You feed: posts from followed accounts plus posts in the user's followed topics,
     * scored by publish time, topic match and content mix from users.user_preferences.
     * Filters: all, following (tracked accounts only), recommended (untracked accounts in the
     * user's topics), topics (posts in the user's topics, or in $topicId only).
     */
    public function personalized(User $user, string $filter = 'all', ?int $topicId = null, ?int $limit = null): Builder
    {
        $prefs = $user->user_preferences ?? [];
        $topicIds = $user->followedTopics()->pluck('topics.id')->map(fn ($id) => (int) $id);

        $followedSql = sprintf(
            'select follow_accounts.influencer_account_id from follow_accounts join follows on follows.id = follow_accounts.follow_id where follows.user_id = %d',
            $user->id,
        );
        $inTopicsSql = fn ($ids) => 'select post_id from post_topic where topic_id in ('.$ids->implode(',').')';

        $followed = fn (Builder $q) => $q->whereRaw("posts.influencer_account_id in ({$followedSql})");
        $inTopics = fn (Builder $q, $ids) => $ids->isEmpty() ? $q->whereRaw('1 = 0') : $q->whereRaw("posts.id in ({$inTopicsSql($ids)})");

        $base = fn () => Post::query()
            ->visible()
            ->where(fn (Builder $q) => match ($filter) {
                'following' => $followed($q),
                'recommended' => $inTopics($q->whereRaw("posts.influencer_account_id not in ({$followedSql})"), $topicIds),
                'topics' => $inTopics($q, $topicId ? collect([$topicId]) : $topicIds),
                // A union of the two id sets, not "followed or in topics": MySQL can't use an index for that OR (2x slower).
                default => $topicIds->isEmpty() ? $followed($q) : $q->whereIn('posts.id', DB::query()->fromSub(
                    DB::table('posts')->whereRaw("influencer_account_id in ({$followedSql})")->select('id')
                        ->union(DB::table('post_topic')->whereIn('topic_id', $topicIds)->select('post_id')),
                    'candidates',
                )->select('id')),
            })
            ->when($prefs['post_types'] ?? [], fn (Builder $q, $types) => $q->whereIn('posts.type', $types))
            ->when($prefs['platforms'] ?? [], fn (Builder $q, $platforms) => $q->whereIn('posts.platform', $platforms));

        $topicBoost = $topicIds->isEmpty() ? '0' : sprintf(
            'case when posts.id in (%s) then %d else 0 end',
            $inTopicsSql($topicIds),
            (self::TOPIC_BOOST_HOURS[$prefs['freshness'] ?? 'relevant'] ?? self::TOPIC_BOOST_HOURS['relevant']) * 3600,
        );

        $mixBoost = match ($prefs['content_mix'] ?? 'balanced') {
            'followed' => sprintf('case when posts.influencer_account_id in (%s) then %d else 0 end', $followedSql, self::MIX_BOOST_HOURS * 3600),
            'discovery' => sprintf('case when posts.influencer_account_id in (%s) then 0 else %d end', $followedSql, self::MIX_BOOST_HOURS * 3600),
            default => '0',
        };

        $score = "{$this->epoch('posts.published_at')} + {$topicBoost} + {$mixBoost}";

        $ranked = $base()
            ->where(fn (Builder $q) => $q
                ->whereNull('posts.group_id')
                ->orWhereIn('posts.id', $base()->whereNotNull('group_id')->groupBy('group_id')->selectRaw('min(id)')));

        if ($limit) {
            // Rank ids only, then load the winners: sorting whole rows was ~5x slower at 600k posts.
            $ids = (clone $ranked)->toBase()->select('posts.id')->orderByRaw("{$score} desc")->orderByDesc('posts.id')->limit($limit);
            $ranked = Post::query()->whereIn('posts.id', DB::query()->fromSub($ids, 'ranked')->select('id'));
        }

        return $ranked
            ->select('posts.*')
            ->selectRaw("{$score} as score")
            ->orderByDesc('score')
            ->orderByDesc('posts.id');
    }

    /**
     * Share (0-100) of the user's recent followed posts that are in one of their topics.
     */
    public function matchPercent(User $user, int $sample = 100): int
    {
        $topicIds = $user->followedTopics()->pluck('topics.id');
        $postIds = Post::query()->feedFor($user)->limit($sample)->pluck('id');

        if ($topicIds->isEmpty() || $postIds->isEmpty()) {
            return 0;
        }

        $matching = DB::table('post_topic')->whereIn('post_id', $postIds)->whereIn('topic_id', $topicIds)->distinct()->count('post_id');

        return (int) round($matching / $postIds->count() * 100);
    }

    /** SQL for a post's likes + comments, from posts.metrics. */
    public static function engagement(string $table): string
    {
        return collect(['likes', 'comments'])
            ->map(fn ($metric) => "coalesce(cast(json_extract({$table}.metrics, '$.{$metric}') as decimal(20)), 0)")
            ->implode(' + ');
    }

    protected function epoch(string $column): string
    {
        return DB::getDriverName() === 'sqlite' ? "cast(strftime('%s', {$column}) as integer)" : "unix_timestamp({$column})";
    }
}
