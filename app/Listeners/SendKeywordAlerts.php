<?php

namespace App\Listeners;

use App\Discovery\Pulse;
use App\Enums\RadarType;
use App\Events\PostsSynced;
use App\Jobs\SendPush;
use App\Models\Follow;
use App\Models\Post;
use App\Models\Radar;
use App\Models\Topic;
use App\Models\User;
use App\Notifications\KeywordAlertNotification;
use App\Notifications\NewPostNotification;
use App\Notifications\NotificationPreferences;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

/**
 * Smart Notifications: the one matcher that runs after each sync.
 *
 * 1. Radar: every enabled keyword, creator and topic radar (narrowed to its platforms) is checked
 *    against each new post. A post gets one alert per user however many rules match, flagged
 *    Breaking when it is far above the account's usual engagement or its topic is spiking.
 * 2. Followed creators: the rest of the posts become one new post notification per follow.
 *    Posts a user already got an alert for are left out, and a followed creator's Breaking post
 *    becomes a Breaking alert instead.
 *
 * Back catalogue posts (older than max_post_age_hours), posts from before the follow, muted
 * platforms and types with every channel off are skipped. Pushes respect quiet hours and the
 * hourly cap; held ones go to the digest.
 */
class SendKeywordAlerts implements ShouldQueue
{
    /** @var array<int, list<int>> user id => post ids alerted in this run */
    protected array $alerted = [];

    /** @var list<int> */
    protected array $breaking = [];

    public function handle(PostsSynced $event): void
    {
        $cutoff = now()->subHours(config('notifications.max_post_age_hours'));

        $posts = $event->posts->filter(fn (Post $post) => $post->published_at?->gte($cutoff))->sortByDesc('published_at')->values();

        if ($posts->isEmpty()) {
            return;
        }

        (new Collection($posts->all()))->load(['influencer', 'topics']);
        $this->breaking = $posts->filter(fn (Post $post) => Pulse::lift($post) >= config('notifications.breaking.lift'))->pluck('id')->all();

        $this->matchRadars($event, $posts);
        $this->notifyFollowers($event, $posts);
    }

    /**
     * Whole word (or phrase), case-insensitive: "cat" matches "Cat!" but not "category".
     * Lookarounds instead of \b so Arabic and other non-Latin keywords work too.
     */
    public static function matches(string $keyword, string $text): bool
    {
        $keyword = trim($keyword);

        return $keyword !== '' && preg_match('/(?<![\p{L}\p{N}_])'.preg_quote($keyword, '/').'(?![\p{L}\p{N}_])/iu', $text) === 1;
    }

    /**
     * The labels and kinds of the radars that $post matches.
     *
     * @param  \Illuminate\Support\Collection<int, Radar>  $radars
     * @return array{0: list<string>, 1: list<string>, 2: bool} labels, kinds, a matched topic is spiking
     */
    public static function match(Post $post, $radars, array $topicNames = [], array $spiking = []): array
    {
        $text = $post->title.' '.$post->body;
        $labels = $kinds = [];
        $spike = false;

        // Creators first, then keywords, then topics: the first kind names the alert.
        foreach ($radars->sortBy(fn (Radar $radar) => array_search($radar->type->value, ['creator', 'keyword', 'topic'])) as $radar) {
            if ($radar->platforms?->isNotEmpty() && ! $radar->platforms->contains($post->platform)) {
                continue;
            }

            $hit = match ($radar->type) {
                RadarType::Keyword => self::matches($radar->target, $text),
                RadarType::Creator => (string) $post->influencer_id === $radar->target,
                // Topics come from AI tagging, which may not have run yet, so the name counts too.
                RadarType::Topic => $post->topics->contains('id', (int) $radar->target)
                    || (isset($topicNames[$radar->target]) && self::matches($topicNames[$radar->target], $text)),
            };

            if ($hit) {
                $labels[] = match ($radar->type) {
                    RadarType::Keyword => $radar->target,
                    RadarType::Creator => $post->influencer->name,
                    RadarType::Topic => $topicNames[$radar->target] ?? 'Topic',
                };
                $kinds[] = $radar->type->value;
                $spike = $spike || ($radar->type === RadarType::Topic && in_array((int) $radar->target, $spiking, true));
            }
        }

        return [array_values(array_unique($labels)), array_values(array_unique($kinds)), $spike];
    }

    protected function matchRadars(PostsSynced $event, $posts): void
    {
        $radars = Radar::query()->where('enabled', true)
            ->whereHas('user', fn ($query) => $query->where('alerts_enabled', true))
            ->where(fn ($query) => $query->whereIn('type', [RadarType::Keyword, RadarType::Topic])
                ->orWhere(fn ($query) => $query->where('type', RadarType::Creator)->whereIn('target', $posts->pluck('influencer_id')->unique()->map(fn ($id) => (string) $id)->all())))
            ->orderBy('user_id')->get();

        if ($radars->isEmpty()) {
            return;
        }

        $topicIds = $radars->where('type', RadarType::Topic)->pluck('target');
        $topicNames = $topicIds->isEmpty() ? [] : Topic::whereIn('id', $topicIds)->pluck('name', 'id')->mapWithKeys(fn ($name, $id) => [(string) $id => $name])->all();
        $spiking = $topicIds->isEmpty() ? [] : Pulse::spikingTopicIds();

        $radars->groupBy('user_id')->chunk(200)->each(function ($chunk) use ($posts, $event, $topicNames, $spiking) {
            $users = User::whereKey($chunk->keys())->withExists('deviceTokens')->get();

            foreach ($users as $user) {
                if (! $user->wantsPostsFrom($event->account->platform) || ! $user->wantsPostNotifications()) {
                    continue;
                }

                foreach ($posts as $post) {
                    [$labels, $kinds, $spike] = self::match($post, $chunk[$user->id], $topicNames, $spiking);

                    if ($labels) {
                        $this->alert($user, $post, $labels, $kinds, $spike || in_array($post->id, $this->breaking, true));
                    }
                }
            }
        });
    }

    protected function notifyFollowers(PostsSynced $event, $posts): void
    {
        Follow::query()
            ->whereHas('accounts', fn (Builder $q) => $q->whereKey($event->account->id))
            ->with(['user' => fn ($q) => $q->withExists('deviceTokens')])
            ->chunkById(500, function ($follows) use ($event, $posts) {
                foreach ($follows as $follow) {
                    $user = $follow->user;

                    if (! $user->wantsPostNotifications() || ! $user->wantsPostsFrom($event->account->platform)) {
                        continue;
                    }

                    $since = $posts->filter(fn ($post) => $post->published_at->gt($follow->created_at) && ! in_array($post->id, $this->alerted[$user->id] ?? [], true));

                    [$breaking, $since] = $since->partition(fn ($post) => in_array($post->id, $this->breaking, true));

                    foreach ($breaking as $post) {
                        $this->alert($user, $post, ['Breaking'], [], true);
                    }

                    if ($since->isNotEmpty() && NotificationPreferences::wantsAny($user, 'post')) {
                        $notification = new NewPostNotification($event->account, new Collection($since->values()->all()));
                        $update = $notification->toArray($user);

                        $this->deliver($user, $notification, 'post', $follow->notify, $update['influencer_name'],
                            $update['count'] > 1 ? "{$update['count']} new posts" : ($update['title'] ?: 'New post'),
                            ['type' => 'new-post', 'creator_slug' => $update['influencer_slug']], silentRefresh: true);
                    }
                }
            });
    }

    protected function alert(User $user, Post $post, array $labels, array $kinds, bool $breaking): void
    {
        $notification = new KeywordAlertNotification($post, $labels, $kinds, $breaking);

        // With this type switched off the post may still reach the user as a new post.
        if (! NotificationPreferences::wantsAny($user, $notification->kind())) {
            return;
        }

        $this->alerted[$user->id][] = $post->id;

        if ($user->notifications()->where('type', 'keyword-alert')->where('data->post_id', $post->id)->exists()) {
            return;
        }

        $this->deliver($user, $notification, $notification->kind(), true,
            ($breaking ? 'Breaking: ' : 'Alert: ').$labels[0],
            $post->influencer->name.': '.Str::limit($post->title ?: (string) $post->body, 80),
            ['type' => 'keyword-alert', 'creator_slug' => $post->influencer->slug, 'post_id' => $post->id, 'breaking' => $breaking ? '1' : '0']);
    }

    /**
     * Store the notification and push it when the user wants push for this type, it is outside
     * quiet hours and under the hourly cap; otherwise it is held for the digest. New post
     * notifications that don't alert still send a silent refresh so the watch stays current.
     */
    protected function deliver(User $user, KeywordAlertNotification|NewPostNotification $notification, string $type, bool $alert, string $title, string $body, array $data, bool $silentRefresh = false): void
    {
        // Chosen up front because the push opens this notification on the watch.
        $notification->id = (string) Str::uuid();

        $wantsPush = $alert && $user->device_tokens_exists && NotificationPreferences::wants($user, $type, 'push');
        $push = $wantsPush && NotificationPreferences::takePushSlot($user);
        $notification->held = $wantsPush && ! $push;

        $user->notify($notification);

        if ($push || ($silentRefresh && $user->device_tokens_exists)) {
            SendPush::dispatch($user->id, $push ? $title : null, $push ? $body : null, ['type' => $data['type'], 'notification_id' => $notification->id, ...$data]);
        }
    }
}
