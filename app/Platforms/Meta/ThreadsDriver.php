<?php

namespace App\Platforms\Meta;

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
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Threads public profiles through the Threads API profile discovery endpoints
 * (threads_profile_discovery permission, 1,000 requests a day per token).
 * Per-post likes and replies are not available for other people's posts, so posts have no metrics.
 */
class ThreadsDriver extends Driver
{
    use MetaRequests;

    protected const API_URL = 'https://graph.threads.com/v1.0';

    /** Renewed by threads:refresh-token; falls back to THREADS_ACCESS_TOKEN. */
    public const TOKEN_CACHE_KEY = 'platforms:threads:token';

    public function platform(): Platform
    {
        return Platform::Threads;
    }

    public static function token(): ?string
    {
        return Cache::get(self::TOKEN_CACHE_KEY) ?? config('services.threads.token');
    }

    /**
     * threads.com/@name, threads.com/@name/post/<code>, or a bare username.
     */
    protected function lookup(string $urlOrHandle): ?AccountData
    {
        if (! self::token()) {
            return null;
        }

        $handle = $this->isUrl($urlOrHandle)
            ? (str_starts_with($first = $this->segments($urlOrHandle)[0] ?? '', '@') ? $this->cleanHandle($first) : null)
            : $this->cleanHandle($urlOrHandle);

        return $handle ? $this->toAccount($this->api('/profile_lookup', ['username' => $handle])) : null;
    }

    public function fetchProfile(InfluencerAccount $account): AccountData
    {
        return $this->toAccount($this->api('/profile_lookup', ['username' => ltrim($account->handle, '@')]))
            ?? throw AccountNotFoundException::for($this->platform(), $account->handle);
    }

    public function fetchRecentPosts(InfluencerAccount $account, ?CarbonInterface $since = null): Collection
    {
        $posts = $this->api('/profile_posts', array_filter([
            'username' => ltrim($account->handle, '@'),
            'fields' => 'id,media_type,media_url,thumbnail_url,permalink,text,timestamp,is_quote_post,children{media_url,thumbnail_url}',
            'limit' => config('platforms.posts_per_fetch'),
            'since' => $since?->getTimestamp(),
        ])) ?? throw AccountNotFoundException::for($this->platform(), $account->handle);

        return collect($posts['data'] ?? [])
            ->filter(fn ($post) => isset($post['id'], $post['timestamp']) && ($post['media_type'] ?? null) !== 'REPOST_FACADE')
            ->map(fn (array $post) => new PostData(
                externalId: (string) $post['id'],
                type: match ($post['media_type'] ?? null) {
                    'VIDEO' => PostType::Video,
                    'IMAGE' => PostType::Image,
                    'CAROUSEL_ALBUM' => PostType::Carousel,
                    default => PostType::Text,
                },
                publishedAt: CarbonImmutable::parse($post['timestamp']),
                body: ($post['text'] ?? null) ?: null,
                // A video's media_url is the video file, so only its thumbnail is an image.
                images: collect($post['children']['data'] ?? [$post])
                    ->map(fn (array $media) => $media['thumbnail_url'] ?? (($media['media_type'] ?? null) === 'VIDEO' ? null : ($media['media_url'] ?? null)))
                    ->filter()->values()->all(),
                permalink: $post['permalink'] ?? null,
            ))
            ->filter(fn (PostData $post) => ! $since || $post->publishedAt->gt($since))
            ->sortByDesc(fn (PostData $post) => $post->publishedAt)
            ->values();
    }

    protected function toAccount(?array $profile): ?AccountData
    {
        if (! isset($profile['username'])) {
            return null;
        }

        return new AccountData(
            platform: Platform::Threads,
            externalId: (string) ($profile['id'] ?? $profile['username']),
            handle: $profile['username'],
            name: ($profile['name'] ?? null) ?: $profile['username'],
            url: Platform::Threads->profileUrl($profile['username']),
            avatarUrl: $profile['profile_picture_url'] ?? null,
            bio: ($profile['biography'] ?? null) ?: null,
            followers: (int) ($profile['follower_count'] ?? 0),
            isVerified: (bool) ($profile['is_verified'] ?? false),
            links: $this->linksIn($profile['biography'] ?? null),
        );
    }

    /**
     * @throws PlatformException
     */
    protected function api(string $path, array $query): ?array
    {
        $token = self::token() ?: throw new PlatformException($this->platform(), 'THREADS_ACCESS_TOKEN is not set');

        return $this->meta(self::API_URL.$path, $query, $token);
    }
}
