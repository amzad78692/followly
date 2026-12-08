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
 * Instagram through the Graph API's Business Discovery, read via Followly's own Instagram Business account.
 * It only sees Business and Creator accounts: personal accounts are reported as not found.
 * Needs META_ACCESS_TOKEN and META_INSTAGRAM_USER_ID.
 */
class InstagramGraphDriver extends Driver
{
    use MetaRequests;

    protected const CACHE_MINUTES = 10;

    protected const RESERVED = ['p', 'reel', 'reels', 'tv', 'explore', 'accounts', 'direct', 'stories'];

    public function platform(): Platform
    {
        return Platform::Instagram;
    }

    public static function configured(): bool
    {
        return config('services.meta.token') && config('services.meta.instagram_user_id');
    }

    protected function lookup(string $urlOrHandle): ?AccountData
    {
        $handle = $this->isUrl($urlOrHandle) ? $this->handleFromUrl($urlOrHandle) : $this->cleanHandle($urlOrHandle);

        if (! $handle) {
            return null;
        }

        return $this->toAccount($this->discover($handle));
    }

    public function fetchProfile(InfluencerAccount $account): AccountData
    {
        return $this->toAccount($this->discover($account->handle))
            ?? throw AccountNotFoundException::for($this->platform(), $account->handle);
    }

    public function fetchRecentPosts(InfluencerAccount $account, ?CarbonInterface $since = null): Collection
    {
        $profile = $this->discover($account->handle)
            ?? throw AccountNotFoundException::for($this->platform(), $account->handle);

        return collect($profile['media']['data'] ?? [])
            ->filter(fn ($media) => isset($media['id'], $media['timestamp']))
            ->map(fn (array $media) => new PostData(
                externalId: (string) $media['id'],
                type: match ($media['media_type'] ?? null) {
                    'VIDEO' => PostType::Video,
                    'CAROUSEL_ALBUM' => PostType::Carousel,
                    default => PostType::Image,
                },
                publishedAt: CarbonImmutable::parse($media['timestamp']),
                body: ($media['caption'] ?? null) ?: null,
                // media_url is the video file for videos (and is left out for licensed audio), so prefer the thumbnail.
                images: array_values(array_filter([$media['thumbnail_url'] ?? (($media['media_type'] ?? null) === 'VIDEO' ? null : ($media['media_url'] ?? null))])),
                permalink: $media['permalink'] ?? null,
                metrics: $this->metrics([
                    'views' => $media['view_count'] ?? null,
                    // Missing when the owner hides likes: unknown, not zero.
                    'likes' => $media['like_count'] ?? null,
                    'comments' => $media['comments_count'] ?? null,
                ]),
            ))
            ->filter(fn (PostData $post) => ! $since || $post->publishedAt->gt($since))
            ->sortByDesc(fn (PostData $post) => $post->publishedAt)
            ->values();
    }

    protected function handleFromUrl(string $url): ?string
    {
        $segments = $this->segments($url);

        if (($segments[0] ?? null) === 'stories') {
            return $this->cleanHandle($segments[1] ?? null);
        }

        return in_array($segments[0] ?? null, self::RESERVED, true) ? null : $this->cleanHandle($segments[0] ?? null);
    }

    protected function toAccount(?array $profile): ?AccountData
    {
        if (! isset($profile['id'], $profile['username'])) {
            return null;
        }

        return new AccountData(
            platform: Platform::Instagram,
            externalId: (string) $profile['id'],
            handle: $profile['username'],
            name: ($profile['name'] ?? null) ?: $profile['username'],
            url: Platform::Instagram->profileUrl($profile['username']),
            avatarUrl: $profile['profile_picture_url'] ?? null,
            bio: ($profile['biography'] ?? null) ?: null,
            followers: (int) ($profile['followers_count'] ?? 0),
            links: collect([$profile['website'] ?? null])->merge($this->linksIn($profile['biography'] ?? null))->filter()->unique()->values()->all(),
        );
    }

    /**
     * The business_discovery object with up to posts_per_fetch posts, or null when Instagram will not show it.
     *
     * @throws PlatformException
     */
    protected function discover(string $handle): ?array
    {
        if (! self::configured()) {
            throw new PlatformException($this->platform(), 'META_ACCESS_TOKEN and META_INSTAGRAM_USER_ID are not set');
        }

        $handle = strtolower(ltrim($handle, '@'));
        $limit = (int) config('platforms.posts_per_fetch');

        return Cache::remember("platforms:instagram-graph:{$handle}:{$limit}", now()->addMinutes(self::CACHE_MINUTES), fn () => $this->meta(
            'https://graph.facebook.com/'.config('services.meta.graph_version').'/'.config('services.meta.instagram_user_id'),
            ['fields' => "business_discovery.username({$handle}){id,username,name,biography,website,profile_picture_url,followers_count,media_count,"
                ."media.limit({$limit}){id,caption,media_type,media_product_type,media_url,thumbnail_url,permalink,timestamp,like_count,comments_count,view_count}}"],
            config('services.meta.token'),
        )['business_discovery'] ?? null);
    }
}
