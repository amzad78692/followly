<?php

/*
| The Followly phone app (Android and iOS), served by the /api/v1 API.
| The app reads these through GET /api/v1/app/config when it starts.
*/

return [
    /*
    | Version of the /api/v1 contract shown in the API docs. Additions keep v1; a change that
    | breaks old app builds needs /api/v2.
    */
    'api_version' => '1.0.0',

    // Versions are "major.minor.patch". Below the minimum the app must update before it can be used;
    // below the latest it may show a gentle "update available" message.
    'versions' => [
        'android' => [
            'minimum' => env('MOBILE_ANDROID_MIN_VERSION', '1.0.0'),
            'latest' => env('MOBILE_ANDROID_LATEST_VERSION', '1.0.0'),
        ],
        'ios' => [
            'minimum' => env('MOBILE_IOS_MIN_VERSION', '1.0.0'),
            'latest' => env('MOBILE_IOS_LATEST_VERSION', '1.0.0'),
        ],
    ],

    'store_urls' => [
        'android' => env('MOBILE_ANDROID_STORE_URL', 'https://play.google.com/store/apps/details?id=com.followly.app'),
        'ios' => env('MOBILE_IOS_STORE_URL'),
    ],

    // Switches the app checks before showing a feature, so one can be turned off without an app release.
    'features' => [
        'google_sign_in' => (bool) env('MOBILE_GOOGLE_SIGN_IN', true),
        'apple_sign_in' => (bool) env('MOBILE_APPLE_SIGN_IN', true),
        'add_creator' => (bool) env('MOBILE_ADD_CREATOR', true),
        'for_you' => (bool) env('MOBILE_FOR_YOU', true),
        'radar' => (bool) env('MOBILE_RADAR', true),
    ],

    /*
    | App links: web addresses that open in the phone app when it is installed, served at
    | /.well-known/apple-app-site-association and /.well-known/assetlinks.json. The team ID is
    | the Apple developer team's; the fingerprints are the SHA-256 of the Android signing keys
    | (Play's app signing key and the upload key), comma separated.
    */
    'app_links' => [
        'ios_team_id' => env('MOBILE_IOS_TEAM_ID', env('APPLE_TEAM_ID')),
        'ios_bundle_ids' => ['com.followly.app'],
        'android_package' => 'com.followly.app',
        'android_sha256' => array_values(array_filter(array_map('trim', explode(',', (string) env('MOBILE_ANDROID_SHA256', ''))))),
        'paths' => ['/influencers/*', '/c/*', '/f/*', '/u/*'],
    ],

    // List sizes for cursor-paginated endpoints: the app may ask for a page size up to max.
    'per_page' => [
        'default' => 20,
        'max' => 50,
    ],

    // Requests a minute: sign-in attempts per email and IP, and everything else per user.
    'rate_limits' => [
        'auth' => (int) env('MOBILE_AUTH_PER_MINUTE', 10),
        'api' => (int) env('MOBILE_API_PER_MINUTE', 180),
    ],

];
