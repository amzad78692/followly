<?php

namespace App\Discovery;

use App\Enums\Platform;
use App\Feed\SmartFeed;
use App\Models\InfluencerAccount;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Writes creator_ranks for /leaderboard: one row per creator for all platforms ('all') and one per
 * platform account, with followers, engagement rate (likes + comments per post as % of followers,
 * last 30 days) and follower growth over 7 and 30 days. Platforms without follower counts get
 * null followers and engagement, so they are left out of those rankings.
 */
class LeaderboardRanker
{
    public const ALL = 'all';

    public function __construct(protected TrendingRanker $trending) {}

    /**
     * Rebuild every row. Returns how many creators were ranked.
     */
    public function rank(): int
    {
        $accounts = InfluencerAccount::query()
            ->join('influencers', 'influencers.id', '=', 'influencer_accounts.influencer_id')
            ->whereNull('influencers.deleted_at')
            ->get(['influencer_accounts.influencer_id', 'influencer_accounts.platform', 'influencer_accounts.followers', 'influencers.category_id', 'influencers.country_id']);

        $counted = collect(Platform::cases())->filter->hasFollowerCount()->map->value->values();
        $now = now();
        $rows = [];

        $engagement = $this->engagement($counted);
        $growth = [7 => $this->trending->growth(7), 30 => $this->trending->growth(30)];

        foreach ($accounts->groupBy('influencer_id') as $influencerId => $own) {
            $withCounts = $own->filter(fn ($a) => $a->platform->hasFollowerCount());
            $rows[] = $this->row(self::ALL, $own->first(), $withCounts->isEmpty() ? null : $withCounts->sum('followers'), $engagement[$influencerId] ?? null, $growth, $now);
        }

        foreach ($accounts->groupBy(fn ($a) => $a->platform->value) as $platform => $own) {
            $platform = Platform::from($platform);
            $hasCounts = $platform->hasFollowerCount();
            $engagement = $hasCounts ? $this->engagement(collect([$platform->value])) : collect();
            $growth = $hasCounts ? [7 => $this->trending->growth(7, $platform), 30 => $this->trending->growth(30, $platform)] : [7 => collect(), 30 => collect()];

            foreach ($own as $account) {
                $rows[] = $this->row($platform->value, $account, $hasCounts ? $account->followers : null, $engagement[$account->influencer_id] ?? null, $growth, $now);
            }
        }

        DB::transaction(function () use ($rows) {
            DB::table('creator_ranks')->delete();

            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('creator_ranks')->insert($chunk);
            }
        });

        return $accounts->pluck('influencer_id')->unique()->count();
    }

    protected function row(string $platform, $account, ?int $followers, ?float $engagement, array $growth, $now): array
    {
        $id = $account->influencer_id;

        return [
            'platform' => $platform,
            'influencer_id' => $id,
            'category_id' => $account->category_id,
            'country_id' => $account->country_id,
            'followers' => $followers,
            'engagement_rate' => $engagement === null ? null : round($engagement, 4),
            'growth_7d' => isset($growth[7][$id]) ? round($growth[7][$id], 4) : null,
            'growth_30d' => isset($growth[30][$id]) ? round($growth[30][$id], 4) : null,
            'ranked_at' => $now,
        ];
    }

    /**
     * Average per post of (likes + comments) / account followers × 100, last 30 days, per influencer id.
     *
     * @return Collection<int, float>
     */
    protected function engagement(Collection $platforms): Collection
    {
        return DB::table('posts')
            ->join('influencer_accounts as accounts', 'accounts.id', '=', 'posts.influencer_account_id')
            ->whereIn('accounts.platform', $platforms)
            ->where('accounts.followers', '>', 0)
            ->whereNull('posts.hidden_at')
            ->where('posts.published_at', '>=', now()->subDays(30))
            ->groupBy('posts.influencer_id')
            ->selectRaw('posts.influencer_id, avg(('.SmartFeed::engagement('posts').') * 100.0 / accounts.followers) as rate')
            ->pluck('rate', 'influencer_id')
            ->map(fn ($rate) => (float) $rate);
    }
}
