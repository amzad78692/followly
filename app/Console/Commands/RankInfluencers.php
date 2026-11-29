<?php

namespace App\Console\Commands;

use App\Discovery\LeaderboardRanker;
use App\Discovery\TrendingRanker;
use App\Models\Influencer;
use Illuminate\Console\Command;

class RankInfluencers extends Command
{
    protected $signature = 'influencers:rank {--leaderboard : Also rebuild the creator leaderboard (creator_ranks)}';

    protected $description = 'Recalculate trending scores, the cached Followly follower counts and, with --leaderboard, the leaderboard ranks';

    public function handle(TrendingRanker $ranker, LeaderboardRanker $leaderboard): int
    {
        Influencer::recountFollowers();

        $this->info("{$ranker->rank()} influencers are trending.");

        if ($this->option('leaderboard')) {
            $this->info("{$leaderboard->rank()} creators ranked on the leaderboard.");
        }

        return self::SUCCESS;
    }
}
