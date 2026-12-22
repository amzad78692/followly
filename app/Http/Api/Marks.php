<?php

namespace App\Http\Api;

use App\Models\Influencer;
use App\Models\Post;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Adds the signed-in user's state to a page of models in one query each: whether they follow a
 * creator or topic, and whether they saved a post. The V1 resources show these when set.
 */
class Marks
{
    /**
     * @param  Collection<int, Influencer>  $influencers
     */
    public static function influencers(Collection $influencers, User $user): Collection
    {
        $followed = $user->follows()->whereIn('influencer_id', $influencers->pluck('id'))->pluck('influencer_id')->flip();

        return $influencers->each(fn (Influencer $influencer) => $influencer->setAttribute('following', $followed->has($influencer->id)));
    }

    /**
     * @param  Collection<int, Topic>  $topics
     */
    public static function topics(Collection $topics, User $user): Collection
    {
        $followed = $user->followedTopics()->whereIn('topics.id', $topics->pluck('id'))->pluck('topics.id')->flip();

        return $topics->each(fn (Topic $topic) => $topic->setAttribute('following', $followed->has($topic->id)));
    }

    /**
     * Saved state, creators (with their follow state) and the SmartLink versions of each post.
     *
     * @param  Collection<int, Post>  $posts
     */
    public static function posts(Collection $posts, User $user): Collection
    {
        (new EloquentCollection($posts->all()))->loadMissing('influencer.media');

        $saved = $user->savedPosts()->whereIn('posts.id', $posts->pluck('id'))->pluck('posts.id')->flip();
        $versions = Post::visible()->whereIn('group_id', $posts->pluck('group_id')->filter()->unique())->get()->groupBy('group_id');

        $posts->each(function (Post $post) use ($saved, $versions) {
            $post->setAttribute('saved', $saved->has($post->id));
            $post->setRelation('versions', $post->group_id ? ($versions[$post->group_id] ?? collect()) : collect());
        });

        static::influencers($posts->pluck('influencer')->filter()->unique('id')->values(), $user);

        return $posts;
    }
}
