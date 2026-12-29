# Followly Mobile App Plan (Android and iOS)

**Goal:** publish Followly as a phone app on Google Play and the App Store. First we build a versioned REST API in this Laravel project. Then we build one Flutter app for Android and iOS on top of that API.

**Scope of v1:** the core of the website, plus everything on the web phone tab bar. That is sign-in, My Feed, For You, Discover, Radar, collections, creators (follow and add), creator profiles, search, saved posts, notifications with push, settings and account deletion. Pulse, Leaderboard and AI Intelligence come in v1.1. Community, Smart Feeds, Calendar, Compare, user profiles and SmartLink come in v1.2.

**Stack:**
- API: Laravel 13, Sanctum tokens, API Resources, Pest tests, Scramble for OpenAPI docs. All of these are already installed.
- App: Flutter (stable), Dart 3, Riverpod, go_router, dio, freezed and json_serializable, flutter_secure_storage, firebase_messaging, cached_network_image, google_sign_in, sign_in_with_apple, app_links.

**App identity:** name **Followly**, application ID and bundle ID `com.followly.app`, first release version `1.0.0` (build 1). Code in a new repository, `followly-mobile`.

**Effort estimate:** about 15–19 developer-weeks for v1 with one experienced developer: API 5–6 weeks, app 9–11 weeks, store release 1–2 weeks. Store reviews can add waiting time. v1.1 takes about 2–3 weeks and v1.2 about 3–4 weeks.

Legend: `[x]` done · `[ ]` to do

## Progress

- [ ] Phase 0: Decisions, accounts and design
- [x] Phase 1: API foundation
- [x] Phase 2: Authentication API
- [x] Phase 3: Core content API (feed, For You, posts, creators, search, Discover)
- [x] Phase 4: Personal API (saved, collections, Radar, notifications, push, settings, account)
- [ ] Phase 5: API docs, tests, hardening and deploy (all done except the staging server and production deploy, which need you)
- [x] Phase 6: Flutter project setup and design system (in `followly-mobile`; Firebase moved to Phase 9)
- [x] Phase 7: App sign-in and onboarding (Google and Apple need their IDs set up; notification permission moved to Phase 9)
- [x] Phase 8: App core screens (no hide-post API; breaking-alert push opening moved to Phase 9)
- [ ] Phase 9: App personal screens, push and deep links
- [ ] Phase 10: QA, store preparation and release of v1
- [ ] Phase 11: v1.1 (Pulse, Leaderboard, AI Intelligence)
- [ ] Phase 12: v1.2 (Community, Smart Feeds, Calendar, Compare, profiles, SmartLink) (API and app screens done; the store update release needs you)

**Build order:** Phases 1–5 (the API) come before the app screens that use them. Phase 0 starts on day one, because developer accounts and Apple/Google sign-in setup take time. Phase 6 (Flutter setup and design system) can start while Phases 3–4 are being built. Every app phase uses the API phase before it.

---

## Key decisions

| Topic | Decision |
|---|---|
| App technology | Flutter: one codebase for Android and iOS |
| App name and ID | **Followly**, `com.followly.app` on Android and iOS, version `1.0.0` (build 1) for the first release |
| Code location | New repository `followly-mobile` |
| Relation to the watch companion | **A separate app.** The Flutter watch companion (`com.followly.companion`) stays as it is. The useful code (API client, token storage, push setup) is copied over, not shared |
| Design | Reuse the web design: gold theme, colours, fonts, icons (Heroicons), cards and the Phase A layout. No new mockups |
| Navigation | Same as the web on phones (see below) |
| Minimum OS | Android 7.0 (API 24) and iOS 15, unless you choose otherwise |
| API style | REST + JSON under `/api/v1`, Sanctum bearer tokens with the `mobile` ability |
| Existing watch API | `/api/watch/*` and `/api/mobile/login` stay exactly as they are, so the watch apps and companion keep working |
| Business rules | Stay in Laravel. The API reuses the services the web pages already use (`SmartFeed`, `GlobalSearch`, `TrendingRanker`, `Recommendations`, `Pulse`, `LeaderboardRanker`, `SmartLink`, `Intelligence`, `User::follow()`). Nothing is rewritten for mobile |
| Sign-in | Email and password, Google and Apple. Apple requires Sign in with Apple in the iOS app when Google sign-in is offered |
| Language | English only in v1. All app texts go in ARB files, so Arabic and RTL can be added later without rework |
| Payments | None in v1 |
| Offline | Not in v1, beyond normal image caching |
| Push | FCM on Android and APNs on iOS through the existing `DeviceToken` and `PushSender` (`android` and `ios` already exist in `DevicePlatform`) |

### Navigation (copied from the web phone layout)

**Bottom tab bar:** the same five tabs, icons and order as the web phone tab bar in `components/layouts/dashboard.blade.php`.

| Tab | Icon (Heroicons) | Web page |
|---|---|---|
| My Feed | `home` | `/dashboard` |
| For You | `heart` | `/for-you` |
| Discover | `globe-alt` | `/discover` |
| Radar | `signal` | `/radar` |
| Collections | `folder` | `/collections` |

The selected tab is gold with the solid icon; the others are grey with the outline icon, as on the web.

**Top bar on every tab:** menu button (left), search field (centre), notification bell with unread count, avatar (right). This is the web header.

**Avatar menu:** name and email, Profile, Notification settings, Settings, Log out.

**Side menu (the web sidebar):** My Creators, Add Creator, Watchlist, Saved posts, Notifications, Settings and the user's collections. v1.1 and v1.2 pages are added here as they are built (Pulse, Leaderboard, Intelligence, Community, Smart Feeds, Calendar, Compare, SmartLink, Timeline, Analytics).

### Screen coverage by release

| Area | Web page(s) | v1 | v1.1 | v1.2 |
|---|---|---|---|---|
| Sign in, register, forgot password | `/login`, `/register`, `/forgot-password` | Yes | | |
| My Feed | `/dashboard` | Yes | | |
| Creator profile | `/influencers/{slug}` | Yes | | |
| My Creators, Add Creator | `/influencers`, `/influencers/add` | Yes | | |
| Search | `/search` | Yes | | |
| Discover | `/discover` | Yes | | |
| For You | `/for-you` | Yes | | |
| Radar | `/radar` | Yes | | |
| Saved posts, Watchlist | `/dashboard` (saved), `/watchlist` | Yes | | |
| Collections (own, shared, explore) | `/collections`, `/collections/explore`, `/c/{token}` | Yes | | |
| Notifications | `/notifications` | Yes | | |
| Settings, profile, account deletion | `/settings` | Yes | | |
| Pulse, Leaderboard | `/pulse`, `/leaderboard` | | Yes | |
| AI Intelligence and Daily Briefing | `/intelligence` | | Yes | |
| Community | `/community` | | | Yes |
| Smart Feeds | `/feeds`, `/f/{token}` | | | Yes |
| Calendar, Compare | `/calendar`, `/compare` | | | Yes |
| User profiles and following users | `/u/{username}` | | | Yes |
| SmartLink, Timeline, Analytics | `/smartlink`, `/timeline`, `/analytics` | | | Yes |

### Not in v1

- Arabic and RTL, paid subscriptions, offline mode
- Tablet-specific layouts (the app runs on tablets using the phone layout)
- Watch pairing from the phone app (the companion app and web settings already do this)
- Huawei HMS push and AppGallery: Android v1 needs Google Play services

---

## Phase 0: Decisions, accounts and design

**Estimate:** 1 week, alongside Phase 1.

### Accounts
- [ ] Apple Developer Program account (organization, needs a D-U-N-S number) and App Store Connect access
- [ ] Google Play Console account (organization) and identity verification
- [ ] Firebase project for the app (Android and iOS apps registered; `google-services.json`, `GoogleService-Info.plist`)
- [ ] APNs auth key (`.p8`) uploaded to Firebase and stored for Laravel
- [ ] Google Cloud OAuth client IDs for Android, iOS and the web (server) audience
- [ ] Sign in with Apple: App ID capability, Services ID and key; confirm the existing web Apple login uses the same team

### Decisions
- [x] App name **Followly**; application ID and bundle ID `com.followly.app`
- [x] Code lives in a new repository, `followly-mobile`
- [x] First release version `1.0.0` (build 1)
- [ ] Minimum OS versions: Android 7.0 (API 24) and iOS 15 proposed; confirm
- [x] Design: reuse the web design (no new mockups)
- [x] Bottom tab bar: My Feed, For You, Discover, Radar, Collections (same as the web phone tab bar)
- [ ] Check that `com.followly.app` and the name "Followly" are free in App Store Connect and Play Console
- [x] Create the `followly-mobile` repository on GitHub
- [ ] Analytics and crash reporting: Firebase Analytics and Crashlytics proposed

### Design (reuse the web)
- [x] Take the colours, font, radius and spacing from the web Tailwind theme (`resources/css/app.css`) into a design-token list (done in Phase 6: `lib/core/theme/tokens.dart` and `colors.dart` in the app)
- [ ] Screenshot every v1 web page at phone width (light and dark) as the reference for each app screen
- [x] App icon and splash screen from the existing Followly logo (`public/favicon.svg`, `apple-touch-icon.png`) (set up in Phase 10 with a stand-in gold F; swap in the real logo before release, see Phase 10)
- [ ] Store screenshots style

---

## Phase 1: API foundation

**Estimate:** 1 week. **Done 2026-12-19.**

- [x] Create `routes/api_v1.php`, loaded under the `/api/v1` prefix (route names `api.v1.*`) with the `api` and `MobileClient` middleware, from `bootstrap/app.php`
- [x] Add the `mobile` token ability and the `auth:sanctum` + `CheckAbilities:mobile` middleware group. Watch tokens are refused on `/api/v1` and mobile tokens on `/api/watch`
- [x] Rate limiters: `mobile-auth` (per email + IP) and `mobile-api` (per user), set in `config/mobile.php`
- [x] Controllers in `App\Http\Controllers\Api\V1`. Form Requests in `App\Http\Requests\Api\V1` start in Phase 2, with the first endpoints that need them
- [x] One JSON error format for every error (`message`, `code`, `errors`), including 401, 403, 404, 422, 429 and 500 (`App\Http\Api\ApiError`). 404s never name the model; 500s hide details unless debug is on. The watch API's errors are unchanged
- [x] Return the API's 401 JSON for unauthenticated `/api/*` requests, never a redirect to `/login`. `MobileClient` also forces JSON when the app forgets the `Accept` header
- [x] Cursor pagination helper (`data`, `meta.next_cursor`, `meta.has_more`, `meta.per_page`) for feeds and lists (`App\Http\Api\Pagination`; `cursor` and `per_page` query parameters)
- [x] API Resources for the shared shapes in `App\Http\Resources\V1`: `UserResource`, `PublicUserResource`, `InfluencerResource` (compact and full), `InfluencerAccountResource`, `PostResource`, `TopicResource`, `CategoryResource`, `CollectionResource`, `NotificationResource`
- [x] Image URLs: absolute, signed `img` route for remote images, with sizes (avatars 160×160, covers 1200×400, post images 1080 wide)
- [x] Dates as ISO 8601 UTC (`2026-12-01T10:00:00Z`); counts as integers; enums as their string values
- [x] Locale header (`Accept-Language`) sets the app locale for supported languages (`en`, `ar`), so Arabic can be switched on later
- [x] `X-App-Version` and `X-App-Platform` headers are added to the log context of every request
- [x] `GET /api/v1/app/config`: minimum and latest app version per platform (with `update.required` / `update.available` when the app sends `platform` and `version`), feature flags, store links, support and legal URLs
- [x] `GET /api/v1/me`: basic signed-in user (Phase 2 adds counts and settings)
- [x] Tests: `actingAsMobile()` helper in `tests/Pest.php`; 28 tests for tokens, error format, rate limiting, locale, pagination, app config and resource shapes (`tests/Feature/Api/V1`)
- [x] Scramble docs list the `/api/v1` routes

---

## Phase 2: Authentication API

**Estimate:** 1 week. **Done 2026-12-19.**

Every sign-in answers `{"data": {"token", "token_type": "Bearer", "new_user", "user"}}`, with 201 for a new account and 200 otherwise.

- [x] `POST /auth/register`: name, email, password, `terms` (accepted), device name → user + token. Same rules as the web register page; no password confirmation field (the app shows the password on request)
- [x] `POST /auth/login`: email, password, device name → user + token. Accounts that only use Google or Apple have no password and are refused
- [x] `POST /auth/google`: Google ID token from the app → signature checked against Google's public keys (cached for an hour), issuer, expiry and audience (`GOOGLE_CLIENT_ID` or one of `GOOGLE_MOBILE_CLIENT_IDS`) → find or create the user → token
- [x] `POST /auth/apple`: Apple identity token + raw nonce (+ `given_name` / `family_name` on first sign-in) → verified with Apple's keys, the SHA-256 of the nonce, and the audience `APPLE_BUNDLE_IDS` (`com.followly.app`) → find or create the user → token
- [x] Link a social login to an existing account with the same verified email, as the web does. The rules now live in one class, `App\Auth\SocialSignIn`, used by both the website callback and the API
- [x] `POST /auth/forgot-password`: sends the normal reset email (the link opens the web reset page); same answer whether or not the account exists
- [x] `POST /auth/email/resend` (6 a minute) and `email_verified` in the user payload
- [x] `POST /auth/logout`: deletes the current token and its device push registration
- [x] `GET /me`: adds `meta.counts` (following, collections, saved posts, watchlist, unread notifications) and `meta.settings` (notification switches, digest, muted platforms)
- [x] Token named after the device; list and revoke sessions (`GET /me/sessions` marks the current one and tells phones from watches; `DELETE /me/sessions/{id}`)
- [x] Sign-in routes limited per email and IP (`mobile-auth`)
- [x] `firebase/php-jwt` is now a direct dependency (it was already installed through Google's packages)
- [x] `.env.example` lists the Google and Apple sign-in settings, including the new `GOOGLE_MOBILE_CLIENT_IDS` and `APPLE_BUNDLE_IDS`
- [x] Tests: 29 tests for each flow, wrong password, social-only accounts, throttling, Google tokens (wrong audience, issuer, key, expired, not configured), Apple tokens (nonce, bad token, returning user without name), social account linking, reset and verification emails, logout and sessions
- [ ] Before release: fill `GOOGLE_MOBILE_CLIENT_IDS` with the Android and iOS client IDs and confirm `APPLE_BUNDLE_IDS` once the app IDs are registered (Phase 0)

---

## Phase 3: Core content API

**Estimate:** 1.5 weeks. **Done 2026-12-19.**

Lists are cursor pages. Posts carry `saved`, their creator's `following` and their SmartLink `versions`; creators carry `following`. Creators are addressed by slug.

### Feed and posts
- [x] `GET /feed`: the My Feed posts, same rules as `/dashboard`: `scope` (all, watchlist, collection with `collection_id`, saved), `platform`, `sort` (smart or latest). The Smart ranking pages by its score, so pages never repeat or skip posts while new ones arrive; a test checks the order matches the website's query exactly
- [x] `GET /posts/{post}`: post detail with creator, account, media, counts, AI summary, topics and SmartLink versions; posts an admin hid are not found
- [x] ~~`POST /posts/{post}/hide`~~: dropped. The website has no user-level hide (`hidden_at` is the admin's), so there is nothing to match
- [x] `GET /feed/new-count?since=`: count of new posts since the app loaded the feed, for the "new posts" pill
- [x] `meta.following_anyone` on the feed, for the empty state

### For You
- [x] `GET /for-you`: personalised posts (`filter`: all, following, recommended, topics with `topic_id`), ranked like the website; a test checks the order matches
- [x] `GET /for-you/overview`: onboarding needed, match %, followed and suggested topics, recommended creators, Recommendation Controls
- [x] `PATCH /for-you/preferences`: content mix, freshness, post types, platforms (other preference keys are kept)
- [x] `GET /for-you/onboarding`, `POST /for-you/onboarding`, `POST /for-you/onboarding/skip`
- [x] Topics: `GET /topics` (`followed=1` for the user's), `POST /topics` (add by name), `POST|DELETE /topics/{id}/follow`

### Creators
- [x] `GET /influencers/{slug}`: profile, accounts per platform, topics, follow state; `meta.follow` (tracked accounts, notify, pinned, watchlisted) and `meta.latest_post_at`
- [x] `GET /influencers/{slug}/posts`: paginated, platform filter
- [x] `GET /influencers/{slug}/related`
- [x] `GET /me/influencers`: My Creators with search, category and platform filters
- [x] `POST /influencers/{slug}/follow` (optional `account_ids`; another creator's accounts are refused) and `DELETE /influencers/{slug}/follow`, using `User::follow()` / `unfollow()`
- [x] `PATCH /influencers/{slug}/follow`: `notify`, `pinned` and `account_ids`

### Add Creator
- [x] `POST /influencers/lookup`: link, handle or name → the creator if already on Followly, accounts found on the platforms, pre-ticked keys, and a `lookup_id`. Found accounts stay on the server for 30 minutes, so the app cannot send made-up account data back. 503 when a platform can't be reached
- [x] `POST /influencers/track`: `lookup_id` + chosen keys → creator stored (when new), followed with those accounts, first sync queued; 410 for an expired or someone else's search
- [x] `GET /influencers/{slug}/sync-status`: so the app can show "syncing…" until the first posts arrive

### Search and Discover
- [x] `GET /search?q=&type=`: creators, posts, topics, categories and countries (`type`: all, influencers, posts, topics, places) through `GlobalSearch`; `meta.searchable` below the minimum length
- [x] `GET /discover`: the creator tabs as sections (suggested; trending = Trending Now + Rising This Week), with `category` and `country` filters
- [x] `GET /discover/topics`: Popular Topics with their top creators
- [x] `GET /categories` (with emoji and creator counts) and `GET /countries` (countries with creators, cached for an hour)

### Tests
- [x] 42 tests: feed visibility, filters, scopes and ranked order match the website; paging without repeats; saved and following marks; For You order, onboarding and controls; profile, posts, related, sync status; follow, unfollow and account choice; My Creators filters; Add Creator for known and new creators, forged keys, expired searches, platform outage; search, Discover, topics, categories and countries
- [x] Fixed on the way: `actingAsMobile()` now resets the guard so a test can switch users

---

## Phase 4: Personal API

**Estimate:** 1.5 weeks. **Done 2026-12-19.**

Same rules as the website pages (`collections/*`, `radar`, `notifications`, `settings`, `watchlist`). Only the owner changes a collection (`CollectionPolicy`, 403 otherwise); another user's radar or notification is not found (404).

### Saved and watchlist
- [x] `POST /posts/{post}/save`, `DELETE /posts/{post}/save` (the saved list is already `GET /feed?scope=saved`); a hidden post can't be saved
- [x] `GET /me/watchlist` (each starred creator with its 3 latest posts, `meta.limit` 10), `POST /influencers/{influencer}/watchlist`, `DELETE /influencers/{influencer}/watchlist`; the creator must be followed first and the list holds 10, as on the website
- [x] `PUT /me/watchlist` with `influencer_ids` to reorder it (the website's up/down buttons)

### Collections
- [x] `GET /me/collections` (by name; `?influencer_id=` adds `has_influencer` for an "Add to collection" menu), `GET /me/collections/followed`, `POST /collections`, `GET /collections/{collection}` (own or public), `PATCH /collections/{collection}`, `DELETE /collections/{collection}` (through `CollectionPolicy`)
- [x] `POST /collections/{collection}/cover` and `DELETE /collections/{collection}/cover` (multipart, up to 4 MB, as the website)
- [x] Add and remove creators: `POST /collections/{collection}/influencers` (`influencer_ids`), `DELETE /collections/{collection}/influencers/{influencer}`
- [x] Share / unshare / make public, returning the share link (`/c/{token}`) in `share_url`: `POST` and `DELETE /collections/{collection}/share`, `PUT /collections/{collection}/public`. Unsharing also makes it private, as on the website
- [x] `GET /collections/explore` (`sort` popular, trending, recent, updated; `topic`; top 30 as on the website, featured ones in `meta.featured`) and `GET /collections/shared/{token}` (works for private shared links)
- [x] Follow a public collection (`POST`/`DELETE /collections/{collection}/follow`) and "follow all" its creators (`POST /collections/{collection}/follow-all`, returns `followed_count`)

### Radar
- [x] `GET /radars` (`type` filter, `meta.counts` and `meta.max_per_type` 20), `POST /radars` (keyword, `influencer_id` or `topic_id`, optional `platforms`), `PATCH /radars/{radar}` (enabled, platforms, rename a keyword), `DELETE /radars/{radar}`. Duplicates and the 21st of a type are refused with the website's messages
- [x] `GET /radar/alerts` (paginated, `type` creator/topic/keyword/breaking, each with `matched`, `kinds`, `breaking` and the matched `post`) and `GET /radar/spiking` (topics spiking now)
- [x] `GET /radar/options`: followed creators and topics (featured first, 200) to pick from when adding a radar
- [x] `GET /radar/preferences` and `PATCH /radar/preferences`: `alerts_enabled`, type × channel switches (only the ones sent change), quiet hours (`null` turns them off), plus labels and the phone's last time zone as a default

### Notifications and push
- [x] `GET /notifications` (paginated, the website's filters: all, unread, posts, alerts, system, creators, keywords, topics, breaking; `meta.unread_count`), `POST /notifications/{id}/read`, `POST /notifications/read-all`, `GET /notifications/unread-count`
- [x] `POST /me/devices` and `DELETE /me/devices`: register the FCM/APNs token with `android`, `android_hms` or `ios` (watch platforms refused), linked to the current access token, so signing out stops pushes to that phone
- [x] Every push carries a `type` and target: `new-post` and `keyword-alert` pushes already had `notification_id` and `creator_slug`; keyword alerts now also carry `post_id`; the daily summary is `daily-summary`. (Collections send no pushes)
- [x] APNs topic for the new app: new `app` column on `device_tokens` (migration `2026_12_19_100000_add_app_to_device_tokens`, `mobile` for this app, null for the companion and watches) and `APNS_APP_TOPIC` (default `com.followly.app`); `APNS_PHONE_TOPIC` stays the companion's
- [x] Checked `PushSender` / `SendPush`: new posts and Radar alerts push to phones through `NotificationPreferences` (per-type push switch, quiet hours, `PUSH_MAX_PER_HOUR`), the daily summary too. **Decided:** alerts go to both the watch and the phone app. `SendPush` now sends to the watches plus every `app = mobile` phone; the watch companion is still skipped when a watch is paired (its copy would be a duplicate), and silent refreshes still go to watches only (done in Phase 5).

### Settings and account
- [x] `GET /me/settings` and `PATCH /me/settings`: in-app, push, daily summary, email digest (daily, weekly, `null`/"off"), alerts on/off, muted platforms. (The type × channel switches live in `/radar/preferences`, as on the website)
- [x] `PATCH /me/profile`: name, email (needs verifying again), username, bio, location, public; `POST /me/avatar` (2 MB), `DELETE /me/avatar`, `POST /me/banner` (4 MB), `DELETE /me/banner`
- [x] `PUT /me/password`: current password required when the account has one; Google/Apple accounts set their first password without it, as on the website
- [x] `DELETE /me` with `confirmation`: the password, or the account email for accounts without a password (as on the website); same cleanup (`User::deleteAccount()`), throttled

### Tests
- [x] Each endpoint: owner allowed, other users refused, validation errors (`SavedAndWatchlistTest`, `CollectionsTest`, `RadarAndNotificationsTest`, `AccountTest`: 36 tests). Full suite 676 passed
- [x] Docs only: Scramble couldn't read a few rules that depend on the signed-in user (`DELETE /me`, `PATCH /me/profile`, `PATCH /radars/{radar}`); rewritten in Phase 5, same behaviour

---

## Phase 5: API docs, tests, hardening and deploy

**Estimate:** 0.5–1 week. **Code done 2026-12-19**; the staging server and production deploy are yours (steps below).

- [x] Scramble docs cover `/api/v1` as their own document (`/docs/api/v1` for admins) with 11 grouped sections in tab order (App, Sign-in, Account, My Feed, For You, Topics, Creators, Search and Discover, Collections, Radar, Notifications) and an introduction on sign-in, headers, errors, cursor pages and dates (`resources/docs/api-v1.md`); bearer auth marked on protected endpoints. Exported for the app team to `docs/api/v1.json` (66 paths, no warnings)
- [x] Postman environments for local, staging and production in `docs/api/postman/`; the collection itself is `v1.json` imported into Postman (or Bruno/Insomnia), so it never goes stale. How-to in `docs/api/README.md`. Staging and production hosts are placeholders until the servers exist
- [x] Full Pest suite green (697 tests). `ContractTest`: every v1 route is named, throttled, needs a token with the `mobile` ability (except the 6 sign-in/config routes), answers 401 in the error shape without one, is in `docs/api/v1.json`, and every GET endpoint returns the keys the document lists
- [x] N+1 check: lazy loading is an error in all API tests (`preventLazyLoading` for `tests/Feature/Api`), and `QueryCountTest` checks 12 lists (feed both sorts, my creators, my collections, Explore, radars, Radar alerts and options, notifications, followed topics, search, Discover) run the same number of queries for 10 rows as for 2. Nothing needed fixing
- [x] Caching: countries (1 hour) and now categories (10 minutes) are cached; Discover's trending data comes from `Pulse`, which already caches; personal lists are not cached, as on the website
- [x] Security review: auth, ability and throttle on every route (now enforced by `ContractTest`); objects scoped to their owner (collections through `CollectionPolicy`, radars, notifications, sessions, push tokens, follows); hidden posts never returned; updates take only validated fields; uploads are images with size limits (no SVG); sign-in failures and password reset don't reveal whether an account exists; 500s hide details. Fixed: a collection owner's `profile_url` is now null when their profile is private. No Apple refresh tokens are stored, so deleting an account has nothing to revoke at Apple
- [x] Logging of API errors with the app version (`X-App-Version`) and platform (`X-App-Platform`) through the log's shared context; a test checks it
- [x] `php artisan mobile:test-account {email}`: verified account with a password (shown once), following the 10 most tracked creators, for the app team and the App Store / Google Play reviewers
- [ ] Staging server with the API and test accounts for the app team and store reviewers (needs a server; then fill `STAGING-HOST` in the Postman environment)
- [ ] Deploy to production: follow "Deploy checklist (phone app API)" in `readme.md` (new `.env` keys, `php artisan migrate --force` for `device_tokens.app`)

---

## Phase 6: Flutter project setup and design system

**Estimate:** 1–1.5 weeks. Can start during Phase 3.

```bash
flutter create --org com.followly --project-name followly --platforms=android,ios followly-mobile
```

Flutter generates `com.followly.followly`; change it to `com.followly.app` on both platforms.

- [x] Create the project in the `followly-mobile` repository
- [x] Set the application ID (Android) and bundle ID (iOS) to `com.followly.app`
- [x] Set the display name to "Followly" on both platforms
- [x] Set the version to `1.0.0+1` in `pubspec.yaml`
- [x] Set minimum OS versions (Android `minSdk 24`, iOS 15)
- [x] Flavors / build configs: `dev`, `staging`, `prod` (API base URL, Firebase files, app name suffix) — done on Android (`.dev` / `.staging` ID suffix, app name, `env/<flavor>.json`). Firebase files come in Phase 9. iOS schemes per flavor need Xcode on a Mac
- [x] Folder structure by feature (`lib/features/<feature>/{data,domain,ui}`), shared `lib/core` — shared code in `lib/core`, features in `lib/features/<feature>` (data and ui; a domain folder is added only where a feature needs one)
- [x] Packages: Riverpod, go_router, dio, freezed, json_serializable, flutter_secure_storage, cached_network_image, intl, app_links, url_launcher, share_plus (plus package_info_plus and heroicons)
- [ ] Firebase packages (firebase_core, firebase_messaging, flutter_local_notifications, firebase_crashlytics): moved to Phase 9, they need the Firebase config files
- [x] API client: dio with base URL, bearer token, `Accept-Language`, `X-App-Version`, error mapping to one `ApiError` type, automatic sign-out on 401
- [x] Models generated from the API shapes (freezed + json_serializable)
- [x] Cursor pagination helper and reusable infinite list widget with pull-to-refresh
- [x] Theme copied from the web: Followly gold accent, zinc greys, the web font, light and dark modes, spacing and radius tokens
- [x] Heroicons for Flutter (outline and solid), so icons match the web
- [x] Shared widgets that copy the web components: post card (`post-card`), creator card (`influencer-card`), platform icon (`platform-icon`), verified badge (`verified`), brand (`brand`), empty state, error state with retry, skeleton loaders, buttons, inputs
- [x] Localization setup with ARB files (English only in v1)
- [x] Linting (`flutter_lints` or `very_good_analysis`), formatting, unit test setup
- [x] CI: analyze, test and build on every push (GitHub Actions; Codemagic or a macOS runner for iOS builds) — `.github/workflows/ci.yml`: analyze, format, test, generated-code check, dev APK, unsigned iOS build on a macOS runner. All three jobs pass on GitHub; each run keeps a dev APK as a download for 7 days
- [x] Forced update check through `GET /app/config`

---

## Phase 7: App sign-in and onboarding

**Estimate:** 1 week.

- [x] Splash: read the stored token, load `/me`, go to the feed or sign-in — a refused token is forgotten; offline still opens the app and loads the user later
- [x] Sign in with email and password
- [x] Register
- [x] Forgot password (sends the email; reset happens on the web)
- [x] Sign in with Google (Android and iOS) — shows once the client IDs are in `env/<flavor>.json` (see the followly-mobile README); the server needs `GOOGLE_MOBILE_CLIENT_IDS`
- [x] Sign in with Apple (iOS; Android through the web flow, or hidden on Android) — iPhone only; hidden on Android. Needs Sign in with Apple turned on for `com.followly.app` in the Apple Developer account
- [x] Email verification reminder banner with resend
- [x] Onboarding for new users: pick categories, follow suggested creators (Discover data) — topics (the API and website use topics, not categories) and suggested creators; both skippable
- [ ] Ask for notification permission: moved to Phase 9, with push
- [x] Sign out (deletes token and push registration) — the server deletes the token, and the push registration goes with it
- [x] Secure token storage; clear all cached data on sign-out — data loaded for the previous account is thrown away on sign-out (`sessionKeyProvider`)

---

## Phase 8: App core screens

**Estimate:** 3.5–4 weeks.

### App shell
- [x] Bottom tab bar: My Feed, For You, Discover, Radar, Collections, with the web icons and gold selected state; each tab keeps its own navigation stack
- [x] Top bar: menu button, search field, notification bell with unread badge, avatar menu (Profile, Notification settings, Settings, Log out)
- [x] Side menu: My Creators, Add Creator, Watchlist, Saved posts, Notifications, Settings and the user's collections (tapping one filters My Feed, as on the web)

### Screens
- [x] **My Feed:** infinite list, platform filter chips, sort, collection scope, new-posts pill, pull-to-refresh, empty state that leads to Discover
- [x] **Post detail:** media (image, carousel, video thumbnail that opens the platform), caption, counts, AI summary and topics, open on platform, share, save. *Hide is not built: the API has no hide-post endpoint (the web has none either). Videos open on the platform; in-app playback is not built.*
- [x] **Creator profile:** header, stats, platform accounts, follow / unfollow, notification switches, posts tab with platform filter, about tab, related creators
- [x] **My Creators:** list with search and filters, unfollow, open profile
- [x] **Add Creator:** handle or URL input, results, pick accounts, start tracking, syncing state. *No platform picker: like the web, the link or username finds the platform and the creator's other accounts.*
- [x] **Search:** debounced search, tabs for creators, posts and topics, recent searches
- [x] **Discover:** suggested and trending (with rising this week), category and country filters, popular topics, follow from the card
- [x] **For You:** personalised posts and suggested creators, same sections as the web
- [x] **Radar:** radar list, add / rename / toggle / remove, alerts with breaking label, spiking topics, alert preferences (alerts on/off, each type per channel, quiet hours). *Opening the alert from a breaking-alert push is done with push handling in Phase 9.*
- [x] Open links in the platform app when installed, otherwise in an in-app browser
- [x] Widget tests for the feed, creator profile and follow flow (also My Creators, Add Creator, Search, Discover, For You and Radar)

---

## Phase 9: App personal screens, push and deep links

**Estimate:** 2 weeks.

- [x] **Saved posts** and **Watchlist** (saved posts shipped in Phase 8; Watchlist reorders and unstars)
- [x] **Collections (tab):** my collections, create, edit, delete, add or remove creators, share link and QR code, make public, explore public collections, open a shared collection, follow all
- [x] **Notifications:** list, unread badge on the tab, mark read, mark all read, open target
- [x] **Me / Settings:** profile edit (name, username, bio, location, avatar, banner), notification preferences, email digest, change password, sessions list, privacy policy, terms, contact, app version
- [x] **Delete account** flow with confirmation (password, or the email for Google and Apple accounts)
- [x] Firebase in the app: firebase_core, firebase_messaging, flutter_local_notifications. Configured from `FIREBASE_*` in `env/<flavor>.json` instead of `google-services.json` / `GoogleService-Info.plist`; push stays off until they are set
- [ ] **You:** add the Android and iOS apps to the Firebase project, fill `FIREBASE_*` in each `env/<flavor>.json`, upload the APNs key to Firebase, turn on Push Notifications and Associated Domains for the App ID (steps in the app README)
- [ ] firebase_crashlytics: moved to Phase 10. Its Android SDK stops the app at launch without its Gradle plugin and real Firebase config, so it goes in with the Firebase files
- [x] Push: ask permission at the right moment, register the token after sign-in and on token refresh, show pushes in the foreground, open the right screen from a tapped push (app closed, in background, in foreground), including Radar's breaking alerts
- [x] Android notification channels (new posts, Radar alerts, breaking, daily summary); the server names the channel in each push. The server now sends the phone app's iOS pushes through FCM too, so taps reach the app the same way on both platforms
- [x] Deep links / universal links for `/influencers/{slug}` and `/c/{token}` (app_links). `/f/{token}` (shared Smart Feeds) and `/u/{username}` (profiles) were added in Phase 12; posts have no web page of their own
- [x] Laravel: serve `/.well-known/apple-app-site-association` and `/.well-known/assetlinks.json` (on once `MOBILE_IOS_TEAM_ID` / `APPLE_TEAM_ID` and `MOBILE_ANDROID_SHA256` are set)
- [ ] **You:** set `WEB_HOST` in `env/staging.json` and `env/prod.json` and `APP_LINK_HOST` in `ios/Flutter/AppLinks.xcconfig` to the real site hosts
- [x] Share sheet: creators and collections share their web URLs, so they open the app when installed. Posts share the post's own link on its platform, since the website has no page per post

---

## Phase 10: QA, store preparation and release of v1

**Estimate:** 1–2 weeks, plus review waiting time.

### QA
- [x] Test plan covering every v1 screen and flow, on real devices: `docs/test-plan.md` in the app repo (four devices, flows, push, links, network, performance)
- [ ] **You:** run the test plan on the four devices with a staging build
- [x] No network: an automated test opens every main screen offline, checks the offline state, and checks Try again recovers (it found the creator profile's Try again skipping its posts, fixed). Slow network is in the device test plan
- [x] Dark mode, large text, screen reader labels: an automated test opens every main screen on a 320-point phone at 2× text in light and dark (found and fixed six overflows), and checks tap targets are labelled and at least 48 points
- [x] Image memory: avatars and thumbnails decode at their shown size
- [ ] **You:** measure scroll, memory and cold start on devices (test plan F1–F4)
- [ ] Crashlytics (moved from Phase 9): add once the Firebase apps exist, with its Gradle plugin, then check reports arrive from staging builds
- [ ] Internal testing: TestFlight and Play internal testing track with the client

### Store preparation
- [x] App Store and Play listing text, keywords, categories, URLs, screenshot list: `docs/store-listing.md`
- [ ] **You:** take the screenshots with the reviewer account on a production build; replace the stand-in icon (gold F) with the Followly logo (`assets/icon/`, then `tool/make_icons.sh`); make the 1024 × 500 Play feature graphic
- [x] App Store privacy labels and Play Data safety answers drafted in `docs/store-listing.md`
- [ ] **You:** enter them in App Store Connect and Play Console
- [x] iOS privacy manifest (`ios/Runner/PrivacyInfo.xcprivacy`); the packages ship their own
- [ ] **You:** Google Play content rating questionnaire, target audience (18+), account deletion URL (`/data-deletion`, now covers the app), feature graphic
- [x] Review notes drafted (`docs/store-listing.md`); the account comes from `php artisan mobile:test-account`
- [ ] **You:** create the reviewer account on production and enter it in both stores
- [x] Android release signing reads the upload key from `android/key.properties` (ignored by git); CI builds the prod release App Bundle (this caught staging and prod builds missing their App Links host, fixed)
- [ ] **You:** create the upload key and iOS distribution signing (`docs/release.md`)
- [x] Privacy policy and data deletion page cover the app (device name, push token, time zone, Google and Apple sign-in, photos only when picked, push providers, deleting in the app); effective date 20 December 2026. Terms already apply to the whole service
- [ ] **You:** review the new privacy wording

### Release
- [ ] Submit iOS for review; fix any rejection
- [ ] Play closed testing (new personal accounts need 12 testers for 14 days; organization accounts do not) → production with staged rollout
- [ ] Monitor crashes, API errors and reviews for the first two weeks
- [ ] Tag the API and app versions; update `readme.md` with mobile release notes

---

## Phase 11: v1.1 (Pulse, Leaderboard, AI Intelligence)

**Estimate:** 2–3 weeks.

### API
- [x] `GET /pulse` through `Pulse` (cached like the web), plus `GET /pulse/activity` (uncached, for polling); filters range, platform, category, country, language
- [x] `GET /leaderboard`: creators from `creator_ranks` (`LeaderboardRanker`) by followers, engagement or 7/30-day growth, narrowed by platform, category and country; top public collections; top topics
- [x] AI: `GET /intelligence/briefing` (Daily Briefing), `GET /intelligence` (catch-up, topic highlights, compare, summaries) and `PATCH /intelligence/preferences`. Nothing here calls the AI; `meta.ai_available` tells the app when AI is paused or over budget
- [x] Tests for each (`tests/Feature/Api/V1/PulseLeaderboardIntelligenceTest.php`); docs exported

### App
- [x] Pulse screen (side menu); live activity refreshes every 30 seconds
- [x] Leaderboard screen (side menu)
- [x] AI Intelligence and Daily Briefing screen (side menu), with AI preferences; optional morning briefing push (`notifications:briefing`, hourly, at each user's local `BRIEFING_PUSH_HOUR`, default 8; turned on in AI preferences; opens AI Intelligence)
- [ ] **You:** store update release. v1 is not out yet, so these screens can simply ship in the first release; otherwise raise `version` in `pubspec.yaml` (for example `1.1.0+2`) and follow `docs/release.md`

---

## Phase 12: v1.2 (Community, Smart Feeds, Calendar, Compare, profiles, SmartLink)

**Estimate:** 3–4 weeks.

### API
- [x] Community: `GET /community`, `GET /community/{topic}`
- [x] Smart Feeds: list, create, edit, delete, share, `GET /feeds/shared/{token}`
- [x] `GET /calendar` (creator activity calendar)
- [x] `GET /compare?influencers[]=` with the AI takeaway
- [x] User profiles: `GET /users/{username}`, follow and unfollow users, followers and following lists
- [x] SmartLink, Timeline and Analytics endpoints
- [x] Tests for each

### App
- [x] Community screens
- [x] Smart Feeds screens and shared feed deep link
- [x] Calendar screen
- [x] Compare screen
- [x] User profile screen and following users
- [x] SmartLink, Timeline and Analytics screens
- [ ] Store update release

---

## Later (not planned yet)

- [ ] Arabic and RTL in the app
- [ ] Offline cache of the last feed
- [ ] Home screen widgets (iOS WidgetKit, Android Glance)
- [ ] Huawei AppGallery build with HMS push
- [ ] Tablet layouts
- [ ] Paid plans (App Store and Play billing)
