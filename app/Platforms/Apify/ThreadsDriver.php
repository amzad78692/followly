<?php

namespace App\Platforms\Apify;

use App\Enums\Platform;
use App\Enums\PostType;
use App\Platforms\Data\AccountData;
use App\Platforms\Data\PostData;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Threads through the automation-lab/threads-scraper actor (posts mode, profile included, no login).
 * Only a creator's own top-level posts are kept: replies and reposts are left out.
 * shortcut: maxPosts also counts the replies that are dropped, so a creator who mostly replies shows fewer posts; raise posts_per_fetch if that matters.
 */
class ThreadsDriver extends ApifyDriver
{
    public function platform(): Platform
    {
        return Platform::Threads;
    }

    protected function input(array $handles, int $limit): array
    {
        return ['mode' => 'posts', 'usernames' => $handles, 'maxPosts' => $limit, 'includeProfile' => true];
    }

    protected function handleOf(array $item): ?string
    {
        return $item['username'] ?? null;
    }

    /**
     * threads.com/@name or threads.com/@name/post/<code> (also threads.net).
     */
    protected function handleFromUrl(string $url): ?string
    {
        $first = $this->segments($url)[0] ?? '';

        return str_starts_with($first, '@') ? $this->cleanHandle($first) : null;
    }

    protected function toAccount(array $items): ?AccountData
    {
        $profile = collect($items)->first(fn (array $item) => ($item['type'] ?? null) === 'profile' && isset($item['username']));

        if (! $profile) {
            return null;
        }

        return new AccountData(
            platform: Platform::Threads,
            externalId: (string) ($profile['userId'] ?? $profile['username']),
            handle: $profile['username'],
            name: ($profile['fullName'] ?? null) ?: $profile['username'],
            url: Platform::Threads->profileUrl($profile['username']),
            avatarUrl: ($profile['profilePicUrlHd'] ?? null) ?: ($profile['profilePicUrl'] ?? null),
            bio: ($profile['biography'] ?? null) ?: null,
            followers: (int) ($profile['followerCount'] ?? 0),
            isVerified: (bool) ($profile['isVerified'] ?? false),
            links: collect([$profile['externalUrl'] ?? null, ...($profile['bioLinks'] ?? [])])
                ->merge($this->linksIn($profile['biography'] ?? null))
                ->filter(fn ($link) => is_string($link) && $link !== '')->unique()->values()->all(),
        );
    }

    protected function toPosts(array $items): Collection
    {
        return collect($items)
            ->filter(fn (array $item) => ($item['type'] ?? null) === 'post' && isset($item['postId'], $item['date'])
                && empty($item['isRepost']) && empty($item['isReply']))
            ->map(function (array $item) {
                $media = collect($item['media'] ?? [])->filter(fn ($media) => is_array($media));
                // A video's url is its thumbnail.
                $images = $media->pluck('url')->filter()->values()->all();

                return new PostData(
                    externalId: (string) $item['postId'],
                    type: match (true) {
                        $media->count() > 1 => PostType::Carousel,
                        ($item['mediaType'] ?? null) === 'video' => PostType::Video,
                        $images !== [] => PostType::Image,
                        default => PostType::Text,
                    },
                    publishedAt: CarbonImmutable::parse($item['date']),
                    body: ($item['text'] ?? null) ?: null,
                    images: $images,
                    permalink: $item['url'] ?? null,
                    metrics: $this->metrics([
                        'likes' => $item['likeCount'] ?? null,
                        'comments' => $item['replyCount'] ?? null,
                        'shares' => $item['repostCount'] ?? null,
                    ]),
                );
            })
            ->unique(fn (PostData $post) => $post->externalId)
            ->values();
    }
}
