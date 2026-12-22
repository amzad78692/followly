<?php

/*
|--------------------------------------------------------------------------
| Notifications
|--------------------------------------------------------------------------
|
| New post notifications (App\Listeners\NotifyFollowersOfNewPosts) and the
| email digest (notifications:digest).
|
*/

return [

    // Posts published longer ago than this don't notify. A creator's first sync stores their
    // recent back catalogue, and nobody wants twenty alerts for last month's videos.
    'max_post_age_hours' => (int) env('NOTIFY_MAX_POST_AGE_HOURS', 48),

    'digest' => [
        // When the digests go out (server time). Weekly digests go out on Mondays.
        'time' => env('DIGEST_TIME', '08:00'),

        // Most notifications listed in one digest email.
        'max_items' => (int) env('DIGEST_MAX_ITEMS', 20),
    ],

    // Smart Notifications: pushes beyond this per user per hour are held for the digest.
    'push' => [
        'max_per_hour' => (int) env('PUSH_MAX_PER_HOUR', 5),
    ],

    // Radar "Breaking": a post at this many times its account's usual engagement, or a topic
    // whose posts grew by this % on the day before.
    'breaking' => [
        'lift' => (float) env('BREAKING_LIFT', 3),
        'topic_change' => (float) env('BREAKING_TOPIC_CHANGE', 200),
    ],

    // Local hour (0-23) when the daily summary is pushed to watches and phones.
    'daily_summary_hour' => (int) env('DAILY_SUMMARY_HOUR', 20),

    // Local hour (0-23) when the AI Daily Briefing is pushed to users who turned it on in the app.
    'briefing_hour' => (int) env('BRIEFING_PUSH_HOUR', 8),

    // Keep read notifications this many days (model:prune). Unread ones are kept.
    'retention_days' => (int) env('NOTIFICATION_RETENTION_DAYS', 90),

];
