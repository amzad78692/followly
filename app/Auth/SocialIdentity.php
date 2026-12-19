<?php

namespace App\Auth;

/**
 * Who Google or Apple says signed in, after their token or callback has been verified.
 */
final readonly class SocialIdentity
{
    public function __construct(
        public string $provider,
        public string $id,
        public ?string $email,
        public bool $emailVerified,
        public ?string $name = null,
    ) {}
}
