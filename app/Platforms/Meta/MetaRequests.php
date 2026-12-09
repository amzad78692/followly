<?php

namespace App\Platforms\Meta;

use App\Platforms\Driver;
use App\Platforms\Exceptions\PlatformException;
use App\Platforms\Exceptions\RateLimitedException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;

/**
 * Meta's Graph API (Instagram Business Discovery) answers "not found" and "not a business account" with HTTP 400,
 * so errors are read from the body: a bad token or a rate limit throws, anything else about the
 * account means it cannot be read and returns null.
 *
 * @mixin Driver
 */
trait MetaRequests
{
    /** Graph error codes: 190 bad or expired token, 4/17/32/613 rate limits, 10/200-299 missing permission. */
    protected const TOKEN_ERRORS = [190, 102];

    protected const RATE_LIMIT_ERRORS = [4, 17, 32, 613];

    /**
     * @throws PlatformException
     */
    protected function meta(string $url, array $query, string $token): ?array
    {
        $this->throttle();

        try {
            /** @var PendingRequest $http */
            $http = $this->http();
            $response = $http->get($url, [...$query, 'access_token' => $token]);
        } catch (ConnectionException $e) {
            throw new PlatformException($this->platform(), 'API is unreachable: '.$e->getMessage(), previous: $e);
        }

        if ($response->successful()) {
            return $response->json() ?? [];
        }

        $code = (int) $response->json('error.code');

        if (in_array($code, self::TOKEN_ERRORS, true)) {
            throw new PlatformException($this->platform(), 'the access token is invalid or expired: '.$response->json('error.message'), 401);
        }

        // Missing permission or access tier (e.g. a permission still waiting on App Review): the account may exist, so not "not found".
        if ($code === 10 || ($code >= 200 && $code <= 299)) {
            throw new PlatformException($this->platform(), 'the app does not have access to this yet (Meta App Review may be needed): '.$response->json('error.message'), 403);
        }

        if (in_array($code, self::RATE_LIMIT_ERRORS, true) || $response->status() === 429) {
            throw new RateLimitedException($this->platform(), 3600, 'Meta rate limit reached');
        }

        if ($response->status() === 400 || $response->notFound()) {
            return null;
        }

        throw PlatformException::fromResponse($this->platform(), $response);
    }
}
