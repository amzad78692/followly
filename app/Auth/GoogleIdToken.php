<?php

namespace App\Auth;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Verifies the ID token the phone app gets from Google Sign-In: signed by one of Google's
 * current keys, issued by Google, meant for one of our OAuth client IDs, and not expired.
 */
class GoogleIdToken
{
    public const CERTS_URL = 'https://www.googleapis.com/oauth2/v3/certs';

    protected const ISSUERS = ['accounts.google.com', 'https://accounts.google.com'];

    /**
     * @throws SocialSignInException
     */
    public function verify(string $token): SocialIdentity
    {
        $audiences = $this->audiences();

        if ($audiences === []) {
            throw new SocialSignInException(__('Google sign-in is not available right now.'));
        }

        try {
            JWT::$leeway = 30;
            $claims = (array) JWT::decode($token, JWK::parseKeySet($this->keys(), 'RS256'));
        } catch (Throwable) {
            throw new SocialSignInException(__('We could not sign you in with Google. Please try again.'));
        }

        if (! in_array($claims['iss'] ?? null, self::ISSUERS, true)
            || ! in_array($claims['aud'] ?? null, $audiences, true)
            || empty($claims['sub'])) {
            throw new SocialSignInException(__('We could not sign you in with Google. Please try again.'));
        }

        return new SocialIdentity(
            provider: 'google',
            id: (string) $claims['sub'],
            email: $claims['email'] ?? null,
            emailVerified: filter_var($claims['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN),
            name: $claims['name'] ?? null,
        );
    }

    /**
     * The client IDs a token may be issued to: the web client (which the Android app names as its
     * server client) and the Android and iOS clients.
     *
     * @return list<string>
     */
    protected function audiences(): array
    {
        return array_values(array_filter([
            config('services.google.client_id'),
            ...config('services.google.mobile_client_ids', []),
        ]));
    }

    /**
     * Google's public keys. They rotate every few days, so they are kept for an hour.
     */
    protected function keys(): array
    {
        return Cache::remember('google-id-token-keys', now()->addHour(), fn () => Http::timeout(10)->get(self::CERTS_URL)->throw()->json());
    }
}
