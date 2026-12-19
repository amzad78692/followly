<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Api\Marks;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\TopicResource;
use App\Models\Topic;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * Topics the user follows shape For You. Anyone can add a topic by name, as on the website.
 */
#[Group('Topics', weight: 5)]
class TopicController extends Controller
{
    /**
     * Featured topics first, then the most followed. followed=1 lists only the user's.
     */
    public function index(Request $request): array
    {
        $validated = $request->validate(['followed' => ['nullable', 'boolean']]);

        $topics = ($request->boolean('followed') ? $request->user()->followedTopics() : Topic::query())
            ->withCount('followers')
            ->orderByDesc('is_featured')
            ->orderByDesc('followers_count')
            ->orderBy('name')
            ->limit(100)
            ->get();

        return ['data' => TopicResource::collection(Marks::topics($topics, $request->user()))->resolve($request)];
    }

    /**
     * Follow a topic by name, creating it when it does not exist yet.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate(['name' => ['required', 'string', 'min:2', 'max:50']]);

        $name = Str::title(trim($validated['name']));
        $topic = Topic::firstOrCreate(['slug' => Str::slug($name)], ['name' => $name]);
        $request->user()->followedTopics()->syncWithoutDetaching([$topic->id]);

        return (new TopicResource($topic->setAttribute('following', true)))->response()->setStatusCode($topic->wasRecentlyCreated ? 201 : 200);
    }

    public function follow(Request $request, Topic $topic): TopicResource
    {
        $request->user()->followedTopics()->syncWithoutDetaching([$topic->id]);

        return new TopicResource($topic->setAttribute('following', true));
    }

    public function unfollow(Request $request, Topic $topic): Response
    {
        $request->user()->followedTopics()->detach($topic->id);

        return response()->noContent();
    }
}
