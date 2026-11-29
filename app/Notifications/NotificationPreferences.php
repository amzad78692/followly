<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Smart Notifications preferences, kept in users.user_preferences['notifications']:
 * types.{type}.{channel} => bool (missing = on) and quiet_hours => {start, end} ("22:00", "07:00",
 * in quiet_hours.timezone). The global switches (notify_in_app, email_digest, notify_push) still win.
 */
class NotificationPreferences
{
    public const TYPES = [
        'post' => 'New posts from creators you follow',
        'creator' => 'Radar: creators',
        'keyword' => 'Radar: keywords',
        'topic' => 'Radar: topics',
        'breaking' => 'Breaking',
    ];

    public const CHANNELS = ['in_app' => 'In-app', 'email' => 'Email digest', 'push' => 'Push'];

    public static function wants(User $user, string $type, string $channel): bool
    {
        $global = match ($channel) {
            'in_app' => $user->notify_in_app,
            'email' => $user->email_digest !== null,
            'push' => $user->notify_push,
        };

        return $global && (bool) ($user->user_preferences['notifications']['types'][$type][$channel] ?? true);
    }

    /** Any channel on for this type: otherwise the notification is not stored at all. */
    public static function wantsAny(User $user, string $type): bool
    {
        return collect(array_keys(self::CHANNELS))->contains(fn ($channel) => self::wants($user, $type, $channel));
    }

    public static function inQuietHours(User $user, ?Carbon $at = null): bool
    {
        $quiet = $user->user_preferences['notifications']['quiet_hours'] ?? null;

        if (empty($quiet['start']) || empty($quiet['end']) || $quiet['start'] === $quiet['end']) {
            return false;
        }

        $now = ($at ?? now())->copy()->setTimezone($quiet['timezone'] ?? config('app.timezone'))->format('H:i');

        // A range like 22:00 to 07:00 wraps past midnight.
        return $quiet['start'] < $quiet['end']
            ? $now >= $quiet['start'] && $now < $quiet['end']
            : $now >= $quiet['start'] || $now < $quiet['end'];
    }

    /**
     * Take one of the user's push slots for this hour. False during quiet hours or once
     * notifications.push.max_per_hour pushes went out: the caller holds the push for the digest.
     */
    public static function takePushSlot(User $user): bool
    {
        if (self::inQuietHours($user)) {
            return false;
        }

        $key = "smart-push:{$user->id}";

        if (RateLimiter::tooManyAttempts($key, config('notifications.push.max_per_hour'))) {
            return false;
        }

        RateLimiter::hit($key, 3600);

        return true;
    }

    /** Preference type of a stored notification: "post" for new posts, else the alert's kind. */
    public static function typeOf(string $notificationType, array $data): string
    {
        return $notificationType === 'new-post' ? 'post' : ($data['kind'] ?? 'keyword');
    }
}
