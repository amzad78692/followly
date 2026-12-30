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

Platforms: YouTube, Instagram and Apple Podcasts through their official APIs; X, TikTok, LinkedIn, Facebook, Threads and Spotify through Apify (`APIFY_*`). A platform without credentials is skipped.

Pages (signed in): `/smartlink`, `/intelligence` (AI), `/for-you`, `/discover` (`/explore` redirects), `/community`, `/pulse`, `/leaderboard`, `/collections/explore`, `/feeds`, `/radar` (`/alerts` redirects), `/calendar`, `/compare`. Public: `/u/{username}`, `/f/{token}`, `/c/{token}`.

Admin (`/admin`): Topics, Topic suggestions, Collections and Smart Feeds (feature public ones), AI usage, AI controls (pause, budget), Platform status on the dashboard.

Watch / phone API (`/api/watch/*`, Sanctum token with the `watch` ability): adds `GET briefing` (today's AI Daily Briefing) and `GET radar` (Radar alerts, with `matched` and `breaking`).

AI: `OPENAI_API_KEY` turns on post tagging, summaries, briefings and the Compare takeaway. `OPENAI_MONTHLY_BUDGET_USD` caps spend; admins can pause AI in Settings > AI.

## Deploy: report and block (December 2026)

Google Play's User Generated Content policy. `php artisan migrate --force` (`2026_12_30_100000`: `reports`, `blocks`, `users.suspended_at`, `collections.hidden_at`), then `php artisan shield:generate --all --panel=admin` and give the moderating roles the **Report** permissions (view any, update, delete) under Shield → Roles. Reports wait under Moderation → Reports (the badge counts open ones). Suspend and unsuspend users on the Users page; hide and un-hide collections on Collections.

## Deploy checklist (Phase 3)

1. Back up the database (`php artisan db:backup`).
2. Pull the code, then `composer install --no-dev --optimize-autoloader`. `public/build` is committed, so no `npm run build` on the server.
3. Fill the new `.env` keys from `.env.example`: `OPENAI_*`, `APIFY_*`, `META_*`, `PUSH_MAX_PER_HOUR`, `BREAKING_*`.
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
   - `platforms:sync posts` every 15 min, `platforms:sync profiles` daily 03:00
   - `influencers:rank` hourly, `influencers:rank --leaderboard` daily 03:30, `pulse:warm` every 5 min
   - `topics:weights` daily 05:00, `ai:briefings` daily 06:00
   - `notifications:digest daily|weekly`, `notifications:daily-summary` hourly, `apify:costs` every 5 min
10. Smoke test as a user: `/pulse`, `/leaderboard`, `/for-you`, `/radar`, `/calendar`, `/compare`, and in Arabic (`/ar`).

## Phone app API (`/api/v1`)

The API of the Followly Android and iOS apps (`com.followly.app`). Plan and progress: `mobile-app-plan.md`. Docs for the app team: `docs/api/README.md` (OpenAPI file `docs/api/v1.json`, also at `/docs/api/v1` for admins). `/api/watch/*` and `/api/mobile/login` are unchanged.

### Deploy checklist (phone app API)

1. Back up the database (`php artisan db:backup`).
2. Pull the code, then `composer install --no-dev --optimize-autoloader` (adds `firebase/php-jwt`).
3. Fill the new `.env` keys from `.env.example`:
   - `MOBILE_*`: minimum and latest app versions, store links, rate limits. Raise `MOBILE_*_MIN_VERSION` only when old app builds must stop working.
   - `GOOGLE_MOBILE_CLIENT_IDS`: the Android and iOS OAuth client ids from Google Cloud, comma separated. Google sign-in in the app is refused until this is set.
   - `APPLE_BUNDLE_IDS`: `com.followly.app` (plus the web Service ID already in `APPLE_CLIENT_ID`).
   - Push: the phone app gets its pushes through FCM on Android and iOS, with the `FCM_CREDENTIALS_PATH` the watch apps already use. In the Firebase console, add the Android app `com.followly.app` and the iOS app `com.followly.app` to that project, and upload the APNs key there (Project settings, Cloud Messaging) so Firebase can reach iPhones.
   - `MOBILE_IOS_TEAM_ID` (defaults to `APPLE_TEAM_ID`) and `MOBILE_ANDROID_SHA256`: turn on `/.well-known/apple-app-site-association` and `/.well-known/assetlinks.json`, so creator and shared collection links open the app.
4. `php artisan migrate --force` (adds `device_tokens.app`, migration `2026_12_19_100000`).
5. `php artisan optimize`, then `php artisan queue:restart`.
6. Test accounts for the app team and the store reviewers: `php artisan mobile:test-account reviewer@example.com`. It prints a password once; it follows the 10 most tracked creators so My Feed has posts.
7. Smoke test: `GET /api/v1/app/config`, sign in with the test account (`POST /api/v1/auth/login`), `GET /api/v1/feed`, `GET /api/v1/discover`.
