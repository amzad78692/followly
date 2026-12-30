<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * A user's named group of influencers, optionally shared by link and listed publicly in Explore.
 */
class Collection extends Model implements HasMedia
{
    use InteractsWithMedia;

    protected $fillable = [
        'user_id',
        'name',
        'description',
        'share_token',
        'is_public',
        'followers_count',
        'featured_at',
        'hidden_at',
    ];

    protected function casts(): array
    {
        return [
            'is_public' => 'boolean',
            'followers_count' => 'integer',
            'featured_at' => 'datetime',
            'hidden_at' => 'datetime',
        ];
    }

    /** A hidden collection stays private however it is saved, on the website or in the app. */
    protected static function booted(): void
    {
        static::saving(function (Collection $collection) {
            if ($collection->hidden_at) {
                $collection->is_public = false;
            }
        });
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('cover')->singleFile();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function influencers(): BelongsToMany
    {
        return $this->belongsToMany(Influencer::class);
    }

    public function followers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'collection_follows')->withTimestamps();
    }

    public function coverUrl(): ?string
    {
        return $this->getFirstMediaUrl('cover') ?: null;
    }

    /**
     * The public link, creating its token on first use.
     */
    public function shareUrl(): string
    {
        abort_if($this->hidden_at !== null, 403, __('This collection was hidden by a moderator and can\'t be shared.'));

        if (! $this->share_token) {
            $this->update(['share_token' => Str::random(32)]);
        }

        return route('collections.shared', $this->share_token);
    }

    public function reports(): MorphMany
    {
        return $this->morphMany(Report::class, 'reportable');
    }

    /**
     * Leaves out collections of suspended users and of users the viewer blocked. For lists of
     * other users' collections; the viewer's own are never left out.
     */
    public function scopeVisibleTo(Builder $query, User $viewer): void
    {
        $query->whereNotIn($this->qualifyColumn('user_id'), User::query()->whereNotNull('suspended_at')->whereKeyNot($viewer->id)->select('id'))
            ->whereNotIn($this->qualifyColumn('user_id'), $viewer->blockedUsers()->select('users.id'));
    }

    /**
     * Taken down by an admin after a report: private, its share link off, and the owner can't
     * make it public or share it again until an admin un-hides it.
     */
    public function hide(): void
    {
        $this->update(['hidden_at' => now(), 'is_public' => false, 'share_token' => null, 'featured_at' => null]);
    }

    /** The owner can share it again; it stays private until they do. */
    public function unhide(): void
    {
        $this->update(['hidden_at' => null]);
    }
}
