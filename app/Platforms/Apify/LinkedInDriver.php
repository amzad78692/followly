<?php

namespace App\Platforms\Apify;

use App\Enums\Platform;
use App\Enums\PostType;
use App\Platforms\Data\AccountData;
use App\Platforms\Data\PostData;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * LinkedIn personal profiles through the harvestapi/linkedin-profile-posts actor (no cookies).
 * The profile comes from the author of the posts, so the actor gives no follower count (stays 0),
 * and a profile with no recent posts is not found.
 * shortcut: personal profiles (/in/) only; company pages need harvestapi/linkedin-company-posts, add it when a client asks.
 */
class LinkedInDriver extends ApifyDriver
{
    public function platform(): Platform
    {
        return Platform::LinkedIn;
    }

    protected function input(array $handles, int $limit): array
    {
        return [
            'targetUrls' => array_map(fn (string $handle) => "https://www.linkedin.com/in/{$handle}", $handles),
            'maxPosts' => $limit,
        ];
    }

    protected function handleOf(array $item): ?string
    {
        // Reposts carry the original author, so they land under another handle and are left out.
        return $item['author']['publicIdentifier'] ?? null;
    }

    /**
     * linkedin.com/in/<id>/... or a post link linkedin.com/posts/<id>_<slug>-activity-...
     */
    protected function handleFromUrl(string $url): ?string
    {
        $segments = $this->segments($url);

        return match ($segments[0] ?? null) {
            'in' => $this->cleanHandle(isset($segments[1]) ? rawurldecode($segments[1]) : null),
            'posts' => $this->cleanHandle(strstr($segments[1] ?? '', '_', true) ?: null),
            default => null,
        };
    }

    protected function toAccount(array $items): ?AccountData
    {
        $author = collect($items)->pluck('author')->first(fn ($author) => isset($author['publicIdentifier']));

        if (! $author) {
            return null;
        }

        return new AccountData(
            platform: Platform::LinkedIn,
            externalId: $author['publicIdentifier'],
            handle: $author['publicIdentifier'],
            name: ($author['name'] ?? null) ?: $author['publicIdentifier'],
            url: "https://www.linkedin.com/in/{$author['publicIdentifier']}",
            avatarUrl: $author['avatar']['url'] ?? null,
            bio: ($author['info'] ?? null) ?: null,
            links: array_values(array_filter([$author['website'] ?? null])),
        );
    }

    protected function toPosts(array $items): Collection
    {
        return collect($items)
            ->filter(fn ($item) => ($item['type'] ?? 'post') === 'post' && isset($item['id']) && ($item['postedAt']['date'] ?? $item['postedAt']['timestamp'] ?? null))
            ->map(function (array $item) {
                $images = collect($item['postImages'] ?? [])
                    ->map(fn ($image) => is_array($image) ? ($image['url'] ?? null) : $image)
                    ->push($item['document']['coverPages'][0]['imageUrls'][0] ?? null)
                    ->filter()->values()->all();

                return new PostData(
                    externalId: (string) $item['id'],
                    type: match (true) {
                        count($images) > 1 => PostType::Carousel,
                        count($images) === 1 => PostType::Image,
                        default => PostType::Text,
                    },
                    publishedAt: isset($item['postedAt']['date'])
                        ? CarbonImmutable::parse($item['postedAt']['date'])
                        : CarbonImmutable::createFromTimestampMs($item['postedAt']['timestamp']),
                    title: ($item['document']['title'] ?? null) ? trim($item['document']['title']) : null,
                    body: ($item['content'] ?? null) ?: null,
                    images: $images,
                    permalink: $item['linkedinUrl'] ?? null,
                    metrics: $this->metrics([
                        'likes' => $item['engagement']['likes'] ?? null,
                        'comments' => $item['engagement']['comments'] ?? null,
                        'shares' => $item['engagement']['shares'] ?? null,
                    ]),
                );
            })
            ->unique(fn (PostData $post) => $post->externalId)
            ->values();
    }
}
