# Followly Phase 3 Plan

**Goal:** add new platforms through their official APIs (X, TikTok, LinkedIn and Facebook use Apify), and build the 13 Phase 3 features from the client's mockups (SmartLink, AI Intelligence, Personalized, Community, Collections and profiles, Pulse, Leaderboard, Radar, Calendar, Compare, Notifications, Discover, Shareable Feeds). Finish what is left of Phase 2 first.

**Stack (unchanged):** Laravel, Livewire with Volt, Flux UI, Tailwind, Filament (admin), MySQL, queues and the scheduler.

**Data sources:**
- Official APIs: YouTube (already live), Instagram, Threads, Apple Podcasts, Spotify.
- Apify: **X, TikTok, LinkedIn and Facebook** (Facebook moves to the Graph API only if Meta approves PPCA). Instagram is fully off Apify (2026-12-08).

**Reuse, do not rebuild:** `PlatformDriver` contract and `PlatformManager`, `SyncAccountProfile` / `SyncAccountPosts` jobs, `SmartLink`, `SmartFeed`, `TrendingRanker`, `GlobalSearch`, `KeywordAlert` + `KeywordAlertNotification`, `Collection` (already has `is_public` and `share_token`), `influencer-analytics`, `influencer-timeline`, `CreatorReport`, the gold theme and the Phase A layout, inline SVG charts (no chart library).

Legend: `[x]` done · `[ ]` to do

## Progress

- [ ] Phase 0: Decisions, API accounts and app reviews
- [ ] Phase 1: Finish Phase 2 (client item 14)
- [x] Phase 2: Platform drivers (4 official APIs + LinkedIn and Facebook on Apify)
- [x] Phase 3: Database groundwork
- [x] Phase 4: SmartLink across all platforms (item 1)
- [x] Phase 5: AI layer (topics, summaries) and AI Intelligence page (item 2)
- [x] Phase 6: Personalized Experience and Followly Discover (items 3, 12)
- [x] Phase 7: Followly Pulse and Creator Leaderboard (items 6, 7)
- [x] Phase 8: Community Feeds (item 4)
- [x] Phase 9: User profiles, Public Collections and Shareable Smart Feeds (items 5, 13)
- [x] Phase 10: Followly Radar and Smart Notifications (items 8, 11)
- [x] Phase 11: Creator Activity Calendar and Creator Compare (items 9, 10)
- [ ] Phase 12: Navigation, admin, mobile check, tests and launch

**Build order:** Phase 0 starts on day one, because Meta app reviews take weeks. Phase 1 runs while we wait. Phase 3 must come before Phases 4 to 11. Phase 5 (topics) must come before Phases 6, 7 and 8. Phases 9, 10 and 11 do not depend on each other and can be built in parallel. Drivers in Phase 2 can be added one by one as each review is approved; every feature works with whatever platforms are live.

---

## Phase 0: Decisions, API accounts and app reviews

### What each official API can really give us

This is the most important part of the plan. Most platforms do **not** let an app read any creator's public posts. The table shows what is possible.

| Platform | Official API | Read any public creator? | What we get | Approval needed |
|---|---|---|---|---|
| Facebook | Graph API (Pages) | Only with **Page Public Content Access** (PPCA) | Page name, picture, followers, public posts, reactions and comments counts | Meta App Review for PPCA + Business Verification. Hard to get; Meta often refuses it → **Apify until approved** |
| Instagram | Graph API **Business Discovery** | Yes, but only **Business and Creator** accounts (most influencers) | Followers, media count, recent posts, likes, comments, captions, links. No views for most posts | Meta App Review (`instagram_basic`, `pages_show_list`, `pages_read_engagement`) + Business Verification. We need our own Instagram Business account linked to a Facebook Page |
| Threads | Threads API (`threads_profile_discovery`, `threads_keyword_search`) | Yes, public profiles | Profile, followers, recent posts, likes, replies, reposts, views | Meta App Review |
| LinkedIn | Community Management API | **No.** Only pages you admin | Nothing for other people's profiles or posts → **use Apify** | None (Apify) |
| Apple Podcasts | iTunes Search + Lookup API, then the show's RSS feed | Yes | Show name, artwork, category, episode list with dates and links | None (no key). About 20 calls a minute. No follower or play counts exist |
| Spotify | Web API (client credentials) | Yes, podcasts and artists | Shows, episodes, artists (followers, popularity) | Developer app. Dev mode has user and endpoint limits that Spotify has tightened since 2024; check before building |
| TikTok | Display API (Login Kit) / Research API | **No.** Display API reads only accounts that log in to us. Research API is for academic researchers only | Only for creators who connect their own TikTok | TikTok app review |

### Decisions

- [x] **TikTok:** stays on Apify (the official API cannot read creators who have not connected their account).
- [x] **LinkedIn:** use Apify (no official way to read other people's posts).
- [x] **Facebook:** apply for PPCA, but build on Apify first so Facebook works without waiting for Meta. Switch to the Graph API only if PPCA is approved; if refused, stay on Apify.
- [x] **Instagram:** move to Business Discovery for Business and Creator accounts; personal accounts are not supported (the Apify fallback was removed on 2026-12-08).
- [ ] **Apple Podcasts and Spotify:** these are podcasts and music, not posts. Agree that an episode is a post (`type = episode`), and that "followers" is empty for Apple and comes from Spotify only for artists.
- [x] **AI provider:** OpenAI API. A small, cheap model for per-post topic tags and short summaries (high volume), a stronger model for the Daily Briefing and Compare takeaway. Model names live in `.env` (`OPENAI_SMALL_MODEL`, `OPENAI_LARGE_MODEL`), picked from OpenAI's current list when building. Monthly budget cap `OPENAI_MONTHLY_BUDGET_USD`, like `APIFY_MONTHLY_BUDGET_USD`.
- [x] **Community Feeds scope:** topic feeds built from creator posts only. User posts, polls, comments and contributor points from the mockup are out of Phase 3.
- [ ] **Navigation:** the mockups mix a top bar and a sidebar. Keep the Phase A sidebar and add the new pages to it, grouped (Feed, Intelligence, Discover, Community, Tools).
- [ ] **Leaderboard ranking:** combined followers across platforms by default, with engagement rate as a second tab. Only verified metrics (from APIs, not estimates).
- [ ] **Languages:** do AI summaries follow the user's site language (English and Arabic)?

### Accounts and keys

- [ ] Meta developer app (Business type) and Meta Business Verification
- [ ] Facebook Page + Instagram Business account owned by Followly, linked together (Business Discovery reads through it)
- [ ] Submit Meta App Review: Instagram Business Discovery, Threads profile discovery and keyword search, Facebook PPCA. Each needs a screencast and a privacy policy URL (`/privacy` exists)
- [ ] Spotify developer app (client ID and secret)
- [ ] OpenAI API key (organisation account with a usage limit set on OpenAI's side too)
- [ ] Add all keys to `.env.example` and `config/services.php`

---

## Phase 1: Finish Phase 2 (client item 14)

Client: "Fix Creator Analytics, Watchlist, My Feed, Timeline, Explore Influencers, search, sorting, notifications, cross-platform synchronization, creator links, and account functionality."

- [ ] Get the client's list of broken things, with screenshots or steps, and turn each into a checkbox here
- [x] UI redesign Phase G: Search, Discover, Notifications and Settings restyle
- [x] UI redesign Phase H: mobile check, tests and push
- [x] Go through each page on desktop and mobile: Creator Analytics, Watchlist, My Feed, Timeline, Explore Influencers, Search, Notifications, Settings (12 pages load, no sideways scroll at 375px)
- [x] Check every sort option on every list works and is kept in the URL (My Influencers filters were not; fixed with a test)
- [x] Sync health: find accounts stuck in a failed state, check `SyncStatus` handling and retries, check the `CheckHealth` alerts fire (stuck "syncing" retried after 1 hour, failed after `failed_retry_hours`; local failures are demo seed accounts with fake ids)
- [x] Creator links: every platform icon opens the right profile (`Platform::profileUrl`) (checked YouTube, Instagram, TikTok and X on the About tab)
- [ ] Account: register, login, Google and Apple login, password set and reset, email verify, delete account (covered by the auth tests; Google and Apple still need a live check on staging)
- [ ] Fix all found bugs, each with a test

---

## Phase 2: Platform drivers (4 official APIs + LinkedIn and Facebook on Apify)

Each driver implements the existing `PlatformDriver` contract (`resolve`, `fetchProfile`, `fetchRecentPosts`) and returns `AccountData` / `PostData`, so syncing, the admin "Add from link" action and the feed work without changes.

**Built and tested with recorded responses. Not yet tried against the live APIs:** that needs the keys from Phase 0 (Meta, Threads, Spotify) and an Apify test run for LinkedIn and Facebook.

### Shared

- [x] Add `Facebook`, `Threads`, `LinkedIn`, `Spotify`, `ApplePodcasts` to the `Platform` enum: label, colour, `profileUrl`, `hosts`
- [x] Add `episode` to `PostType` (counts as "Other" in the analytics content breakdown)
- [x] Per-platform rate limit, sync minutes and max in `.env.example` and `config/platforms.php`
- [x] Bare usernames are only guessed on YouTube, Instagram, TikTok, X and Threads (`Platform::guessesHandle`); LinkedIn and Facebook guesses would each cost an Apify run, podcasts have no usernames
- [x] Shared `Driver::getJson()` (throttle, retries, 404 → not found, 429 → rate limited) and `Meta\MetaRequests` (reads Meta's 400 errors: bad token throws, rate limit throws, anything else = account cannot be read)
- [x] ~~Threads token renewal~~: removed on 2026-12-09 when Threads moved to Apify (Meta App Review needs a registered company). Instagram uses a Meta System User token, which does not expire
- [x] Daily profile refresh (`platforms:sync profiles`) now also covers Instagram (Graph) and Apple Podcasts; Apify runs return the profile with every post sync
- [x] Platform icons for the new platforms
- [x] Tests with recorded API responses for every driver (`tests/Feature/Platforms/NewPlatformDriversTest.php`)

### Drivers

- [x] **Instagram** (`Meta\InstagramGraphDriver`): Business Discovery, needs `META_ACCESS_TOKEN` and `META_INSTAGRAM_USER_ID` (verified live on 2026-12-08)
- [x] ~~Personal Instagram accounts through Apify~~: removed on 2026-12-08; accounts Business Discovery cannot read are reported as not found, and the `via` column is dropped
- [x] **Threads** (`Apify\ThreadsDriver`, actor `automation-lab/threads-scraper`): moved off the Threads API on 2026-12-09, because `threads_profile_discovery` needs Meta App Review and that needs a registered company. Followers, verified, bio, and posts with likes, replies and reposts; replies and reposts are left out
- [x] **Facebook** (`Apify\FacebookDriver`, actor `apify/facebook-posts-scraper`): pages and public profiles. The actor gives no follower count, and a page with no recent posts is not found
- [ ] **Facebook Graph** (only if PPCA is approved): page lookup, page fields, `/posts` with reactions and comments summaries; then switch Facebook from Apify to it
- [x] **Apple Podcasts** (`ApplePodcasts\ApplePodcastsDriver`): one iTunes Lookup call returns the show and its latest episodes (no RSS parsing needed). Apple publishes no follower or play counts
- [x] **Spotify** (`Apify\SpotifyDriver`, actor `foxlabs/spotify-podcast-scraper`): moved off the Web API on 2026-12-09 (it needs the app owner on Spotify Premium). Podcast shows found by link, episodes with date and duration; no follower counts
- [x] **TikTok**: stays on `Apify\TikTokDriver`, no change
- [x] **LinkedIn** (`Apify\LinkedInDriver`, actor `harvestapi/linkedin-profile-posts`, no cookies, about $1.50 per 1,000 posts): personal profiles. No follower count; company pages need a second actor (`harvestapi/linkedin-company-posts`), add when asked
- [x] **X**: stays on Apify, no change
- [x] Admin: the existing platform status widget lists every platform's last success and errors automatically
- [ ] Live check with real keys: add one creator per new platform on staging and run a sync

---

## Phase 3: Database groundwork

One migration batch for Phases 4 to 11.

- [x] `topics` table (`id`, `name`, `slug`, `icon`, `is_featured`): own `topics` table and `Topic` model, not `Taxonomy`. AI tagging creates topics in bulk, and the taxonomy package rewrites its nested set (lft/rgt) on every insert; categories stay in `taxonomies`
- [x] `post_topic` (post_id, topic_id) and `influencer_topic` (influencer_id, topic_id, weight)
- [x] `posts.summary` (text, nullable), `posts.summarized_at`, `posts.hashtags` (json)
- [x] `topic_follows` (user_id, topic_id)
- [x] `user_preferences` json on `users`: interests, content mix (followed / balanced / discovery), freshness (latest / relevant), post types, platforms, language
- [x] `users.username` (unique), `users.bio`, `users.is_public`, avatar through media library (the existing `users` media collection, no column)
- [x] `collection_follows` (user_id, collection_id), `collections.cover`, `collections.followers_count`, `collections.featured_at`. The cover was already in the media library (`cover` collection), so no column
- [x] `smart_feeds` (user_id, name, description, rules json: creators, topics, platforms, keywords; is_public, share_token, followers_count) and `smart_feed_follows`
- [x] `radars` (user_id, type: creator / keyword / topic, target, platforms json, enabled) — merge with `keyword_alerts` (migrate rows, keep one table). Done: rows keep their ids as `type = keyword` radars, `keyword` became `target`, `KeywordAlert` is gone and `User::keywordAlerts()` is now the keyword radars (`RadarType` enum)
- [x] `ai_briefings` (user_id, date, content json, created_at)
- [x] `ai_usage` (date, model, input_tokens, output_tokens, cost_usd) for the budget cap: one row per day per model (unique), added to after each call
- [x] Indexes for the new queries (posts by topic and date, influencers by country / category / platform): `post_topic` keyed topic first, `influencers (country_id | category_id, followers_count)`, `influencer_accounts (platform, followers)`. Tests: `tests/Feature/Models/Phase3GroundworkTest.php`

---

## Phase 4: SmartLink across all platforms (client item 1)

`SmartLink` already groups posts by the same creator within 24 hours with a shared link or 80% similar captions. Extend it, do not replace it.

- [x] Run it for every new platform (Facebook, Threads, LinkedIn, Spotify, Apple Podcasts): every driver stores posts through `AccountSyncer`, which fires `PostsSynced` → `GroupNewPosts`; `SmartLink` itself is platform-agnostic
- [x] Title match for podcasts and video: same episode on Spotify, Apple and YouTube (when either post is `PostType::Episode`, titles at least 80% similar)
- [x] Optional AI check for close calls only (similarity 60–80%), so most grouping stays free: `SmartLink::aiSaysSameStory()` asks the small OpenAI model, and says no when AI is off
- [x] SmartLink page (`/smartlink`) like the mockup: stats (total posts, groups, duplicates merged), "Group similar posts" switch, filters by creator, topic and platform, grouped card with every source and "Open on …"
- [x] "Paste a post link" box: find the creator and the post, add the creator if needed (reuse `AccountFinder`). Finds a stored post by permalink; a known creator without that post gets a "not synced yet" note; an unknown one goes to the Add page (`/influencers/add?q=<link>`, which runs `InfluencerLookup` / `AccountFinder`)
- [x] Re-run `BackfillSmartLink` for existing posts: `posts:smartlink` uses the same `SmartLink::group()`, so it applies the new rules. **Run `php artisan posts:smartlink` on production after deploying Phase 4**
- [x] Tests: cross-platform group, podcast episode on 3 platforms, no false group across creators (`tests/Feature/Feed/SmartLinkTest.php`, with the page and its filters)

---

## Phase 5: AI layer and AI Intelligence page (client item 2)

### AI layer (used by Phases 6–11)

- [x] `App\AI\OpenAI` client (plain Laravel `Http`, no SDK needed): one place for calls, structured JSON output, retries, token counting, budget check, `ai_usage` log
- [x] Queue job `TagPost`: after `PostsSynced`, batch new posts → topics, hashtags and a one-line summary (small model). Skip posts with no text
- [x] Creator topic weights from their tagged posts (nightly)
- [x] Admin: AI spend this month, budget, pause switch; email when budget is reached (like `ApifyBudgetReached`)

### AI Intelligence page (`/intelligence`)

- [x] **AI Daily Briefing:** each morning, per user, the main stories from followed creators, grouped by topic, with links to the posts. Generated by a scheduled job, stored in `ai_briefings`, sent in the email digest too
- [x] **Smart Catch-Up:** "since your last visit" (use `user_activity_days`): new posts, key updates, creator alerts, and a short summary
- [x] **Summarized posts:** list with the AI one-line summary and topic badge
- [x] **Topic Highlights:** top topics among followed creators with post counts and "Trending / Hot / Rising"
- [x] **Creator Compare preview:** what 3 creators said about one topic + a key takeaway (full Compare in Phase 11)
- [x] Personalize AI: my topics, followed creators, summary style (short / detailed), digest schedule
- [ ] "Play Summary" (audio) is left out unless the client asks — needs a text-to-speech service

---

## Phase 6: Personalized Experience and Followly Discover (client items 3, 12)

### Personalized (`/for-you`)

- [x] Onboarding: pick topics and a few creators after sign-up
- [x] Smart Feed: extend `SmartFeed` scoring with topic match, content mix (followed vs. discovery) and freshness setting; filters All / Following / Recommended / Topics; list and grid view
- [x] "Your Personalized Profile" match % = share of recent feed posts that match the user's interests
- [x] Recommendations: creators who share topics with the user's followed creators and are followed by similar users; hide already followed
- [x] Keyword Alerts panel (links to Radar)
- [x] Topic Preferences: follow / unfollow topics, add topic
- [x] Recommendation Controls: content mix, freshness, post types, saved to `user_preferences`

### Followly Discover (`/discover`, replaces `/explore`)

- [x] Search creators, topics and interests (reuse `GlobalSearch`)
- [x] Tabs: Suggested Creators (from recommendations), Popular Topics, Trending Now
- [x] Follow from the card
- [x] Redirect `/explore` to `/discover`
- [x] Tests: recommendations exclude followed creators, preferences change the feed order

---

## Phase 7: Followly Pulse and Creator Leaderboard (client items 6, 7)

### Followly Pulse (`/pulse`)

- [x] Pulse header: new posts, active creators, change vs. last 24h, countries
- [x] Trending Topics: posts per topic now vs. the previous period, % change, small inline SVG sparkline
- [x] Popular Posts (last 24 hours): highest engagement compared with each creator's usual
- [x] Rising Creators: reuse `TrendingRanker` growth
- [x] Real-Time Activity: latest syncs ("@MrBeast uploaded a video on YouTube", 20s ago); Livewire polling, no websockets
- [x] Filters: platform, category, country, language, time range
- [x] Global Trend Map: interest by country from creators' `country_id` (simple list with flags; map image only if time allows)
- [x] Cache Pulse numbers for 5 minutes

### Creator Leaderboard (`/leaderboard`)

- [x] Tabs: Top Creators, Top Collections, Top Topics
- [x] Filters: Worldwide / country, category, platform
- [x] Sort: combined followers, engagement rate, growth (7 / 30 days)
- [x] Only verified metrics; platforms without follower counts (Apple Podcasts) are left out of follower rankings
- [x] Nightly job writes ranks so the page is one indexed query (extend `RankInfluencers`)

---

## Phase 8: Community Feeds (client item 4)

Creator posts only (Phase 0 decision). No user posts, polls or comments.

- [x] `/community`: topic tiles with follower counts and Follow buttons
- [x] Topic page `/community/{topic}`: feed of creator posts in that topic; tabs Community Feed, Creator Updates, Trending, Collections
- [x] Topic overview: followers, posts, active creators; Top creators in this topic
- [x] Trending Discussions: most-engaged posts / stories in the topic
- [x] "My Followed Topics" with Manage
- [x] "Suggest a topic" form → admin review in Filament

---

## Phase 9: User profiles, Public Collections and Shareable Smart Feeds (client items 5, 13)

### User profiles

- [x] Public profile `/u/{username}`: avatar, bio, location, joined date, interest badges, collections, shared feeds, followers / following counts
- [x] Follow other users; Similar Curators
- [x] Public / private profile switch in Settings
- [x] Share profile link and QR code (reuse `chillerlan/php-qrcode`)

### Public Collections (`/collections/explore`)

- [x] Featured collections (admin picks), popular, recently shared
- [x] Browse by topic; sort: most followed, trending, recently updated, most saved
- [x] Follow / save a collection; the creators in it appear in a "Followed collections" feed filter
- [x] Collection cover image

### Shareable Smart Feeds (`/feeds`)

- [x] Create a feed from rules: creators, topics, platforms, keywords
- [x] My Feeds / Popular Feeds
- [x] Public link `/f/{token}` works for guests (like `/c/{token}`), with Open Graph image for WhatsApp and X previews
- [x] Copy link, share to WhatsApp and X
- [x] Follow a feed; owner can edit, unpublish or delete
- [x] Tests: private feed link returns 404, guest can view a public feed

---

## Phase 10: Followly Radar and Smart Notifications (client items 8, 11)

### Followly Radar (`/radar`, takes over `/alerts`)

- [x] Watch creators, keywords and topics, per platform
- [x] Tabs: All Alerts, Creators, Topics, Keywords
- [x] "Breaking" flag: a post far above the creator's usual engagement, or a topic suddenly spiking
- [x] Add Alert dialog
- [x] Redirect `/alerts` to `/radar`; move existing keyword alerts

### Smart Notifications

- [x] One matcher after each sync: followed creator posts, Radar keywords, topic updates, breaking alerts (extend `KeywordAlertNotification` / `NewPostNotification`)
- [x] Per-type preferences: in-app, email, push (mobile / watch already use `SendPush`), and quiet hours
- [x] Batch: never more than N push notifications an hour; the rest go into the digest
- [x] Notification history page with filters and mark all read (exists; add types and filters)
- [x] Tests: no duplicate alert when one post matches two rules

---

## Phase 11: Creator Activity Calendar and Creator Compare (client items 9, 10)

### Calendar (`/calendar`)

- [x] Month, week and day views of posts by followed creators, coloured dots per platform
- [x] Filters: creators, platforms, collection
- [x] Upcoming activity: scheduled YouTube premieres / live streams where the API gives a start time; otherwise only past posts (no guessing)
- [x] Click a day → that day's posts

### Compare (`/compare`)

- [x] Pick 2–5 creators (search + add)
- [x] Period: 7 / 30 / 90 days
- [x] Rows: total posts, posting frequency, total views, average engagement, top topics, platforms
- [x] "Not available" where a platform has no metric, never 0
- [x] AI key takeaway (large model), cached per creator set and period
- [x] Share comparison link

---

## Phase 12: Navigation, admin, mobile check, tests and launch

- [x] Sidebar groups with the new pages; mobile bottom bar keeps the 5 main ones
  - Groups: top (My Feed, For You, Watchlist, Radar, Search), Explore, Organize, Insights, then Settings. Phone tab bar: My Feed, For You, Discover, Radar, Collections.
- [x] Admin: topics, featured collections and feeds, suggested topics, AI usage, platform status
  - New: Topics, Smart Feeds (Feature puts a feed first in Popular Feeds), AI usage. Existing: Collections, Topic suggestions, AI controls, Platform status widget.
- [x] Watch / mobile API: add Briefing, Radar and new platforms to the existing endpoints (only what the app needs)
  - `GET /api/watch/briefing`, `GET /api/watch/radar`; updates already carry any platform value.
- [x] Every new page checked at phone width and on desktop, in English and Arabic (RTL)
  - Every page measured for horizontal overflow at 375 px and 1280 px, LTR and RTL: none. Fixed: Leaderboard rows hid creator names on phones.
  - Not verified: RTL by eye beyond a few screenshots (the browser pane was hidden, so screenshots timed out). There are no Arabic translations; Arabic is the RTL layout only.
- [x] Feature tests for every page and job; driver tests with recorded responses
  - Added page smoke tests (`tests/Feature/Pages/Phase3PagesTest.php`); every Phase 3 job and command already had tests. Driver tests use `Http::fake` responses.
- [x] Load check: Pulse, Leaderboard and feeds under 300 ms with production-size data
  - Scratch MySQL DB: 5k creators, 15k accounts, 600k posts, 1.2M topic tags, 2k users, 3k Smart Feeds. Server time with opcache, after warm-up: Pulse ~100 ms, Leaderboard ~120 ms, /feeds ~50 ms, /f/{token} ~160 ms, My Feed ~200 ms.
  - Pulse cold (filtered, not yet cached) is still 2–3 s for 30 days; `pulse:warm` keeps the unfiltered ranges cached. For You is ~400 ms (main query 1.6 s → 0.2 s). Community topic counts are cached 10 minutes.
- [x] Update `readme.md` and `.env.example`
- [ ] Deploy: migrations, queue workers, scheduler entries for AI and ranking jobs
  - Checklist in `readme.md` ("Deploy checklist (Phase 3)"). Left for the deploy.
