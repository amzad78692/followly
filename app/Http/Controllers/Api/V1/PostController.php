<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Api\Marks;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\PostResource;
use App\Models\Post;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('My Feed', weight: 3)]
class PostController extends Controller
{
    /**
     * A post with its creator, account, topics and SmartLink versions. Posts an admin hid are
     * not found.
     */
    public function show(Request $request, Post $post): PostResource
    {
        abort_if($post->isHidden(), 404);

        $post->load(['influencer.media', 'account', 'topics']);
        Marks::posts(collect([$post]), $request->user());

        return new PostResource($post);
    }

    /**
     * Save a post (the bookmark). Saving twice is fine. Saved posts are listed by GET /feed?scope=saved.
     */
    public function save(Request $request, Post $post): JsonResponse
    {
        abort_if($post->isHidden(), 404);

        $request->user()->savedPosts()->syncWithoutDetaching([$post->id]);

        return response()->json(['data' => ['saved' => true]]);
    }

    public function unsave(Request $request, Post $post): JsonResponse
    {
        $request->user()->savedPosts()->detach($post->id);

        return response()->json(['data' => ['saved' => false]]);
    }
}
