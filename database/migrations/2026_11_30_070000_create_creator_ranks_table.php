<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Leaderboard metrics written by `influencers:rank` (App\Discovery\LeaderboardRanker), one row per
 * creator for all platforms combined ('all') plus one per platform, so /leaderboard is one query.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('creator_ranks', function (Blueprint $table) {
            $table->id();
            $table->string('platform', 20);
            $table->foreignId('influencer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->nullable();
            $table->foreignId('country_id')->nullable();
            // Null where the platform reports no follower count, so those rows drop out of follower rankings.
            $table->unsignedBigInteger('followers')->nullable();
            $table->float('engagement_rate')->nullable();
            $table->float('growth_7d')->nullable();
            $table->float('growth_30d')->nullable();
            $table->timestamp('ranked_at');

            $table->unique(['platform', 'influencer_id']);
            $table->index(['platform', 'followers']);
            $table->index(['platform', 'engagement_rate']);
            $table->index(['platform', 'growth_7d']);
            $table->index(['platform', 'growth_30d']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('creator_ranks');
    }
};
