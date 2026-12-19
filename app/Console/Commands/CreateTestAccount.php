<?php

namespace App\Console\Commands;

use App\Models\Influencer;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * A ready-to-use account for the app team or the App Store / Google Play reviewers: verified,
 * with a password, following the most tracked creators so My Feed has posts on first sign-in.
 */
class CreateTestAccount extends Command
{
    protected $signature = 'mobile:test-account
        {email : Email to sign in with}
        {--name=Followly Reviewer : Display name}
        {--follow=10 : How many of the most tracked creators to follow}';

    protected $description = 'Create (or reset) a verified test account for the phone app, following popular creators';

    public function handle(): int
    {
        $email = Str::lower($this->argument('email'));

        if (Validator::make(['email' => $email], ['email' => ['required', 'email']])->fails()) {
            $this->error('That is not an email address.');

            return self::FAILURE;
        }

        $password = Str::password(16, symbols: false);

        $user = User::firstOrNew(['email' => $email]);
        $existed = $user->exists;
        $user->fill(['name' => $this->option('name'), 'password' => $password]);
        $user->email_verified_at ??= now();
        $user->save();

        Influencer::mostTracked()->limit(max(0, (int) $this->option('follow')))->get()
            ->each(fn (Influencer $influencer) => $user->follow($influencer));

        $this->info(($existed ? 'Reset' : 'Created')." {$email} (following {$user->follows()->count()} creators).");
        $this->line("Password: {$password}");
        $this->warn('Shown once. Give it to the reviewer through App Store Connect / Play Console, not by email.');

        return self::SUCCESS;
    }
}
