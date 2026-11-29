<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ComputeTopicWeights extends Command
{
    protected $signature = 'topics:weights {--days=90 : Posts published this many days back count}';

    protected $description = 'Set each creator\'s topic weights (share of their tagged posts per topic) from AI-tagged posts';

    public function handle(): int
    {
        $since = now()->subDays((int) $this->option('days'));

        $tagged = DB::table('posts')->whereNotNull('summarized_at')->where('published_at', '>=', $since)
            ->groupBy('influencer_id')->selectRaw('influencer_id, count(*) as posts')->pluck('posts', 'influencer_id');

        $rows = DB::table('post_topic')
            ->join('posts', 'posts.id', '=', 'post_topic.post_id')
            ->whereNotNull('posts.summarized_at')->where('posts.published_at', '>=', $since)
            ->groupBy('posts.influencer_id', 'post_topic.topic_id')
            ->select('posts.influencer_id', 'post_topic.topic_id', DB::raw('count(*) as posts'))
            ->get()
            ->map(fn ($row) => [
                'influencer_id' => $row->influencer_id,
                'topic_id' => $row->topic_id,
                'weight' => round($row->posts / max(1, $tagged[$row->influencer_id] ?? 1), 4),
            ]);

        DB::transaction(function () use ($rows) {
            DB::table('influencer_topic')->delete();
            $rows->chunk(500)->each(fn ($chunk) => DB::table('influencer_topic')->insert($chunk->values()->all()));
        });

        $this->info("{$rows->count()} creator topic weights set.");

        return self::SUCCESS;
    }
}
