# Followly Influencer Dashboard, Publishing and Homepage Plan

**Goal:**
1. Replace the static sample influencers on the homepage with real data.
2. Give influencers their own dashboard, where they claim their profile, edit it and manage their posts.
3. Let influencers upload a video, photos or text once and publish it to several platforms.

**Stack (unchanged):** Laravel, Livewire with Volt, Flux UI, Tailwind, Filament (admin), MySQL, database queue and the scheduler.

**Reuse, do not rebuild:** `Influencer`, `InfluencerAccount`, `Post`, `Platform` enum, `PlatformManager` and the read drivers, `AccountSyncer`, `SyncDispatcher`, `influencer-analytics`, `x-influencer-card`, `x-post-card`, `image_url()`, Socialite, media library, the notification system and the dashboard layout.

Legend: `[x]` done · `[ ]` to do · **You:** needs the owner, not code

## Progress

- [ ] Phase 0: Decisions, developer accounts and platform reviews
- [ ] Phase 1: Homepage with real data
- [ ] Phase 2: Influencer ownership and profile claims
- [ ] Phase 3: Influencer dashboard and profile management
- [ ] Phase 4: Connect platform accounts
- [ ] Phase 5: Video and photo uploads
- [ ] Phase 6: Create and manage posts
- [ ] Phase 7: Publishing engine
- [ ] Phase 8: YouTube and Instagram publishing
- [ ] Phase 9: TikTok and Facebook publishing
- [ ] Phase 10: X, Threads and LinkedIn publishing
- [ ] Phase 11: Analytics, notifications and admin
- [ ] Phase 12: Privacy, security, tests and launch

**Build order:** Phase 1 stands alone and can ship first. Phase 0 starts on day one, because platform reviews are outside our control. Phases 2 to 7 are built in order. Phases 8 to 10 go live one platform at a time, as each review is approved.

**First release:** Phases 1 to 8, plus the Phase 11 and 12 items that apply to YouTube and Instagram.

---

## Phase 0: Decisions, developer accounts and platform reviews

### Decisions

Each has a recommended default. Tick it once agreed, or change the text.

- [ ] **Platform order:** YouTube and Instagram, then TikTok and Facebook, then X, Threads and LinkedIn.
- [ ] **How influencers join:** both ways. They claim their own profile, and admins can send an invitation.
- [ ] **Who can manage a profile:** one owner per influencer in the first release. Team members and agencies come later.
- [ ] **Dashboard address:** `/studio`, shown as "Influencer Dashboard". `/dashboard` is already the fan feed.
- [ ] **Where posts live:** the platforms host the published post. Followly shows it through the normal sync, and does not become a video host.
- [ ] **How long uploaded files are kept:** 30 days after publishing, and 30 days for unused uploads.
- [ ] **Upload limits:** maximum file size, video length and storage per influencer.
- [ ] **File storage:** S3-compatible storage (AWS S3 or Cloudflare R2), not the web server's disk.
- [ ] **Cost:** is publishing free for influencers? X charges per use, so agree on a monthly budget.
- [ ] **Homepage samples:** use real data, and hide a section when there is not enough of it.

### What each platform allows

Checked on 29 December 2026. Rows marked † still need checking against the official docs before that platform is built.

| Platform | Video | Photo | Text only | Account needed | Main limits |
|---|---|---|---|---|---|
| YouTube | Yes | No † | No † | Channel | Private until Google audits the app. 100 uploads a day for the whole app |
| Instagram | Yes (Reels, Stories) | Yes (JPEG, carousels) | No | Professional account | 100 API posts per account in 24 hours. File must be at a public URL |
| TikTok | Yes | Yes | No | Any | Private until audited, and at most 5 posting users in 24 hours. Shows the creator's options and asks for consent before posting |
| Facebook | Yes | Yes † | Yes † | Page, not a personal profile | Reels: 30 API posts in 24 hours, 3 to 90 seconds |
| X | Yes | Yes | Yes | Any | Pay per use; check prices in the X developer console |
| Threads | Yes | Yes | Yes | Any † | 250 API posts in 24 hours. Video up to 5 minutes and 1 GB, at a public URL |
| LinkedIn | Yes | Yes † | Yes † | Member or organisation | Organisation posts need Community Management approval. Check what "Share on LinkedIn" alone allows |
| Spotify, Apple Podcasts | No | No | No | n/a | Not included. Podcasts are published through a podcast host |

Editing or deleting a post after it is published differs per platform. Confirm it for each one and list it in the capability config (Phase 7). Where it is not possible, link to the post on the platform.

Sources: [YouTube quota](https://developers.google.com/youtube/v3/determine_quota_cost), [YouTube uploads](https://developers.google.com/youtube/v3/docs/videos/insert), [YouTube policies](https://developers.google.com/youtube/terms/developer-policies), [Instagram publishing](https://developers.facebook.com/documentation/instagram-platform/content-publishing), [TikTok guidelines](https://developers.tiktok.com/docs/en/content-sharing-guidelines), [TikTok media transfer](https://developers.tiktok.com/docs/en/content-posting-api-media-transfer-guide), [Facebook Reels](https://developers.facebook.com/documentation/video-api/guides/reels-publishing), [Threads posts](https://developers.facebook.com/documentation/threads/posts), [X media upload](https://docs.x.com/x-api/media/quickstart/media-upload-chunked), [LinkedIn videos](https://learn.microsoft.com/en-us/linkedin/marketing/community-management/shares/videos-api)

### Accounts and reviews

- [ ] **You:** Google Cloud: OAuth consent screen, YouTube upload permission, app verification if Google asks for it
- [ ] **You:** YouTube API audit, so uploads can be public. Ask for more than 100 uploads a day if needed
- [ ] **You:** Meta Business Verification and App Review for `instagram_business_basic` and `instagram_business_content_publish`
- [ ] **You:** Meta App Review for `pages_show_list`, `pages_read_engagement` and `pages_manage_posts` (Facebook) and `threads_content_publish` (Threads)
- [ ] **You:** TikTok developer app, Login Kit, Content Posting API and its audit. Verify our media domain with TikTok
- [ ] **You:** X developer app with billing and a spending limit
- [ ] **You:** LinkedIn app and the products it needs
- [ ] **You:** storage bucket and keys
- [ ] **You:** confirm the server can run an extra queue worker (see Phase 7) and has a staging address with HTTPS for testing sign-ins
- [ ] Record a demo video of the connect and publish steps for the reviews (needs Phases 4 to 8 working in test mode)

---

## Phase 1: Homepage with real data

File: `resources/views/pages/home.blade.php`. "Discover Trending Influencers" is already dynamic; everything below is static today.

### Replace static content

- [ ] **Main banner card:** a featured creator (`is_featured`, else the top trending one) with their real photo, latest visible post and metrics
- [ ] **Numbers under the banner:** the real influencer count instead of "1,000+", and the real number of supported platforms
- [ ] **"Your Personalized Feed":** the latest visible posts from trending creators, at most one per creator, with real times, thumbnails and metrics
- [ ] **"We found these accounts":** a real creator with their stored accounts and follower counts
- [ ] **Profile preview:** the same data as that creator's public profile, with working links
- [ ] **Preview Follow button:** use `TogglesFollow`, which already sends guests to sign up
- [ ] **"My Influencers":** five real creators linking to their profiles, titled so guests do not take it for their own list
- [ ] Remove the constants no longer used: `FEED_POSTS`, `FOUND_ACCOUNTS`, `PROFILE_STATS`, `PROFILE_PLATFORMS`, `MY_INFLUENCERS`

### Text fixes

- [ ] "Leo Fridman" becomes "Lex Fridman" (two places; both go away with the constants above)
- [ ] FAQ "Which platforms are supported?" lists every platform from the `Platform` enum
- [ ] Review claims we cannot prove: "Join thousands of users", "Unlimited Influencers", "Automatic Categories"

### Behaviour

- [ ] Missing metrics are left out, never shown as 0
- [ ] A section with too little data is hidden, and the page still looks right with an empty database
- [ ] Hidden posts and deleted influencers never appear
- [ ] Images go through `image_url()`, with initials or a placeholder when missing
- [ ] Cache the homepage data for about 10 minutes and avoid N+1 queries

### Data check

- [ ] **You:** check that the 7 demo creators from `DemoSeeder` are not on the live site, and remove them if they are
- [ ] **You:** choose the featured creators in the admin panel

### Tests

- [ ] Real creators and posts appear; hidden and deleted ones do not
- [ ] The page works with no creators, no posts, and missing images or metrics
- [ ] Update `tests/Feature/Pages/PublicPagesTest.php`; check phone, desktop and RTL

**Done when:** no creator name, number or post on the homepage is typed into the code.

---

## Phase 2: Influencer ownership and profile claims

Today an influencer is only a listed profile. `created_by` records who added it, and does **not** mean they own it.

### Database

- [ ] `influencers`: add `owner_id` (nullable user) and `claimed_at`
- [ ] `influencer_claims`: influencer, user, method, status (pending, approved, rejected), evidence, reviewer, reason and dates
- [ ] `influencer_invitations`: influencer, email, hashed token, expiry and accepted date

### Claiming

- [ ] "Is this you? Claim this profile" on the public profile, when it has no owner
- [ ] **Automatic approval:** the user signs in to a platform account that matches one of the profile's accounts (uses the Phase 4 connection)
- [ ] **Manual approval:** the user sends proof, such as a code in their platform bio, and an admin reviews it
- [ ] An influencer who is not listed yet adds themselves through the existing add flow, then claims the profile
- [ ] Admin invitation by email: single use, expires, and still needs a verified email
- [ ] A verified email is required, and claim attempts are rate limited
- [ ] Two people claiming the same profile goes to an admin. An existing owner is never replaced automatically

### Access

- [ ] `InfluencerPolicy`: only the owner can manage a profile, its connections and its posts
- [ ] Admin: approve, reject, transfer and remove ownership, with a log of who did it
- [ ] Tests: wrong user, unverified email, expired invitation, reused invitation, competing claims

**Done when:** a user can prove they own a profile, and nobody else can manage it.

---

## Phase 3: Influencer dashboard and profile management

### Layout

- [ ] `/studio` routes behind sign-in, verified email and ownership
- [ ] Studio menu: Overview, Posts, Create, Calendar, Accounts, Analytics, Profile
- [ ] "Influencer Dashboard" link in the user menu and sidebar, for owners only
- [ ] The same user can switch between the fan feed and the studio
- [ ] Works on phones and in RTL

### Pages

- [ ] **Overview:** followers per platform, recent posts, scheduled posts, failed posts and accounts that need reconnecting
- [ ] **Empty state:** checklist: complete your profile, connect an account, publish your first post
- [ ] **Profile:** edit name, bio, photo, cover, category, country and language, with a preview of the public page
- [ ] **Posts on platforms:** every synced post with platform, type and date filters, plus its metrics and link
- [ ] Hide or show a synced post on their Followly profile

### Rules

- [ ] Profile edits change **Followly only**. Say this on the page, since most platforms do not let us edit the platform profile
- [ ] A sync never overwrites what the influencer edited. Uploaded photos already win over platform ones
- [ ] The influencer cannot set their own verified badge, featured status or follower counts
- [ ] Keep influencer-hidden separate from admin-hidden (`hidden_at`), so an influencer cannot show a post an admin hid
- [ ] Every query that lists posts respects both kinds of hiding (`Post::scopeVisible`)

**Done when:** an owner can manage their public profile and see all their synced posts in one place.

---

## Phase 4: Connect platform accounts

### Database

- [ ] `social_connections`: influencer account, user, platform, platform user ID, granted permissions, encrypted access and refresh tokens, expiry, status, last error and dates
- [ ] Tokens use Laravel's encrypted casts, stay out of logs and API responses, and are never shown to admins

### Connecting

- [ ] Connect, reconnect and disconnect for each platform, with separate routes from Google and Apple **sign-in**
- [ ] Ask for publishing permission only when connecting, never at sign-in
- [ ] Protect the callback with OAuth state (and PKCE where supported), and check the user still owns the profile
- [ ] After connecting, match the platform account to the existing `InfluencerAccount`, or create one
- [ ] **Check the IDs per platform.** Login IDs can differ from the IDs our read drivers store, notably on TikTok and Instagram. Match the username too, and never create a duplicate account
- [ ] Refuse a platform account that belongs to another influencer, and send the case to an admin
- [ ] Handle accounts that cannot publish: Instagram personal accounts, no Facebook Page, no YouTube channel, permission not granted
- [ ] Let the user pick when they have several Facebook Pages or channels

### Keeping connections working

- [ ] Refresh tokens before they expire, with a lock so two jobs do not refresh at once
- [ ] Mark a connection as "Reconnect needed" when access is revoked, and notify the influencer
- [ ] Disconnecting revokes access at the platform where possible, deletes the tokens and cancels scheduled posts for that account
- [ ] Connected accounts sync even when no fan follows them (today `InfluencerAccount::scopeTracked` skips them)

**Done when:** an influencer can connect YouTube and Instagram, see the status, and disconnect cleanly.

---

## Phase 5: Video and photo uploads

The site only accepts small images today. Livewire's default limit is 12 MB and the media library's is 10 MB, so video needs its own path.

- [ ] Install `league/flysystem-aws-s3-v3` and add a private `publishing` disk
- [ ] Upload straight from the browser to storage in parts, so large files do not pass through PHP
- [ ] Progress bar, cancel, and resume after a lost connection
- [ ] `media_assets`: owner, file, type, size, duration, dimensions, checksum, status and expiry
- [ ] Check the real file type on the server, not only its extension
- [ ] Read duration and dimensions on the server (FFprobe if the server has it, otherwise a PHP library)
- [ ] Enforce the size, length and storage limits from Phase 0
- [ ] Custom cover image where the platform supports it
- [ ] Give platforms short-lived signed links to fetch the file. TikTok needs a domain we have verified, with no redirects
- [ ] Daily cleanup of unfinished uploads and expired files, never one a pending post still needs
- [ ] No automatic video conversion in the first release: explain what is wrong with the file instead

**Done when:** a large video uploads reliably from a phone and a computer, and only its owner can open it.

---

## Phase 6: Create and manage posts

### Database

- [ ] `publications`: influencer, author, type, title, text, status, scheduled time and time zone
- [ ] `publication_media`: the files and their order
- [ ] `publication_targets`: one row per platform account, with its own text, options, status, platform post ID, link, error, attempts and dates
- [ ] Keep these separate from `posts`, which holds what the sync reads from the platforms

### Create page

- [ ] Choose a type (video, photo, carousel or text), upload, then pick the connected accounts
- [ ] Platforms that cannot take that type are disabled, with the reason
- [ ] Shared text, plus different text for each platform when wanted
- [ ] Platform options, such as YouTube title, visibility and "made for kids", or TikTok privacy and interaction settings
- [ ] Declarations for paid partnerships and AI-generated content where the platform has them
- [ ] Check text length, file size, duration, shape and daily limits before publishing
- [ ] Preview and a final confirmation listing exactly which accounts will be posted to
- [ ] Save draft, publish now or schedule in the influencer's own time zone

### Manage page

- [ ] Tabs: Drafts, Scheduled, Publishing, Published, Failed
- [ ] Status for each platform, for example published on YouTube but failed on Instagram
- [ ] Edit or cancel before publishing starts; duplicate a post; retry only the platforms that failed
- [ ] Edit or delete a published post where the platform allows it, otherwise open it on the platform
- [ ] Make clear whether "delete" removes the post from Followly or from the platform
- [ ] Calendar of scheduled and published posts

**Done when:** an influencer can prepare one post for several platforms and always see what happened on each.

---

## Phase 7: Publishing engine

### Structure

- [ ] `PlatformPublisher` contract: validate, publish, check status, and edit or delete where supported
- [ ] `PublisherManager`, separate from the read-only `PlatformDriver` classes
- [ ] `config/publishing.php`: what each platform supports, its limits, and an on/off switch per platform
- [ ] One queued job per platform, so one failure does not stop the others

### Reliability

- [ ] **Separate `publishing` queue worker.** Today the scheduler runs a single worker for everything, so a long video upload would hold up notifications and syncing
- [ ] Set the job timeouts below the queue's `retry_after` (660 seconds now), or raise it, so a long upload is not started twice
- [ ] Split upload, processing and publishing into steps that can continue after a restart
- [ ] Wait for processing by re-queuing status checks, or with webhooks, not by keeping a job running
- [ ] **Never post twice:** lock each target, and save the platform's ID at every step
- [ ] When a publish request times out with no clear answer, check the platform before trying again
- [ ] Retry temporary errors with increasing delays; stop on errors the influencer must fix
- [ ] Clear error messages for influencers, technical details for admins only
- [ ] Track the daily limits per app and per account, and delay or refuse when they are reached
- [ ] Every minute, queue the scheduled posts that are due, and mark ones that missed their time by too long instead of posting them late

### After publishing

- [ ] Queue a sync for that account, and link the synced `Post` to its target by platform post ID
- [ ] **Do not insert the `Post` row directly.** `AccountSyncer::syncPosts` only reads posts newer than the latest one stored, so a direct insert could make it skip other new posts
- [ ] Allow for platforms where the published ID arrives later or differs from the synced ID

**Done when:** test publishers prove that retries, crashes and timeouts never create a duplicate post.

---

## Phase 8: YouTube and Instagram publishing

### YouTube

- [ ] Resumable upload, title, description, tags, category, visibility, "made for kids" and thumbnail
- [ ] Show that videos stay private until our app passes Google's audit
- [ ] Count uploads against the shared daily limit
- [ ] Edit and delete, if the granted permissions allow it

### Instagram

- [ ] Reels, single photos and carousels; Stories if wanted in the first release
- [ ] Convert photos to JPEG
- [ ] Create the container, wait until it is ready, then publish. Containers expire after 24 hours
- [ ] Check the account's remaining posts before publishing

### Release

- [ ] Tests with recorded responses: success, processing, expired access, limit reached, rejected file and timeout
- [ ] Real test posts on staging with accounts we own
- [ ] **You:** submit the YouTube audit and Meta review with the demo video
- [ ] Turn each platform on for everyone only after its approval

**Done when:** one video publishes to both platforms from one form, and each result shows in the dashboard.

---

## Phase 9: TikTok and Facebook publishing

- [ ] **TikTok:** load the creator's current options before each post, and show the account that will be posted to
- [ ] **TikTok:** the influencer chooses privacy and interaction settings and gives consent; follow the content sharing guidelines screen by screen
- [ ] **TikTok:** video and photo posts, then status by polling or webhook
- [ ] **TikTok:** "private only" notice until the audit is passed
- [ ] **Facebook:** Page selection, Reels, normal videos, photos and text
- [ ] **Facebook:** check the Page role, the permissions and the 30 Reels limit
- [ ] Tests, staging posts and approvals, as in Phase 8

---

## Phase 10: X, Threads and LinkedIn publishing

- [ ] **X:** upload in parts, text, photos and video, with spend tracking and a monthly budget cap
- [ ] **Threads:** text, photo, carousel and video, with the 250 posts limit
- [ ] **LinkedIn:** member posts first; organisation posts once approved
- [ ] Confirm the † rows in the platform table before building each one
- [ ] Tests, staging posts and approvals, as in Phase 8

---

## Phase 11: Analytics, notifications and admin

### Analytics

- [ ] Studio analytics built on `influencer-analytics` and `CreatorReport`
- [ ] Compare how the same post did on each platform
- [ ] Private insights (reach, audience age and country) only where the influencer grants that extra permission
- [ ] Show private insights to the owner only, never on the public profile

### Notifications

- [ ] Published, failed, partly failed and "reconnect needed", in the app and by email
- [ ] Claim approved or rejected
- [ ] Settings to choose which ones to receive

### Admin (Filament)

- [ ] Claims queue, invitations and ownership
- [ ] Connections with status only, never tokens
- [ ] Publications with their platform errors, and a retry that keeps the no-duplicates rule
- [ ] Switches to pause publishing for one platform, one influencer or everyone
- [ ] Widget with failures, queue delay, storage use, daily limits and X spend
- [ ] Permissions for each new admin page (Filament Shield), and an activity log

---

## Phase 12: Privacy, security, tests and launch

### Privacy

- [ ] Update `/privacy`, `/terms` and `/data-deletion` for connected accounts, uploads and publishing
- [ ] Delete or refresh YouTube data within 30 days, and delete it when access is revoked, as YouTube's policies require
- [ ] Meta deauthorise and data deletion callbacks
- [ ] Deleting a user account revokes connections, cancels scheduled posts, deletes uploads and releases the profile (`User::deleteAccount`)
- [ ] Get consent for the influencer's rights to the content, including music

### Security

- [ ] Ownership checked on every studio page, action, upload and job
- [ ] Rate limits on claims, connections, uploads and publishing
- [ ] Webhook signatures verified
- [ ] Keep `APP_KEY` safe: losing it makes every stored token unreadable

### Tests

- [ ] Full path: claim, connect, upload, publish, sync, view on the public profile
- [ ] One user cannot open or change another influencer's data
- [ ] Partial failures, retries, schedules, time zones and expired access
- [ ] Phone, desktop, RTL, keyboard and screen reader checks

### Launch

- [ ] Add every new key to `.env.example` and `config/services.php`; update `readme.md`
- [ ] Database backup, migrations, storage rules and the new queue worker
- [ ] Pilot with a few invited influencers, then open it to everyone
- [ ] Watch failures and limits closely after launch, with a tested way to switch publishing off

---

## Not in this plan

- Publishing from the phone app (`/api/v1`): add it once the web version is stable
- Team and agency access
- Replying to comments and messages
- Video editing and automatic conversion
- Publishing podcasts to Spotify or Apple Podcasts
- Paid plans for influencers

---

## Change log

Add a line for each finished phase or changed decision.

| Date | Change |
|---|---|
| 2026-12-29 | Plan created |
