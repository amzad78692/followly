<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A topic a user asked for on /community, waiting for an admin to approve or reject it.
 */
class TopicSuggestion extends Model
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    protected $fillable = [
        'user_id',
        'name',
        'reason',
        'status',
        'topic_id',
        'reviewed_at',
    ];

    protected function casts(): array
    {
        return ['reviewed_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function topic(): BelongsTo
    {
        return $this->belongsTo(Topic::class);
    }

    /**
     * Creates the topic (or reuses one with the same slug) and marks the suggestion approved.
     */
    public function approve(): Topic
    {
        $topic = Topic::firstOrCreate(['slug' => Str::slug($this->name)], ['name' => $this->name]);

        $this->update(['status' => self::APPROVED, 'topic_id' => $topic->id, 'reviewed_at' => now()]);

        return $topic;
    }

    public function reject(): void
    {
        $this->update(['status' => self::REJECTED, 'reviewed_at' => now()]);
    }
}
