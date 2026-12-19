<?php

use App\Enums\DevicePlatform;
use App\Models\DeviceToken;
use App\Models\User;
use Firebase\JWT\JWT;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Socialite\Socialite;
use SocialiteProviders\Apple\Provider as AppleProvider;
use SocialiteProviders\Manager\OAuth2\User as SocialUser;

uses(RefreshDatabase::class);

describe('register', function () {
    it('creates the account and returns a working mobile token', function () {
        Event::fake([Registered::class]);

        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Sara Ali',
            'email' => ' Sara@Example.com ',
            'password' => 'a-long-password',
            'terms' => true,
            'device_name' => 'Pixel 9',
        ])->assertCreated()
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonPath('data.new_user', true)
            ->assertJsonPath('data.user.email', 'sara@example.com')
            ->assertJsonPath('data.user.email_verified', false);

        Event::assertDispatched(Registered::class);
        expect(PersonalAccessToken::findToken($response->json('data.token')))
            ->name->toBe('Pixel 9')
            ->abilities->toBe(['mobile']);

        $this->withToken($response->json('data.token'))->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.name', 'Sara Ali');
    });

    it('refuses a taken email', function () {
        User::factory()->create(['email' => 'sara@example.com']);

        $this->postJson('/api/v1/auth/register', ['name' => 'Sara', 'email' => 'SARA@example.com', 'password' => 'a-long-password', 'terms' => true, 'device_name' => 'Pixel'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    });

    it('requires the terms to be accepted', function () {
        $this->postJson('/api/v1/auth/register', ['name' => 'Sara', 'email' => 'sara@example.com', 'password' => 'a-long-password', 'device_name' => 'Pixel'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('terms');
    });
});

describe('login', function () {
    it('signs in with email and password', function () {
        $user = User::factory()->create(['email' => 'sara@example.com', 'password' => 'secret-password']);

        $this->postJson('/api/v1/auth/login', ['email' => 'Sara@Example.com', 'password' => 'secret-password', 'device_name' => 'iPhone'])
            ->assertOk()
            ->assertJsonPath('data.new_user', false)
            ->assertJsonPath('data.user.id', $user->id);
    });

    it('refuses a wrong password', function () {
        User::factory()->create(['email' => 'sara@example.com', 'password' => 'secret-password']);

        $this->postJson('/api/v1/auth/login', ['email' => 'sara@example.com', 'password' => 'wrong', 'device_name' => 'iPhone'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonValidationErrors('email');
    });

    it('refuses a password for an account that only uses Google', function () {
        User::factory()->create(['email' => 'sara@example.com', 'password' => null, 'google_id' => 'g-1']);

        $this->postJson('/api/v1/auth/login', ['email' => 'sara@example.com', 'password' => '', 'device_name' => 'iPhone'])->assertUnprocessable();
        $this->postJson('/api/v1/auth/login', ['email' => 'sara@example.com', 'password' => 'anything', 'device_name' => 'iPhone'])->assertUnprocessable();
    });

    it('slows down repeated attempts', function () {
        config(['mobile.rate_limits.auth' => 3]);

        foreach (range(1, 3) as $i) {
            $this->postJson('/api/v1/auth/login', ['email' => 'sara@example.com', 'password' => 'x', 'device_name' => 'iPhone'])->assertUnprocessable();
        }

        $this->postJson('/api/v1/auth/login', ['email' => 'sara@example.com', 'password' => 'x', 'device_name' => 'iPhone'])
            ->assertTooManyRequests()
            ->assertJsonPath('code', 'too_many_requests');
    });
});

describe('Google', function () {
    beforeEach(function () {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $this->privateKey);
        $rsa = openssl_pkey_get_details($key)['rsa'];
        $b64 = fn (string $bytes) => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');

        Http::fake(['www.googleapis.com/oauth2/v3/certs' => Http::response(['keys' => [
            ['kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => 'test-key', 'n' => $b64($rsa['n']), 'e' => $b64($rsa['e'])],
        ]])]);

        config(['services.google.client_id' => 'web-client', 'services.google.mobile_client_ids' => ['ios-client']]);

        $this->googleToken = fn (array $claims = []) => JWT::encode([
            'iss' => 'https://accounts.google.com',
            'aud' => 'ios-client',
            'sub' => 'g-123',
            'email' => 'sara@example.com',
            'email_verified' => true,
            'name' => 'Sara Ali',
            'iat' => time(),
            'exp' => time() + 3600,
            ...$claims,
        ], $this->privateKey, 'RS256', 'test-key');
    });

    it('creates a verified account for a new Google user', function () {
        $this->postJson('/api/v1/auth/google', ['id_token' => ($this->googleToken)(), 'device_name' => 'iPhone'])
            ->assertCreated()
            ->assertJsonPath('data.new_user', true)
            ->assertJsonPath('data.user.name', 'Sara Ali')
            ->assertJsonPath('data.user.email_verified', true)
            ->assertJsonPath('data.user.has_password', false);

        expect(User::where('google_id', 'g-123')->exists())->toBeTrue();
    });

    it('accepts tokens issued to the web client (Android server client ID)', function () {
        $this->postJson('/api/v1/auth/google', ['id_token' => ($this->googleToken)(['aud' => 'web-client']), 'device_name' => 'Pixel'])->assertCreated();
    });

    it('links an existing account when Google has verified the email', function () {
        $user = User::factory()->create(['email' => 'sara@example.com']);

        $this->postJson('/api/v1/auth/google', ['id_token' => ($this->googleToken)(), 'device_name' => 'iPhone'])
            ->assertOk()
            ->assertJsonPath('data.user.id', $user->id);

        expect($user->fresh()->google_id)->toBe('g-123');
    });

    it('does not link an existing account when the email is unverified', function () {
        $user = User::factory()->create(['email' => 'sara@example.com']);

        $this->postJson('/api/v1/auth/google', ['id_token' => ($this->googleToken)(['email_verified' => false]), 'device_name' => 'iPhone'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonValidationErrors('social');

        expect($user->fresh()->google_id)->toBeNull();
    });

    it('refuses a token for another app', function () {
        $this->postJson('/api/v1/auth/google', ['id_token' => ($this->googleToken)(['aud' => 'someone-else']), 'device_name' => 'iPhone'])
            ->assertUnprocessable()->assertJsonValidationErrors('social');
    });

    it('refuses an expired token', function () {
        $this->postJson('/api/v1/auth/google', ['id_token' => ($this->googleToken)(['exp' => time() - 3600, 'iat' => time() - 7200]), 'device_name' => 'iPhone'])
            ->assertUnprocessable()->assertJsonValidationErrors('social');
    });

    it('refuses a token from another issuer', function () {
        $this->postJson('/api/v1/auth/google', ['id_token' => ($this->googleToken)(['iss' => 'https://evil.example.com']), 'device_name' => 'iPhone'])
            ->assertUnprocessable()->assertJsonValidationErrors('social');
    });

    it('refuses a token signed with another key', function () {
        $other = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($other, $otherPem);
        $forged = JWT::encode(['iss' => 'https://accounts.google.com', 'aud' => 'ios-client', 'sub' => 'g-1', 'exp' => time() + 60], $otherPem, 'RS256', 'test-key');

        $this->postJson('/api/v1/auth/google', ['id_token' => $forged, 'device_name' => 'iPhone'])
            ->assertUnprocessable()->assertJsonValidationErrors('social');
    });

    it('refuses everything when no client ID is set', function () {
        config(['services.google.client_id' => null, 'services.google.mobile_client_ids' => []]);

        $this->postJson('/api/v1/auth/google', ['id_token' => ($this->googleToken)(), 'device_name' => 'iPhone'])
            ->assertUnprocessable()->assertJsonValidationErrors('social');
    });
});

describe('Apple', function () {
    /**
     * Apple's own token check is the provider's; here it is replaced, and the test checks
     * that the hashed nonce is what gets verified.
     */
    function fakeApple(?SocialUser $user, string $expectedNonce): void
    {
        $driver = Mockery::mock(AppleProvider::class);
        $expectation = $driver->shouldReceive('userByIdentityToken')->once()->with('apple-token', hash('sha256', $expectedNonce));
        $user ? $expectation->andReturn($user) : $expectation->andThrow(new Exception('Invalid JWT Signature'));

        Socialite::shouldReceive('driver')->with('apple')->andReturn($driver);
    }

    it('creates an account with the name the app sends on first sign-in', function () {
        fakeApple((new SocialUser)->setRaw(['email_verified' => 'true'])->map(['id' => 'a-1', 'email' => 'x1@privaterelay.appleid.com', 'name' => null]), 'a-random-nonce-1234');

        $this->postJson('/api/v1/auth/apple', [
            'identity_token' => 'apple-token',
            'nonce' => 'a-random-nonce-1234',
            'given_name' => 'Sara',
            'family_name' => 'Ali',
            'device_name' => 'iPhone',
        ])->assertCreated()
            ->assertJsonPath('data.user.name', 'Sara Ali')
            ->assertJsonPath('data.user.email_verified', true);

        expect(User::where('apple_id', 'a-1')->exists())->toBeTrue();
    });

    it('signs in a returning Apple user who sends no name', function () {
        $user = User::factory()->create(['name' => 'Sara Ali']);
        $user->forceFill(['apple_id' => 'a-1'])->save();
        fakeApple((new SocialUser)->setRaw([])->map(['id' => 'a-1', 'email' => null]), 'a-random-nonce-1234');

        $this->postJson('/api/v1/auth/apple', ['identity_token' => 'apple-token', 'nonce' => 'a-random-nonce-1234', 'device_name' => 'iPhone'])
            ->assertOk()
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.user.name', 'Sara Ali');
    });

    it('refuses a token Apple did not sign or with the wrong nonce', function () {
        fakeApple(null, 'a-random-nonce-1234');

        $this->postJson('/api/v1/auth/apple', ['identity_token' => 'apple-token', 'nonce' => 'a-random-nonce-1234', 'device_name' => 'iPhone'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('social');
    });

    it('requires a nonce', function () {
        $this->postJson('/api/v1/auth/apple', ['identity_token' => 'apple-token', 'device_name' => 'iPhone'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('nonce');
    });
});

describe('password reset and email verification', function () {
    it('sends a reset link and answers the same for an unknown email', function () {
        Notification::fake();
        $user = User::factory()->create(['email' => 'sara@example.com']);

        $known = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'Sara@example.com'])->assertOk()->json();
        $unknown = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'nobody@example.com'])->assertOk()->json();

        expect($known)->toBe($unknown);
        Notification::assertSentTo($user, ResetPassword::class);
    });

    it('resends the verification email to an unverified user', function () {
        Notification::fake();
        $user = actingAsMobile(User::factory()->unverified()->create());

        $this->postJson('/api/v1/auth/email/resend')->assertOk();

        Notification::assertSentTo($user, VerifyEmail::class);
    });

    it('does not resend to a verified user', function () {
        Notification::fake();
        actingAsMobile();

        $this->postJson('/api/v1/auth/email/resend')->assertOk();

        Notification::assertNothingSent();
    });
});

describe('logout and sessions', function () {
    it('deletes the token and its push registration', function () {
        $user = User::factory()->create();
        $token = $user->createToken('Pixel', ['mobile']);
        DeviceToken::create(['user_id' => $user->id, 'personal_access_token_id' => $token->accessToken->id, 'platform' => DevicePlatform::Android, 'token' => 'fcm-1']);

        $this->withToken($token->plainTextToken)->postJson('/api/v1/auth/logout')->assertNoContent();

        expect(PersonalAccessToken::count())->toBe(0)
            ->and(DeviceToken::count())->toBe(0);
    });

    it('lists the devices signed in, marking this one', function () {
        $user = User::factory()->create();
        $user->createToken('Galaxy Watch', ['watch']);
        actingAsMobile($user);

        $sessions = $this->getJson('/api/v1/me/sessions')->assertOk()->json('data');

        expect($sessions)->toHaveCount(2)
            ->and(collect($sessions)->firstWhere('current', true))->toMatchArray(['name' => 'Pixel 9', 'app' => 'phone'])
            ->and(collect($sessions)->firstWhere('current', false))->toMatchArray(['name' => 'Galaxy Watch', 'app' => 'watch']);
    });

    it('signs out another device', function () {
        $user = User::factory()->create();
        $watch = $user->createToken('Galaxy Watch', ['watch'])->accessToken;
        actingAsMobile($user);

        $this->deleteJson("/api/v1/me/sessions/{$watch->id}")->assertNoContent();

        expect(PersonalAccessToken::find($watch->id))->toBeNull();
    });

    it('cannot sign out another user\'s device', function () {
        $other = User::factory()->create()->createToken('Theirs', ['mobile'])->accessToken;
        actingAsMobile();

        $this->deleteJson("/api/v1/me/sessions/{$other->id}")->assertNotFound();

        expect(PersonalAccessToken::find($other->id))->not->toBeNull();
    });
});

describe('me', function () {
    it('includes the menu counts and notification settings', function () {
        $user = actingAsMobile();

        $this->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('meta.counts', ['following' => 0, 'collections' => 0, 'saved_posts' => 0, 'watchlist' => 0, 'unread_notifications' => 0])
            ->assertJsonPath('meta.settings.notify_push', true)
            ->assertJsonPath('meta.settings.muted_platforms', []);
    });
});

it('accepts Apple tokens issued to the phone app\'s bundle ID', function () {
    config([
        'services.apple.client_id' => 'com.followly.web',
        'services.apple.client_secret' => 'unused',
        'services.apple.audiences' => ['com.followly.app'],
    ]);

    $driver = Socialite::driver('apple');

    expect((new ReflectionMethod($driver, 'audiences'))->invoke($driver))->toBe(['com.followly.web', 'com.followly.app']);
});
