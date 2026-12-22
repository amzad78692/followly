<?php

namespace App\Console\Commands;

use App\Jobs\SendPush;
use App\Models\User;
use App\Notifications\NotificationPreferences;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class SendBriefingPushes extends Command
{
    protected $signature = 'notifications:briefing';

    protected $description = 'Push the AI Daily Briefing to users who turned it on, in their local morning';

    public function handle(): int
    {
        $sent = 0;

        User::where('notify_push', true)
            ->where('user_preferences->ai->briefing_push', true)
            ->whereHas('deviceTokens', fn ($q) => $q->whereNotNull('timezone'))
            ->with('deviceTokens')
            ->chunkById(200, function ($users) use (&$sent) {
                foreach ($users as $user) {
                    $timezone = $user->deviceTokens->whereNotNull('timezone')->sortByDesc('last_seen_at')->first()->timezone;

                    if (now($timezone)->hour !== config('notifications.briefing_hour') || NotificationPreferences::inQuietHours($user)) {
                        continue;
                    }

                    // Briefings are written once a day; push one that is less than a day old, once.
                    $briefing = $user->aiBriefings()->where('created_at', '>=', now()->subDay())->latest('date')->first();

                    if (! $briefing || ! Cache::add("briefing-push:{$briefing->id}", true, now()->addDays(2))) {
                        continue;
                    }

                    SendPush::dispatch($user->id, 'Your Daily Briefing', $briefing->content['headline'] ?? 'What the creators you follow posted.', ['type' => 'briefing']);
                    $sent++;
                }
            });

        $this->info("Sent {$sent} briefing pushes.");

        return self::SUCCESS;
    }
}
