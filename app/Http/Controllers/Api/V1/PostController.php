<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Api\Marks;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\PostResource;
use App\Models\Post;
use Illuminate\Http\Request;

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
}
