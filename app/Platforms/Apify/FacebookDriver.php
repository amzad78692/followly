<?php

namespace App\Platforms\Apify;

use App\Enums\Platform;
use App\Enums\PostType;
use App\Platforms\Data\AccountData;
use App\Platforms\Data\PostData;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Facebook pages and public profiles through the apify/facebook-posts-scraper actor.
 * The page comes from the posts' author, so there is no follower count (stays 0) and a page with
 * no recent posts is not found. Moves to the Graph API only if Meta approves Page Public Content Access.
 */
class FacebookDriver extends ApifyDriver
{
    /** First path segments that are not page names. */
    protected const RESERVED = ['pages', 'groups', 'watch', 'events', 'share', 'sharer', 'sharer.php', 'reel', 'reels', 'photo', 'photo.php', 'permalink.php', 'story.php', 'hashtag', 'login', 'marketplace', 'gaming'];

    public function platform(): Platform
    {
        return Platform::Facebook;
    }

    protected function input(array $handles, int $limit): array
    {
        return [
            'startUrls' => array_map(fn (string $handle) => ['url' => $this->pageUrl($handle)], $handles),
            'resultsLimit' => $limit,
        ];
    }

    protected function handleOf(array $item): ?string
    {
        // The input URL is the one we sent, so it always maps back to the handle asked for.
        return isset($item['inputUrl']) ? $this->handleFromUrl($item['inputUrl']) : ($item['pageName'] ?? null);
    }

    /**
     * facebook.com/<page>/..., or facebook.com/profile.php?id=<number> (the number is the handle).
     */
    protected function handleFromUrl(string $url): ?string
    {
        $first = $this->segments($url)[0] ?? null;

        if ($first === 'profile.php') {
            return ctype_digit((string) $this->query($url, 'id')) ? $this->query($url, 'id') : null;
        }

        return in_array($first, self::RESERVED, true) ? null : $this->cleanHandle($first);
    }

    protected function toAccount(array $items): ?AccountData
    {
        $post = collect($items)->first(fn ($item) => isset($item['postId']) && (isset($item['user']['id']) || isset($item['facebookId'])));

        if (! $post) {
            return null;
        }

        $handle = $this->handleOf($post) ?? (string) ($post['user']['id'] ?? $post['facebookId']);

        return new AccountData(
            platform: Platform::Facebook,
            externalId: (string) ($post['user']['id'] ?? $post['facebookId']),
            handle: $handle,
            name: ($post['user']['name'] ?? null) ?: $handle,
            url: $this->pageUrl($handle),
            avatarUrl: $post['user']['profilePic'] ?? null,
        );
    }

    protected function toPosts(array $items): Collection
    {
        return collect($items)
            ->filter(fn ($item) => isset($item['postId']) && ($item['time'] ?? $item['timestamp'] ?? null))
            ->map(function (array $item) {
                $media = collect($item['media'] ?? [])->filter(fn ($media) => is_array($media));
                $isVideo = $media->contains(fn (array $media) => ($media['__typename'] ?? null) === 'Video');

                return new PostData(
                    externalId: (string) $item['postId'],
                    type: match (true) {
                        $isVideo => PostType::Video,
                        $media->count() > 1 => PostType::Carousel,
                        $media->isNotEmpty() => PostType::Image,
                        default => PostType::Text,
                    },
                    publishedAt: isset($item['time']) ? CarbonImmutable::parse($item['time']) : CarbonImmutable::createFromTimestamp($item['timestamp']),
                    body: ($item['text'] ?? null) ?: null,
                    images: $media->map(fn (array $media) => $media['thumbnail'] ?? $media['photo_image']['uri'] ?? null)->filter()->values()->all(),
                    permalink: $item['url'] ?? $item['topLevelUrl'] ?? null,
                    metrics: $this->metrics([
                        'views' => $item['viewsCount'] ?? null,
                        'likes' => $item['likes'] ?? null,
                        'comments' => $item['comments'] ?? null,
                        'shares' => $item['shares'] ?? null,
                    ]),
                );
            })
            ->unique(fn (PostData $post) => $post->externalId)
            ->values();
    }

    protected function pageUrl(string $handle): string
    {
        return ctype_digit($handle) ? "https://www.facebook.com/profile.php?id={$handle}" : "https://www.facebook.com/{$handle}";
    }
}
