<?php

namespace App\Models;

use App\Enums\Platform;
use App\Enums\RadarType;
use Illuminate\Database\Eloquent\Casts\AsEnumCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something a user watches: a creator, keyword or topic, optionally on some platforms only.
 * Keyword radars are the Alerts page's keyword alerts.
 */
class Radar extends Model
{
    protected $fillable = [
        'user_id',
        'type',
        'target',
        'platforms',
        'enabled',
    ];

    protected $attributes = [
        'enabled' => true,
    ];

    protected function casts(): array
    {
        return [
            'type' => RadarType::class,
            'platforms' => AsEnumCollection::of(Platform::class),
            'enabled' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
