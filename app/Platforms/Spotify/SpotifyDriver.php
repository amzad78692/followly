<?php

namespace App\Platforms\Spotify;

use App\Enums\Platform;
use App\Enums\PostType;
use App\Models\InfluencerAccount;
use App\Platforms\Data\AccountData;
use App\Platforms\Data\PostData;
use App\Platforms\Driver;
use App\Platforms\Exceptions\AccountNotFoundException;
use App\Platforms\Exceptions\PlatformException;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Spotify podcast shows and their episodes through the Web API (client credentials).
 * Artists are not supported: Spotify removed artist follower counts in February 2026.
 * Spotify shows no follower counts for shows either, so followers stay 0.
 */
class SpotifyDriver extends Driver
{
    protected const API_URL = 'https://api.spotify.com/v1';

    protected const TOKEN_URL = 'https://accounts.spotify.com/api/token';

    protected const CACHE_MINUTES = 10;

    public function platform(): Platform
    {
        return Platform::Spotify;
    }

    /**
     * A show link: open.spotify.com/show/<id> (or /intl-xx/show/<id>).
     */
    protected function lookup(string $urlOrHandle): ?AccountData
    {
        if (! $this->isUrl($urlOrHandle)) {
            return null;
        }

        $segments = $this->segments($urlOrHandle);
        $index = array_search('show', $segments, true);
        $id = $index === false ? null : ($segments[$index + 1] ?? null);

        return $id && preg_match('/^[A-Za-z0-9]{22}$/', $id) ? $this->toAccount($this->show($id)) : null;
    }

    public function fetchProfile(InfluencerAccount $account): AccountData
    {
        return $this->toAccount($this->show($account->external_id))
            ?? throw AccountNotFoundException::for($this->platform(), $account->external_id);
    }

    public function fetchRecentPosts(InfluencerAccount $account, ?CarbonInterface $since = null): Collection
    {
        $episodes = $this->api("/shows/{$account->external_id}/episodes", ['limit' => min(50, config('platforms.posts_per_fetch'))])
            ?? throw AccountNotFoundException::for($this->platform(), $account->external_id);

        return collect($episodes['items'] ?? [])
            ->filter(fn ($item) => is_array($item) && isset($item['id'], $item['release_date']))
            ->map(fn (array $item) => new PostData(
                externalId: $item['id'],
                type: PostType::Episode,
                publishedAt: CarbonImmutable::parse($item['release_date']),
                title: $item['name'] ?? null,
                body: ($item['description'] ?? null) ?: null,
                images: array_values(array_filter([$item['images'][0]['url'] ?? null])),
                durationSeconds: isset($item['duration_ms']) ? intdiv((int) $item['duration_ms'], 1000) : null,
                permalink: $item['external_urls']['spotify'] ?? "https://open.spotify.com/episode/{$item['id']}",
            ))
            ->filter(fn (PostData $post) => ! $since || $post->publishedAt->gt($since))
            ->sortByDesc(fn (PostData $post) => $post->publishedAt)
            ->values();
    }

    protected function toAccount(?array $show): ?AccountData
    {
        if (! isset($show['id'], $show['name'])) {
            return null;
        }

        return new AccountData(
            platform: Platform::Spotify,
            externalId: $show['id'],
            handle: Str::limit(Str::slug($show['name']), 60, '') ?: $show['id'],
            name: $show['name'],
            url: $show['external_urls']['spotify'] ?? "https://open.spotify.com/show/{$show['id']}",
            avatarUrl: $show['images'][0]['url'] ?? null,
            bio: ($show['publisher'] ?? null) ?: null,
            links: $this->linksIn($show['description'] ?? null),
        );
    }

    protected function show(string $id): ?array
    {
        return Cache::remember("platforms:spotify:show:{$id}", now()->addMinutes(self::CACHE_MINUTES), fn () => $this->api("/shows/{$id}"));
    }

    /**
     * @throws PlatformException
     */
    protected function api(string $path, array $query = []): ?array
    {
        return $this->getJson(self::API_URL.$path, [...$query, 'market' => config('services.spotify.market')], $this->token());
    }

    /**
     * A client-credentials token, cached until shortly before it expires (about an hour).
     *
     * @throws PlatformException
     */
    protected function token(): string
    {
        if ($token = Cache::get('platforms:spotify:token')) {
            return $token;
        }

        $id = config('services.spotify.client_id');
        $secret = config('services.spotify.client_secret');

        if (! $id || ! $secret) {
            throw new PlatformException($this->platform(), 'SPOTIFY_CLIENT_ID and SPOTIFY_CLIENT_SECRET are not set');
        }

        try {
            $response = Http::asForm()->withBasicAuth($id, $secret)->timeout(30)->post(self::TOKEN_URL, ['grant_type' => 'client_credentials']);
        } catch (ConnectionException $e) {
            throw new PlatformException($this->platform(), 'token endpoint is unreachable: '.$e->getMessage(), previous: $e);
        }

        if ($response->failed() || ! $response->json('access_token')) {
            throw PlatformException::fromResponse($this->platform(), $response);
        }

        Cache::put('platforms:spotify:token', $token = $response->json('access_token'), now()->addSeconds(max(60, (int) $response->json('expires_in', 3600) - 60)));

        return $token;
    }
}
