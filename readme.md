## Setup Steps

- Configure env file (copy `.env.example`; every Phase 3 setting is listed there with its default)

- run the following commands

```
composer install
```

```
php artisan migrate
```

```
php artisan key:generate
```

- Now you need to create a super admin. Run this command to create a super admin

```
php artisan shield:install
php artisan shield:super-admin
php artisan shield:generate --all --panel=admin
```

- Now run this command to add all countries and cities

```
php -d memory_limit=512M -d max_execution_time=300 artisan db:seed --class=WorldSeeder
```

## What Phase 3 added

Platforms: YouTube, Instagram, Threads, Spotify and Apple Podcasts through their official APIs; X, TikTok, LinkedIn and Facebook through Apify (`APIFY_*`). A platform without credentials is skipped.

Pages (signed in): `/smartlink`, `/intelligence` (AI), `/for-you`, `/discover` (`/explore` redirects), `/community`, `/pulse`, `/leaderboard`, `/collections/explore`, `/feeds`, `/radar` (`/alerts` redirects), `/calendar`, `/compare`. Public: `/u/{username}`, `/f/{token}`, `/c/{token}`.

Admin (`/admin`): Topics, Topic suggestions, Collections and Smart Feeds (feature public ones), AI usage, AI controls (pause, budget), Platform status on the dashboard.

Watch / phone API (`/api/watch/*`, Sanctum token with the `watch` ability): adds `GET briefing` (today's AI Daily Briefing) and `GET radar` (Radar alerts, with `matched` and `breaking`).

AI: `OPENAI_API_KEY` turns on post tagging, summaries, briefings and the Compare takeaway. `OPENAI_MONTHLY_BUDGET_USD` caps spend; admins can pause AI in Settings > AI.

## Deploy checklist (Phase 3)

1. Back up the database (`php artisan db:backup`).
2. Pull the code, then `composer install --no-dev --optimize-autoloader`. `public/build` is committed, so no `npm run build` on the server.
3. Fill the new `.env` keys from `.env.example`: `OPENAI_*`, `APIFY_*`, `META_*`, `THREADS_ACCESS_TOKEN`, `SPOTIFY_*`, `PUSH_MAX_PER_HOUR`, `BREAKING_*`.
4. `php artisan migrate --force` (Phase 3 migrations run from `2026_11_29_100000` to `2026_12_01_*`; the posts index migration takes a few seconds per million posts).
5. `php artisan shield:generate --all --panel=admin`, then give the admin roles the new permissions (Topic, TopicSuggestion, SmartFeed, AiUsage).
6. One-off backfills, in this order:
   - `php artisan posts:smartlink` (groups existing cross-posts)
   - `php artisan topics:weights` (after AI has tagged some posts)
   - `php artisan influencers:rank --leaderboard` (fills `/leaderboard` before the nightly run)
   - `php artisan pulse:warm`
7. `php artisan optimize` (config, routes, views, events), then `php artisan queue:restart`.
8. Queue: the scheduler already runs `queue:work --queue=default,platforms --stop-when-empty` every minute. With many creators, add a long-running supervisor worker for the same queues so AI tagging and syncs don't wait for the next minute.
9. Scheduler: one cron entry, `* * * * * php /path/to/artisan schedule:run`. It runs, among others:
   - `platforms:sync posts` every 15 min, `platforms:sync profiles` daily 03:00, `threads:refresh-token` weekly
   - `influencers:rank` hourly, `influencers:rank --leaderboard` daily 03:30, `pulse:warm` every 5 min
   - `topics:weights` daily 05:00, `ai:briefings` daily 06:00
   - `notifications:digest daily|weekly`, `notifications:daily-summary` hourly, `apify:costs` every 5 min
10. Smoke test as a user: `/pulse`, `/leaderboard`, `/for-you`, `/radar`, `/calendar`, `/compare`, and in Arabic (`/ar`).
