<?php

namespace App\Notifications;

use App\Models\Post;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * Followly Radar: a new post matched the user's Radar rules (keywords, creators, topics) or is
 * Breaking. One per post, however many rules match. `keywords` holds the matched rule labels and
 * `kind` the preference type (NotificationPreferences). Same data keys as NewPostNotification,
 * so the bell, digest and watch show it without special cases.
 */
class KeywordAlertNotification extends Notification
{
    /**
     * @param  list<string>  $keywords  labels of the rules the post matched
     * @param  list<string>  $kinds  creator, keyword and/or topic; empty for a Breaking-only alert
     */
    public function __construct(public Post $post, public array $keywords, public array $kinds = ['keyword'], public bool $breaking = false) {}

    /** The push was held (quiet hours or the hourly cap), so the digest carries it. */
    public bool $held = false;

    public function kind(): string
    {
        return $this->breaking ? 'breaking' : ($this->kinds[0] ?? 'keyword');
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function databaseType(object $notifiable): string
    {
        return 'keyword-alert';
    }

    public function toArray(object $notifiable): array
    {
        $influencer = $this->post->influencer;

        return [
            'post_id' => $this->post->id,
            'keywords' => $this->keywords,
            'kind' => $this->kind(),
            'kinds' => $this->kinds,
            'breaking' => $this->breaking,
            'held' => $this->held,
            'influencer_id' => $influencer->id,
            'influencer_name' => $influencer->name,
            'influencer_slug' => $influencer->slug,
            'avatar' => $influencer->avatar,
            'platform' => $this->post->platform->value,
            'count' => 1,
            'title' => Str::limit($this->post->title ?: (string) $this->post->body, 120),
            'image' => $this->post->images[0] ?? null,
            'permalink' => $this->post->permalink,
            'published_at' => $this->post->published_at?->toIso8601String(),
        ];
    }
}
