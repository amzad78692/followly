<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A user's AI Daily Briefing, one per day.
 */
class AiBriefing extends Model
{
    const UPDATED_AT = null;

    protected $fillable = [
        'user_id',
        'date',
        'content',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'content' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
