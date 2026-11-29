<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Schema for Phases 4 to 11: topics, AI summaries, preferences, public profiles,
 * followable collections and Smart Feeds, AI briefings and spend.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Own table, not `taxonomies`: AI tagging creates topics in bulk, and the taxonomy
        // package keeps a nested set (lft/rgt) that is rewritten on every insert.
        Schema::create('topics', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('icon')->nullable();
            $table->boolean('is_featured')->default(false)->index();
            $table->timestamps();
        });

        Schema::create('post_topic', function (Blueprint $table) {
            $table->foreignId('post_id')->constrained()->cascadeOnDelete();
            $table->foreignId('topic_id')->constrained()->cascadeOnDelete();

            // Topic first: "posts in this topic" joins posts and orders by posts.published_at.
            $table->primary(['topic_id', 'post_id']);
            $table->index('post_id');
        });

        Schema::create('influencer_topic', function (Blueprint $table) {
            $table->foreignId('influencer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('topic_id')->constrained()->cascadeOnDelete();
            $table->float('weight')->default(0);

            $table->primary(['influencer_id', 'topic_id']);
            $table->index(['topic_id', 'weight']);
        });

        Schema::create('topic_follows', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('topic_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['user_id', 'topic_id']);
            $table->index('topic_id');
        });

        Schema::table('posts', function (Blueprint $table) {
            $table->text('summary')->nullable();
            $table->timestamp('summarized_at')->nullable();
            $table->json('hashtags')->nullable();
        });

        // The avatar stays in the media library ("users" collection).
        Schema::table('users', function (Blueprint $table) {
            $table->string('username')->nullable()->unique();
            $table->text('bio')->nullable();
            $table->boolean('is_public')->default(false);
            $table->json('user_preferences')->nullable();
        });

        // The cover is already in the media library ("cover" collection), so no column.
        Schema::table('collections', function (Blueprint $table) {
            $table->unsignedInteger('followers_count')->default(0);
            $table->timestamp('featured_at')->nullable()->index();
        });

        Schema::create('collection_follows', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('collection_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['user_id', 'collection_id']);
            $table->index('collection_id');
        });

        Schema::create('smart_feeds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->json('rules')->nullable();
            $table->boolean('is_public')->default(false)->index();
            $table->string('share_token')->nullable()->unique();
            $table->unsignedInteger('followers_count')->default(0);
            $table->timestamps();
        });

        Schema::create('smart_feed_follows', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('smart_feed_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['user_id', 'smart_feed_id']);
            $table->index('smart_feed_id');
        });

        Schema::create('ai_briefings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->json('content');
            $table->timestamp('created_at')->nullable();

            $table->unique(['user_id', 'date']);
        });

        // One row per day per model, added to after each call.
        Schema::create('ai_usage', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->string('model');
            $table->unsignedBigInteger('input_tokens')->default(0);
            $table->unsignedBigInteger('output_tokens')->default(0);
            $table->decimal('cost_usd', 12, 6)->default(0);

            $table->unique(['date', 'model']);
        });

        // Leaderboard and Pulse filters.
        Schema::table('influencers', function (Blueprint $table) {
            $table->index(['country_id', 'followers_count']);
            $table->index(['category_id', 'followers_count']);
        });

        Schema::table('influencer_accounts', function (Blueprint $table) {
            $table->index(['platform', 'followers']);
        });
    }

    public function down(): void
    {
        Schema::table('influencer_accounts', fn (Blueprint $table) => $table->dropIndex(['platform', 'followers']));

        Schema::table('influencers', function (Blueprint $table) {
            // MySQL dropped the foreign keys' own indexes once these covered them; put them back first.
            $table->index('country_id');
            $table->index('category_id');
            $table->dropIndex(['country_id', 'followers_count']);
            $table->dropIndex(['category_id', 'followers_count']);
        });

        Schema::dropIfExists('ai_usage');
        Schema::dropIfExists('ai_briefings');
        Schema::dropIfExists('smart_feed_follows');
        Schema::dropIfExists('smart_feeds');
        Schema::dropIfExists('collection_follows');

        Schema::table('collections', function (Blueprint $table) {
            $table->dropIndex(['featured_at']);
            $table->dropColumn(['followers_count', 'featured_at']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['username']);
            $table->dropColumn(['username', 'bio', 'is_public', 'user_preferences']);
        });

        Schema::table('posts', fn (Blueprint $table) => $table->dropColumn(['summary', 'summarized_at', 'hashtags']));

        Schema::dropIfExists('topic_follows');
        Schema::dropIfExists('influencer_topic');
        Schema::dropIfExists('post_topic');
        Schema::dropIfExists('topics');
    }
};
