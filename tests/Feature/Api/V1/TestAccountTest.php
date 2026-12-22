<?php

use App\Models\Influencer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

it('creates a verified test account that can sign in to the app and follows popular creators', function () {
    Influencer::factory()->count(3)->create();

    $this->artisan('mobile:test-account', ['email' => 'Review@Example.com', '--follow' => 2])
        ->expectsOutputToContain('Created review@example.com (following 2 creators).')
        ->assertSuccessful();

    $user = User::where('email', 'review@example.com')->sole();
    expect($user->hasVerifiedEmail())->toBeTrue()->and($user->follows()->count())->toBe(2);
});

it('resets the password of an existing account', function () {
    $user = User::factory()->create(['email' => 'review@example.com', 'password' => 'old-password']);

    $this->artisan('mobile:test-account', ['email' => 'review@example.com', '--follow' => 0])
        ->expectsOutputToContain('Reset review@example.com')
        ->assertSuccessful();

    expect(Hash::check('old-password', $user->fresh()->password))->toBeFalse();
});

it('refuses something that is not an email', function () {
    $this->artisan('mobile:test-account', ['email' => 'nope'])->assertFailed();
});
