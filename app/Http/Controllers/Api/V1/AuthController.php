<?php

namespace App\Http\Controllers\Api\V1;

use App\Auth\AppleIdToken;
use App\Auth\GoogleIdToken;
use App\Auth\SocialIdentity;
use App\Auth\SocialSignIn;
use App\Auth\SocialSignInException;
use App\Http\Api\ApiError;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\AppleSignInRequest;
use App\Http\Requests\Api\V1\GoogleSignInRequest;
use App\Http\Requests\Api\V1\LoginRequest;
use App\Http\Requests\Api\V1\RegisterRequest;
use App\Http\Resources\V1\UserResource;
use App\Models\User;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Signing in to the phone app. Every way in answers with the same shape:
 *
 *     {"data": {"token": "…", "token_type": "Bearer", "new_user": false, "user": {…}}}
 *
 * The token carries the `mobile` ability and is named after the device, so the user can see
 * and sign out their devices.
 */
#[Group('Sign-in', 'Email, Google and Apple sign-in. Returns a bearer token with the `mobile` ability.', weight: 1)]
class AuthController extends Controller
{
    public function register(RegisterRequest $request): JsonResponse
    {
        $user = User::create(Arr::only($request->validated(), ['name', 'email', 'password']));

        event(new Registered($user));

        return $this->signedIn($user, $request->validated('device_name'), isNew: true);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $user = User::where('email', Str::lower($request->validated('email')))->first();

        // Social-only accounts have no password, and Hash::check() refuses an empty hash.
        if (! $user || ! $user->password || ! Hash::check($request->validated('password'), $user->password)) {
            throw ValidationException::withMessages(['email' => __('auth.failed')]);
        }

        return $this->signedIn($user, $request->validated('device_name'));
    }

    public function google(GoogleSignInRequest $request, GoogleIdToken $google, SocialSignIn $signIn): JsonResponse
    {
        return $this->social(fn () => $google->verify($request->validated('id_token')), $signIn, $request->validated('device_name'));
    }

    public function apple(AppleSignInRequest $request, AppleIdToken $apple, SocialSignIn $signIn): JsonResponse
    {
        return $this->social(
            fn () => $apple->verify($request->validated('identity_token'), $request->validated('nonce'), $request->fullName()),
            $signIn,
            $request->validated('device_name'),
        );
    }

    /**
     * Sends the reset email; the link opens the website's reset page. The answer is the same
     * whether or not the account exists, so accounts can't be probed.
     */
    public function forgotPassword(Request $request): array
    {
        $validated = $request->validate(['email' => ['required', 'string', 'email']]);

        Password::sendResetLink(['email' => Str::lower($validated['email'])]);

        return ['message' => __('A reset link will be sent if the account exists.')];
    }

    public function resendVerification(Request $request): array
    {
        if ($request->user()->hasVerifiedEmail()) {
            return ['message' => __('Your email address is already verified.')];
        }

        $request->user()->sendEmailVerificationNotification();

        return ['message' => __('A new verification link has been sent to your email address.')];
    }

    /**
     * Sign this device out. Its push registration goes with the token (database cascade).
     */
    public function logout(Request $request): Response
    {
        $request->user()->currentAccessToken()->delete();

        return response()->noContent();
    }

    /**
     * @param  callable(): SocialIdentity  $verify
     */
    protected function social(callable $verify, SocialSignIn $signIn, string $deviceName): JsonResponse
    {
        try {
            [$user, $isNew] = $signIn->resolve($verify());
        } catch (SocialSignInException $e) {
            return ApiError::response(422, $e->getMessage(), ['social' => [$e->getMessage()]]);
        }

        return $this->signedIn($user, $deviceName, $isNew);
    }

    protected function signedIn(User $user, string $deviceName, bool $isNew = false): JsonResponse
    {
        if ($user->isSuspended()) {
            return ApiError::response(403, __('This account has been suspended.'));
        }

        return new JsonResponse(['data' => [
            'token' => $user->createToken($deviceName, ['mobile'])->plainTextToken,
            'token_type' => 'Bearer',
            'new_user' => $isNew,
            'user' => (new UserResource($user))->resolve(request()),
        ]], $isNew ? 201 : 200);
    }
}
