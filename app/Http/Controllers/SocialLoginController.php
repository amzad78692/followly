<?php

namespace App\Http\Controllers;

use App\Auth\SocialIdentity;
use App\Auth\SocialSignIn;
use App\Auth\SocialSignInException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Socialite;
use Throwable;

class SocialLoginController extends Controller
{
    public function redirect(string $provider): RedirectResponse
    {
        return $this->driver($provider)->redirect();
    }

    public function callback(string $provider, SocialSignIn $signIn): RedirectResponse
    {
        try {
            $social = $this->driver($provider)->user();
        } catch (Throwable $e) {
            // Cancelled login, expired state or a provider error.
            Log::info("{$provider} login failed: {$e->getMessage()}");

            return $this->fail('We could not sign you in. Please try again.');
        }

        try {
            [$user] = $signIn->resolve(new SocialIdentity(
                provider: $provider,
                id: (string) $social->getId(),
                email: $social->getEmail(),
                emailVerified: filter_var($social->getRaw()['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN),
                name: $social->getName(),
            ));
        } catch (SocialSignInException $e) {
            return $this->fail($e->getMessage());
        }

        Auth::login($user, remember: true);
        session()->regenerate();

        return redirect()->intended(route('dashboard', absolute: false));
    }

    private function driver(string $provider): Provider
    {
        $driver = Socialite::driver($provider);

        // Apple posts the callback cross-site, so the session cookie is not sent; the provider carries the nonce in its own cookie instead.
        return $provider === 'apple' ? $driver->stateless()->cookieNonce() : $driver;
    }

    private function fail(string $message): RedirectResponse
    {
        return redirect()->route('login')->withErrors(['social' => $message]);
    }
}
