<?php

use App\Models\DeviceToken;
use App\Models\Influencer;
use App\Models\User;
use App\Watch\PushSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

describe('settings', function () {
    it('reads and changes the notification settings', function () {
        $user = actingAsMobile();

        $this->getJson('/api/v1/me/settings')->assertOk()
            ->assertJsonPath('data.notify_push', true)
            ->assertJsonPath('data.muted_platforms', []);

        $this->patchJson('/api/v1/me/settings', [
            'notify_push' => false,
            'email_digest' => 'weekly',
            'muted_platforms' => ['tiktok', 'x'],
            'alerts_enabled' => false,
        ])->assertOk()
            ->assertJsonPath('data.notify_push', false)
            ->assertJsonPath('data.email_digest', 'weekly')
            ->assertJsonPath('data.muted_platforms', ['tiktok', 'x'])
            ->assertJsonPath('data.alerts_enabled', false)
            ->assertJsonPath('data.notify_in_app', true);

        $this->patchJson('/api/v1/me/settings', ['email_digest' => 'off', 'muted_platforms' => []])->assertOk()
            ->assertJsonPath('data.email_digest', null)->assertJsonPath('data.muted_platforms', []);

        $this->patchJson('/api/v1/me/settings', ['email_digest' => 'hourly', 'muted_platforms' => ['myspace']])
            ->assertUnprocessable()->assertJsonValidationErrors(['email_digest', 'muted_platforms.0']);
    });
});

describe('profile', function () {
    it('changes the profile and asks for a new email to be verified', function () {
        $user = actingAsMobile(User::factory()->create(['email_verified_at' => now()]));

        $this->patchJson('/api/v1/me/profile', ['name' => 'Sara', 'username' => 'sara_k', 'bio' => '', 'public' => true, 'email' => 'new@example.com'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Sara')
            ->assertJsonPath('data.username', 'sara_k')
            ->assertJsonPath('data.bio', null)
            ->assertJsonPath('data.public', true)
            ->assertJsonPath('data.email_verified', false);
    });

    it('refuses a taken or badly formed username', function () {
        User::factory()->create(['username' => 'taken']);
        actingAsMobile();

        $this->patchJson('/api/v1/me/profile', ['username' => 'taken'])->assertUnprocessable()->assertJsonValidationErrors('username');
        $this->patchJson('/api/v1/me/profile', ['username' => 'Bad Name'])->assertUnprocessable()->assertJsonValidationErrors('username');
    });

    it('uploads and removes the avatar and banner', function () {
        Storage::fake('public');
        $user = actingAsMobile();

        $this->post('/api/v1/me/avatar', ['avatar' => UploadedFile::fake()->image('me.jpg')])->assertOk();
        $this->post('/api/v1/me/banner', ['banner' => UploadedFile::fake()->image('wide.jpg', 1200, 400)])->assertOk();
        expect($user->fresh()->getFirstMedia('users'))->not->toBeNull()
            ->and($user->fresh()->getFirstMedia('banners'))->not->toBeNull();

        $this->deleteJson('/api/v1/me/avatar')->assertOk();
        $this->deleteJson('/api/v1/me/banner')->assertOk()->assertJsonPath('data.banner', null);
        expect($user->fresh()->getFirstMedia('users'))->toBeNull();

        $this->post('/api/v1/me/avatar', ['avatar' => UploadedFile::fake()->image('big.jpg')->size(3000)])
            ->assertUnprocessable()->assertJsonValidationErrors('avatar');
    });
});

describe('password', function () {
    it('needs the current password when the account has one', function () {
        $user = actingAsMobile(User::factory()->create(['password' => 'old-password']));

        $this->putJson('/api/v1/me/password', ['current_password' => 'wrong', 'password' => 'new-password-1', 'password_confirmation' => 'new-password-1'])
            ->assertUnprocessable()->assertJsonValidationErrors('current_password');

        $this->putJson('/api/v1/me/password', ['current_password' => 'old-password', 'password' => 'new-password-1', 'password_confirmation' => 'new-password-1'])
            ->assertNoContent();

        expect(Hash::check('new-password-1', $user->fresh()->password))->toBeTrue();
    });

    it('lets a Google or Apple account set its first password', function () {
        $user = actingAsMobile(User::factory()->create(['password' => null]));

        $this->putJson('/api/v1/me/password', ['password' => 'first-password', 'password_confirmation' => 'first-password'])->assertNoContent();

        expect(Hash::check('first-password', $user->fresh()->password))->toBeTrue();
    });
});

describe('devices', function () {
    it('registers a phone for push against the current session and removes it', function () {
        $user = actingAsMobile();

        $this->postJson('/api/v1/me/devices', ['platform' => 'ios', 'token' => 'apns-token', 'timezone' => 'Asia/Kuwait'])->assertNoContent();

        $device = DeviceToken::sole();
        expect($device->user_id)->toBe($user->id)
            ->and($device->app)->toBe(DeviceToken::APP_MOBILE)
            ->and($device->personal_access_token_id)->toBe($user->tokens()->sole()->id);

        $this->getJson('/api/v1/me/sessions')->assertOk();
        $this->deleteJson('/api/v1/me/devices', ['token' => 'apns-token'])->assertNoContent();
        expect(DeviceToken::count())->toBe(0);
    });

    it('takes phone platforms only', function () {
        actingAsMobile();

        $this->postJson('/api/v1/me/devices', ['platform' => 'apple_watch', 'token' => 't'])->assertUnprocessable()->assertJsonValidationErrors('platform');
    });

    it('stops pushing to a phone once its session signs out', function () {
        actingAsMobile();
        $this->postJson('/api/v1/me/devices', ['platform' => 'android', 'token' => 'fcm-token'])->assertNoContent();

        $this->postJson('/api/v1/auth/logout')->assertNoContent();

        expect(DeviceToken::count())->toBe(0);
    });

    it('sends the iOS phone app pushes through FCM and the companion through APNs', function () {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_pkey_export($key, $pem);
        $path = tempnam(sys_get_temp_dir(), 'apns');
        file_put_contents($path, $pem);
        config(['services.push.apns.key_path' => $path, 'services.push.apns.key_id' => 'K', 'services.push.apns.team_id' => 'T']);
        Http::fake(['api.push.apple.com/*' => Http::response()]);
        useFcm();
        fakeFcm();

        actingAsMobile();
        $this->postJson('/api/v1/me/devices', ['platform' => 'ios', 'token' => 'app-token'])->assertNoContent();
        $companion = DeviceToken::sole()->replicate()->fill(['token' => 'companion-token', 'app' => null]);
        $companion->save();

        app(PushSender::class)->send(DeviceToken::firstWhere('token', 'app-token'), 'Title', 'Body');
        app(PushSender::class)->send($companion, 'Title', 'Body');

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'fcm.googleapis.com') && $r['message']['token'] === 'app-token');
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/app-token'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/companion-token') && $r->hasHeader('apns-topic', 'com.followly.companion'));
    });
});

describe('deleting the account', function () {
    it('deletes the account after the password is confirmed', function () {
        $user = actingAsMobile(User::factory()->create(['password' => 'secret-pass']));
        $influencer = Influencer::factory()->create();
        $user->follow($influencer);

        $this->deleteJson('/api/v1/me', ['confirmation' => 'wrong'])->assertUnprocessable()->assertJsonValidationErrors('confirmation');
        $this->deleteJson('/api/v1/me', ['confirmation' => 'secret-pass'])->assertNoContent();

        expect(User::find($user->id))->toBeNull()
            ->and($user->tokens()->count())->toBe(0);
    });

    it('asks an account without a password to type its email', function () {
        $user = actingAsMobile(User::factory()->create(['password' => null, 'email' => 'sara@example.com']));

        $this->deleteJson('/api/v1/me', ['confirmation' => 'other@example.com'])->assertUnprocessable()->assertJsonValidationErrors('confirmation');
        $this->deleteJson('/api/v1/me', ['confirmation' => 'sara@example.com'])->assertNoContent();

        expect(User::find($user->id))->toBeNull();
    });
});
