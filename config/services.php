<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],
    'youtube' => [
        'key' => env('YOUTUBE_API_KEY'),
        // Free daily quota; units used are counted per Pacific day (when Google resets it).
        'daily_quota' => (int) env('YOUTUBE_DAILY_QUOTA', 10000),
    ],

    'apify' => [
        'token' => env('APIFY_TOKEN'),
        // Seconds to wait for a run in one request (Apify allows up to 60) and in total.
        'wait_seconds' => (int) env('APIFY_WAIT_SECONDS', 60),
        'timeout_seconds' => (int) env('APIFY_TIMEOUT_SECONDS', 300),
        // Monthly spend in USD; when reached, Apify runs stop until next month and admins get an email. 0 for no limit.
        'monthly_budget_usd' => (float) env('APIFY_MONTHLY_BUDGET_USD', 0),
        // One actor per platform; each returns the profile and its recent posts.
        'actors' => [
            'tiktok' => env('APIFY_TIKTOK_ACTOR', 'clockworks/tiktok-scraper'),
            'x' => env('APIFY_X_ACTOR', 'apidojo/tweet-scraper'),
            'linkedin' => env('APIFY_LINKEDIN_ACTOR', 'harvestapi/linkedin-profile-posts'),
            'facebook' => env('APIFY_FACEBOOK_ACTOR', 'apify/facebook-posts-scraper'),
            'threads' => env('APIFY_THREADS_ACTOR', 'automation-lab/threads-scraper'),
            'spotify' => env('APIFY_SPOTIFY_ACTOR', 'foxlabs/spotify-podcast-scraper'),
        ],
    ],

    // Meta Graph API. Instagram uses Business Discovery through Followly's own Instagram Business
    // account; Instagram needs both values. A System User token does not expire.
    'meta' => [
        'graph_version' => env('META_GRAPH_VERSION', 'v27.0'),
        'token' => env('META_ACCESS_TOKEN'),
        'instagram_user_id' => env('META_INSTAGRAM_USER_ID'),
    ],

    // OpenAI (App\AI\OpenAI). No key, a reached budget or the admin pause switch turns AI off; the app works without it.
    'openai' => [
        'key' => env('OPENAI_API_KEY'),
        'url' => env('OPENAI_URL', 'https://api.openai.com/v1'),
        'timeout_seconds' => (int) env('OPENAI_TIMEOUT_SECONDS', 60),
        // Small model for tagging posts, larger one for briefings.
        'models' => [
            'small' => env('OPENAI_SMALL_MODEL', 'gpt-6.1-terra'),
            'large' => env('OPENAI_LARGE_MODEL', 'gpt-6.2-sol'),
        ],
        // USD per million tokens [input, output], for the spend log. Unknown models count as free.
        'prices' => [
            env('OPENAI_SMALL_MODEL', 'gpt-6.1-terra') => [(float) env('OPENAI_SMALL_INPUT_PRICE', 1.00), (float) env('OPENAI_SMALL_OUTPUT_PRICE', 5.00)],
            env('OPENAI_LARGE_MODEL', 'gpt-6.2-sol') => [(float) env('OPENAI_LARGE_INPUT_PRICE', 2.00), (float) env('OPENAI_LARGE_OUTPUT_PRICE', 10.00)],
        ],
        // Monthly spend in USD; when reached, AI calls stop until next month and admins get an email. 0 for no limit.
        'monthly_budget_usd' => (float) env('OPENAI_MONTHLY_BUDGET_USD', 0),
    ],

    // Push to watches and phones. A provider left empty is skipped.
    'push' => [
        'fcm_credentials' => env('FCM_CREDENTIALS_PATH'), // Firebase service account JSON file

        'apns' => [
            'key_path' => env('APNS_KEY_PATH'), // .p8 file
            'key_id' => env('APNS_KEY_ID'),
            'team_id' => env('APNS_TEAM_ID'),
            'sandbox' => (bool) env('APNS_SANDBOX', false),
            'watch_topic' => env('APNS_WATCH_TOPIC', 'com.followly.watch'),
            'phone_topic' => env('APNS_PHONE_TOPIC', 'com.followly.companion'),
            'app_topic' => env('APNS_APP_TOPIC', 'com.followly.app'), // the Followly phone app
        ],

        'hms' => [
            'app_id' => env('HMS_PUSH_APP_ID'),
            'secret' => env('HMS_PUSH_APP_SECRET'),
        ],
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => '/auth/google/callback',
        // The phone app's Android and iOS OAuth client IDs (comma separated). Its ID tokens are
        // accepted when issued to one of these or to the web client above.
        'mobile_client_ids' => array_filter(array_map('trim', explode(',', (string) env('GOOGLE_MOBILE_CLIENT_IDS')))),
    ],

    // Client secret is generated from the .p8 key on each request, so it never expires.
    'apple' => [
        'client_id' => env('APPLE_CLIENT_ID'), // Services ID
        'client_secret' => env('APPLE_CLIENT_SECRET'),
        'key_id' => env('APPLE_KEY_ID'),
        'team_id' => env('APPLE_TEAM_ID'),
        'private_key' => env('APPLE_PRIVATE_KEY'), // absolute path to AuthKey_XXXX.p8
        'redirect' => '/auth/apple/callback',
        // Bundle IDs whose Sign in with Apple identity tokens are accepted (the phone app).
        'audiences' => array_filter(array_map('trim', explode(',', (string) env('APPLE_BUNDLE_IDS', 'com.followly.app')))),
    ],

    // Admin dashboard traffic numbers. The tracking tag's measurement ID lives in Admin > Settings > General.
    'google_analytics' => [
        'property_id' => env('GA4_PROPERTY_ID'), // numeric, e.g. 123456789
        'credentials' => env('GA4_CREDENTIALS_PATH'), // absolute path to the service account JSON key
    ],

    'myfatoorah' => [
        'test_key' => 'SK_KWT_vVZlnnAqu8jRByOWaRPNId4ShzEDNt256dvnjebuyzo52dXjAfRx2ixW5umjWSUx',
        'callback_url' => env('MF_CALLBACK'),
        'live_key' => env('MF_API_KEY'),
        'is_test' => env('MF_IS_TEST', true),
    ],
];
