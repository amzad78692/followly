<?php

namespace App\Platforms\Apify;

use App\Enums\Platform;
use App\Enums\PostType;
use App\Models\InfluencerAccount;
use App\Platforms\Data\AccountData;
use App\Platforms\Data\PostData;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Spotify podcast shows and their episodes through the foxlabs/spotify-podcast-scraper actor.
 * Spotify shows no follower counts, so followers stay 0. Shows are found by link only, and are
 * looked up by their (case-sensitive) show id; the handle is a readable slug of the show name.
 */
class SpotifyDriver extends ApifyDriver
{
    public function platform(): Platform
    {
        return Platform::Spotify;
    }

    protected function input(array $handles, int $limit): array
    {
        return [
            'showUrls' => array_map(fn (string $id) => "https://open.spotify.com/show/{$id}", $handles),
            'episodesPerShow' => $limit,
            // The actor runs an example search unless told not to, and bills every show it finds.
            'searchQueries' => [],
        ];
    }

    protected function handleOf(array $item): ?string
    {
        return $item['showId'] ?? null;
    }

    protected function accountKey(InfluencerAccount $account): string
    {
        return (string) $account->external_id;
    }

    protected function key(string $handle): string
    {
        return ltrim($handle, '@');
    }

    /**
     * open.spotify.com/show/<id> (or /intl-xx/show/<id>).
     */
    protected function handleFromUrl(string $url): ?string
    {
        $segments = $this->segments($url);
        $index = array_search('show', $segments, true);
        $id = $index === false ? null : ($segments[$index + 1] ?? null);

        return $id && preg_match('/^[A-Za-z0-9]{22}$/', $id) ? $id : null;
    }

    protected function toAccount(array $items): ?AccountData
    {
        $show = collect($items)->first(fn (array $item) => ($item['rowType'] ?? null) === 'show' && isset($item['showId'], $item['name']));

        if (! $show) {
            return null;
        }

        return new AccountData(
            platform: Platform::Spotify,
            externalId: $show['showId'],
            handle: Str::limit(Str::slug($show['name']), 60, '') ?: $show['showId'],
            name: $show['name'],
            url: $show['url'] ?? "https://open.spotify.com/show/{$show['showId']}",
            avatarUrl: $show['coverArtUrl'] ?? null,
            bio: ($show['description'] ?? null) ?: (($show['publisher'] ?? null) ?: null),
            links: collect([$show['websiteUrl'] ?? null, $show['youtubeUrl'] ?? null, $show['instagramUrl'] ?? null, $show['twitterUrl'] ?? null,
                $show['tiktokUrl'] ?? null, $show['linkedinUrl'] ?? null, $show['applePodcastsUrl'] ?? null])
                ->merge($this->linksIn($show['description'] ?? null))
                ->filter()->unique()->values()->all(),
        );
    }

    protected function toPosts(array $items): Collection
    {
        return collect($items)
            ->filter(fn (array $item) => ($item['rowType'] ?? null) === 'episode' && isset($item['episodeId'], $item['releaseDate']))
            ->map(fn (array $item) => new PostData(
                externalId: $item['episodeId'],
                type: PostType::Episode,
                publishedAt: CarbonImmutable::parse($item['releaseDate']),
                title: $item['name'] ?? null,
                body: ($item['description'] ?? null) ?: null,
                images: array_values(array_filter([$item['coverArtUrl'] ?? null])),
                durationSeconds: isset($item['durationMs']) ? intdiv((int) $item['durationMs'], 1000) : null,
                permalink: $item['url'] ?? "https://open.spotify.com/episode/{$item['episodeId']}",
            ))
            ->unique(fn (PostData $post) => $post->externalId)
            ->values();
    }
}
