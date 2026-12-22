<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Platform;
use App\Http\Api\Marks;
use App\Http\Api\Pagination;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\PostResource;
use App\Http\Resources\V1\SmartFeedResource;
use App\Models\Influencer;
use App\Models\SmartFeed;
use App\Models\Topic;
use App\Models\User;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Smart Feeds: feeds the user builds from creators, topics, platforms and keywords, other users'
 * public ones (Popular), following them, and a feed's posts. The same rules as pages/feeds/* on
 * the website: only the owner changes a feed, and a private feed is only found by its owner.
 */
#[Group('Smart Feeds', 'Feeds built from rules, Popular feeds, following them and their posts.', weight: 9)]
class SmartFeedController extends Controller
{
    public const TABS = ['mine', 'popular', 'following'];

    /** Popular shows this many, as the website does. */
    public const POPULAR_LIMIT = 24;

    public const MAX_KEYWORDS = 10;

    /**
     * The user's feeds (`mine`, newest first), the top public ones (`popular`: featured, then by
     * followers) or the ones they follow (`following`).
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate(['tab' => ['nullable', Rule::in(SmartFeedController::TABS)]]);
        $user = $request->user();

        $feeds = match ($validated['tab'] ?? 'mine') {
            'popular' => SmartFeed::where('is_public', true)->with('user')
                ->orderByRaw('featured_at is null')->orderByDesc('featured_at')
                ->orderByDesc('followers_count')->latest()->orderByDesc('id')->limit(self::POPULAR_LIMIT)->get(),
            'following' => $user->followedSmartFeeds()->where('is_public', true)->with('user')
                ->orderByDesc('smart_feed_follows.created_at')->get(),
            default => $user->smartFeeds()->with('user')->latest()->orderByDesc('id')->get(),
        };

        $this->mark($feeds, $user);
        $this->name($feeds);

        return response()->json(['data' => SmartFeedResource::collection($feeds)->resolve($request)]);
    }

    /**
     * What a feed's rules can pick from: the creators the user follows, and featured or followed
     * topics, as in the website's form.
     */
    public function options(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json(['data' => [
            'creators' => $user->followedInfluencers()->orderBy('name')->get(['influencers.id', 'influencers.name'])
                ->map(fn (Influencer $i) => ['id' => $i->id, 'name' => $i->name])->values(),
            'topics' => Topic::where('is_featured', true)
                ->orWhereIn('id', $user->followedTopics()->select('topics.id'))
                ->orderBy('name')->get(['id', 'name', 'icon'])
                ->map(fn (Topic $t) => ['id' => $t->id, 'name' => $t->name, 'icon' => $t->icon])->values(),
            'platforms' => collect(Platform::cases())->map(fn (Platform $p) => $p->value)->values(),
            'max_keywords' => self::MAX_KEYWORDS,
        ]]);
    }

    /**
     * Create a feed. It needs at least one rule: a creator, topic, platform or keyword.
     */
    public function store(Request $request): JsonResponse
    {
        $feed = $request->user()->smartFeeds()->create($this->fields($request));

        return (new SmartFeedResource($this->full($feed, $request->user())))->response()->setStatusCode(201);
    }

    /**
     * A feed opened from its link (/f/{token}): anyone's public feed, or the user's own.
     */
    public function shared(Request $request, string $token): SmartFeedResource
    {
        return new SmartFeedResource($this->full($this->visible($request, $token), $request->user()));
    }

    /**
     * The posts a feed's rules pick, newest first.
     */
    public function posts(Request $request, string $token): JsonResponse
    {
        $feed = $this->visible($request, $token);

        $page = Pagination::paginate(
            $feed->posts()->reorder()->with('influencer.media')->orderByDesc('published_at')->orderByDesc('id'),
            $request,
        );

        Marks::posts($page->getCollection(), $request->user());

        return Pagination::response($page, PostResource::class);
    }

    /**
     * Change a feed. The fields sent replace the old ones; `rules` is replaced whole.
     */
    public function update(Request $request, SmartFeed $feed): SmartFeedResource
    {
        Gate::authorize('update', $feed);

        $feed->update($this->fields($request, $feed));

        return new SmartFeedResource($this->full($feed, $request->user()));
    }

    public function destroy(SmartFeed $feed): Response
    {
        Gate::authorize('delete', $feed);

        $feed->delete();

        return response()->noContent();
    }

    /**
     * Follow someone else's public feed.
     */
    public function follow(Request $request, SmartFeed $feed): SmartFeedResource
    {
        abort_unless($feed->is_public, 404);

        if ($feed->user_id === $request->user()->id) {
            throw ValidationException::withMessages(['feed' => 'You cannot follow your own feed.']);
        }

        $request->user()->followedSmartFeeds()->syncWithoutDetaching([$feed->id]);
        $feed->refreshFollowersCount();

        return new SmartFeedResource($this->full($feed, $request->user()));
    }

    public function unfollow(Request $request, SmartFeed $feed): Response
    {
        $request->user()->followedSmartFeeds()->detach($feed->id);
        $feed->refreshFollowersCount();

        return response()->noContent();
    }

    /**
     * @return array<string, mixed>
     */
    protected function fields(Request $request, ?SmartFeed $feed = null): array
    {
        $required = $feed ? 'sometimes' : 'required';

        $validated = $request->validate([
            'name' => [$required, 'string', 'max:60'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'public' => ['sometimes', 'boolean'],
            'rules' => [$required, 'array'],
            'rules.creators' => ['sometimes', 'array', 'max:100'],
            'rules.creators.*' => ['integer', Rule::exists('influencers', 'id')],
            'rules.topics' => ['sometimes', 'array', 'max:50'],
            'rules.topics.*' => ['integer', Rule::exists('topics', 'id')],
            'rules.platforms' => ['sometimes', 'array'],
            'rules.platforms.*' => [Rule::enum(Platform::class)],
            'rules.keywords' => ['sometimes', 'array', 'max:'.SmartFeedController::MAX_KEYWORDS],
            'rules.keywords.*' => ['nullable', 'string', 'max:60'],
        ]);

        $fields = [];

        foreach (['name' => 'name', 'description' => 'description', 'public' => 'is_public'] as $key => $column) {
            if (array_key_exists($key, $validated)) {
                $fields[$column] = $key === 'description' ? ($validated[$key] ?: null) : $validated[$key];
            }
        }

        if (array_key_exists('rules', $validated)) {
            $rules = $validated['rules'];
            $fields['rules'] = [
                'creators' => array_values(array_unique(array_map('intval', $rules['creators'] ?? []))),
                'topics' => array_values(array_unique(array_map('intval', $rules['topics'] ?? []))),
                'platforms' => array_values(array_unique($rules['platforms'] ?? [])),
                'keywords' => collect($rules['keywords'] ?? [])->map(fn ($k) => trim((string) $k))->filter()->unique()->take(self::MAX_KEYWORDS)->values()->all(),
            ];

            if (! array_filter($fields['rules'])) {
                throw ValidationException::withMessages(['rules' => 'Add at least one rule: a creator, topic, platform or keyword.']);
            }
        }

        return $fields;
    }

    protected function visible(Request $request, string $token): SmartFeed
    {
        $feed = SmartFeed::where('share_token', $token)->firstOrFail();

        abort_unless($feed->is_public || $feed->user_id === $request->user()->id, 404);

        return $feed;
    }

    /**
     * The feed with its owner, following flag and the names of its creators and topics.
     */
    protected function full(SmartFeed $feed, User $user): SmartFeed
    {
        $feed->load('user');
        $this->mark(collect([$feed]), $user);
        $this->name(collect([$feed]));

        return $feed;
    }

    /**
     * Sets `rule_names` (creators and topics with their names) on each feed, in one query per kind.
     *
     * @param  Collection<int, SmartFeed>  $feeds
     */
    protected function name(Collection $feeds): void
    {
        $creators = Influencer::whereIn('id', $feeds->flatMap(fn (SmartFeed $f) => $f->rule('creators'))->unique())
            ->orderBy('name')->get(['id', 'name']);
        $topics = Topic::whereIn('id', $feeds->flatMap(fn (SmartFeed $f) => $f->rule('topics'))->unique())
            ->orderBy('name')->get(['id', 'name']);

        $feeds->each(fn (SmartFeed $feed) => $feed->setAttribute('rule_names', [
            'creators' => $creators->whereIn('id', $feed->rule('creators'))->map(fn (Influencer $i) => ['id' => $i->id, 'name' => $i->name])->values()->all(),
            'topics' => $topics->whereIn('id', $feed->rule('topics'))->map(fn (Topic $t) => ['id' => $t->id, 'name' => $t->name])->values()->all(),
        ]));
    }

    /**
     * @param  Collection<int, SmartFeed>  $feeds
     */
    protected function mark(Collection $feeds, User $user): void
    {
        $followed = $user->followedSmartFeeds()->whereIn('smart_feeds.id', $feeds->pluck('id'))->pluck('smart_feeds.id')->flip();

        $feeds->each(fn (SmartFeed $feed) => $feed->setAttribute('following', $followed->has($feed->id)));
    }
}
