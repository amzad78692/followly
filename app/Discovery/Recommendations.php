<?php

namespace App\Discovery;

use App\Models\Influencer;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Creators to suggest on For You and Discover. A candidate scores for every topic it shares with
 * the user's followed creators or followed topics (1 + the topic's weight on the candidate), and
 * for every "similar user" (someone who follows one of the same creators) who follows it.
 * Creators the user already follows are never suggested.
 */
class Recommendations
{
    /**
     * @return Collection<int, Influencer> best match first
     */
    public function for(User $user, int $limit = 12): Collection
    {
        $followed = $user->follows()->pluck('influencer_id');

        $topicIds = DB::table('influencer_topic')->whereIn('influencer_id', $followed)->pluck('topic_id')
            ->merge($user->followedTopics()->pluck('topics.id'))
            ->unique();

        $byTopic = DB::table('influencer_topic')
            ->whereIn('topic_id', $topicIds)
            ->whereNotIn('influencer_id', $followed)
            ->groupBy('influencer_id')
            ->selectRaw('influencer_id, count(*) + sum(weight) as score')
            ->pluck('score', 'influencer_id');

        $similarUsers = DB::table('follows')->whereIn('influencer_id', $followed)->where('user_id', '!=', $user->id)->select('user_id');

        $bySimilarUsers = DB::table('follows')
            ->whereIn('user_id', $similarUsers)
            ->whereNotIn('influencer_id', $followed)
            ->groupBy('influencer_id')
            ->selectRaw('influencer_id, count(*) as score')
            ->pluck('score', 'influencer_id');

        $scores = $byTopic->keys()->merge($bySimilarUsers->keys())->unique()
            ->mapWithKeys(fn ($id) => [$id => ($byTopic[$id] ?? 0) + ($bySimilarUsers[$id] ?? 0)])
            ->sortDesc()
            ->take($limit);

        // No signal yet (new user): fall back to the category-based picks.
        if ($scores->isEmpty()) {
            return Influencer::query()->with(['category', 'country', 'accounts', 'media'])->recommendedFor($user)->limit($limit)->get();
        }

        return Influencer::query()
            ->with(['category', 'country', 'accounts', 'media'])
            ->whereKey($scores->keys())
            ->get()
            ->sortBy([fn ($a, $b) => $scores[$b->id] <=> $scores[$a->id], fn ($a, $b) => $b->followers_count <=> $a->followers_count])
            ->values();
    }
}
