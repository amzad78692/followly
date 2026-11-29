<?php

namespace App\AI;

use App\Models\Post;
use App\Models\Topic;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The AI Intelligence page's numbers, built from posts already tagged by TagPost (no AI call here).
 */
class Intelligence
{
    /** Choices for user_preferences.ai.summary_style; short is the default. */
    const STYLES = ['short' => 'Short', 'detailed' => 'Detailed'];

    public static function style(User $user): string
    {
        $style = $user->user_preferences['ai']['summary_style'] ?? 'short';

        return array_key_exists($style, self::STYLES) ? $style : 'short';
    }

    protected function feed(User $user): Builder
    {
        return Post::feedFor($user)->visible();
    }

    /**
     * The start of the user's last visit before today, or a day ago for a first visit.
     */
    public function lastVisit(User $user): CarbonInterface
    {
        $date = DB::table('user_activity_days')->where('user_id', $user->id)
            ->where('date', '<', today()->toDateString())->max('date');

        return $date ? Carbon::parse($date)->startOfDay() : now()->subDay();
    }

    /**
     * Since the last visit: how many posts, from which creators, the latest summarized ones and unread alerts.
     *
     * @return array{since: CarbonInterface, posts: int, creators: Collection, latest: Collection, alerts: int}
     */
    public function catchUp(User $user): array
    {
        $since = $this->lastVisit($user);
        $new = fn () => $this->feed($user)->where('published_at', '>=', $since);

        return [
            'since' => $since,
            'posts' => $new()->count(),
            'creators' => $new()->reorder()->join('influencers', 'influencers.id', '=', 'posts.influencer_id')
                ->groupBy('influencers.id', 'influencers.name')
                ->selectRaw('influencers.name, count(*) as posts')
                ->orderByDesc('posts')->limit(5)->get(),
            'latest' => $new()->whereNotNull('summary')->with('influencer', 'topics')->limit(3)->get(),
            'alerts' => $user->unreadNotifications()->where('type', 'keyword-alert')->where('created_at', '>=', $since)->count(),
        ];
    }

    /**
     * Top topics among followed creators' posts this week. Hot is the biggest, Rising at least doubled
     * on the week before, the rest Trending.
     *
     * @return Collection<int, array{topic: Topic, posts: int, label: string}>
     */
    public function topicHighlights(User $user, int $limit = 6): Collection
    {
        $week = now()->subWeek();
        $posts = $this->feed($user)->reorder()->where('published_at', '>=', now()->subWeeks(2))->select('posts.id', 'posts.published_at');

        $rows = DB::table('post_topic')
            ->joinSub($posts, 'p', 'p.id', '=', 'post_topic.post_id')
            ->groupBy('post_topic.topic_id')
            ->selectRaw('post_topic.topic_id, sum(case when p.published_at >= ? then 1 else 0 end) as recent, sum(case when p.published_at < ? then 1 else 0 end) as earlier', [$week, $week])
            ->get()
            ->filter(fn ($row) => $row->recent > 0)
            ->sortByDesc('recent')
            ->take($limit)
            ->values();

        $topics = Topic::findMany($rows->pluck('topic_id'))->keyBy('id');

        return $rows->map(fn ($row, $i) => [
            'topic' => $topics->get($row->topic_id),
            'posts' => (int) $row->recent,
            'label' => match (true) {
                $i === 0 => 'Hot',
                $row->recent >= 2 * $row->earlier => 'Rising',
                default => 'Trending',
            },
        ])->filter(fn ($item) => $item['topic'])->values();
    }

    /**
     * The latest summarized post from up to 3 followed creators on one topic (the top topic by default).
     *
     * @return array{topic: Topic, posts: Collection<int, Post>}|null null when fewer than 2 creators posted about it
     */
    public function compare(User $user, ?Topic $topic = null): ?array
    {
        $topic ??= $this->topicHighlights($user, 1)->first()['topic'] ?? null;

        if (! $topic) {
            return null;
        }

        $posts = $this->feed($user)->whereNotNull('summary')
            ->whereHas('topics', fn (Builder $q) => $q->whereKey($topic->id))
            ->with('influencer')->limit(30)->get()
            ->unique('influencer_id')->take(3)->values();

        return $posts->count() >= 2 ? ['topic' => $topic, 'posts' => $posts] : null;
    }
}
