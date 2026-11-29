<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A user-built feed of creators' posts. Rules: creators, topics, platforms, keywords.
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
    ];

    protected function casts(): array
    {
        return [
            'rules' => 'array',
            'is_public' => 'boolean',
            'followers_count' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function followers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'smart_feed_follows')->withTimestamps();
    }
}
