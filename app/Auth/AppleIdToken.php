<?php

namespace App\Auth;

use Laravel\Socialite\Socialite;
use SocialiteProviders\Apple\Provider as AppleProvider;
use Throwable;

/**
 * Verifies the identity token the iPhone app gets from Sign in with Apple: signed by Apple,
 * meant for our app's bundle ID (services.apple.audiences) and carrying the nonce the app sent.
 */
class AppleIdToken
{
    /**
     * @param  string  $rawNonce  the nonce the app generated; Apple received its SHA-256
     * @param  string|null  $name  Apple gives the name to the app on the first sign-in only
     *
     * @throws SocialSignInException
     */
    public function verify(string $token, string $rawNonce, ?string $name = null): SocialIdentity
    {
        try {
            /** @var AppleProvider $driver */
            $driver = Socialite::driver('apple');
            $user = $driver->userByIdentityToken($token, hash('sha256', $rawNonce));
        } catch (Throwable) {
            throw new SocialSignInException(__('We could not sign you in with Apple. Please try again.'));
        }

        return new SocialIdentity(
            provider: 'apple',
            id: (string) $user->getId(),
            email: $user->getEmail(),
            emailVerified: filter_var($user->getRaw()['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN),
            name: $name,
        );
    }
}
