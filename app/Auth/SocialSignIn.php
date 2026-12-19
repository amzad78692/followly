<?php

namespace App\Auth;

use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Str;

/**
 * Finds or creates the user for a verified Google or Apple identity. Used by the website's
 * callback and by the phone app's API, so both follow the same rules:
 *
 * - a known provider id signs in that user;
 * - otherwise an account with the same email is linked, but only when the provider has
 *   verified the email (anyone could otherwise take over an account);
 * - otherwise a new account is created, which needs an email.
 */
class SocialSignIn
{
    /**
     * @return array{0: User, 1: bool} the user, and whether the account was just created
     *
     * @throws SocialSignInException
     */
    public function resolve(SocialIdentity $identity): array
    {
        $column = "{$identity->provider}_id";
        $email = Str::lower((string) $identity->email);
        $isNew = false;

        $user = User::where($column, $identity->id)->first();

        if (! $user && $email !== '') {
            $user = User::where('email', $email)->first();

            if ($user && ! $identity->emailVerified) {
                throw new SocialSignInException(__('Sign in with your password, then try again.'));
            }

            $user?->forceFill([$column => $identity->id]);
        }

        if (! $user) {
            if ($email === '') {
                throw new SocialSignInException(__('Your account did not share an email address, so we could not sign you in.'));
            }

            // Apple sends the name on the first sign-in only, and it is user input.
            $name = Str::limit(trim(strip_tags((string) $identity->name)), 255, '') ?: Str::before($email, '@');

            $user = User::create(['name' => $name, 'email' => $email]);
            $user->forceFill([$column => $identity->id]);
            $isNew = true;
        }

        if ($identity->emailVerified && ! $user->email_verified_at) {
            $user->forceFill(['email_verified_at' => now()]);
        }

        $user->save();

        if ($isNew) {
            event(new Registered($user));
        }

        return [$user, $isNew];
    }
}
