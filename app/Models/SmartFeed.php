<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A user-built feed of creators' posts. Rules: creators (influencer ids), topics (topic ids),
 * platforms (Platform values), keywords. Creators and topics pick the posts; platforms and
 * keywords narrow them. A public feed has a guest link at /f/{token}.
 */
class SmartFeed extends Model
{
    protected $fillable = [
        'user_id',
        'name',
        'description',
        'rules',
        'is_public',
        'share_token',
        'followers_count',
        'featured_at',
    ];

    protected function casts(): array
    {
        return [
            'rules' => 'array',
            'is_public' => 'boolean',
            'followers_count' => 'integer',
            'featured_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (SmartFeed $feed) => $feed->share_token ??= Str::random(32));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function followers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'smart_feed_follows')->withTimestamps();
    }

    public function rule(string $key): array
    {
        return array_values(array_filter((array) ($this->rules[$key] ?? [])));
    }

    /** Posts matching the rules, newest first. */
    public function posts(): Builder
    {
        $creators = $this->rule('creators');
        $topics = $this->rule('topics');
        $keywords = $this->rule('keywords');

        return Post::query()
            ->visible()
            ->when($creators || $topics, fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->whereIn('influencer_id', $creators ?: [0])
                ->orWhereIn('posts.id', DB::table('post_topic')->whereIn('topic_id', $topics ?: [0])->select('post_id'))))
            ->when($this->rule('platforms'), fn (Builder $q, $platforms) => $q->whereIn('platform', $platforms))
            ->when($keywords, fn (Builder $q) => $q->where(function (Builder $q) use ($keywords) {
                foreach ($keywords as $keyword) {
                    $q->orWhere('title', 'like', "%{$keyword}%")->orWhere('body', 'like', "%{$keyword}%");
                }
            }))
            ->latest('published_at');
    }

    public function shareUrl(): string
    {
        return route('feeds.shared', $this->share_token);
    }

    public function refreshFollowersCount(): void
    {
        $this->update(['followers_count' => $this->followers()->count()]);
    }
}
