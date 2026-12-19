<?php

namespace App\Http\Resources\V1;

use DateTimeInterface;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * Base for /api/v1 resources. A single resource comes wrapped in "data"; lists use
 * App\Http\Api\Pagination. Dates are ISO 8601 in UTC, counts are integers and enums are their
 * string values, so the app never has to guess a format.
 */
abstract class Resource extends JsonResource
{
    protected static function date(?DateTimeInterface $date): ?string
    {
        return $date ? Carbon::instance($date)->utc()->toIso8601ZuluString() : null;
    }
}
