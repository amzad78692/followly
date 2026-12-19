<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\DevicePlatform;
use App\Http\Controllers\Controller;
use App\Models\DeviceToken;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * Push tokens of the phone app. A token belongs to the access token that registered it, so
 * signing out (or ending the session in Settings) stops pushes to that phone.
 */
#[Group('Account', weight: 2)]
class DeviceController extends Controller
{
    /** Phone platforms: watches register through /api/watch. */
    public const PLATFORMS = [DevicePlatform::Android, DevicePlatform::AndroidHms, DevicePlatform::Ios];

    /**
     * Register this phone for push, or move an existing token to the signed-in user.
     */
    public function store(Request $request): Response
    {
        $validated = $request->validate([
            'platform' => ['required', Rule::enum(DevicePlatform::class)->only(DeviceController::PLATFORMS)],
            'token' => ['required', 'string', 'max:512'],
            'timezone' => ['nullable', 'timezone:all'],
        ]);

        DeviceToken::updateOrCreate(['token' => $validated['token']], [
            'user_id' => $request->user()->id,
            'personal_access_token_id' => $request->user()->currentAccessToken()->id,
            'platform' => $validated['platform'],
            'app' => DeviceToken::APP_MOBILE,
            'timezone' => $validated['timezone'] ?? null,
            'last_seen_at' => now(),
        ]);

        return response()->noContent();
    }

    public function destroy(Request $request): Response
    {
        $validated = $request->validate(['token' => ['required', 'string', 'max:512']]);

        $request->user()->deviceTokens()->where('token', $validated['token'])->delete();

        return response()->noContent();
    }
}
