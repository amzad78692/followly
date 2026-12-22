<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

/**
 * The files that let Android and iOS open Followly links (creators and shared collections) in
 * the phone app when it is installed. Each answers 404 until the app's signing details are set.
 */
class AppLinksController extends Controller
{
    /** /.well-known/apple-app-site-association */
    public function apple(): JsonResponse
    {
        $teamId = config('mobile.app_links.ios_team_id');
        abort_unless($teamId, 404);

        $components = [
            // The web's Add Creator page has no app twin at this address.
            ['/' => '/influencers/add', 'exclude' => true],
            ...array_map(fn (string $path) => ['/' => $path], config('mobile.app_links.paths')),
        ];

        return response()->json([
            'applinks' => [
                'details' => [[
                    'appIDs' => array_map(fn (string $bundleId) => "{$teamId}.{$bundleId}", config('mobile.app_links.ios_bundle_ids')),
                    'components' => $components,
                ]],
            ],
        ]);
    }

    /** /.well-known/assetlinks.json */
    public function android(): JsonResponse
    {
        $fingerprints = config('mobile.app_links.android_sha256');
        abort_unless($fingerprints, 404);

        return response()->json([[
            'relation' => ['delegate_permission/common.handle_all_urls'],
            'target' => [
                'namespace' => 'android_app',
                'package_name' => config('mobile.app_links.android_package'),
                'sha256_cert_fingerprints' => $fingerprints,
            ],
        ]]);
    }
}
