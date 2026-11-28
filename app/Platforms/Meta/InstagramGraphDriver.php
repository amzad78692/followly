<?php

namespace App\Platforms\Meta;

use App\Enums\Platform;
use App\Enums\PostType;
use App\Models\InfluencerAccount;
use App\Platforms\Apify\InstagramDriver;
use App\Platforms\Data\AccountData;
use App\Platforms\Data\PostData;
use App\Platforms\Driver;
use App\Platforms\Exceptions\PlatformException;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Instagram through the Graph API's Business Discovery, read via Followly's own Instagram Business account.
 * It only sees Business and Creator accounts; any other account is marked via = "apify" on its first
 * sync and is read through the Apify driver from then on. PlatformManager uses this driver only when
 * META_ACCESS_TOKEN and META_INSTAGRAM_USER_ID are set.
 */
class InstagramGraphDriver extends Driver
{
    use MetaRequests;

    public const VIA_APIFY = 'apify';

    protected const CACHE_MINUTES = 10;

    protected const RESERVED = ['p', 'reel', 'reels', 'tv', 'explore', 'accounts', 'direct', 'stories'];

    public function __construct(protected InstagramDriver $apify) {}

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

        return $this->toAccount($this->discover($handle)) ?? $this->apify->resolve($urlOrHandle);
    }

    public function fetchProfile(InfluencerAccount $account): AccountData
    {
        if ($account->via !== self::VIA_APIFY && $profile = $this->toAccount($this->discover($account->handle))) {
            return $profile;
        }

        return $this->apify->fetchProfile($this->useApify($account));
    }

    public function fetchRecentPosts(InfluencerAccount $account, ?CarbonInterface $since = null): Collection
    {
        $profile = $account->via === self::VIA_APIFY ? null : $this->discover($account->handle);

        if (! $profile) {
            return $this->apify->fetchRecentPosts($this->useApify($account), $since);
        }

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

    /**
     * shortcut: an account stays on Apify once marked, even if it later becomes a Creator account; clear `via` by hand to retry.
     */
    protected function useApify(InfluencerAccount $account): InfluencerAccount
    {
        if ($account->via !== self::VIA_APIFY) {
            $account->forceFill(['via' => self::VIA_APIFY])->saveQuietly();
        }

        return $account;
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
