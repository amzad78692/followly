<?php

use App\AI\OpenAI;
use App\Discovery\Pulse;
use App\Jobs\GenerateBriefing;
use App\Models\AccountSnapshot;
use App\Models\ApifyRun;
use App\Models\User;
use App\Platforms\Apify\ApifyClient;
use App\Support\RemoteImage;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('queue:work --queue=default,'.config('platforms.sync.queue').' --stop-when-empty')
    ->everyMinute()
    ->withoutOverlapping();

// Platform syncing: each run queues only the accounts that are due (see config/platforms.php).
Schedule::command('platforms:sync posts')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

Schedule::command('platforms:sync profiles')
    ->dailyAt('03:00');

// Apify charges reach a run a few seconds after it finishes, so its logged cost is filled in later.
Artisan::command('apify:costs', function (ApifyClient $client) {
    $this->info($client->refreshCosts().' Apify run costs updated.');
})->purpose('Fill in the cost of recent Apify runs that were logged before Apify charged them');

Schedule::command('apify:costs')
    ->everyFiveMinutes()
    ->withoutOverlapping();

// Trending scores and cached follower counts for Explore (see config/discovery.php).
Schedule::command('influencers:rank')
    ->hourly()
    ->withoutOverlapping();

// Nightly leaderboard ranks for /leaderboard (App\Discovery\LeaderboardRanker).
Schedule::command('influencers:rank --leaderboard')
    ->dailyAt('03:30')
    ->withoutOverlapping();

// Pulse's unfiltered ranges, recomputed ahead of visitors (cached for Pulse::CACHE_SECONDS).
Artisan::command('pulse:warm', fn () => Pulse::warm())->purpose('Recompute the cached Followly Pulse numbers');
Schedule::command('pulse:warm')
    ->everyFiveMinutes()
    ->withoutOverlapping();

// Email digests of new post notifications (users choose daily or weekly).
Schedule::command('notifications:digest daily')
    ->dailyAt(config('notifications.digest.time'));

Schedule::command('notifications:digest weekly')
    ->weeklyOn(1, config('notifications.digest.time'));

// Watch and phone summaries go out in each user's own evening, so this checks every hour.
Schedule::command('notifications:daily-summary')
    ->hourly()
    ->withoutOverlapping();

Schedule::call(fn () => DB::table('notifications')
    ->where('read_at', '<', now()->subDays(config('notifications.retention_days')))
    ->delete())
    ->name('prune-read-notifications')
    ->dailyAt('03:45');

// Downloaded platform images nobody has requested lately (see config/images.php).
Artisan::command('images:prune', function () {
    $this->info(RemoteImage::prune().' cached images removed.');
})->purpose('Remove cached platform images that have not been requested lately');

Schedule::command('images:prune')
    ->dailyAt('04:00');

Schedule::command('model:prune', ['--model' => [AccountSnapshot::class, ApifyRun::class]])
    ->dailyAt('03:30');

// AI: creator topic weights from tagged posts, then each user's Daily Briefing (see config/services.php openai).
Schedule::command('topics:weights')
    ->dailyAt('05:00')
    ->withoutOverlapping();

Artisan::command('ai:briefings', function (OpenAI $ai) {
    if (! $ai->available()) {
        return $this->warn('AI is off (no key, paused or over budget); no briefings.');
    }

    User::whereHas('follows')->select('id')->chunkById(500, fn ($users) => $users->each(fn (User $user) => GenerateBriefing::dispatch($user->id)));
    $this->info('Daily Briefings queued.');
})->purpose('Queue today\'s AI Daily Briefing for every user who follows someone');

Schedule::command('ai:briefings')
    ->dailyAt('06:00')
    ->withoutOverlapping();

// The briefing push goes out in each user's own morning, so this checks every hour.
Schedule::command('notifications:briefing')
    ->hourly()
    ->withoutOverlapping();

// Emails to admins about failed jobs and failing syncs, and the daily backup (see config/operations.php).
Schedule::command('monitor:check')
    ->hourly()
    ->withoutOverlapping();

Schedule::command('db:backup')
    ->dailyAt('02:30')
    ->withoutOverlapping();

// Automatic log cleanup - runs daily at 2:00 AM
Schedule::command('log:cleanup')
    ->when(function () {
        $maxFileSize = config()->integer('filament-log-viewer.max_log_file_size', 2048) * 1024;
        $file_size = filesize(storage_path('logs/laravel.log')) ?? 0;

        return config('filament-log-viewer.auto_cleanup_enabled') && $file_size > $maxFileSize;
    })
    ->onSuccess(fn () => logger()->info('Log cleanup completed successfully'))
    ->onFailure(fn () => logger()->error('Log cleanup failed'));
