<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Request;

/**
 * What the app needs before sign-in: whether this version must update, which features are on,
 * and where the store, support and legal pages are.
 */
#[Group('App', 'Settings the app reads before anyone signs in: versions, store links and features.', weight: 0)]
class AppConfigController extends Controller
{
    public function __invoke(Request $request): array
    {
        $validated = $request->validate([
            'platform' => ['nullable', 'in:android,ios'],
            'version' => ['nullable', 'string', 'regex:/^\d+\.\d+\.\d+$/'],
        ]);

        $platform = $validated['platform'] ?? null;
        $version = $validated['version'] ?? null;

        return ['data' => [
            'versions' => config('mobile.versions'),
            // Only when the app says which platform and version it is.
            'update' => $platform && $version ? [
                'required' => version_compare($version, config("mobile.versions.$platform.minimum"), '<'),
                'available' => version_compare($version, config("mobile.versions.$platform.latest"), '<'),
                'store_url' => config("mobile.store_urls.$platform"),
            ] : null,
            'store_urls' => config('mobile.store_urls'),
            'features' => config('mobile.features'),
            'locales' => config('app.supported_locales'),
            'per_page' => config('mobile.per_page'),
            'links' => [
                'website' => url('/'),
                'privacy' => route('privacy'),
                'terms' => route('terms'),
                'data_deletion' => route('data-deletion'),
                'contact' => route('contact'),
                'forgot_password' => route('password.request'),
            ],
        ]];
    }
}
