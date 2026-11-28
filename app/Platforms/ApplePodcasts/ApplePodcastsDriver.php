<?php

namespace App\Platforms\ApplePodcasts;

use App\Enums\Platform;
use App\Enums\PostType;
use App\Models\InfluencerAccount;
use App\Platforms\Data\AccountData;
use App\Platforms\Data\PostData;
use App\Platforms\Driver;
use App\Platforms\Exceptions\AccountNotFoundException;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Apple Podcasts through the free iTunes Lookup API (no key): one call returns the show and its
 * latest episodes. Apple publishes no follower or play counts, so followers stay 0.
 */
class ApplePodcastsDriver extends Driver
{
    protected const LOOKUP_URL = 'https://itunes.apple.com/lookup';

    /** A sync calls fetchProfile and fetchRecentPosts; both reuse one lookup for this long. */
    protected const CACHE_MINUTES = 10;

    public function platform(): Platform
    {
        return Platform::ApplePodcasts;
    }

    /**
     * A show link (podcasts.apple.com/us/podcast/name/id1234) or a bare show id.
     */
    protected function lookup(string $urlOrHandle): ?AccountData
    {
        $id = $this->isUrl($urlOrHandle)
            ? (preg_match('~/id(\d+)~', $urlOrHandle, $m) ? $m[1] : null)
            : (ctype_digit($urlOrHandle) ? $urlOrHandle : null);

        return $id ? $this->toAccount($this->results($id)) : null;
    }

    public function fetchProfile(InfluencerAccount $account): AccountData
    {
        return $this->toAccount($this->results($account->external_id))
            ?? throw AccountNotFoundException::for($this->platform(), $account->external_id);
    }

    public function fetchRecentPosts(InfluencerAccount $account, ?CarbonInterface $since = null): Collection
    {
        return collect($this->results($account->external_id))
            ->filter(fn (array $item) => ($item['wrapperType'] ?? null) === 'podcastEpisode' && isset($item['trackId'], $item['releaseDate']))
            ->map(fn (array $item) => new PostData(
                externalId: (string) $item['trackId'],
                type: PostType::Episode,
                publishedAt: CarbonImmutable::parse($item['releaseDate']),
                title: $item['trackName'] ?? null,
                body: ($item['description'] ?? $item['shortDescription'] ?? null) ?: null,
                images: array_values(array_filter([$item['artworkUrl600'] ?? $item['artworkUrl160'] ?? null])),
                durationSeconds: isset($item['trackTimeMillis']) ? intdiv((int) $item['trackTimeMillis'], 1000) : null,
                permalink: $item['trackViewUrl'] ?? null,
            ))
            ->filter(fn (PostData $post) => ! $since || $post->publishedAt->gt($since))
            ->sortByDesc(fn (PostData $post) => $post->publishedAt)
            ->values();
    }

    /**
     * @param  array<int, array<string, mixed>>  $results
     */
    protected function toAccount(array $results): ?AccountData
    {
        $show = collect($results)->first(fn (array $item) => ($item['kind'] ?? null) === 'podcast' && isset($item['collectionId']));

        if (! $show) {
            return null;
        }

        return new AccountData(
            platform: Platform::ApplePodcasts,
            externalId: (string) $show['collectionId'],
            handle: Str::limit(Str::slug($show['collectionName'] ?? (string) $show['collectionId']), 60, ''),
            name: $show['collectionName'] ?? 'Podcast',
            url: strtok($show['collectionViewUrl'] ?? "https://podcasts.apple.com/podcast/id{$show['collectionId']}", '?'),
            avatarUrl: $show['artworkUrl600'] ?? $show['artworkUrl100'] ?? null,
            bio: trim(($show['artistName'] ?? '').' · '.($show['primaryGenreName'] ?? ''), ' ·') ?: null,
            links: array_values(array_filter([$show['feedUrl'] ?? null])),
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function results(string $id): array
    {
        return Cache::remember("platforms:apple_podcasts:{$id}", now()->addMinutes(self::CACHE_MINUTES), fn () => $this->getJson(self::LOOKUP_URL, [
            'id' => $id,
            'entity' => 'podcastEpisode',
            'limit' => config('platforms.posts_per_fetch'),
        ])['results'] ?? []);
    }
}
