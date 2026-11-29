<?php

namespace App\Models;

use Database\Factories\TopicFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A subject posts and creators are tagged with (by AI), and users follow.
 */
class Topic extends Model
{
    /** @use HasFactory<TopicFactory> */
    use HasFactory;

    protected $fillable = [
        'name',
        'slug',
        'icon',
        'is_featured',
    ];

    protected function casts(): array
    {
        return ['is_featured' => 'boolean'];
    }

    public function posts(): BelongsToMany
    {
        return $this->belongsToMany(Post::class);
    }

    /** Creators with how much of their content is about this topic. */
    public function influencers(): BelongsToMany
    {
        return $this->belongsToMany(Influencer::class)->withPivot('weight');
    }

    public function followers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'topic_follows')->withTimestamps();
    }
}
