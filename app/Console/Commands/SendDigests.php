<?php

namespace App\Console\Commands;

use App\Enums\DigestFrequency;
use App\Models\User;
use App\Notifications\NewPostsDigest;
use App\Notifications\NotificationPreferences;
use Illuminate\Console\Command;

class SendDigests extends Command
{
    protected $signature = 'notifications:digest {frequency : daily or weekly}';

    protected $description = 'Email users who chose this digest their unread new post notifications';

    public function handle(): int
    {
        $frequency = DigestFrequency::tryFrom($this->argument('frequency'));

        if (! $frequency) {
            $this->error('Frequency must be "daily" or "weekly".');

            return self::INVALID;
        }

        $sent = 0;

        User::where('email_digest', $frequency)->whereNotNull('email')->chunkById(200, function ($users) use ($frequency, &$sent) {
            foreach ($users as $user) {
                $since = $user->digest_sent_at && $user->digest_sent_at->gt($frequency->since()) ? $user->digest_sent_at : $frequency->since();

                // Types with email off are left out, unless their push was held (quiet hours, hourly cap).
                // shortcut: filters in PHP, fine for a digest's worth of unread rows; move to SQL if they pile up.
                $items = $user->unreadNotifications()->whereIn('type', ['new-post', 'keyword-alert'])->where('created_at', '>', $since)->get()
                    ->filter(fn ($item) => ($item->data['held'] ?? false) || NotificationPreferences::wants($user, NotificationPreferences::typeOf($item->type, $item->data), 'email'))
                    ->values();
                $total = $items->count();
                // The daily digest also carries this morning's AI Daily Briefing.
                $briefing = $frequency === DigestFrequency::Daily ? $user->aiBriefings()->whereDate('date', today())->first() : null;

                if ($total > 0 || $briefing) {
                    $user->notify(new NewPostsDigest($frequency, $items->take(config('notifications.digest.max_items')), $total, $briefing));
                    $sent++;
                }

                $user->forceFill(['digest_sent_at' => now()])->saveQuietly();
            }
        });

        $this->info("Sent {$sent} {$frequency->value} digests.");

        return self::SUCCESS;
    }
}
