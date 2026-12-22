<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Country;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Support\Facades\Cache;

#[Group('Search and Discover', weight: 7)]
class CountryController extends Controller
{
    /**
     * Countries that have creators, most creators first, for the Discover filter. Kept for an
     * hour: it changes only when creators are added.
     */
    public function __invoke(): array
    {
        return ['data' => Cache::remember('api:v1:countries', now()->addHour(), fn () => Country::whereHas('influencers')
            ->withCount('influencers')
            ->orderByDesc('influencers_count')
            ->orderBy('name')
            ->get()
            ->map(fn (Country $country) => static::format($country))
            ->all())];
    }

    public static function format(Country $country): array
    {
        return array_filter([
            'id' => $country->id,
            'name' => $country->name,
            'iso2' => $country->iso2,
            'influencers_count' => $country->influencers_count,
        ], fn ($value) => $value !== null);
    }
}
