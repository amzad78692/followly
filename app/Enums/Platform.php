<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum Platform: string implements HasColor, HasLabel
{
    case YouTube = 'youtube';
    case Instagram = 'instagram';
    case TikTok = 'tiktok';
    case X = 'x';
    case Facebook = 'facebook';
    case Threads = 'threads';
    case LinkedIn = 'linkedin';
    case Spotify = 'spotify';
    case ApplePodcasts = 'apple_podcasts';

    public function label(): string
    {
        return match ($this) {
            self::YouTube => 'YouTube',
            self::Instagram => 'Instagram',
            self::TikTok => 'TikTok',
            self::X => 'X',
            self::Facebook => 'Facebook',
            self::Threads => 'Threads',
            self::LinkedIn => 'LinkedIn',
            self::Spotify => 'Spotify',
            self::ApplePodcasts => 'Apple Podcasts',
        };
    }

    public function getLabel(): string
    {
        return $this->label();
    }

    /**
     * Badge colour in the admin panel.
     */
    public function getColor(): string
    {
        return match ($this) {
            self::YouTube => 'danger',
            self::Instagram => 'warning',
            self::TikTok, self::Facebook, self::LinkedIn => 'info',
            self::X, self::Threads => 'gray',
            self::Spotify => 'success',
            self::ApplePodcasts => 'primary',
        };
    }

    /**
     * What the platform calls its audience ("Subscribers" / "Followers").
     */
    public function unit(): string
    {
        return $this === self::YouTube ? 'Subscribers' : 'Followers';
    }

    /**
     * Whether the platform reports a follower count. Facebook, LinkedIn, Spotify and Apple Podcasts
     * drivers store 0, so they stay out of follower rankings and engagement rates.
     */
    public function hasFollowerCount(): bool
    {
        return in_array($this, [self::YouTube, self::Instagram, self::TikTok, self::X, self::Threads], true);
    }

    /**
     * Whether a bare username can be tried on this platform when looking a creator up.
     * Podcasts have no usernames, and LinkedIn and Facebook guesses each cost an Apify run.
     */
    public function guessesHandle(): bool
    {
        return in_array($this, [self::YouTube, self::Instagram, self::TikTok, self::X, self::Threads], true);
    }

    /**
     * Fallback profile link when a driver gave none. Podcast links need the show id, so drivers always store them.
     */
    public function profileUrl(string $handle): string
    {
        $handle = ltrim($handle, '@');

        return match ($this) {
            self::YouTube => "https://www.youtube.com/@{$handle}",
            self::Instagram => "https://www.instagram.com/{$handle}",
            self::TikTok => "https://www.tiktok.com/@{$handle}",
            self::X => "https://x.com/{$handle}",
            self::Facebook => "https://www.facebook.com/{$handle}",
            self::Threads => "https://www.threads.com/@{$handle}",
            self::LinkedIn => str_contains($handle, '/') ? "https://www.linkedin.com/{$handle}" : "https://www.linkedin.com/in/{$handle}",
            self::Spotify => 'https://open.spotify.com/search/'.rawurlencode($handle),
            self::ApplePodcasts => 'https://podcasts.apple.com/search?term='.rawurlencode($handle),
        };
    }

    /**
     * Hosts that belong to this platform, used to detect a platform from a pasted link.
     */
    public function hosts(): array
    {
        return match ($this) {
            self::YouTube => ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtu.be'],
            self::Instagram => ['instagram.com', 'www.instagram.com'],
            self::TikTok => ['tiktok.com', 'www.tiktok.com', 'vm.tiktok.com'],
            self::X => ['x.com', 'www.x.com', 'twitter.com', 'www.twitter.com', 'mobile.twitter.com'],
            self::Facebook => ['facebook.com', 'www.facebook.com', 'm.facebook.com', 'web.facebook.com', 'fb.com'],
            self::Threads => ['threads.com', 'www.threads.com', 'threads.net', 'www.threads.net'],
            self::LinkedIn => ['linkedin.com', 'www.linkedin.com'],
            self::Spotify => ['open.spotify.com'],
            self::ApplePodcasts => ['podcasts.apple.com'],
        };
    }

    /**
     * SQL that sorts a platform column in case order (YouTube first).
     */
    public static function orderSql(string $column = 'platform'): string
    {
        $cases = collect(self::cases())->map(fn (self $p, int $i) => "when '{$p->value}' then {$i}")->join(' ');

        return "case {$column} {$cases} else ".count(self::cases()).' end';
    }

    public static function fromUrl(string $url): ?self
    {
        $host = strtolower(parse_url(str_contains($url, '://') ? $url : "https://{$url}", PHP_URL_HOST) ?? '');

        foreach (self::cases() as $platform) {
            if (in_array($host, $platform->hosts(), true)) {
                return $platform;
            }
        }

        return null;
    }
}
