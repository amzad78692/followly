<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\DigestFrequency;
use App\Enums\Platform;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\UserResource;
use App\Models\User;
use Closure;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * The signed-in user: profile, notification settings, password and deleting the account. The
 * same rules as pages/settings on the website.
 */
#[Group('Account', 'The signed-in user: profile, settings, password, account deletion, sessions and push tokens.', weight: 2)]
class MeController extends Controller
{
    public function show(Request $request): UserResource
    {
        $user = $request->user();

        return (new UserResource($user))->additional(['meta' => [
            'counts' => $this->counts($user),
            'settings' => $this->settingsOf($user),
        ]]);
    }

    public function settings(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->settingsOf($request->user())]);
    }

    /**
     * Change any of the settings. email_digest is daily, weekly, or null (or "off") for none;
     * muted_platforms lists the platforms the user gets no new post notifications for.
     */
    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'notify_in_app' => ['sometimes', 'boolean'],
            'notify_push' => ['sometimes', 'boolean'],
            'push_daily_summary' => ['sometimes', 'boolean'],
            'alerts_enabled' => ['sometimes', 'boolean'],
            'email_digest' => ['sometimes', 'nullable', Rule::in(['off', ...array_column(DigestFrequency::cases(), 'value')])],
            'muted_platforms' => ['sometimes', 'nullable', 'array'],
            'muted_platforms.*' => [Rule::enum(Platform::class), 'distinct'],
        ]);

        $user = $request->user();

        if (array_key_exists('email_digest', $validated)) {
            $validated['email_digest'] = DigestFrequency::tryFrom((string) $validated['email_digest']);
        }

        if (array_key_exists('muted_platforms', $validated)) {
            $validated['muted_platforms'] = empty($validated['muted_platforms']) ? null : array_values($validated['muted_platforms']);
        }

        $user->update($validated);

        return response()->json(['data' => $this->settingsOf($user->refresh())]);
    }

    /**
     * Change any of name, email, username, bio, location and public. A new email must be
     * verified again.
     */
    public function updateProfile(Request $request): UserResource
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'string', 'lowercase', 'email', 'max:255', Rule::unique(User::class)->ignore($request->user()?->id)],
            'username' => ['sometimes', 'string', 'min:3', 'max:30', 'regex:/^[a-z0-9_]+$/', Rule::unique(User::class)->ignore($request->user()?->id)],
            'bio' => ['sometimes', 'nullable', 'string', 'max:300'],
            'location' => ['sometimes', 'nullable', 'string', 'max:100'],
            'public' => ['sometimes', 'boolean'],
        ], ['username.regex' => 'Use lowercase letters, numbers and underscores only.']);

        if (array_key_exists('public', $validated)) {
            $validated['is_public'] = $validated['public'];
            unset($validated['public']);
        }

        foreach (['bio', 'location'] as $field) {
            if (array_key_exists($field, $validated)) {
                $validated[$field] = $validated[$field] ?: null;
            }
        }

        $user->fill($validated);

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        $user->save();

        return new UserResource($user);
    }

    /** Upload the profile picture (multipart, field `avatar`, up to 2 MB). */
    public function uploadAvatar(Request $request): UserResource
    {
        return $this->upload($request, 'avatar', 'users', 2048);
    }

    public function deleteAvatar(Request $request): UserResource
    {
        $request->user()->load('media')->clearMediaCollection('users');

        return new UserResource($request->user()->refresh());
    }

    /** Upload the profile banner (multipart, field `banner`, up to 4 MB). */
    public function uploadBanner(Request $request): UserResource
    {
        return $this->upload($request, 'banner', 'banners', 4096);
    }

    public function deleteBanner(Request $request): UserResource
    {
        $request->user()->load('media')->clearMediaCollection('banners');

        return new UserResource($request->user()->refresh());
    }

    /**
     * Change the password. Accounts made with Google or Apple have none yet, so they set one
     * without current_password. Other sessions stay signed in, as on the website.
     */
    public function updatePassword(Request $request): Response
    {
        $validated = $request->validate([
            'current_password' => [Rule::requiredIf(fn () => $request->user()->password !== null), 'nullable', 'string', 'current_password:sanctum'],
            'password' => ['required', 'string', 'confirmed', Password::defaults()],
        ]);

        $request->user()->update(['password' => $validated['password']]);

        return response()->noContent();
    }

    /**
     * Delete the account and everything in it, as the website does. Confirmed with the password,
     * or by typing the account's email when it has no password (Google or Apple sign-in).
     */
    public function destroy(Request $request): Response
    {
        $user = $request->user();

        $request->validate(['confirmation' => ['required', 'string', function (string $attribute, string $value, Closure $fail) use ($user) {
            if ($user->password && ! Hash::check($value, $user->password)) {
                $fail('The password is incorrect.');
            } elseif (! $user->password && Str::lower(trim($value)) !== Str::lower($user->email)) {
                $fail('Type your email address to confirm.');
            }
        }]]);

        $user->deleteAccount();

        return response()->noContent();
    }

    protected function upload(Request $request, string $field, string $collection, int $maxKb): UserResource
    {
        $request->validate([$field => ['required', 'image', "max:{$maxKb}"]]);

        $file = $request->file($field);
        $request->user()->addMedia($file->getRealPath())
            ->usingFileName($file->hashName())
            ->toMediaCollection($collection);

        return new UserResource($request->user()->refresh());
    }

    /**
     * @return array<string, mixed>
     */
    protected function settingsOf(User $user): array
    {
        return [
            'notify_in_app' => (bool) $user->notify_in_app,
            'notify_push' => (bool) $user->notify_push,
            'push_daily_summary' => (bool) $user->push_daily_summary,
            'email_digest' => $user->email_digest?->value,
            'alerts_enabled' => (bool) $user->alerts_enabled,
            'muted_platforms' => $user->muted_platforms?->map->value->values()->all() ?? [],
        ];
    }

    protected function counts(User $user): array
    {
        return [
            // Creators can be soft deleted; their follows stay until the hourly clean-up.
            'following' => $user->follows()->whereHas('influencer')->count(),
            'collections' => $user->collections()->count(),
            'saved_posts' => $user->savedPosts()->count(),
            'watchlist' => $user->watchlist()->count(),
            'unread_notifications' => $user->unreadNotifications()->count(),
        ];
    }
}
