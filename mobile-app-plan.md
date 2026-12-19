# Followly Mobile App Plan (Android and iOS)

**Goal:** publish Followly as a phone app on Google Play and the App Store. First we build a versioned REST API in this Laravel project. Then we build one Flutter app for Android and iOS on top of that API.

**Scope of v1:** the core of the website. That is sign-in, My Feed, creators (follow and add), creator profiles, search, Discover, saved posts, collections, notifications with push, settings and account deletion. Pulse, Leaderboard, Radar, AI Intelligence and For You come in v1.1. Community, Smart Feeds, Calendar, Compare, user profiles and SmartLink come in v1.2.

**Stack:**
- API: Laravel 13, Sanctum tokens, API Resources, Pest tests, Scramble for OpenAPI docs. All of these are already installed.
- App: Flutter (stable), Dart 3, Riverpod, go_router, dio, freezed and json_serializable, flutter_secure_storage, firebase_messaging, cached_network_image, google_sign_in, sign_in_with_apple, app_links.

**Effort estimate:** about 13–17 developer-weeks for v1 with one experienced developer: API 4–5 weeks, app 8–10 weeks, store release 1–2 weeks. Store reviews can add waiting time. v1.1 and v1.2 take about 3–4 weeks each.

Legend: `[x]` done · `[ ]` to do

## Progress

- [ ] Phase 0: Decisions, accounts and design
- [ ] Phase 1: API foundation
- [ ] Phase 2: Authentication API
- [ ] Phase 3: Core content API (feed, posts, creators, search, Discover)
- [ ] Phase 4: Personal API (saved, collections, notifications, push, settings, account)
- [ ] Phase 5: API docs, tests, hardening and deploy
- [ ] Phase 6: Flutter project setup and design system
- [ ] Phase 7: App sign-in and onboarding
- [ ] Phase 8: App core screens
- [ ] Phase 9: App personal screens, push and deep links
- [ ] Phase 10: QA, store preparation and release of v1
- [ ] Phase 11: v1.1 (Pulse, Leaderboard, Radar, AI Intelligence, For You)
- [ ] Phase 12: v1.2 (Community, Smart Feeds, Calendar, Compare, profiles, SmartLink)

**Build order:** Phases 1–5 (the API) come before the app screens that use them. Phase 0 starts on day one, because developer accounts and Apple/Google sign-in setup take time. Phase 6 (Flutter setup and design system) can start while Phases 3–4 are being built. Every app phase uses the API phase before it.

---

## Key decisions

| Topic | Decision |
|---|---|
| App technology | Flutter: one codebase for Android and iOS |
| Relation to the watch companion | **A separate app.** The Flutter watch companion (`com.followly.companion`) stays as it is. The new app has its own bundle ID (proposed `com.followly.app`). The useful code (API client, token storage, push setup) is copied over, not shared |
| API style | REST + JSON under `/api/v1`, Sanctum bearer tokens with the `mobile` ability |
| Existing watch API | `/api/watch/*` and `/api/mobile/login` stay exactly as they are, so the watch apps and companion keep working |
| Business rules | Stay in Laravel. The API reuses the services the web pages already use (`SmartFeed`, `GlobalSearch`, `TrendingRanker`, `Recommendations`, `Pulse`, `LeaderboardRanker`, `SmartLink`, `Intelligence`, `User::follow()`). Nothing is rewritten for mobile |
| Sign-in | Email and password, Google and Apple. Apple requires Sign in with Apple in the iOS app when Google sign-in is offered |
| Language | English only in v1. All app texts go in ARB files, so Arabic and RTL can be added later without rework |
| Payments | None in v1 |
| Offline | Not in v1, beyond normal image caching |
| Push | FCM on Android and APNs on iOS through the existing `DeviceToken` and `PushSender` (`android` and `ios` already exist in `DevicePlatform`) |

### Screen coverage by release

| Area | Web page(s) | v1 | v1.1 | v1.2 |
|---|---|---|---|---|
| Sign in, register, forgot password | `/login`, `/register`, `/forgot-password` | Yes | | |
| My Feed | `/dashboard` | Yes | | |
| Creator profile | `/influencers/{slug}` | Yes | | |
| My Creators, Add Creator | `/influencers`, `/influencers/add` | Yes | | |
| Search | `/search` | Yes | | |
| Discover | `/discover` | Yes | | |
| Saved posts, Watchlist | `/dashboard` (saved), `/watchlist` | Yes | | |
| Collections (own, shared, explore) | `/collections`, `/collections/explore`, `/c/{token}` | Yes | | |
| Notifications | `/notifications` | Yes | | |
| Settings, profile, account deletion | `/settings` | Yes | | |
| For You | `/for-you` | | Yes | |
| Pulse, Leaderboard | `/pulse`, `/leaderboard` | | Yes | |
| Radar | `/radar` | | Yes | |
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
- [ ] Confirm bundle ID / application ID (`com.followly.app` proposed) and app display name
- [ ] Confirm where the Flutter code lives: a new repository `followly-mobile` (recommended) or a `mobile/` folder in this repository
- [ ] Minimum OS versions: Android 7.0 (API 24) and iOS 15 proposed
- [ ] Design source: reuse the web gold theme and Phase A layout, or new mobile mockups (Figma)
- [ ] Confirm the bottom tab bar: Feed, Discover, Search, Notifications, Me (proposed; it follows the web phone tab bar)
- [ ] Analytics and crash reporting: Firebase Analytics and Crashlytics proposed

### Design
- [ ] Screen list and navigation map for v1
- [ ] Mobile mockups for the v1 screens (light and dark)
- [ ] App icon, splash screen, store screenshots style

---

## Phase 1: API foundation

**Estimate:** 1 week.

- [ ] Create `routes/api_v1.php`, loaded under the `/api/v1` prefix with the `api` middleware
- [ ] Add the `mobile` token ability and the `auth:sanctum` + `abilities:mobile` middleware group
- [ ] Rate limiters: `mobile-auth` (per email + IP) and `mobile-api` (per user)
- [ ] Controllers in `App\Http\Controllers\Api\V1`, Form Requests in `App\Http\Requests\Api\V1`
- [ ] One JSON error format for every error (`message`, `errors`, `code`), including 401, 403, 404, 422, 429 and 500
- [ ] Return the API's 401 JSON for unauthenticated `/api/*` requests, never a redirect to `/login`
- [ ] Cursor pagination helper (`data`, `meta.next_cursor`, `meta.has_more`) for feeds and lists
- [ ] API Resources for the shared shapes: `UserResource`, `InfluencerResource` (compact and full), `InfluencerAccountResource`, `PostResource`, `TopicResource`, `CollectionResource`, `NotificationResource`
- [ ] Image URLs: absolute, signed `img` route for remote images, with thumbnail sizes where Glide supports them
- [ ] Dates as ISO 8601 UTC; counts as integers; enums as their string values
- [ ] Locale header (`Accept-Language`) passed to `SetLocale`, so Arabic can be switched on later
- [ ] `GET /api/v1/app/config`: minimum supported app version per platform, feature flags, store links, support and legal URLs
- [ ] Tests: base API test helpers (`actingAsMobile()`), error format tests

---

## Phase 2: Authentication API

**Estimate:** 1 week.

- [ ] `POST /auth/register`: name, email, password, device name → user + token
- [ ] `POST /auth/login`: email, password, device name → user + token
- [ ] `POST /auth/google`: Google ID token from the app → verified with Google → find or create the user (reuse `SocialLoginController` rules) → token
- [ ] `POST /auth/apple`: Apple identity token + nonce (+ name on first sign-in) → verified with Apple's keys → find or create the user → token
- [ ] Link a social login to an existing account with the same verified email, as the web does
- [ ] `POST /auth/forgot-password`: sends the normal reset email; the link opens the web reset page
- [ ] `POST /auth/email/resend` and `email_verified_at` in the user payload
- [ ] `POST /auth/logout`: deletes the current token and its device push registration
- [ ] `GET /me`: the signed-in user with settings summary and counts
- [ ] Token naming per device; list and revoke sessions (`GET /me/sessions`, `DELETE /me/sessions/{id}`)
- [ ] Tests: each flow, wrong password, throttling, invalid Google and Apple tokens, social account linking

---

## Phase 3: Core content API

**Estimate:** 1.5 weeks.

### Feed and posts
- [ ] `GET /feed`: the My Feed posts, same rules as `/dashboard` (platform filter, sort, collection scope, show everything), cursor paginated
- [ ] `GET /posts/{post}`: post detail with creator, platform, media, counts, AI summary and topics when present
- [ ] `POST /posts/{post}/hide` and `DELETE /posts/{post}/hide`
- [ ] `GET /feed/updates-since?cursor=`: count of new posts, for the "new posts" pill

### Creators
- [ ] `GET /influencers/{influencer}`: profile, accounts per platform, stats, follow state
- [ ] `GET /influencers/{influencer}/posts`: paginated, platform filter
- [ ] `GET /influencers/{influencer}/related`
- [ ] `GET /me/influencers`: My Creators with search, platform and category filters
- [ ] `POST /influencers/{influencer}/follow` (optional account IDs) and `DELETE /influencers/{influencer}/follow`, using `User::follow()` / `unfollow()`
- [ ] `PATCH /influencers/{influencer}/follow`: per-creator notification switches and followed accounts

### Add Creator
- [ ] `POST /influencers/lookup`: platform + handle or URL → found accounts (same logic as `/influencers/add`)
- [ ] `POST /influencers/track`: start tracking the selected accounts, returns the creator and sync status
- [ ] `GET /influencers/{influencer}/sync-status`: so the app can show "syncing…" until the first posts arrive

### Search and Discover
- [ ] `GET /search?q=&type=`: creators, posts and topics through `GlobalSearch`
- [ ] `GET /discover`: the Discover tabs (trending, new, by category, by country) through `TrendingRanker`
- [ ] `GET /categories` and `GET /topics`
- [ ] `GET /countries`: for the Discover filter (cached)

### Tests
- [ ] Feed visibility and filters match the web page for the same user
- [ ] Follow / unfollow / track flows, guest and other-user access refused

---

## Phase 4: Personal API

**Estimate:** 1 week.

### Saved and watchlist
- [ ] `GET /me/saved`, `POST /posts/{post}/save`, `DELETE /posts/{post}/save`
- [ ] `GET /me/watchlist`, `POST /influencers/{influencer}/watchlist`, `DELETE /influencers/{influencer}/watchlist`

### Collections
- [ ] `GET /me/collections`, `POST /collections`, `PATCH /collections/{collection}`, `DELETE /collections/{collection}` (through `CollectionPolicy`)
- [ ] Add and remove creators in a collection
- [ ] Share / unshare / make public, returning the share link (`/c/{token}`)
- [ ] `GET /collections/explore` and `GET /collections/shared/{token}`
- [ ] Follow a collection and "follow all" its creators

### Notifications and push
- [ ] `GET /notifications` (paginated), `POST /notifications/{id}/read`, `POST /notifications/read-all`, `GET /notifications/unread-count`
- [ ] `POST /devices` and `DELETE /devices`: register the FCM/APNs token with `android` or `ios`, linked to the current access token
- [ ] Every push carries a `type` and target (`post`, `influencer`, `collection`, `notification`) so the app can open the right screen
- [ ] Confirm `PushSender` sends phone pushes for new posts, keyword/Radar alerts and the digest, and respects `PUSH_MAX_PER_HOUR` and user preferences

### Settings and account
- [ ] `GET /me/settings` and `PATCH /me/settings`: notification preferences, email digest frequency, alert switches
- [ ] `PATCH /me/profile`: name, username, bio, location; `POST /me/avatar`, `DELETE /me/avatar`, `POST /me/banner`, `DELETE /me/banner`
- [ ] `PUT /me/password` (not shown for social-only accounts)
- [ ] `DELETE /me`: account deletion with password or recent sign-in check, same cleanup as the web (required by Apple and Google)

### Tests
- [ ] Each endpoint: owner allowed, other users refused, validation errors

---

## Phase 5: API docs, tests, hardening and deploy

**Estimate:** 0.5–1 week.

- [ ] Scramble docs cover `/api/v1` with grouped tags; export `api.json` for the app team
- [ ] Postman (or Bruno) collection and environment for local, staging and production
- [ ] Full Pest suite green; add a contract test that every v1 endpoint returns the documented shape
- [ ] N+1 check on feed, creator and Discover endpoints (eager loading, `preventLazyLoading` in tests)
- [ ] Response caching where the web already caches (Discover, categories, countries)
- [ ] Security review: authorization on every route, throttles, no private fields in resources, token abilities
- [ ] Logging of API errors with the app version (`X-App-Version` header) and platform
- [ ] Staging server with the API and test accounts for the app team and store reviewers
- [ ] Deploy to production (follow the readme deploy checklist; `php artisan migrate --force` if new tables)

---

## Phase 6: Flutter project setup and design system

**Estimate:** 1–1.5 weeks. Can start during Phase 3.

```bash
flutter create --org com.followly --project-name followly --platforms=android,ios followly-mobile
```

- [ ] Create the project; set application ID and bundle ID; app name; minimum OS versions
- [ ] Flavors / build configs: `dev`, `staging`, `prod` (API base URL, Firebase files, app name suffix)
- [ ] Folder structure by feature (`lib/features/<feature>/{data,domain,ui}`), shared `lib/core`
- [ ] Packages: Riverpod, go_router, dio, freezed, json_serializable, flutter_secure_storage, cached_network_image, intl, firebase_core, firebase_messaging, flutter_local_notifications, firebase_crashlytics, app_links, url_launcher, share_plus
- [ ] API client: dio with base URL, bearer token, `Accept-Language`, `X-App-Version`, error mapping to one `ApiError` type, automatic sign-out on 401
- [ ] Models generated from the API shapes (freezed + json_serializable)
- [ ] Cursor pagination helper and reusable infinite list widget with pull-to-refresh
- [ ] Theme: Followly gold palette, typography, light and dark modes, spacing tokens
- [ ] Shared widgets: post card, creator card, platform icon, verified badge, empty state, error state with retry, skeleton loaders, buttons, inputs
- [ ] Localization setup with ARB files (English only in v1)
- [ ] Linting (`flutter_lints` or `very_good_analysis`), formatting, unit test setup
- [ ] CI: analyze, test and build on every push (GitHub Actions; Codemagic or a macOS runner for iOS builds)
- [ ] Forced update check through `GET /app/config`

---

## Phase 7: App sign-in and onboarding

**Estimate:** 1 week.

- [ ] Splash: read the stored token, load `/me`, go to the feed or sign-in
- [ ] Sign in with email and password
- [ ] Register
- [ ] Forgot password (sends the email; reset happens on the web)
- [ ] Sign in with Google (Android and iOS)
- [ ] Sign in with Apple (iOS; Android through the web flow, or hidden on Android)
- [ ] Email verification reminder banner with resend
- [ ] Onboarding for new users: pick categories, follow suggested creators (Discover data), allow notifications
- [ ] Sign out (deletes token and push registration)
- [ ] Secure token storage; clear all cached data on sign-out

---

## Phase 8: App core screens

**Estimate:** 2.5–3 weeks.

- [ ] Bottom tab bar shell: Feed, Discover, Search, Notifications, Me
- [ ] **My Feed:** infinite list, platform filter chips, sort, collection scope, new-posts pill, pull-to-refresh, empty state that leads to Discover
- [ ] **Post detail:** media (image, carousel, video thumbnail that opens the platform), caption, counts, AI summary and topics, open on platform, share, save, hide
- [ ] **Creator profile:** header, stats, platform accounts, follow / unfollow, notification switches, posts tab with platform filter, about tab, related creators
- [ ] **My Creators:** list with search and filters, unfollow, open profile
- [ ] **Add Creator:** platform picker, handle or URL input, results, pick accounts, start tracking, syncing state
- [ ] **Search:** debounced search, tabs for creators, posts and topics, recent searches
- [ ] **Discover:** trending, new, categories, country filter, follow from the card
- [ ] Open links in the platform app when installed, otherwise in an in-app browser
- [ ] Widget tests for the feed, creator profile and follow flow

---

## Phase 9: App personal screens, push and deep links

**Estimate:** 2 weeks.

- [ ] **Saved posts** and **Watchlist**
- [ ] **Collections:** my collections, create, edit, delete, add or remove creators, share link and QR code, make public, explore public collections, open a shared collection, follow all
- [ ] **Notifications:** list, unread badge on the tab, mark read, mark all read, open target
- [ ] **Me / Settings:** profile edit (name, username, bio, location, avatar, banner), notification preferences, email digest, change password, sessions list, privacy policy, terms, contact, app version
- [ ] **Delete account** flow with confirmation
- [ ] Push: ask permission at the right moment, register the token after sign-in and on token refresh, show pushes in the foreground, open the right screen from a tapped push (app closed, in background, in foreground)
- [ ] Android notification channels (new posts, alerts, digest)
- [ ] Deep links / universal links for `/influencers/{slug}`, `/c/{token}`, `/f/{token}`, `/u/{username}`, posts
- [ ] Laravel: serve `/.well-known/apple-app-site-association` and `/.well-known/assetlinks.json`
- [ ] Share sheet from posts, creators and collections uses the web URLs, so they open the app when installed

---

## Phase 10: QA, store preparation and release of v1

**Estimate:** 1–2 weeks, plus review waiting time.

### QA
- [ ] Test plan covering every v1 screen and flow, on real devices (small and large Android, iPhone SE size, latest iPhone)
- [ ] Test on slow and no network; error and retry states everywhere
- [ ] Dark mode, large text / accessibility sizes, screen reader labels on main actions
- [ ] Performance: feed scroll at 60 fps, image memory, cold start time
- [ ] Crashlytics receiving reports from staging builds
- [ ] Internal testing: TestFlight and Play internal testing track with the client

### Store preparation
- [ ] App Store listing: name, subtitle, description, keywords, screenshots (6.7" and 5.5" iPhone), app preview optional, support and privacy URLs
- [ ] App Store privacy "nutrition labels" and Google Play Data safety form
- [ ] iOS privacy manifest (`PrivacyInfo.xcprivacy`) for the app and its packages
- [ ] Google Play: content rating, target audience, account deletion URL (`/data-deletion`), feature graphic
- [ ] Reviewer demo account on production with followed creators, and review notes
- [ ] Release signing: Android upload key (stored safely), iOS distribution certificate and profiles
- [ ] Confirm the privacy policy and terms mention the mobile app and push notifications

### Release
- [ ] Submit iOS for review; fix any rejection
- [ ] Play closed testing (new personal accounts need 12 testers for 14 days; organization accounts do not) → production with staged rollout
- [ ] Monitor crashes, API errors and reviews for the first two weeks
- [ ] Tag the API and app versions; update `readme.md` with mobile release notes

---

## Phase 11: v1.1 (Pulse, Leaderboard, Radar, AI Intelligence, For You)

**Estimate:** 3–4 weeks.

### API
- [ ] `GET /for-you` through `Recommendations`
- [ ] `GET /pulse` through `Pulse` (cached like the web)
- [ ] `GET /leaderboard` with period and category filters through `LeaderboardRanker`
- [ ] Radar: `GET /radars`, `POST /radars`, `PATCH /radars/{radar}`, `DELETE /radars/{radar}`, `GET /radar/alerts`, `GET /radar/spiking`, preferences
- [ ] AI: `GET /intelligence/briefing` (Daily Briefing), `GET /intelligence` (topics and summaries), respecting the AI pause and budget
- [ ] Tests for each

### App
- [ ] For You tab or section on the feed
- [ ] Pulse screen
- [ ] Leaderboard screen
- [ ] Radar: list, add / rename / toggle / remove, alerts, breaking-alert push handling
- [ ] AI Intelligence and Daily Briefing screen; optional morning briefing push
- [ ] Store update release

---

## Phase 12: v1.2 (Community, Smart Feeds, Calendar, Compare, profiles, SmartLink)

**Estimate:** 3–4 weeks.

### API
- [ ] Community: `GET /community`, `GET /community/{topic}`
- [ ] Smart Feeds: list, create, edit, delete, share, `GET /feeds/shared/{token}`
- [ ] `GET /calendar` (creator activity calendar)
- [ ] `GET /compare?influencers[]=` with the AI takeaway
- [ ] User profiles: `GET /users/{username}`, follow and unfollow users, followers and following lists
- [ ] SmartLink, Timeline and Analytics endpoints
- [ ] Tests for each

### App
- [ ] Community screens
- [ ] Smart Feeds screens and shared feed deep link
- [ ] Calendar screen
- [ ] Compare screen
- [ ] User profile screen and following users
- [ ] SmartLink, Timeline and Analytics screens
- [ ] Store update release

---

## Later (not planned yet)

- [ ] Arabic and RTL in the app
- [ ] Offline cache of the last feed
- [ ] Home screen widgets (iOS WidgetKit, Android Glance)
- [ ] Huawei AppGallery build with HMS push
- [ ] Tablet layouts
- [ ] Paid plans (App Store and Play billing)
