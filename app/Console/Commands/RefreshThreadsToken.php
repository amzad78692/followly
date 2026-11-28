<?php

namespace App\Console\Commands;

use App\Models\Admin;
use App\Notifications\HealthAlert;
use App\Platforms\Meta\ThreadsDriver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Long-lived Threads tokens last 60 days and can be renewed once they are a day old. Run weekly, a failure
 * leaves weeks to fix it before the token expires, and admins get an email straight away.
 */
class RefreshThreadsToken extends Command
{
    protected $signature = 'threads:refresh-token';

    protected $description = 'Renew the long-lived Threads API token (keeps Threads syncing)';

    public function handle(): int
    {
        if (! $token = ThreadsDriver::token()) {
            $this->info('THREADS_ACCESS_TOKEN is not set; nothing to renew.');

            return self::SUCCESS;
        }

        try {
            $response = Http::timeout(30)->get('https://graph.threads.com/refresh_access_token', [
                'grant_type' => 'th_refresh_token',
                'access_token' => $token,
            ]);
            $fresh = $response->successful() ? $response->json('access_token') : null;
            $error = $fresh ? null : ($response->json('error.message') ?? "HTTP {$response->status()}");
        } catch (Throwable $e) {
            $fresh = null;
            $error = $e->getMessage();
        }

        if (! $fresh) {
            Notification::send(Admin::all(), new HealthAlert('Followly: the Threads token could not be renewed', [
                "Threads answered: {$error}",
                'Threads stops syncing when the token expires (60 days after it was issued). Put a new long-lived token in THREADS_ACCESS_TOKEN and run "php artisan threads:refresh-token".',
            ]));
            $this->error("Could not renew the Threads token: {$error}");

            return self::FAILURE;
        }

        // Kept until replaced: the cache survives deploys (see .env.example), and THREADS_ACCESS_TOKEN is the fallback.
        Cache::forever(ThreadsDriver::TOKEN_CACHE_KEY, $fresh);
        $this->info('Threads token renewed; it is valid for about '.round($response->json('expires_in', 5184000) / 86400).' days.');

        return self::SUCCESS;
    }
}
