<?php

use App\Enums\Platform;
use App\Enums\RadarType;
use App\Models\AiBriefing;
use App\Models\Post;
use App\Models\Radar;
use App\Models\SmartFeed;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

it('moves keyword alerts into radars and back', function () {
    $migration = require database_path('migrations/2026_11_29_100001_merge_keyword_alerts_into_radars.php');
    $user = User::factory()->create();

    $migration->down();
    DB::table('keyword_alerts')->insert([
        ['id' => 7, 'user_id' => $user->id, 'keyword' => 'launch', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
        ['id' => 9, 'user_id' => $user->id, 'keyword' => 'iphone', 'enabled' => false, 'created_at' => now(), 'updated_at' => now()],
    ]);

    $migration->up();

    expect(Schema::hasTable('keyword_alerts'))->toBeFalse()
        ->and($user->keywordAlerts()->orderBy('id')->get(['id', 'type', 'target', 'enabled'])->toArray())->toBe([
            ['id' => 7, 'type' => 'keyword', 'target' => 'launch', 'enabled' => true],
            ['id' => 9, 'type' => 'keyword', 'target' => 'iphone', 'enabled' => false],
        ]);

    $migration->down();
    expect(DB::table('keyword_alerts')->orderBy('id')->pluck('keyword', 'id')->all())->toBe([7 => 'launch', 9 => 'iphone']);
    $migration->up();
});

it('gives keyword alerts the keyword type and keeps other radars out of them', function () {
    $user = User::factory()->create();

    $alert = $user->keywordAlerts()->create(['target' => 'launch']);
    $user->radars()->create(['type' => RadarType::Creator, 'target' => '5', 'platforms' => [Platform::YouTube]]);

    expect($alert->type)->toBe(RadarType::Keyword)
        ->and($user->keywordAlerts()->pluck('target')->all())->toBe(['launch'])
        ->and($user->radars()->count())->toBe(2)
        ->and(Radar::where('type', RadarType::Creator)->first()->platforms->all())->toBe([Platform::YouTube]);
});

it('links topics to posts, creators and followers', function () {
    $user = User::factory()->create();
    $topic = Topic::factory()->create();
    $post = Post::factory()->create(['summary' => 'A launch', 'hashtags' => ['tech'], 'summarized_at' => now()]);

    $post->topics()->attach($topic);
    $post->influencer->topics()->attach($topic, ['weight' => 0.75]);
    $user->followedTopics()->attach($topic);

    expect($topic->posts->first()->is($post))->toBeTrue()
        ->and($post->fresh()->hashtags)->toBe(['tech'])
        ->and($topic->influencers->first()->pivot->weight)->toEqual(0.75)
        ->and($topic->followers->first()->is($user))->toBeTrue();
});

it('stores profile fields, preferences, follows, feeds and briefings on users', function () {
    $user = User::factory()->create();
    $collection = User::factory()->create()->collections()->create(['name' => 'Tech']);

    $user->update(['username' => 'sam', 'bio' => 'Hi', 'is_public' => true, 'user_preferences' => ['content_mix' => 'balanced']]);
    $user->followedCollections()->attach($collection);
    $feed = $user->smartFeeds()->create(['name' => 'AI news', 'rules' => ['keywords' => ['ai']]]);
    $user->followedSmartFeeds()->attach($feed);
    $user->aiBriefings()->create(['date' => today(), 'content' => ['stories' => []]]);

    $user = $user->fresh();

    expect($user->user_preferences)->toBe(['content_mix' => 'balanced'])
        ->and($user->is_public)->toBeTrue()
        ->and($collection->followers->first()->is($user))->toBeTrue()
        ->and($feed->fresh()->rules)->toBe(['keywords' => ['ai']])
        ->and($feed->followers->first()->is($user))->toBeTrue()
        ->and($user->aiBriefings->first()->date->isToday())->toBeTrue();

    $user->deleteAccount();

    expect(SmartFeed::count())->toBe(0)
        ->and(AiBriefing::count())->toBe(0)
        ->and(DB::table('collection_follows')->count())->toBe(0);
});
