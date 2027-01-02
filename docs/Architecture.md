# Aloha Social — Architecture Overview

## Identifier width and PHP 32-bit support

Stream `nid` values are decimal identifiers stored in the database's `BIGINT` columns. They are generated from the published timestamp followed by a fixed-width random suffix, so database ordering remains chronological. The timestamp is capped at the moment the row is written (`StreamRequest::nidTime()`), so a remote post dated in the future is numbered as of its arrival rather than sitting at the top of every timeline until that date (and a date past 2262 cannot overflow the `BIGINT`); the `published` it states is kept for display. A `nid` can exceed `PHP_INT_MAX` on a 32-bit PHP build even though its timestamp component is representable, and even a 64-bit PHP integer exceeds JavaScript's exact-integer range. The application therefore keeps stream identifiers as normalized decimal strings from HTTP route and cursor input through models, pagination, database parameters, and JSON output. In particular, local status `id` and `nid` fields must be strings so browser clients can round-trip the exact identifier; `Tools\Nid` handles comparisons without converting the full value to a PHP integer. Do not cast a stream `nid`, or bind it as `PARAM_INT`; bind it as a decimal string. Ordinary counters, timestamps, media sizes, and auto-increment row IDs remain integers.

Regression coverage includes identifiers above the 32-bit signed integer range and verifies normalization, ordering, and generator shape. Database integration runs against the supported database engines on the normal 64-bit CI runtime; Nextcloud documents 32-bit PHP as supported but recommends 64-bit PHP.

## Contents

- [Introduction](#introduction)
- [Directory Structure](#directory-structure)
- [HTTP routing](#http-routing)
- [Database Schema](#database-schema)
- [Key Services](#key-services)
- [ActivityPub Federation](#activitypub-federation)
- [Frontend Architecture](#frontend-architecture)
- [Integration Points](#integration-points)
- [Account export and import](#account-export-and-import)
- [External users](#external-users)
- [Aloha Directory](#aloha-directory)
- [Security](#security)
- [Keeping this document in sync](#keeping-this-document-in-sync)

---
## Introduction

Aloha Social is a federated social networking app built on the W3C ActivityPub standard. It integrates into Nextcloud as an app, providing each user with an ActivityPub identity (Person actor) that can interact with Mastodon, Friendica, and other Fediverse platforms.

**App ID:** `social`  
**Namespace:** `OCA\Social`  
**License:** AGPL-3.0-or-later  
**App version:** 1.0.2
**Supported Nextcloud versions:** 34 – 36  
**Supported PHP versions:** 8.3 – 8.5  

All of the above come from `appinfo/info.xml`.

---

## Directory Structure

```
social/
├── appinfo/
│   ├── info.xml                # App metadata, dependencies, cron jobs, occ commands
│   └── routes.php              # One route; the other 258 are attributes on the controller methods
├── lib/
│   ├── AP.php                  # ActivityPub type registry (factory + interface lookup)
│   ├── AppInfo/
│   │   └── Application.php     # Bootstrap, integration registration
│   ├── Command/                # occ CLI commands (+ ExtendedBase, a shared base that registers no command of its own)
│   ├── Controller/             # HTTP entry points (ActivityPub, Mastodon-ish API, local API, OAuth, OStatus, navigation, queue, config, moderation, public pages)
│   ├── Cron/                   # Background jobs (Cache, Queue, ScheduledPosts, NotificationDigests, Backups, ExpiredStories, InterestHides; DomainPurge, HiddenServerFollows, ActorCleanup, RunBackup, TranscodeBeforeDelivery, StreamAuthorHosts and CompactStoredCopies are queued with an argument)
│   ├── Dashboard/              # Nextcloud Dashboard widgets
│   ├── Db/                     # Query-builder based repositories (`*Request` + `*RequestBuilder` pairs), on the public `IQueryBuilder`
│   ├── Exceptions/             # Custom exceptions
│   ├── Interfaces/             # Per-ActivityPub-type handlers (Activity/, Actor/, Object/, Internal/)
│   ├── Listeners/              # Event listeners (ProfileSectionListener, UserAccountListener, UserDeletedListener)
│   ├── Migration/              # Database schema migrations + repair steps
│   ├── Model/                  # ActivityPub model objects + support models
│   ├── Notification/           # Nextcloud notification integration (Notifier)
│   ├── Providers/              # Contacts menu integration
│   ├── Search/                 # Unified search integration
│   ├── Service/                # Business logic services
│   ├── Security/               # Key cipher, secret hasher, HTML sanitizer, outbound-address guard
│   ├── Settings/               # Admin settings (moderation panel: reports, Fediverse access list, Server card)
│   ├── SetupChecks/            # The four ISetupCheck classes shown in Administration → Overview
│   ├── Tools/                  # Vendored helper layer (query builder helpers, traits, exceptions) — see docs/Technical-Debt.md
│   ├── UserMigration/          # Account export/import (`SocialMigrator`, the Nextcloud user-migration framework)
│   ├── Traits/                 # TDetails
│   └── WellKnown/              # WebFinger / NodeInfo / host-meta handler and responses
├── src/                        # Vue 3 frontend
│   ├── main.js                 # Main SPA entry
│   ├── dashboard.js            # Dashboard widget entry
│   ├── oauth.js                # OAuth authorization page entry
│   ├── ostatus.js              # OStatus entry (built, but no server route loads it — see below)
│   ├── profile.js              # Profile-page custom element entry
│   ├── App.vue                 # Root component of the main SPA
│   ├── router.js               # Vue Router configuration
│   ├── store/                  # Pinia stores (index.js + timeline, account, settings, errors, notifications)
│   ├── views/                  # Route- and entry-level components
│   ├── components/             # UI components (`.vue`, plus MessageContent.js)
│   ├── services/               # eventBus, logger, notifications, clock, draft, draftSync (+ draftSync/), shortcuts
│   ├── composables/            # useAccount, useCurrentUser, useServerData, useSoundAutoplay, …
│   ├── directives/             # focusOnCreate
│   ├── styles/                 # shared Sass partials: _layout (breakpoints), _embed (the frame of link previews, quoted posts and events)
│   ├── utils/                  # sanitizeHtml (+ its unit test), dominantColour, emojiCodePoint, instanceIdentity, locale, relativeTime, viewTransition
│   └── types/                  # JSDoc type definitions (ActivityPub, Mastodon)
├── templates/                  # PHP templates: main.php (SPA), oauth2.php
├── l10n/                       # Translations
└── docs/                       # Documentation
```

There is no `lib/bootstrap.php`; Composer's autoloader is pulled in by `lib/AppInfo/Application.php`.

---

## HTTP routing

The app's routes, apart from the few in `appinfo/routes.php`, are
`#[FrontpageRoute]` attributes on the controller method that answers the request, next to the `#[PublicPage]`,
`#[NoCSRFRequired]` and rate-limit attributes that decide who may call it — url
and policy in one place. None are `#[ApiRoute]`: that is the OCS type, and the
server serves OCS routes under `/ocsapp`, which is not where these paths are
published.

A `#[PublicPage]` route that carries `#[UserRateLimit]` carries a matching
`#[AnonymousRateLimit]` (`OCA\Social\Middleware`) as well, for callers who
are nobody; no route uses Nextcloud's `#[AnonRateLimit]`. A client holding one
of this app's OAuth tokens has no Nextcloud session, and Nextcloud's limiter,
which decides by the session alone, would hold it to the anonymous limit per
address, so people posting through one address would use up each other's.
`ApiRateLimitMiddleware` applies `AnonymousRateLimit` instead, through
Nextcloud's `ILimiter` under the name Nextcloud's middleware gives the route
(same counters, same 429, an administrator's `ratelimit_overwrite` honoured),
to callers who are neither signed in nor carry a valid token, and, as
Nextcloud does, to everybody on a route without a `UserRateLimit`. For a
token it counts the route's `UserRateLimit` for the token's account, and the
app's default budget for routes without a limit of their own is the account's
too (`RateLimitService` resolves the token once per request, through
`ClientService::getFromTokenOfRequest()`, which the controller then reuses).
A Bluesky app's access token on `/xrpc/` — an app-password session's or an
OAuth one — is such a token too: `Atproto\Client\XrpcCaller` checks its
signature, scope and expiry and counts the call against its DID (600
queries and 300 procedures a minute), so people behind one address keep
their own budgets; the session behind it is checked when the call is
answered. An XRPC call past its budget, the app's or Nextcloud's, is
answered as the reference PDS answers it, `429 {"error":
"RateLimitExceeded", "message"}` with `RateLimit-Limit`, `-Remaining`,
`-Reset` (seconds since the epoch) and `-Policy` (`limit;w=seconds`)
and `Retry-After`, CORS-readable (`AtprotoXrpcController::rateLimited()`);
every XRPC answer carries the `RateLimit-*` headers beside the
`X-RateLimit-*` ones. A route without `#[PublicPage]` is refused
to a caller who is not signed in before any limit is read, so `UserRateLimit`
alone is enough there. `RateLimitAttributesTest` holds every controller to it.

Two things about the order the server reads routes in, because two routes of this
app can match the same url:

- `OC\Route\Router::getAttributeRoutes()` walks `lib/Controller` with a
  `DirectoryIterator` and reflects over each `*Controller.php`, so attributes
  are read in method-declaration order **within** a class, and in whatever order
  the filesystem lists the files **between** classes. Where a url is ambiguous,
  only the within-a-class order can be relied on:
  `ActivityPubController::displayPost()` (`/@{username}/{token}`) is declared
  after `getInbox()`, `outbox()`, `followers()` and `following()` for that
  reason, and has to stay there.
- `appinfo/routes.php` is loaded after every attribute route of the app. That is
  why `AccountApiController::accountGet()` is still declared there: its
  `/api/v1/accounts/{id}` accepts slashes in `{id}`, so it also matches
  `/api/v1/accounts/{account}/lists` and `/api/v1/accounts/{account}/featured_tags`,
  which live in `ListController` and `DiscoveryController` — no arrangement of
  attributes can put it after routes of another class.
- A trait's methods come after the class's own. `statusWatched()` once sat in
  a trait, so `statusAction()`'s `/api/v1/statuses/{nid}/{act}` was offered
  first and `POST …/watched` never reached it; `StatusApiController` declares
  it, and every other route that path shape also matches, ahead of
  `statusAction()`. `NotificationController::policy()` is declared ahead of
  `group()` for the same reason: `/api/v2/notifications/{group_key}` matches
  `/api/v2/notifications/policy`.

**Routes at the root of the domain.** Clients and other servers ask for
`/api/`, `/oauth/`, `/xrpc/` and some documents below `/.well-known/` at the
root of the domain. Nextcloud honours the `root` of a route only for the apps in
`RouteParser::rootUrlApps`; for every other app it ignores it, and the web
server's rules (`contrib/webserver`) proxy those paths to `/apps/social`.
`AppInfo\RootRoutes` therefore declares these routes a second time with
`root: ''`, from `appinfo/routes.php`, which works on both kinds of server. The
copies are made from the attributes, so a new route needs nothing extra, and
only for a request that asks for one of those paths, because the router compares
every route of every app with any address outside `/apps/`. One copy, the
*marker* (`/api/v2/instance`), is always declared:
`CheckService::serverRoutesAtRoot()` asks the URL generator for its address and
so learns, through the public API, whether the server allowed it. Where it did,
the setup check, the page an administrator opens and the set-up guide ask for
pretty URLs instead of web-server rules, and only if a probe got a wrong answer.

`tests/AppInfo/RouteOrderTest.php` holds all three rules: it reads the routes in
the server's order and fails on any route a path of which is caught by one read
before it — or by one in another controller, whose order is not defined.

A route's name is derived, not written: the controller's short name without the
`Controller` suffix, then `#`, then the method. Two routes on one method
therefore share a name unless one carries a `postfix`, and the later one wins —
which is what `NavigationController::navigate()` and `personal()` use `postfix` for.

---

## Database Schema

Every query in the app is built by one class chain. `ExtendedQueryBuilder`
(`lib/Tools/Db/`) holds a query builder the server handed it through
`IDBConnection::getQueryBuilder()` and delegates the whole `IQueryBuilder`
interface to it, adding the `limitTo*` / `searchIn*` helpers the `lib/Db/`
repositories are written against. `SocialCoreQueryBuilder` adds the viewer,
and `SocialCross`, `SocialLimits`, `SocialFilters` and `SocialQueryBuilder`
add the joins, visibility filters and pagination on top of it.

It is composition rather than inheritance on purpose: the chain used to extend
`OC\DB\QueryBuilder\QueryBuilder` from the server's `lib/private/`, which put
all 68 repository classes on a constructor signature that carries no stability
promise and broke outright when Nextcloud 35 added a method to the public
interface. Nothing in `lib/` now names a class outside `OCP\`.

`StreamRequest`, the repository of `social_stream`, is one class spread over
several files: what it reads and writes for one concern is a trait it uses —
`StreamTimelines` (every timeline), `StreamInterests` (For you),
`StreamThreads` (replies and the conversation under a post), `StreamSearch`
(full-text search), `StreamCounters` (the reply/like/boost counters),
`StreamMedia` (stored attachment copies and `social_stream_media`),
`StreamStatistics` (tallies for the admin, profile and statistics pages) and
`StreamDeletion` (removing posts and what hangs off them). A trait rather than
a class because each reaches into `StreamRequest` for its query builders and
injected requests; the header of `StreamTimelines` says why. Writing and
reading a single post stays in `StreamRequest.php`.

The tables are created by `lib/Migration/Version1000Date20221118000002.php` — the whole schema in one step — all prefixed with `social_`:

| Table | Purpose |
|-------|---------|
| `social_action` | Like/Announce actions as ActivityPub objects (actor → object, with type); a `Vote` row also carries `poll_prim`, the md5 of the poll it was cast in (indexed, `''` on every other action), so the closed-poll sweep reads the voters of all its polls in one `IN` |
| `social_actor` | Local user actors (tied to NC accounts, holds the RSA key pair) |
| `social_cache_actor` | Cached remote federated actors (inbox/outbox URLs, public keys, counts), the refresh bookkeeping `sync_attempt`/`sync_failures`, and `account_lower`, the handle lowercased and indexed (`social_ca_al`) for the account search and the lookup by handle. `description` (TEXT, nullable) is the bio as `HtmlSanitizer` makes it out of `summary` (which keeps the bio as it arrived), written with it on every save and update, and `sanitized` (SMALLINT, default 0) the `HtmlSanitizer::version()` it was made under; both added by `Version1000Date20261110000002` |
| `social_cache_doc` | Cached remote and local media attachments. `ai_source` (SMALLINT, default 0) is the machine-generation provenance the picture's metadata stated when it was stored — `1` IPTC's `trainedAlgorithmicMedia`, `2` its `compositeWithTrainedAlgorithmicMedia` — read by `ImageMetadataService::digitalSourceType()` *before* the metadata is stripped, because the stored bytes no longer say it; rows from before the column read as 0. `cached` (DATETIME, nullable, indexed as `social_cd_cached`) is when the copy now on disk was written, and null where there is none — never stored, or taken by the media cache purge, which reads the cached copies oldest first by it. `local_copy_prim` and `resized_copy_prim` (VARCHAR(32), indexed as `social_cd_lcp` and `social_cd_rcp`, added by `Version1000Date20261110000001`, which keys the rows already there in pages of 500) are the md5 of each copy name (`CacheDocumentsRequestBuilder::copyPrim()`), written with the names on every insert and update; the copy columns themselves are unindexed text |
| `social_client` | OAuth 2.0 client registrations |
| `social_device_auth` | hashed one-time OAuth device codes, short user codes, scope grants, polling interval and expiry; pruned with the OAuth client sweep and removed by the account cascade when the approved Nextcloud user is deleted |
| `social_follow` | Follow relationships (actor → object, with accepted flag) |
| `social_hashtag` | Hashtag trend data: a JSON `trend` blob per hashtag, plus one sortable integer column per window (`trend_1h` … `trend_10d`). A row is written with zero counts when a public post first carries the hashtag (`StreamTagsRequest::generateStreamTags()`), so a hashtag search finds it at once; the trends cron fills the counts |
| `social_tag_hour` | The hourly buckets the trend windows are counted from (`StreamTrendBuckets`, `Version1000Date20261113200002`): per `hashtag` (VARCHAR 127, the width of `social_stream_tag.hashtag`) and `hour_start` (BIGINT, the Unix time the hour starts, indexed), how many public statuses published in that hour carry the tag (`uses`). A bucket is always recounted from the posts, never incremented; only the hours of the widest window and after are kept |
| `social_tag_dirty` | The hours (`hour_start`, primary key) a deletion or an edit may have changed since their buckets were counted, marked by `StreamDeletion` and `StreamRequest::update()` while the row still says when it was published, and taken off by the next trends pass, which recounts them |
| `social_instance` | Known federated instances (version, metadata) |
| `social_req_queue` | Outbound ActivityPub delivery queue, indexed for the drain's own order on `(status, priority, last, id)`. `creation` is when a row was queued, read on `(status, creation)` to give up on a row older than the whole retry schedule (`RequestQueueService::MAX_AGE`); `(author_prim, status)` says whether a deleted account still has deliveries waiting |
| `social_host_breaker` | The host circuit breakers: one row per server that failed within the last four hours (`HostBreaker::STRIKE_WINDOW`), keyed case-insensitively by its authority (host, and port when it is not the scheme's default), with its consecutive failures and the moment it is worth asking again, in unix seconds. Two breakers share the table: the delivery one (`HostBreaker`), opened only by failed deliveries and read once per drain by `ActivityService`, and the fetch one (`FetchHostBreaker`, keys prefixed `fetch:`), opened by fetches that could not reach a server and read by `StreamQueueService`, `RemoteMediaPrefetcher` and `FediversePostSource`. A row addressed to a dead server is held back without spending a timeout; cleared when the server answers, forgotten four hours after its last failure (`Cron\Queue`) |
| `social_stream` | Core content table: posts, notes, activities. Nine JSON-in-TEXT columns (`to_array`, `cc`, `bcc`, `hashtags`, `tags`, `details`, `instances`, `attachments`, `cache`) beside the scalar ones; `source` holds the ActivityPub wire object verbatim, and `archived` — a post its author has put away. `count_replies`, `count_likes`, `count_boosts` and `count_dislikes` (INTEGER, default 0) are the post's counters, written only by `StreamRequest::recount()` and laid over the matching `details` keys on read. `poll_ends_at` (BIGINT, indexed, NULL on everything but a poll with an end) is a poll's `endTime` as a Unix time, copied out on every save and edit, so the closed-poll sweep reads exactly the polls that closed in its window, earliest first. `poll_ends_at` (BIGINT, indexed, NULL on everything but a poll with an end) is a poll's `endTime` as a Unix time, copied out on every save and edit, so the closed-poll sweep reads exactly the polls that closed in its window, earliest first. `author_host` (VARCHAR 191, indexed) is the lower-cased host of `attributed_to`, written on every save and author rewrite and backfilled by `Cron\StreamAuthorHosts`; NULL on a row the job has not reached, `''` for an id with no host. `root_prim` (VARCHAR 32, indexed) is the prim of the root of a direct message's thread, written when the message is stored (`ConversationsRequest::storeRoot()`) and backfilled by `Cron\ThreadRoots`; NULL on every other post and on a direct message the job has not reached. `sanitized` (SMALLINT, default 0, `Version1000Date20261110000002`) is the `HtmlSanitizer::version()` the stored `content` was sanitized under: `StreamRequest` sanitizes `content` on every insert and update and stamps it, and 0 is a row written before the column `source_digest` (TEXT, NULL until written, `Version1000Date20261113200001`) is what a read takes out of `source` beside the columns — the post's custom emoji and the like, share and reply totals its origin stated — as a small JSON object (`Stream::sourceDigestOf()`), written by `setPostFields()` on every insert and update with `source` and backfilled by `Cron\SourceDigests`; a row that has one is read without decoding `source`, a row that has none (NULL) is read out of `source` as before |
| `social_discover_cat` | The subjects an instance says Explore is about: a name and the hashtags it means, in the order an administrator put them in |
| `social_trend_review` | What a moderator has decided about something that is trending: one row per rejected (or approved) tag, link or status |
| `social_relay` | The relays this instance subscribes to: one row per subscription, with the `Follow` it sent, the inbox to deliver to and whether the relay answered |
| `social_channel` | The `Group` actors an account publishes videos under: one row per channel, binding it to the account that owns it. A channel is deleted with the account that owns it, as an account of its own (`AccountService::deleteActor()`) |
| `social_watch` | Where a reader stopped watching a video: one row per (post, viewer), never federated |
| `social_video_views` | How many times each video posted here was watched: one row per post, unique on it, a counter moved in SQL (`VideoViewService`), deleted with the post |
| `social_video_seen` | Who has already been counted watching a video today: one row per (post, viewer hash), unique on the pair, where the hash is keyed with the instance secret over (day, post, account or session); the rows of earlier days are deleted by `Cron\Cache`, so nothing about who watched outlives the day |
| `social_video_rendition` | The rungs of a local video's ladder: one row per (video, height), each naming one fragmented MP4 and the playlist that addresses it |
| `social_file_post` | Which Nextcloud file a post was made from: one row per (file, post), written with the attachment's nid when the file is copied in and given its post when the post is published; a row still without a post after two days is cleared |
| `social_file_comment` | Which comment on a file stands for which reply: one row per (reply, file), marked `outbound` when the comment was written in Files and went out as the reply |

| `social_quote_grant` | The permissions this instance has given out to quote its posts: one row per (quoted post, quoting post), with the `QuoteRequest` it answered so the grant can be taken back |
| `social_team` | The accounts a Nextcloud group posts from: one row per team account, bound to the group whose members may speak as it |
| `social_team_post` | Who actually wrote each post from a team account: one row per post, shown to the team and to moderators |
| `social_media_tag` | Who is named in a post's pictures: one row per (post, account), deleted with the post |
| `social_story_react` | What was said back to a story: one row per reaction or reply, deleted with the story it answers |
| `social_stream_view` | Who has opened a post's own page: one row per (post, viewer), unique on the pair, so the number the author sees is people rather than visits |
| `social_stream_act` | Per-viewer stream flags (`liked`, `boosted`, `replied`, `bookmarked`, `values`) and when the like and the bookmark were set (`liked_nid`, `bookmarked_nid`: an id on the post nid's scale, zero while the mark is not set), which the favourites and bookmarks lists are ordered and paged by |
| `social_stream_dest` | Stream visibility targets (who sees what) |
| `social_stream_queue` | Inbound stream processing queue |
| `social_stream_tag` | Stream-to-hashtag mapping: one row per (post, tag), the tag in the form `FollowedTagsRequest::normalise()` gives it, so every reader compares it as it stands |
| `social_search_term` | The content search's word index: one row per (word, post) except the function words in `SearchTerms::STOP_WORDS`, the word as `SearchTerms` normalises it, unique on (term, nid) — the index every search reads newest-first — indexed on (head, nid) for a search that ends in a word beginning, and on `stream_id_prim` for the edit and the delete |
| `social_starter_pack` | The collections other servers publish (FEP-7aa9, Mastodon's Collections), read in by `CollectionPackService` and offered as starter packs: one row per collection, unique on the md5 of its id (`uri_prim`) and on its `slug`, with the curator (`curator`, `curator_acct`), `name`, `summary`, `topic`, `language`, `url`, `members` (the JSON list of the actor ids whose `featureAuthorization` held, in the curator's order), `member_count` (how many, so the index of packs reads no member list; added and counted from `members` by `Version1000Date20261016000030`) and when it was read (`fetched`). A row read again keeps the slug it was first stored with |
| `social_stream_media` | Which cached documents each of this instance's own posts carries: one row per (document nid, post `stream_id_prim`), the pair the primary key, with the post indexed on its own. Written when a local post is stored, and rewritten by an edit or by a stored-copy rewrite that swaps a document; a remote post is not linked when it is stored. A finished transcode finds the posts to rewrite here rather than by `LIKE` on `attachments`, and the post's rows go with it in `deleteRelatedTo()` |
| `social_actor_relation` | Blocks and mutes: one row per (local actor, target actor, `block`/`mute`/`blocked_by`). A `blocked_by` row written from an incoming `Block` keeps the md5 of the block's id in `activity_id_prim` (indexed; added by `Version1000Date20261016100300`), so an `Undo` that names the block by its id alone finds it |
| `social_report` | Moderation reports, local and federated `Flag` activities, with a `resolved` flag and the rules a violation named (`rules`, `Version1000Date20261108400001`) |
| `social_media_block` | Pictures this instance refuses by sha256 of the file, with the reason, who decided it, and how many times it has since been turned away |
| `social_server_block` | What is recorded about an instance-wide block or silence beside the domain: the moderators' note (`private_comment`), the reason the published list shows (`public_comment`) and when it was written; unique on the domain. The two lists in app config still decide what is blocked; `FediverseService` deletes a row once its domain is on neither (`Version1000Date20261113400001`) |
| `social_moderation` | The decision taken about an account: one row per silenced or suspended actor (`level`), and `force_sensitive` — every post by this account marked sensitive |
| `social_strike` | Every decision ever taken about an account, including the warnings that took none: `action`, `text`, who took it and which report it came from |
| `social_client_auth` | One authorization per (app, account): the code, the redirect URI it was sent to, the access token and its refresh token (both hashed), when the access token was issued (`token_creation`) and how often it was refreshed (`refresh_count`), the scopes granted and the account they were granted to. Unique on (client, account); `Version1000Date20261113500001` adds the refresh columns |
| `social_client_refresh_spent` | The digests of refresh tokens already exchanged, with the authorization each was spent on, so that one presented again revokes that authorization. Unique on the digest; swept once the authorization is gone (`Version1000Date20261113500001`) |
| `social_access_block` | The blocks that are about an address rather than an account: an IP range this instance answers nothing from, and an email domain it gives no fediverse account to |
| `social_announce_react` | The emoji accounts have put on an announcement, unique on (announcement, account, emoji) |
| `social_emoji` | The custom emoji this instance publishes: `shortcode` (unique), the appdata file behind it, its media type, its picker category and whether a picker offers it |
| `social_emoji_remote` | Other servers' custom emoji, as Mastodon's `custom_emojis` keeps them: one row per (`domain`, `shortcode`) (unique, both lower-cased), the `Emoji` object's `uri`, the picture on its own server (`image_url`), `doc_id_prim` (the md5 of the id of the `social_cache_doc` row caching that picture, which holds the copy, its type and size), `disabled`, and `created_at` and `updated_at` (unix seconds; `updated_at` is when the origin says the picture last changed, 0 when it did not say) — see **RemoteEmojiService** |
| `social_stream_card` | The link-preview card of a status (url, title, description, image, provider), one row per stream. `url_prim` is the md5 of the url, indexed, which is what the cards of one link are found by |
| `social_atp_chat_message` | Persistent local-to-Bluesky chat message identifiers, removed with their local message; `message_prim` (md5 of the Bluesky id, indexed with `did`) finds the local message of a Bluesky id |
| `social_reaction` | Who reacted to which post with which emoji; unique on (actor, post, emoji), so a redelivered `EmojiReact` is refused rather than counted twice. Inserts skip uniqueness conflicts at the database level, preserving an enclosing PostgreSQL transaction. Object-based removal also matches the activity ID, so a delayed Undo or post-insert cleanup cannot delete a newer reaction with the same emoji. A reaction bar is counted by the database (`ReactionsRequest::countByObjectIds()`, `GROUP BY object_id_prim, emoji`, one query for a page) with the reader's own emoji read by a second (`emojisOf()`), so a post is counted in full however many reacted. Not counted: suspended and silenced accounts, accounts on a blocked or silenced instance, and, for the reader, accounts they block, are blocked by or mute (`NOT EXISTS` probes on `social_actor_relation`'s unique index and `social_mute_expiry`). An inbound `EmojiReact` from an account the local author blocked is dropped (`EmojiReactInterface::save()`), and a local reaction to an author who blocked the reader is refused (`ReactionService::create()`, `BlockedByService`) |
| `social_gif` | The instance's shared picture library the composer offers, unique on the slug; the bytes live in appdata beside the custom emoji |
| `social_followed_tag` | The hashtags an account follows: one row per (actor, lowercased tag), unique on the pair; `filled` is when the tag's posts were last read from beyond this server (`FollowedTagsFill`, Unix time, 0 for never), indexed with the tag (`Version1000Date20261009000710`) |
| `social_interest` | For you: one row per (reader, lowercased tag), unique on the pair — the score reading earned it, when (`scored_at`, unix time, so decay is worked out on read), whether the reader added it (`manual`), the rank they pinned it to (`position`, null to float) and the score as the current week began (`score_week`, for the trend arrow) |
| `social_interest_hide` | The posts a reader said "less like this" about, by `stream_nid`, unique on (reader, post); forgotten once older than the feed looks back |
| `social_rec_signal` | For You behavioural learning: owner-scoped fast/slow affinity aggregates, bounded to 300 topics, 400 authors and 20 formats; entries untouched for 180 days can be evicted at capacity. Learning defaults off; consent generations reject late events. |
| `social_rec_event` | For You: a seven-day event-idempotency ledger, so a learning event sent twice counts once. |
| `social_rec_seen` | For You: bounded hashed post/session exposure counts. |
| `social_rec_profile` | For You: one row per reader with the learning consent (`off`, `on`, `paused`), the reader's generation, content balance and onboarding progress, updated by profile-version compare-and-swap (`RecommendationPreferenceRequest`). |
| `social_rec_pref` | For You: a reader's explicit topic preferences, one row per topic and mode. |
| `social_rec_feedback` | For You: the bounded, owner-scoped history of "more like this" / "less like this" feedback that undo needs (`RecommendationFeedbackRequest`). |
| `social_rec_epoch` | One instance-wide epoch used with each reader's local generation to invalidate stale learning events and cursors when an administrator changes the learning switch, without rewriting every reader's profile row. |
| `social_rec_discovery` | Instance-wide hourly ActivityPub/ATProto discovery counters, last attempt/success and batch duration; seven-day retention, with no query terms, topic labels, reader IDs or post IDs. |
| `social_collection` | Collections: an album an account curates out of its own posts, with its title, description and visibility |
| `social_collection_item` | What is in a collection: one row per (collection, post), unique on the pair, ordered by `position` |
| `social_place` | Places: one row per distinct place this instance has seen, deduplicated on (name, country). No geocoder — see the migration. An incoming post's `location` (Pixelfed's `Place`) is found or made here by `NoteInterface`; one of our own posts with a place sends it as `location` |
| `social_import_post` | What an account has brought over from another server: one row per (account, original id), unique on the pair, naming the local post it became |
| `social_import` | The imports an account asked for — a kept upload or a server to pull from — with where the run got to (`state`), when a waiting one goes on (`resume_at`) and what it came to; `Cron\RunImport` works a row off and the Migration page polls it |
| `social_atproto_identity` | One row per local account that is also a Bluesky account: its `did:plc`, its handle (`alice.<host>`, stored, never recomputed), a custom handle on the person's own domain when they set one (`custom_handle`, with when it was last checked and how many checks in a row failed; the account's only while it is here: in `moved_away` and `tombstoned`, `Identity::HANDLE_RELEASED`, handle lookups and the uniqueness check pass it over, while the assigned handle stays the row's for good), its signing key sealed with the instance secret, the public halves, and its state (`active`, `deactivated` — switched off by its owner, `moved_away`, `tombstoned`) |
| `social_atproto_instance_key` | The instance's own keys: the rotation key listed first on every account's DID and the service key its `did:web` names, sealed; a rotated rotation key stays, retired, for the PLC's 72-hour window |
| `social_atproto_repo` | Each repository's signed head: the commit CID and revision, the record count and the blob bytes — written last in a commit, so a failure half-way leaves the previous commit as the repository |
| `social_atproto_record` | The live records of every repository with their DAG-CBOR bytes, the collection and rkey (unique by the hash of the path), and the Social object each came from (`local_id`), so a post maps to its record and back in one lookup, and the revision whose commit wrote it (`rev`, NULL for what was written before it was kept), for `getRepo` with `since` |
| `social_atproto_block` | The Merkle search tree nodes and the commits, by CID: what `getRepo` and the firehose serve, each with the revision whose commit wrote it (`rev`). Records are not duplicated here; they are read from their own table. `getRepo` with `since` serves the head commit and the nodes and records written after that revision, or whose revision is not known (`RepositoryService::streamCar()`) |
| `social_atproto_blob` | The blobs of a repository: a CID naming one of the app's stored documents, its type and size, and `temp_since`, when it became temporary (unix seconds; 0 while a record names it) — see *Blob lifecycle* |
| `social_atproto_blob_ref` | Which record names which blob: the account, the blob's CID and the record's `path_prim`, unique per (record, blob); deleted with the repository |
| `social_atproto_event` | The firehose, one frame per commit, identity or account change or `#sync`, numbered by the database (`seq`) and kept for the 72-hour replay window; `occ social:atproto:serve` reads it |
| `social_atproto_plc_log` | Every PLC directory operation this instance made, logged before it is sent and marked when the directory took it, so `occ social:atproto:plc --repair` can resend what never got through |
| `social_atproto_watch` | One row per Bluesky author somebody here follows: the author-feed cursor the poller continues from, when it last read and when it is due again (`next_sync`, backed off after empty pages), failures and the last error |
| `social_atproto_notify_cursor` | The same bookkeeping per local account with a Bluesky identity, for the AppView's notifications of follows, likes, reposts, replies, mentions and quotes of its records |
| `social_atproto_chat_cursor` | The same bookkeeping per local account with a Bluesky identity, for its direct messages on Bluesky's chat service (`ChatPoller`): the chat log's `rev` read up to |
| `social_atproto_blocklist` | The administrator's Bluesky block list: a PDS host or a DID, with the reason. A blocked account is not resolved, read or heard from; a blocked host blocks every account whose PDS it is |
| `social_atproto_labeler` | The Bluesky labelers each person subscribes to, by DID, with their choice per label value (`ignore`, `warn`, `hide`) as JSON; Bluesky's own moderation service is always applied and needs no row |
| `social_atproto_app_password` | The app passwords a person made for Bluesky apps, by name, stored as password hashes only — the password is shown once — and whether each is `privileged`, which lets an app signed in with it reach the Bluesky direct messages. Good for this app's Bluesky surface and nothing else of Nextcloud |
| `social_atproto_session` | The sessions Bluesky apps opened with those passwords, by the id of their refresh token, with the password that opened them: refresh consumes the row atomically, and access checks that the password still exists, so ending a session or revoking its password ends its tokens |
| `social_atproto_video` | A local post's video on its way through Bluesky's video service: the post and its video document, the state (`queued`, `processing`, `done`, `failed`), the service's job, the blob it stored here, the tries and the reason it failed. The post goes to Bluesky once the row has ended — naming the blob, or as a link; a failed publish attempt is re-queued as `Cron\AtprotoPublish` for bounded retries — and ended rows are pruned after a week |
| `social_atproto_oauth_request` | Bluesky sign-in (OAuth) requests a Bluesky app pushed: the app's `client_id`, how it authenticated, what it asked for, the DPoP key it asked with and its PKCE challenge; once the person agreed, who agreed and the hash of the code handed out, and once that code was exchanged, the session it started — so a second exchange ends that session. Kept a day past expiry, so a PKCE challenge is not taken twice |
| `social_atproto_oauth_session` | The Bluesky apps signed in through OAuth: account, app, granted scopes, the DPoP key every token is bound to, the hash of the one refresh token that is good and of the one it replaced (presenting that one ends the session), and when it ends — two weeks for a public app, never for a confidential one |
| `social_atproto_oauth_replay` | One-time values that may not be used twice — DPoP proof ids, client assertion ids — by hash, until they could no longer be fresh |
| `social_atproto_move` | Moves of a Bluesky account between this server and another PDS, either way (`direction` `away` or `in`): the other PDS, the handle there, the step reached (`repo`, `blobs`, `prefs`, `follows`, `code`, `identity`, `activate`, `done`), how it ended or that it waits for the person's e-mailed code, and why it stopped; while it runs, the session on the other PDS — and, moving here, the signing key made for the account and the code — sealed with the instance secret, all dropped once the move is done |
| `social_verification` | The accounts this instance verified (`VerificationService`), one row per account, unique on the hash of its id: the moderator who verified it and when, and the DID, handle and display name its published verification record names — the DID `''` for an account that has none, verified here only |
| `social_post_hold` | The posts waiting for a moderator: the client's request, the rule that held it, and the digest the queue is unique on |
| `social_story` | Stories — the web client's 24-hour shorts: one picture, video or text card that expires after a day, with its caption, hold time, `expires_at`, the ActivityPub id it travels under (`source_id`/`source_id_prim`) and whether this instance wrote it (`local`) |
| `social_story_view` | Who has seen a story: one row per (story, viewer), unique on the pair |
| `social_list` | Mastodon lists: one row per (owner, list), with its title, `replies_policy` and `exclusive` flag — `group_id`, the Nextcloud group a list follows, `''` for one made by hand, and `visibility`, `private` (the default) or `public`, a list its owner made public and that is a Bluesky list too (see **Lists, here and on Bluesky**) |
| `social_list_member` | Who is in a list: one row per (list, account), unique on the pair |
| `social_filter` | Keyword filters: one row per (account, filter) with its contexts, action and expiry |
| `social_filter_kw` | The keywords of a filter: one row per keyword, with its `whole_word` flag |
| `social_filter_st` | The posts a filter covers by name: one row per (filter, post) |
| `social_convo_state` | What one account has done with one conversation: how far it has read and dismissed the thread, both as a message nid, and whether it has muted it, one row per (account, thread root). The mute is read in three places: `StreamRequestBuilder::markMutedConversations()` sets each status's `muted` for the viewer, a page at a time (reply chains walked to their roots, compared with the viewer's muted roots — memoised per request, the memo dropped first thing in `ConversationsRequest::setMuted()`); the notification queries leave a muted thread's notifications out of the list, the unread count and the digest (`filterMutedConversations()`); and `NotificationService::emit()` raises nothing for one (`rootOf()` against `getMutedRoots()`, the walk made only for a recipient who muted something) |
| `social_domain_block` | Instances one account has blocked for itself: one row per (account, domain), unique on the pair |
| `social_account_note` | The private note one account keeps about another: one row per pair, never federated |
| `social_mute_expiry` | When a mute runs out: one row per (muter, muted), and only for a mute that was given a duration |
| `social_stream_rev` | The versions a status has been through: one row per version including the original, oldest first. `media` (TEXT, nullable) is the attachments of that version as a JSON list of client `MediaAttachment` entities, the shape `social_stream.attachments` stores — kept on the revision because `media_attributes` rewrites a description or focal point on the attachment itself; null on rows from before the column, which read as no attachments |
| `social_stream_del` | A bounded cursor of public and direct-message deletions: status id, visibility, and for direct messages the original recipient actor hashes; public stream filters are kept only for public statuses, and clients receive ids only |
| `social_featured_tag` | The hashtags an account pins to its profile: one row per (actor, lowercased tag), unique on the pair |
| `social_announcement` | The instance's announcements: one row per notice, with the text as typed and the window it is served in (both bounds nullable) |
| `social_announce_read` | Who has dismissed which announcement: one row per (account, announcement), unique on the pair |
| `social_scheduled` | Posts asked to be published later: one row per waiting post, with the client's request as JSON in `params` and the resolved visibility inside it. Since `Version1000Date20261223010001` also how far its publishing got: `state` (0 scheduled, 1 publishing, 2 failed), `attempts`, `retry_at` (unix seconds: when the next attempt may start, or a claim lapses) and `post_id`, the id the post is published under |
| `social_durable_cache` | `DurableCache`'s entries on an instance with no memcache: a hashed key, a JSON value and the unix time it expires at, indexed on that for the purge in `Cron\Cache`. Wherever a memcache is configured, only what `setShared()` writes for a background job and a web request to share — such as the Jetstream listener's cursor and report (`JetstreamState`) |
| `social_ext_user` | The logins of self-registered external users: the Nextcloud user id, which is also their handle, its lowercase form (unique), the password hash, the display name and how the account came to be (`origin`). Everything else about the person is where Nextcloud keeps it for any user |
| `social_ext_signup` | Registrations of external users that are not accounts yet: the handle and email they reserve, the password hash, the SHA-256 of the confirmation token, whether the email is confirmed (`verified`) and whether an administrator has to decide (`approval`), the invitation used and a salted hash of the address it came from Since `Version1000Date20261114000002` also the app authorization request a registration started from an app returns to (`return_to`), and the HMAC of the code sent with the confirmation link (`code_hash`) with the wrong codes tried (`code_attempts`). |
| `social_ext_invite` | Invitation links for external users: the token as it is sent, who made it, how many registrations it admits (`max_uses`, 0 for any number), how many it has (`uses`) and when it expires (`expires`, unix seconds, 0 for never) |

Collection item pages count only readable posts. `CollectionsRequest` reads at most 100 ordered membership keys per batch, hydrates them with the same per-post visibility and archive predicates as before, and refills until the visible page is full or the collection ends. The visible offset also applies to previews; the raw membership count remains the collection's size and capacity check.

AT Protocol TIDs (`Tid`) combine 53-bit microsecond timestamps and a 10-bit
clock id into 13 sortable base32 characters. Encoding, decoding, monotonic
revision advancement and future-revision checks use decimal-string arithmetic,
so this protocol identifier does not depend on PHP's native integer width.

`Version1000Date20261114000002` adds `return_to`, `code_hash` and `code_attempts` to `social_ext_signup`, so a registration made from a phone app can be confirmed in the page it was made on and lead back to the app — see *Registering from an app* under [External users](#external-users). All three are empty or 0 for registrations made before, which then confirm by their link only.

`Version1000Date20261116000001` adds `creation` to `social_req_queue` with the indexes `(status, creation)` and `(author_prim, status)`, and dates the rows already queued with the time of the upgrade — see *Delivering at scale*.

`Version1000Date20261215080001` adds `social_emoji_remote`, other servers' custom emoji served from here — see **RemoteEmojiService**.

`Version1000Date20261216010001` adds `social_atproto_blob.temp_since` and `social_atproto_blob_ref` (see *Blob lifecycle*) and replaces the scan-based sweep of unreferenced blobs `Version1000Date20261215070001` added a column for: it drops `social_atproto_blob.unreferenced`, whether or not that step ran, and the sweep's `atproto_blob_sweep_cursor`. Existing blobs start permanent; the upgrade reads every stored record once in 500-row pages, writes down the blobs it names, and finds unnamed blobs with a paginated join rather than retaining all CIDs in application memory. Blobs no record names become temporary from the time of the upgrade (a blob the sweep had marked included), so the expiry removes them a day later. It stays in the upgrade rather than a background job: a record deleted while the references were still being filled in would take with it a blob another record still names.

`Version1000Date20261214400001` replaces the drain's index on `social_req_queue`, `(status, priority, tries, last)`, with `(status, priority, last, id)`, the order `getStandby()` reads in — see *Delivering at scale*.

`Version1000Date20260927000010` adds the three tables of self-registered external users, `social_ext_user`, `social_ext_signup` and `social_ext_invite` — see [External users](#external-users).

`SessionService::create()` resolves a Bluesky login by handle or DID directly. A
Nextcloud email identifier may match several local accounts, so each matching
account is checked against its own Bluesky identity and app-password hashes;
an account without an identity does not prevent a later match from signing in.

`Version1000Date20260907000001` adds the timeline indexes and the missing primary keys, `Version1000Date20260907000002` adds `social_actor_relation`, `Version1000Date20260907000003` adds the `bookmarked` flag to `social_stream_act`, `Version1000Date20260908000001` widens `social_client.app_client_secret` for its hashed value, `Version1000Date20260908000002` adds the `locked` flag to `social_actor`, `Version1000Date20260908000003` adds `social_report` (moderation reports), `Version1000Date20260908000004` adds the `fields` column to `social_actor` (the profile metadata fields), `Version1000Date20260908000005` adds `social_stream_card` (link previews), `Version1000Date20260909000001` adds `social_moderation` (the silence/suspend decisions, indexed on `level`), `Version1000Date20260910000001` adds the indexes the hot paths were querying as if they existed (`social_cache_doc.id_prim` and `parent_id_prim`, `social_stream_act` by (actor, flag), `social_stream_tag` by tag, `social_action` by (object, type), both queues by `status`/`id`, `social_client.token`, `social_stream.creation`, `social_cache_actor` by (local, details_update) and `social_follow` by (object, actor)) and drops the redundant five-column `ipoha` unique index on `social_stream`, `Version1000Date20260910000002` adds the sortable `trend_*` counter columns to `social_hashtag` zeroed (the JSON `trend` column stays and remains what the API hands back), `Version1000Date20260910000003` fills those columns in from the JSON, `Version1000Date20260911000001` adds the `sensitive` flag to `social_stream`, and `Version1000Date20260911000004` adds `social_followed_tag` (the hashtags an account follows, unique on (actor, tag) — which is also the index the home timeline reads). `Version1000Date20260911000005` adds `social_list` and `social_list_member` — Mastodon's lists and their membership, the membership table unique on (list, account), which is both what makes adding an account twice a no-op and the index the list timeline joins `social_stream.attributed_to_prim` on. `Version1000Date20260911000006` adds `social_filter` and `social_filter_kw` — the keyword filters an account mutes posts with, indexed by owner and by filter, which are the two reads there are. `Version1000Date20260911000007` adds `social_convo_state`, unique on (account, thread root) — the read and dismissed markers behind `/api/v1/conversations`. The conversations themselves get no table: a conversation is a thread of `social_stream` rows derived from `in_reply_to` at read time, and its id is the nid of the thread root. `Version1000Date20260911000008` adds `social_domain_block`, `social_account_note` and `social_mute_expiry` — the per-account instance blocks, the private notes and the expiry of a timed mute, each unique on the pair it is keyed by, which is both what makes writing one twice a no-op and the index its read path probes. An endorsement is not among them: it is a row in `social_actor_relation` with type `endorse`, which is what that table already holds. `Version1000Date20260911000009` adds `social_stream_rev` (the revisions of an edited status, indexed on (status, id), which is the only read there is) and `Version1000Date20260911000010` adds `social_featured_tag` (the hashtags an account pins to its profile, unique on (actor, tag)). `Version1000Date20260911000011` adds `social_announcement` and `social_announce_read` — the announcements and their dismissals, the dismissal table unique on (account, announcement), which is both what makes dismissing twice a no-op and the index the client read probes. The announcements table gets no index beyond its key: every read of it is its whole active set, and it holds a handful of rows. `Version1000Date20260911000014` adds `social_scheduled` — the posts a client asked to have published later — with two indexes, one per read there is: `(actor_id_prim, scheduled_at)` for one account's list and the daily cap, and `(scheduled_at)` for the cron's "what is due across every account", which the first index cannot answer because its leading column is the account. `Version1000Date20260911000020` adds `forwarded` to `social_report`: whether a report was passed on to the instance that hosts the reported account, which the admin API used to answer as a hardcoded `false`. `Version1000Date20260912000001` adds the two indexes `Version1000Date20260910000001` left out: `social_actor.user_id`, which resolves the logged-in user's actor on every authenticated request and had no index at all, and the four trend windows of `social_hashtag` other than `trend_1d` (`trend_1h`, `trend_12h`, `trend_3d`, `trend_10d`), each of which `getTrending()` filters and orders on. `Version1000Date20260912000002` adds `social_actor.bot` — whether a local account is automated, which is what Mastodon's `bot` reports and what decides whether the actor document says `Service` or `Person`; it was accepted from clients and dropped. `Version1000Date20260912000003` adds `social_strike` — the history of moderation decisions, indexed on the account, which is the only read there is. `Version1000Date20260912000011` adds `social_convo_state.muted` — the thread an account has stopped hearing from, a column rather than a table because that row already records what one account has done with one thread. `Version1000Date20260912000010` adds `social_client_auth`, unique on (client, account) with an index on each of the two secrets it is looked up by — and carries the authorization already on each client row across, so a token in use today goes on working. `Version1000Date20260912000006` adds `social_access_block`, unique on (type, value) — one table for two lists, because what differs between Mastodon's two is a severity column and a count, and neither is worth a second table on an instance that holds tens of these rows. `Version1000Date20260912000005` adds `social_announce_react`, unique on (announcement, account, emoji) — both what makes reacting twice with the same emoji a no-op and the index its two reads use. `Version1000Date20260912000004` adds `social_emoji`, unique on the shortcode — which is both what makes re-adding one a replacement rather than a second row nothing can tell from the first, and the index every read of it uses. `Version1000Date20260912000008` adds `social_collection` and `social_collection_item` — the albums an account curates out of its own posts, the item table unique on (collection, post) so adding one twice is a no-op, with a second index on the post because deleting one has to find every collection holding it. `Version1000Date20260912000009` adds `social_story` and `social_story_view` — a picture that expires after a day and who has seen it, indexed on (account, expiry) for the reads and on expiry alone for the cron that sweeps them, the view table unique on (story, viewer). `Version1000Date20260912000012` adds `social_place` and `social_stream.place_id` — where a post was taken, deduplicated on (name, country) with the name hashed because a unique index on a TEXT column is not portable; no geocoder is involved anywhere, see the migration. `Version1000Date20260914000002` adds `social_list.group_id`, indexed — the Nextcloud group a list follows, which is what `GroupListService` reads when a group changes: every list bound to it, whoever owns it. `Version1000Date20260914000001` adds `social_req_queue.object_id_prim`, indexed — the md5 of the id of the object a queued delivery is about, which is what lets a post ask the queue where it got to; empty on rows queued before the column existed, which are at most a few days of retries. `Version1000Date20260914000005` adds `social_gif` — the shared pictures the composer offers, unique on the slug, with the bytes in appdata beside the custom emoji: it is the same shape of thing, a small curated set served to everybody that must not break because a file moved in somebody's Files. `Version1000Date20260914000004` adds `social_reaction` — who reacted to which post with which emoji — unique on (actor, post, emoji) and indexed on the post, which is the read it exists for. A table of its own rather than another `type` in `social_action`: a like and a boost are a fact about a pair, which is what that table's key says, while a reaction carries a third thing and one account may react to one post several times over. `Version1000Date20260915000001` adds `social_filter_st` — the individual posts a filter covers, beside the keywords it matches, which is the other half of Mastodon's v2 filters and the only part of that API this app did not serve. The post is named by its `nid`, the id a client sends, with an index on the filter (how a filter's entries are read and deleted) and one on the status (not unique: two filters of one account, and two accounts, may each cover the same post). `Version1000Date20260915000002` adds `social_import_post` — what an account has brought over from an export, unique on (account, original id). A post written by the importer is a *new local post*: its original id belongs to the server it was written on and cannot be kept, so without this row nothing would remember where it came from, a second run of the same archive would write every post again, and a reply — which an archive names by its parent's original id — would have nothing to hang off. Nothing cascades: a post the account later deletes leaves its row, because the row says "this was imported" and importing it again because it was deleted here would undo a decision the account made. `Version1000Date20260915000003` adds `source_id`, `source_id_prim` and `local` to `social_story`, unique on the hashed id. A story used to be local by definition — no ActivityPub identity, no recipients — so the row had no way of saying whose network it belonged to; it is published to followers as an `Add` now and arrives from peers the same way. The unique index is what makes a story delivered twice one row, which matters more here than elsewhere because a fan-out reaches an instance once per follower on it, and `local` is what decides which stories are published outward and which may be deleted through the API. Existing rows are local and have their id minted on first read rather than in a `postSchemaChange`: a story lives a day, so within a day of the migration the question has answered itself. `Version1000Date20260915000004` adds `social_post_hold` — the review queue. What it stores is the *request*, the same shape `social_scheduled` holds, and not a post: a held post that existed as a row in `social_stream` with a flag on it would be one forgotten predicate away from a timeline, a hashtag page, a profile or an outbox, and this app has shipped exactly that leak before. A post that is not in the table cannot be read out of it by code nobody has written yet. Unique on `digest`, the md5 of the account and the text: a client told its post was held will be pressed again by its user and the Pixelfed app retries a 422 by itself, so without it one post held once would be twenty identical rows for a moderator to work through. Indexed on (`actor_id_prim`, `id`) for the author's own list and the per-account cap; the queue itself is read in `id` order off the primary key, because it is drained by people. `Version1000Date20260915000005` adds `social_stream.archived` — a post its author has put away. Deleting was the only thing this app offered somebody who no longer wanted a post on their profile, which is a bad answer to a common question: a photograph from four years ago is not something to destroy because it has stopped belonging at the top of a profile. A column rather than a table because it is one fact about one post and every read that must not show one is a read of `social_stream`; no index, because almost every row is `false` and always will be, and the queries that filter it are already selected by their own timeline's index. The filter is **fail-closed**: `StreamRequestBuilder::hideArchived()` is applied by the two base selects every stream read is built from, and the two reads that should see an archived post — the author's own list, and a post fetched by its own address — ask for it. A read written later shows none until somebody decides it should, rather than leaking one until somebody notices. Nothing federates: an archived post is still on every server that received it, and taking it back from them is what `Delete` is for. `Version1000Date20260915000006` adds `social_moderation.force_sensitive` and `social_media_block`. The first is the step between doing nothing and silencing — an account asked to put a content warning on its pictures without being taken out of the timelines, which is Mastodon's own tier and what Pixelfed calls `cw` — applied in `StreamRequest::save()` because a local post, a post that arrived in the inbox and a post the importer restored are the same row and a rule that held for one of them would be a rule nobody could explain. The second is the one thing none of the account-level tools does: stop a **file** coming back. A hash of the bytes as they arrive, checked in `CacheDocumentService::saveFromTempToCache()` — the one place an upload and a fetched remote attachment both pass through — with the reason and the moderator beside it, and a count of how many times it has been turned away, because a blocklist with no evidence is one nobody dares remove anything from a year later. `Version1000Date20260915000007` adds `social_stream_view` — who has opened a post. An author could see three likes and had no way to know whether that was three out of five or three out of four hundred; a story has had a view count since it was written and a post had none. What is counted is deliberately narrow: **a post's own page, opened by a signed-in account that is not its author**. Not an impression in a timeline — a post scrolled past has not been read, counting it would make the number meaningless, and it would write a row for every post on every page of every timeline. Unique on (post, viewer), so the number is people rather than visits. It is never federated and is on the author's copy alone: a count that arrived from another server would be a number about that server's readers added to this one's, meaning neither. `Version1000Date20260916000001` adds `social_trend_review` — what a moderator has decided about something that is trending. Trending is counted and shown with nobody in the loop, so the first ugly hashtag to catch on did so on the Explore page of every account here and the only remedy was to wait for it to fall off; Mastodon has nine admin routes for this and the app had none. **Rejected is what is stored, and everything else trends.** The other arrangement Mastodon offers — nothing trends until it is approved — would empty the Explore page of every instance on upgrade and leave it empty until somebody found the new panel; approval is still recorded, because a moderator wants to see what they have already looked at, but it grants nothing that was not already so. One table for the three kinds rather than three: what differs is a word (a tag is named by its text, a link by its URL, a status by its id) and splitting them would be three identical schemas, three queries to keep in step and three things each trend read would have to know about. The filter is applied where a trend list is **read**, never where the counters are written — a rejected tag keeps being counted, so lifting the decision puts it back with the number it would have had, and a decision that could only be undone by waiting for counters to refill is one nobody would risk making. `Version1000Date20260916000004` adds `social_channel`, `social_actor.actor_type` and `social_cache_doc.size` — the three things a `Video` this app publishes needs before a PeerTube will take it. PeerTube has **no video without a channel**: its builder resolves one by looking for a `Group` in the video's `attributedTo` and throws *"Cannot find associated video channel"* when there is none, then fetches that `Group` and looks for a `Person` in *its* `attributedTo`. A Aloha Social account is a `Person` and nothing else, so every `Video` published from here was refused on arrival — silently, and in PeerTube's log rather than in ours. A channel is **an actor like any other** — key pair, inbox, outbox, followers, followable, moderatable — which is the same design `social_team` uses and the reason neither needed the actor machinery written twice; what is new is the type it is served as and who owns it. It is stored under a reserved `channel/<handle>` user id, which no Nextcloud user can have because a user id may not contain a slash. The owner is the **`Person` actor**, not the Nextcloud user, so a channel points at the same thing the wire does. One is made for an account the first time it posts a video and used unless the person picks another: nobody should have to learn what a channel is in order to post a video, and an account that never posts one never grows an actor it did not ask for. It is made when the **post is written**, never when it is serialised — a serialisation happens once per instance a post is delivered to, and making an actor there would be a write on a read path, forty times over. `actor_type` is how it is served as a `Group`. A local actor's type was derived from one flag (`bot`, which moves it between `Person` and `Service`) and there was nowhere to say anything else; `''` means "decide as before", which is every row written until now. `social_cache_doc.size` is how many bytes a stored file is. PeerTube's `isRemoteVideoUrlValid()` wants `size` as an integer on every video file link and drops a link without one, so a `Video` from here arrived with nothing to play; it is recorded when the file is stored rather than measured per serialisation, and the per-account video quota asks the same question. **A post that cannot make a valid `Video` stays a `Note`**: no poster (`icon` is mandatory), no duration, or no channel, and the post is published in the shape Mastodon and Pixelfed both read. Sending a `Video` that is going to be thrown away is strictly worse than sending the one that works. `Version1000Date20261004000002` adds `social_import` — the imports an account asked for, run in the background. Every import used to run inside the request that uploaded the file: each follow is a WebFinger lookup, an actor fetch and a delivery, so a few hundred of them ran into the web server's timeout, and the rate limit that protected the server from that meant a timed-out upload could not be tried again for an hour. A row is one upload (kept in appdata until the run has read it) or one server to pull from, with `total`/`done` written as the run goes and the outcome and a `report` at the end; indexed on (user, id), which is both the page's read and "is one of this kind already under way". `Version1000Date20261008000400` adds `social_stream` (`attributed_to_prim`, `nid`) — a page of one author's posts filters on the author and pages by nid, and with the author alone indexed the database read and sorted every post that author ever wrote before it could hand over twenty. `Version1000Date20261008000401` adds `social_search_term` — the words of each post, so a content search is an indexed equality instead of an `ILIKE '%term%'` no index can answer — and queues `Cron\SearchIndex` to add the posts already stored; the search keeps its bounded scan until that job has reached the newest post. `Version1000Date20261013100200` adds `social_stream_act` (`liked_nid`, `bookmarked_nid`) — when a like and a bookmark were set, as an id on the post nid's scale (`Nid::now()`, the millisecond), so that `/api/v1/favourites` and `/api/v1/bookmarks` are ordered and paged on the mark as Mastodon pages them rather than on the post — with an index per list, (`actor_id_prim`, flag, mark id), which serves the filter and the order as one descending range; the marks already stored are given the id of their post, which keeps them in the order they were listed in until then. `Version1000Date20261016100300` adds `social_actor_relation.activity_id_prim`, indexed — the md5 of the id of the `Block` a `blocked_by` row came from, which is what an `Undo` naming the block by its id alone is matched on; rows stored before it have none. `Version1000Date20261102000001` adds `social_cache_doc.cached` and its index, and dates the copies already stored by `caching`, else `creation`, else the moment of the upgrade. `Version1000Date20261113400001` adds `social_server_block` — the reasons for an instance-wide block or silence, one row a domain, unique on it. The block itself stays where it was, in the two app-config lists `FediverseService` reads on every request; the row only describes an entry on one of them, so a request that decides whether to talk to an instance never reads it.

`Version1000Date20260916000003` adds `social_stream.quote_policy` and `social_quote_grant` — who may quote a post, and the permissions that have been given out. This app answers a `QuoteRequest` already (FEP-044f, the mechanism Mastodon 4.5 quotes run on), but the answer was derived from one thing: whether the post was addressed to the public collection. An author who wanted their public post quoted by their followers and nobody else, or by nobody at all, had no way to say so — and Mastodon's own composer offers exactly that choice on every post. The policy is `public`, `followers` or `nobody`, and **empty for every post written before anybody was asked**, which keeps meaning what it meant: the visibility rule. It lives on the post rather than on the account because it is a decision about *this* post; a default for new posts is a client preference and belongs with the composer's other defaults. What it decides is `Stream::mayBeQuotedBy()`, which is both the rule `QuoteRequestInterface` applies when a request arrives and the rule `quote_approval.current_user` reports to a client, so the two cannot drift. It is advertised outward as `interactionPolicy.canQuote.automaticApproval` — the public collection, the author's followers collection, or the author alone — which is what Mastodon reads before it offers a quote button at all. A quote of a Bluesky post that its author detaches is noticed by the Bluesky maintenance job (`Atproto\Reader\DetachedQuoteSweep`) and reads as `revoked`, the same state a fediverse `Reject` leaves. `social_quote_grant` is one row per permission given: which post was quoted, which post quotes it, who asked, and **the `QuoteRequest` the grant answers**. That last column is the reason the table exists — taking a quote back means sending a `Reject` naming the request that was accepted, and without a row there is nothing to name. Unique on (quoted, quoting), so a request delivered twice (a peer retries) is one row. Changing the policy is deliberately **forward-only**: it does not withdraw permissions already given, because a quote that has been published and read is not undone by a switch being flipped. Taking one back is its own route, which says so and tells the other server.

`Version1000Date20260916000002` adds `social_relay` — the relays this instance subscribes to. A small instance sees only what the people on it follow, so its federated timeline is empty on the first day and thin for months: there is nobody here yet to have found anybody out there, and nobody out there has heard of this server. A relay breaks that circle by rebroadcasting the public posts of every instance subscribed to it. The row is the **subscription**, not the relay: the `Follow` this instance sent, the inbox to deliver to, and whether the relay answered — so a relay nobody here subscribed to has no row, and an `Announce` from a server that merely calls itself one is not treated as a relay's. **The subscription belongs to the instance**, which is why there is no owner column: the `Follow` is signed by the instance actor, and what comes back is for everybody's federated timeline. That also means it cannot go through `social_request_queue`, which resolves its signing key from `social_actor` — `HttpSignatureService::signAsInstance()` signs it and it goes out inline, the same arrangement a forwarded report has. **A relayed `Announce` is not a boost.** Storing it as one would put "relay.example boosted this" in front of every post and hang it off an actor nobody follows; Mastodon treats it as a pointer and so does this — the post is fetched from the server that wrote it through `SearchService::resolveStatus()`, with the same guard a reader pasting a link gets, that the document has to claim the address it came from. Outbound, a **local public** activity is delivered to every accepted relay's inbox beside its followers': subscribing and sending nothing is taking without giving, and an instance that only reads is invisible to every other instance on the relay. Not local, because forwarding a third party's activity would put this instance's name on somebody else's post and loop where two instances both relay; not public, because a followers-only post has an audience that was chosen and a relay is the opposite of one. Unique on `actor_id_prim`, so subscribing twice is the same row.

`Version1000Date20260915000013` adds `social_team` and `social_team_post` — an account a team posts from. Pixelfed's answer to "several people, one voice" is its `Group*` family: twenty models, still beta, and a second social graph beside the one it already has. Nextcloud's answer is the one it has had all along, a group of people who already work together, and this is that group given an account — the one thing in this comparison Nextcloud can do and Pixelfed cannot, because Pixelfed has no idea who works with whom. A team account is **an actor like any other**: a key pair, a followers collection, an inbox and an outbox, followable from Mastodon and Pixelfed, moderatable and suspendable, none of which needed writing again. It is stored under a reserved `team/<group>` user id, which no Nextcloud user can have because a user id may not contain a slash, so it never resolves as somebody's own account on a path that looks one up by user. **No membership is copied**: the Nextcloud group is the membership and it is asked live at the moment somebody tries to post, because a copy of a group is a copy that drifts and the drift is somebody who left the organisation still able to speak for it. `social_team_post` is about accountability rather than display — outside the team the team speaks with one voice, which is the point of having one, and inside it somebody has to be able to find out which of them wrote the thing everybody is now talking about. A moderator sees it too, because a report about a team account is otherwise a report about nobody. `Version1000Date20260915000011` adds `social_cache_doc.transcoded` — whether a stored video has been through the transcoder. This app has never re-encoded anything, deliberately, and the cost of that is not theoretical: **Pixelfed's default `media_types` accepts `video/mp4` and nothing else**, so every `video/quicktime` posted from here, which is every video straight off an iPhone, is dropped by its `verifyAttachments()` without a word to anybody. A column rather than a queue table, because what has to be remembered is one fact about one stored file and the work to do is a query over the documents themselves: a queue table would have to be filled by every path that stores a video and emptied by every path that deletes one, while a column cannot drift from the row it is on. Four states — nobody has looked, converted, not worth converting, tried and failed — and the last two are what stop the same unconvertible file being read on every run for ever. Existing rows are 0, which is correct for both of the things they might be. No index: the job's query is narrowed by `media_type LIKE 'video/%'` on a table where a video is a small minority, and it runs once a quarter-hour over one page. `Version1000Date20260915000010` adds `social_media_tag` — who is named in a post's pictures. Pixelfed's `MediaTag`, and a staple of every photo network there has been; somebody arriving from Instagram expects it on the first day and this app had nothing. A tag is a fact about a **post** rather than about a rectangle on an image: Pixelfed keys its row on a media id and stores a `metadata` blob that in practice holds only a version number, and no client of its own draws a box — so the row here names the post, which is what both reads want, and the day a client wants a rectangle is the day to add the two columns for it. Unique on (post, account), which is what makes re-sending the same list a no-op; a second index leads with the tagged account, because that is what "photos of you" selects on and without it the page is a table scan on every profile visit. The post is recorded twice — by the id a client addresses it with, which orders "photos of you", and by the hash of its ActivityPub id, which is the column `StreamRequest::deleteRelatedTo()` cascades on, so a deleted post takes its tags with it. A tag is also written onto the post as a `Mention` and the post is re-sent as an `Update`: a tag only this instance knew about would notify local accounts and do nothing at all for everybody else. It does not widen who may see the post. `Version1000Date20260915000009` adds `social_story_react` — the reactions and replies a story has been answered with. A story could be watched and nothing else: Pixelfed has three ways of answering one and a verb for each (`View`, `Story:Reaction`, `Story:Reply`), and this app sent and understood none of them, so a story posted to Pixelfed followers came back silent. One table for reactions and replies because they are the same row with a different word on it — who, about which story, what they said — which is how Pixelfed keeps them too. A reply is deliberately **not** a post: no `social_stream` row, so it cannot reach a timeline, a profile or an outbox through a query nobody has written yet, and it is deleted with the story rather than outliving what it was about. Unique on the hash of the activity's own id, which is what makes a retried delivery one row: an inbox is retried, and a reaction counted twice would be two reactions. Indexed on (story, id) for the one read there is and on (story, account) for the per-account cap. Deleting a story now takes its views and its answers with it in one place — `StoriesRequest::deleteRelatedTo()` — which also closes a gap: a story withdrawn by its author with a `Delete` used to leave its view rows behind. `Version1000Date20260915000008` adds `social_discover_cat` — the subjects an instance says it is about. Explore is trending, and trending on a small instance is four hashtags and a wedding, which reads as abandoned rather than as somewhere to start. What an instance would *like* to be known for is a decision its administrators make and not something a counter can arrive at, so this is curated and sits above the counted lists, saying which of the two it is. The hashtags are a JSON array on the row rather than a table of their own: there are a handful of categories on any instance that has them, each naming a handful of tags, nothing joins on them, and the whole set is read at once by the one page that shows it. No index beyond the key, for the same reason. `Version1000Date20260914000003` adds the two columns the actor-cache refresh needed and the index the queue drain was missing: `social_cache_actor.sync_attempt` and `sync_failures` — when this instance last *tried* to refresh a cached remote actor (unix time, 0 for never) and how many attempts in a row have failed since one worked, indexed together with `local`, which is the other predicate of the query that orders on them. Integers rather than a datetime so that "never" is 0 and sorts the same on every database, where a NULL datetime does not. And `social_req_queue (status, priority, tries, last)`: `getStandby()` selects on `status` and orders on the other three, 200 rows at a time, and the only index it had was `(status, id)` — so every drain sorted the whole standby set to pick its window.

`Version1000Date20260927000001` drops `social_feed` and `social_feed_item`, the tables of the feed subscriptions that shipped in 0.26.60 and were removed in 0.26.95; both steps are guarded, so an instance that never had them is left alone.

`Version1000Date20261114000001` drops `social_portfolio`, the table of the portfolio pages, which were removed after 0.26.299; the step is guarded, so an instance that never had it is left alone.

`Version1000Date20261212000001` drops the fourteen `social_3_*` tables Nextcloud Social 0.3 to 0.5 created (`Version0003Date20200611000001`, `Version0003Date20200823023911`), where they still exist: 0.6 started over in the `social_*` tables without copying anything across, so nothing has read them since. Upgrading from before 0.6 is not supported and their rows are not migrated. Each drop is guarded, so on any other instance the step asks for nothing.

`Version1000Date20261215090001` drops the `social_a2_*` tables of Nextcloud Social 0.2 the same way: the ten the released 0.2.x versions created (`social_a2_cache_documts`, `social_a2_request_queue` and `social_a2_stream_action` among them), the shorter names development builds used for those three (`social_a2_cache_docum`, `social_a2_req_queue`, `social_a2_stream_act`), and `social_a2_stream_tags`, `social_a2_stream_dest` and `social_a2_likes`, which only development builds created. 0.3 moved their rows into the `social_3_*` tables, and nothing has read them since.

`Version1000Date20261223020001` adds `social_stream_card.url_prim` with its index, filled by `Cron\BackfillCardUrls`: the url is a TEXT column no database indexes whole, so the posts carrying one link were found by reading every card. It also adds `social_a_crea` (`creation`, `object_id_prim`) to `social_action`, from which the interactions of a trend window are counted without reading the table.

`Version1000Date20261213000001` folds For you's ranked-feed switch into the feature's own: an instance that had `rec_v4_enabled` on gets `interests` on, and `rec_v4_enabled` and `rec_force_legacy_feed`, which served the hashtag feed in the ranked feed's place, are removed. It changes no schema.

`Version1000Date20260925000020` adds `social_interest` and `social_interest_hide` — For you. A step of its own rather than a paragraph of the squash, because the squash is recorded as run on every instance that existed when it was made: a table added to it would reach fresh installs and nobody else. `SquashedSchemaTest` holds only the steps older than the squash to "move data or go into the squash". No index beyond the unique pairs: every read of `social_interest` is one reader's whole set — a few hundred rows at most, because `InterestService` forgets the faintest once there are more — and every read of `social_interest_hide` is one reader's recent hides or the daily purge by `creation`.

`Version1000Date20261023000002` adds the three owner-scoped For You behavioural tables above. Their rows contain only compact scores, event UUIDs and hashed exposure keys; reset and account deletion clear them. `Version1000Date20261025000001` adds the single-row instance epoch used to invalidate every open learning buffer with one database update.

`Version1000Date20261023000003` adds the hourly, instance-wide `social_rec_discovery` table. The administrator health view aggregates these counters by provider and time window; discovery terms and reader or post identifiers are never written.

`Version1000Date20261005000001` adds `social_cache_doc.ai_source`, the provenance a cached picture stated about itself (see the schema table). A column rather than a flag inside `meta`: `meta` is a JSON blob nothing queries, and this one is read on every attachment of every status a client is handed.

`Version1000Date20261016100400` adds `social_stream.root_prim`, indexed — the root of the thread a direct message belongs to, stored with it: its parent's stored root, else the topmost post a walk up reaches, else itself; replies that arrived before their parent are moved under its root when it comes. A chat is a chain of replies each to the one before, and the conversations walked it up a query a level on every read and every poll of their badge, and grouped a chat longer than the walk under wherever the walk stopped, so its conversation id moved with every message. Now the page reads the roots of its messages in one statement, and the thread of a conversation is read from its root however deep it is (`ConversationsRequest::getThread()`); a message without one — stored before the column, until `Cron\ThreadRoots` (queued here) reaches it — is walked as before. For direct threads, when the stored-root read fits within the existing width bound, descendant queries exclude rows already loaded with that exact root. Null or differing roots are still walked, including through messages the eventual viewer did not receive; the final recipient intersection remains mandatory. This avoids spending the remaining reply limit on already loaded messages. Historical direct rows may retain a non-direct stored root. The direct-only thread read loads that indexed legacy cohort within the normal width bound, keeping only descendants reachable from the actual direct root. A bounded fallback walks remaining direct links (up to the conversation width rather than the normal depth) to cover gaps and to resolve historical thread IDs; unrelated direct replies to the public post are never added. The fallback stays width-bounded; threads larger than that may still have incomplete state until repaired. The versioned `thread_roots_direct_filled` flag makes the existing daily BackfillWatch queue a resumable repair on upgraded instances even if the earlier backfill completed. The repair preserves established roots when an intermediate parent is missing, but corrects a known public or other non-direct break, and rewrites only derived root metadata, not content or recipients. Its update compares the observed root first, so a concurrent parent-arrival write wins rather than being overwritten. New messages arriving after the rooted read are picked up by the next refresh. Posts that are not direct messages keep NULL: the muted-thread and hidden-reply checks walk them as they did.

`Version1000Date20261016103300` adds `social_video_views` and `social_video_seen` — the public view count of a video posted here, and the day's dedupe behind it (see the schema table and **Where somebody stopped watching**). Two tables because they keep different things for different lengths of time: the number for as long as the post exists, the viewers for the day they were counted on.

`Version1000Date20261006000010` adds `social_stream_rev.media`, the attachments of each recorded version of a status (see the schema table).

`Version1000Date20261021000001` adds `social_stream_del`, a cursor of the latest 10,000 status deletions, trimmed on every hundredth insert by the id the insert returned (`StatusDeletionEventsRequest::trimBelow()`), so recording a deletion costs no `MAX(id)` read and usually no delete. `Version1000Date20261021000002` adds visibility and the hashes of original recipients; `Version1000Date20261021000003` adds the hashed followers collection for unlisted and followers-only posts. The daemon can remove deleted direct messages only from direct streams belonging to original participants, and unlisted/followers-only deletion events only from home and list streams of original recipients or accepted followers of that exact collection, without retaining post content. Private deletion events carry no hashtags and never reach public or hashtag streams.

**The steps change their tables together.** Every one of them extends `SchemaStep`, not Nextcloud's `SimpleMigrationStep`. Before it changes a table, a step has to know the schema of the whole Nextcloud, and MariaDB opens every table once for every long text column to answer that: a tenth of a second on most servers, five minutes on a Raspberry Pi with many apps ([#3367](https://github.com/AlohaSocial/social/issues/3367)). Nextcloud asks once for a step that changes nothing and three times for one that does, about 250 times for an upgrade from 0.24. So `PrepareUpgrade` tells `SchemaStep` which steps are to run, the first of them makes the changes of all, and the others find theirs made; the rows are still filled in step by step, in order. `PrepareUpgrade` also says before the upgrade how long it will take, and `UpgradeProgress` writes to the terminal how far a long pass over the rows has got. What this asks of a new step:

- Extend `SchemaStep` and change tables in `change()`. Look whether the change is there already, and answer `null` if so.
- Do not carry anything from `change()` to `postSchemaChange()` in a property: another object may have made the change.
- A step that needs the rows of an earlier one filled in first, such as one that drops the column they were read from or adds a unique index over them, answers `true` in `waits()`. The steps from there on make their changes together again.
- In `preSchemaChange()` the tables are those of the *last* step, unless the step waits.
- A hook that needs the schema takes it from `$this->schema($schemaClosure)`, which does not read it again.

Two of those deserve a warning.

`Version1000Date20260907000001` adds an autoincrement `BIGINT` primary key to `social_stream_dest` and `social_stream_tag`, the two highest-cardinality tables. On MySQL/MariaDB that is a full table rebuild, so on a large instance `occ upgrade` will sit there for a while with the instance in maintenance mode. The change is correct and needed; the cost is not obvious from the migration.

`Version1000Date20260910000001` costs what it looks like — fifteen index statements, no table touched — on MySQL/MariaDB and PostgreSQL only. SQLite cannot change an index in place: Doctrine implements every one of them as a full table rebuild, so the same migration copies ten tables (`social_stream`, `social_cache_actor`, `social_cache_doc`, `social_follow`, `social_action`, `social_client`, both queues and both stream side tables) out, drops them, recreates them and copies the rows back. Plan the window for a rewrite of nearly the whole schema and for peak disk of about twice what those tables occupy. Nothing is at risk — SQLite DDL is transactional — but an operator sizing the outage from the MySQL figure will be wrong by an order of magnitude.

`Version1000Date20260910000003` exists because the step before it was wrong about the cron. `manageHashtags()` skips a hashtag whose freshly counted trend equals the JSON already stored, which on an instance that has just upgraded is the normal case — so the zeroed counter columns would never have been written, and `getTrending()` reads nothing else. The backfill pages through `social_hashtag` on its primary key, leaves rows already in agreement alone, and is a no-op on a fresh install. `Version1000Date20261009500100` widens `social_hashtag.hashtag` from 63 to 127 characters, the width of `social_stream_tag.hashtag` it is counted from, on instances that created the table at 63: the squashed schema creates it at 127 but adds only missing columns to a table that exists, so an upgrade from 0.24.1 kept 63, and on PostgreSQL and MySQL a tag between the two widths fails the trends pass. An instance on a release before 0.23 created its tables before every step the squash replaced, and three of their changes cannot wait for a later step, so the squash makes them on a table that exists: its `preSchemaChange()` removes duplicate (object, actor) pairs from `social_follow` — the old unique indexes led with `accepted`, so a pair could be there pending and accepted, and the accepted row is kept — before `social_f_oa_u` makes the pair unique; it widens `social_client.app_client_secret` to 127 before `Version1000Date20261008000100` hashes the secrets into it; and it makes the `id` it adds to `social_stream_dest` and `social_stream_tag` their primary key, which MySQL requires of an autoincrement column. `Version1000Date20261011500100` does the rest: it drops the indexes the history dropped (`afoa`, `aoa`, `social_f_oa`, `ipoha`, `ts` and the unnamed unique index on `social_stream.nid` beside its primary key), gives `social_cache_doc.account` its default, and covers an instance that ran the squash before it did the widening and the keys. `UpgradeFromReleasesTest` replays the upgrade from the schemas 0.10.0 and 0.24.1 leave, and the upgrade workflow runs it from 0.10.0 on Nextcloud 34, then takes Nextcloud to 35.

There is no downgrade path, and none is possible: `Version1000Date20260611000001` drops tables outright.

`Version1000Date20260925000001` brings `social_stream_tag.hashtag` into that normalised form for the rows written before posts' tags were stored in it: they used to be kept as their author wrote them, compared through `LOWER(st.hashtag)`, and no index answers a comparison over a function of the column. It queues `Cron\BackfillHashtags` rather than rewriting the table in maintenance mode; until the job reaches a row, that post is missing from the timeline of a tag it spelled another way. The job pages on the primary key, reads only the rows whose tag is not lowercase where the database's `LOWER()` folds Unicode (every row on SQLite, whose does not), and where two tags of one post become the same one deletes the second rather than letting the unique `(stream_id, hashtag)` index refuse the rewrite. When it is done it drops the trends' bucket mark, so the next trends pass counts its window again from the rewritten rows.

`Version1000Date20260925000002` adds that `account_lower` column and fills it in for the rows already cached, paged on the primary key. The account search behind the mention picker, `/api/v2/search`, `/api/v1/accounts/search` and the unified search used to match a prefix of `account` under `COLLATE utf8mb4_general_ci` on MySQL, and the lookup by handle compared `LOWER(account)`: an unindexed column either way, so every keystroke read every cached actor. They compare the lowercased copy as it stands now (`CacheActorsRequest::searchAccounts()`), which MySQL and MariaDB answer as an index range; PostgreSQL and SQLite plan a prefix `LIKE` as a range only under a C collation or `case_sensitive_like`, so there the search is still a scan, of one short column, while the lookup by handle is an index lookup everywhere.

A row a unique index may refuse — an idempotent save, or an insert that falls back to an update when the row is already there — is written through `CoreRequestBuilder::insertUnlessDuplicate()`. Inside an open transaction it runs the INSERT in a savepoint and rolls back to it when the index refuses the row: PostgreSQL aborts the whole transaction at a failed statement, so a bare insert-then-catch inside the repository batch of a Bluesky app's write, or inside any other transaction, would fail everything after it. Outside a transaction the INSERT runs on its own.

There is no notifications table: in-app notifications are stored in `social_stream` as `SocialAppNotification` items. (A `TABLE_NOTIFICATION` constant naming a `social_notif` table that no migration ever created used to be declared here; it has been removed.)

---

## Key Services

The business logic lives in `lib/Service/`.

### Account & Identity

Remote actor miss entries share one `DurableCache` across requests: permanent
not-found, invalid-response and other non-retryable failures are held for ten
minutes, while transport failures and retryable HTTP statuses (`408`, `425`,
`429` and `5xx`) are held for 30 seconds. A `Retry-After` on an ActivityPub or
AppView error extends that interval to at least the requested delay, capped at
one day, so temporary DNS outages allow recovery sooner and remote rate limits
are not retried before their requested delay.

- **AccountService** — Creates local actors (generating an RSA key pair via `SignatureService`) and marks them deleted, refreshes the local actor cache (avatar, display name, follower/following/post counts), performs "blind key rotation", and reaps actors past their deletion retention
- **ActorService** — Saves/updates cached `Person` rows and resolves an actor's cached header image
- **CacheActorService** — Central actor cache/resolver. Looks up actors by ActivityPub id or `user@host`, fetches unknown remote actors over WebFinger + HTTP on a cache miss, and probes their followers/following/outbox counts. The three collections are fetched together in one `retrieveObjectsMany()` round instead of one after another; a collection that fails or is not an `OrderedCollection` leaves that field's stored total alone while the others update. The cron refresh (`manageCacheRemoteActors()`, `SYNC_BATCH` of 50 per pass) records every attempt in `social_cache_actor.sync_attempt`/`sync_failures` and takes the oldest attempt first. It used to select on `creation` — which for a remote actor is the `published` date its own instance reports and never moves — with no order and no record of having tried, so fifty rows on a dead instance were the fifty the refresh picked every twelve minutes and no live profile was ever refreshed again. A failure now doubles the wait from an hour (`CacheActorsRequest::syncWait()`, applied both in SQL by `limitToSyncDue()` and by the service) and after `SYNC_MAX_FAILURES` (10, about six weeks) the refresh stops asking. Nothing is deleted by any of that: the row, the follows pointing at it and the posts it wrote stay, an on-demand fetch still goes to the network, and one that works resets the count. `getFromId()` memoises what it resolved, so a page that names one author five times asks once; the memo holds at most `MEMO_LIMIT` (500) actors, least recently used out first, and `Cron\Queue` (before each delivery batch and the inbound queue), every `Cron\Cache` step and `social:worker` empty it with `forgetMemoised()`, because cron.php runs every job in one process and an actor held from an earlier batch would hide a key rotation. A fetch on a cache miss that fails is remembered for ten minutes in `DurableCache` (`MISS_NAMESPACE`, `MISS_SECONDS`, the same instance that keeps the `social.actoralias` addresses): until then `getFromId()` answers that id with `CacheActorDoesNotExistException` rather than asking its server again, so a post whose author is gone costs one connect attempt per ten minutes rather than one per like, boost or reply. A Bluesky account the AppView did not give is remembered the same way, unless it has been stored since. A refresh (`getFromId($id, true)`) is not held back. `getCachedFromId()` is the same lookup without any fetch — the row, or the row an alias names — which is what the unified search asks
- **AccountService::assertHandleAvailable() / linkExternalHandle()** — The setup screen's two answers. `NavigationController::navigate()` no longer creates an actor on the first load: a person without one is handed `needsAccount`, a `suggestedHandle` (`generateHandleFromUserId()`) and the `linkedHandle` their profile already names, and `LocalController::accountCreate()` makes the actor when they ask, with the handle they chose — refused when it is another Nextcloud user's id (one person publishing as another) or an actor already holds it. `accountLink()` writes an account elsewhere into the profile's `fediverse` field, which is where `ColleagueService` looks, and creates nothing. An account created here is written into that field too, when it is empty (`publishHandleOnProfile()`, from the local-actor cache refresh, after the cached copy that answers WebFinger is written): Nextcloud verifies the field through a WebFinger request over https before storing it and logs every failure as an error, so the write is not attempted on a plain-http address, a refused value is taken back off core's in-memory account (it would otherwise fail every later write to the account in that process, the display name's included), and a failure is left alone for a day (`HANDLE_PUBLISH_RETRY`, kept per user in `handle_publish_failed`) rather than retried on every profile save and cron pass. **Nothing that reads creates an actor either**: every controller's `initViewer()`, `/api/v1/global/account/info`, `/oauth/userinfo` and the Bluesky settings and recovery routes look one up without the create flag, through `Controller\OwnAccount` where the route acts as the account. They used to set it, so the first request the page made — while the setup screen was still on screen asking — minted the identity, and the answer came back as *that handle is taken*. The two places that do create are where somebody asks: `accountCreate()` and `occ social:account:create`, plus the user-migration import, which is restoring an account that already existed
- **The address, on the first setup** — `cloud_url`, which every id is built from, is never copied silently. `NavigationController::navigate()` hands an administrator the derived address (`CheckService::derivedCloudAddress()`, else the page's own) with `CloudAddressRules::problems()` for it, and stores nothing; `CloudAddressSetup.vue` checks what is typed by the same rules (`src/utils/cloudAddress.js`) and has the server test the address and the domain of the accounts (`POST /admin/hosting/address`, `AddressProbe`) before it posts them to `ConfigController::setCloudAddress()`, which refuses `http`, loopback names, bare IP addresses and `/index.php` unless `allowUnsafe` is sent, refuses anything that is not an absolute http(s) URL always, and refuses with 409 once an address is stored; the page then goes on to the set-up guide. `occ social:reset --uri` follows the same rules (`--allow-unsafe-uri`). A non-administrator on an unconfigured instance is told to ask, and `SetupNotificationService` notifies the administrators once (`setup_admins_notified`). The query-string `cloudAddress` the navigate route once accepted is gone
- **SetupGuideService** — the steps after the address, on `admin/SetupSection.vue`: what each one tests (`check()`), and which are done or skipped (`setup_guide`). The guide tests its way forward and stops at the first step that needs somebody; it is the first section of the Overview until it is closed, then the last. `WebServerInfo` finds out what the rules for the web server are written from, and `src/utils/webServerRules.js` writes them for Apache, nginx, Caddy and Nginx Proxy Manager (`WebServerRules.vue`, also in `SetupChecks.vue`); its test holds them to `contrib/webserver`. `TestMessage` sends a direct message to another server and follows its delivery and the answer
- **A first visit from an app** (alohasocial/social#2455) — Somebody whose first contact with the app is a phone or desktop client signs in on `GET /oauth/authorize` without an account here. `OAuthController::authorize()` runs every check of the request first — the response type, the PKCE method, the client, the registered `redirect_uri`, the scopes — and an invalid request is refused as before, with nothing offered; only then is the account looked up, and where there is none the `oauth2` page gets a `setup` initial state (`suggestedHandle`, `socialAddress`, `bluesky`) in place of `account`. `OAuth2Authorize.vue` asks for the username with `AccountSetupForm.vue`, the same component the setup screen uses, posting to the same `accountCreate()`, and then loads its own address again: the client's request lives in that address, so the consent drawn the second time is for the new account and the same `client_id`, `redirect_uri`, `scope`, `state` and challenge, checked again. `authorizing()` issues no code without an account (403 `account-not-set-up`), so a bearer token still always names one. A Bluesky app's pushed request takes the same path: `AuthorizationServer::requested()` checks the request without an identity, the setup is offered, and on the reload `pending()` makes the account's Bluesky identity, as on any first need of one (until the PLC directory has taken it, the sign-in is refused as `invalid_request` *This account has no active Bluesky identity here*, as for any account in that state). With Bluesky off, a Bluesky app's request is refused before any of this, as it always was. Every other client route a Nextcloud session or app password reaches without an account answers 403 `{"error", "code": "account-not-set-up", "setup_url"}` (`AccountNotSetUpException`, a `ClientNotFoundException`, so the routes that hand their credential failures to `error()` hand this one on too): `MastodonApiController::initViewer()` and `ClientApiController::initViewer()` raise it where the session's user has no actor, a route that also answers anonymous callers (Mastodon's `initViewer()` without `$exception` or with `$publicRoute`, `ClientApiController`'s with `$required = false`) answers such a caller as anybody, and the `Controller\OwnAccount` trait (`ownAccountOf()`, `notSetUp()`, `unlessNotSetUp()`) raises and answers it for every route outside those bases that acts as the reader's own account — `LocalController` (answered by `TNCDataResponse::failFor()`, in its envelope), `AtprotoAccountController`, `AtprotoRecoveryController`, `AtprotoFeedsController`, `ReviewController`, `ModerationListController` and `MigrationController`'s session routes; a route that finds no Bluesky identity to act on says *not set up* where there is no account either. Routes keyed by the Nextcloud user alone (labeler subscriptions, Bluesky app passwords, the list of moderation lists) answer as they did. A bearer token whose account is gone stays a 401: no token is issued without one. `AdminApiControllerBase` resolves no account at all — moderating needs none — and the XRPC routes sign in with a Bluesky identity and an app password made in the account's settings, neither of which exists before the account does, so a sign-in there is refused before anything could say *not set up*, and saying it would tell a stranger which email addresses belong to people here
- **CacheActorService** — Central actor cache/resolver. Looks up actors by ActivityPub id or `user@host`, fetches unknown remote actors over WebFinger + HTTP on a cache miss, and probes their followers/following/outbox counts
- **RelationshipService** — blocking and muting: stores the relation, severs follows in both directions on a block, and federates `Block`/`Undo{Block}` unless the `federate_blocks` app setting is `0`. Mutes are purely local and never federated.

### Content & Timelines

Local post edits write a UTC, second-precision ActivityPub `updated` value
strictly later than the previous edit, so peers can order rapid successive
`Update` activities.

- **StreamService** — Core stream/timeline engine. Assigns ActivityPub ids, expands recipients (public/unlisted/followers/direct), resolves reply chains, detects stream types, deletes local items, and reads the timelines (home, local, global/federated, tag, account, liked, direct, notifications). Deleting a post takes what belongs to it with it: `StreamRequest::deleteRelatedTo()` removes the `social_stream_dest`, `social_stream_tag`, `social_stream_act` and `social_stream_card` rows, the `social_action` rows pointing at the post, and its cached attachment rows together with the files on disk. The cascade sits in `StreamRequest`, so every caller gets it rather than retention alone. `syncRemoteTimelinePage()` processes at most 20 entries per queued request; `RemoteOutboxPageReader` owns fetching one ActivityPub page, resolving its `first` and `next` links, and restricting links to the actor's host and port. A known outbox post is not imported again, but one stored without its attachment metadata gets media restored from the saved `source` and queued for the media worker; a relative object link is resolved against its outbox page. The durable per-account cursor lets a profile request another page only when its locally stored posts run short; a 15-minute refresh of recent posts leaves older-page progress alone. The imported post fields still use the inbox path's validation helpers. It used to read only the first page, leaving the rest of a remote profile's history unavailable
- **PostService** — Creates posts (text, attachments, reply-to, mentions, hashtags, the content warning and the `sensitive` flag) and edits existing local posts, delegating federation to `ActivityService`. A visibility a client sent is translated once, in `Post::setType()`: Mastodon calls a followers-only post `private` and this app calls it `followers`, and a visibility the app does not recognise becomes `direct` rather than being addressed to `as:Public`. The content warning is stored as plain text on both paths (`strip_tags()`), because it is read as plain text everywhere it is shown — as the object's `summary`, as `spoiler_text`, and interpolated rather than rendered by this app's own frontend; entity-encoding it federated `Bob&#039;s finale` and baked the entities into the next edit. The body takes the opposite path: it is rendered by `LinkifyService` after the recipients and hashtags are resolved, so the links in the published HTML and the `tag` array come out of one parse
- **PostReviewService** — First-post review and the spam rules: which posts a person should see before anybody else does, and what happens to one afterwards. Two switches, both on by default (`review_first_post`, `autospam`), and a very short list of rules — the first post of an account that has published nothing here, a wall of links in a short post, and mentions scattered by an account nobody follows and that follows nobody. No wordlist and no score: a queue that says "0.82" tells a moderator nothing they can act on. A **direct message is never held**, because putting private correspondence in front of a moderator who was not written to, for a machine's reason, is worse than the spam; neither is a post by an account a moderator has already decided about, which is being dealt with by that decision. What is held is the request — `StatusAssemblyService` turns it back into the `Post` an immediate one would have been, and approving publishes it dated now, since that is when it became a post. Refusing records a `delete_statuses` strike, so the author is told and the next moderator can see it happened. The review runs in one place, `PostService::review()`, which `createPost()` calls after every refusal and before anything is written, so every local post passes it whatever door it came in by; the caller hears of a hold as a `PostHeldException` carrying the stored request, built from the `Post` by `StatusAssemblyService::paramsOfPost()`. A `Post` says how it is to be reviewed (`Post::REVIEW_*`): held (the default), refused without being stored (a Files comment), or exempt — an approved post, a scheduled post when it goes out, and posts the server writes itself (a move announcement, the Bridgy Fed command, `occ social:note:create`). The review is asked about `Post::getAuthor()`, the person who wrote it, not the team it may be published as. A scheduled post is reviewed by `ScheduledStatusService::schedule()` while its author is there to be told; a held one keeps its `scheduled_at` in the request, and approving it schedules it for that time while it is still ahead (`scheduleApproved()`)
- **StatusAssemblyService** — The post a stored request becomes, and the request a client's `Status` becomes. Shared by the scheduler and the review queue: a note built by one path and federated by another drifts, because the quote approval, the language fallback and the source snapshot all happen inside `PostService::createPost()`. The post a stored reply answers is looked up as its author, since the cron runs with no viewer and an approval with the moderator's, and a followers-only or direct parent is visible to neither; a parent the author can no longer see, or that was deleted while the reply waited, fails the post (`StreamNotFoundException`) instead of publishing it on its own, because the parent is what narrows a reply to a direct message to a direct message
- **ScheduledStatusService** — `POST /api/v1/statuses` with a `scheduled_at`, and the publishing of what it stores. Keeps the client's request rather than a rendered post, because publishing has to go through `PostService::createPost()` over a `Post` assembled exactly as `StatusApiController::statusNew()` assembles one — a note built by one path and federated by another would drift on the quote approval, the language fallback and the source snapshot. `MIN_LEAD_TIME` (300 s) is Mastodon's five-minute minimum and is also what makes the cron interval workable; `MAX_PENDING` (300) and `MAX_PENDING_PER_DAY` (25) are Mastodon's caps, and are needed because a scheduled post is the only thing a client can store unpublished and unbounded where no moderator can find it. The visibility is resolved at scheduling time so a later change of `source[privacy]` cannot move a waiting post's audience, and everything `createPost()` would refuse — length, an unusable poll — is refused while there is still a client to tell. A scheduled `Idempotency-Key` is scoped to the authenticated credential and actor; the decoded request is fingerprinted (object keys sorted, arrays kept in order). `ScheduledStatusesRequest::saveIdempotently()` commits the waiting row and a unique fingerprint/row-id record in `social_durable_cache` in the same outermost database transaction, regardless of configured memcache. The losing insert rolls its row back and reads the winner. For one hour the original row can be replayed before scheduling limits are checked; a different request or a row already published or deleted is a 409, not a second post. Only the digests and row id are in the expiring replay record; the existing cache purge removes it. The pre-schedule review resolves and validates the author's attachments without changing their visibility: a rejected or conflicting schedule must not make an upload public, and the publication path scopes it to the final audience when it goes out. Unkeyed and held requests otherwise keep their existing paths. The posts of an account whose Nextcloud user is disabled are held — not claimed, published once the user is enabled again — and that account is left out of the run's next read (`getDue()`'s `$exceptActors`), so its waiting posts do not fill the window. `publishDue()` claims a row with an `UPDATE` that repeats what made it due, so of two workers that read the same row only one changes it, publishes, and removes the row afterwards. The claim also fixes the id the post gets (`post_id`, handed to `createPost()` with `Post::setId()`) and holds for `CLAIM_SECONDS` (900): a row whose process was killed is due again after that, and the run that takes it looks for a post of that id first. Finding one, it only does what `createPost()` does after storing it (`PostService::completePost()`: the deliveries, unless any are on record, under the `Create` id servers already know, and the event Bluesky listens to), so nothing is posted twice. An attempt that stored nothing is made again after `RETRY_AFTER` (5 and 15 minutes, an hour); after `MAX_ATTEMPTS` (4), or at once for a refusal that would only be repeated, the row stays as `failed` and the author is told once (`scheduled_failed`). `retry()` publishes a failed post in the author's own request
- **PollService** — Federated polls: serves the Mastodon Poll entity of a stored `Question` and votes on remote polls (one vote note per choice to the poll's author; the viewer's choices are remembered in the per-viewer stream action, authoritative counts arrive as `Update{Question}`). A vote, local or arriving as a vote note, is checked and counted under a per-poll lock (`ILockingProvider`, `social/poll-vote/{nid}`) on a copy of the poll read once the lock is held: the counts are written back as a whole row and "already voted" is read before counting, so two votes at once would otherwise both pass and the second would overwrite the first's count. A vote waits up to three seconds for another on the same poll and is refused with a 422 after that. Choice indices must be integers or digit-only form strings within the poll's option range; a malformed choice rejects the whole vote before it is counted or sent. The new counts are in the stored poll when the vote is answered; the followers' servers hear of them from `Cron\PollCounts`, one queued job per poll due three minutes after the first vote it covers (or as the poll closes), as an `Update{Question}` with an id of its own — votes leave the poll's `updated` alone, and an id made of that would be dropped as a repeat
- **FollowService** — Follow/unfollow flows, follower/following collections, and relationship lookups
- **LikeService** — Creates and undoes Like activities
- **ReactionService** — Emoji reactions to posts, sent as `EmojiReact` and taken back with its `Undo`. A reaction is stored before it is sent, and sent only where it can arrive: `reachesAuthor()` reads the post's server's NodeInfo software name from the bounded directory cache (`ActivityService::peerSoftware()`, no network I/O) and answers true for this server and for software that shows `EmojiReact` (Pleroma, Akkoma, the Misskey family, Fedibird), false for software that drops it as an unknown activity (Mastodon and its forks, GoToSocial, Pixelfed, PeerTube, Lemmy) and null for a server not in the cache, which is sent to as before. Where it is false the reaction and its `Undo` stay here, and `POST /api/v1/statuses/{nid}/react` answers `reaction_reaches_author: false`, which the web app turns into a note that the reaction is visible on this server only. It is not sent as a plain `Like` instead, as Misskey does: on Mastodon that becomes a favourite, which the reader's own favourite and their other reactions would share, and taking either back there would undo both
- **StreamPruneService** — Retention: deletes remote statuses older than `retention_days` (default 0 = disabled) that no local user interacted with, whose author nobody follows, that no local status replies to or boosts, and that are not DMs — together with their dest/action/tag rows and cached attachments. Runs bounded in the Cache cron and unbounded via `occ social:stream:prune`. The old remote statuses are walked in (`creation`, `id_prim`) order, a chunk of 500 candidates at a time off the `creation` index, and only the candidates are asked the protection rules; where the walk got to is kept as `retention_checked` (`day|creation|id_prim`) after every chunk, so the next chunk and the next run carry on from there and a kept post — most of the old table on a real instance — is judged once a day rather than on every chunk of every run. The first run of a new day starts again from the oldest row, so a post that lost its protection goes a day later at most. A cron pass with its ceiling of 5,000 deletions judges at most `MAX_CHUNKS` (40) chunks. Whatever `retention_days` says, every pass also purges the queue rows nothing will act on again and the `SocialAppNotification` rows older than `notification_retention_days` (default 90): local rows about a local user's post, read once from the bell and never federated
- **RemoteFetchQueue** — The remote fetches a page would like done and must not wait for. A page shows what is cached here and hands what is missing to this, which queues one background job per piece (`IJobList::has()` first, so a page asked for a hundred times before cron runs is still one job per argument, and at most `MAX_PER_CALL`, 20, per call); the next look at the page has it. `resolveActors()` queues a `Cron\ResolveActor` per uncached actor, and `resolveAccounts()` one per `user@host` handle (an opened starter pack's members not held here) — used for the people named in a page's pictures (`PostDecorationService::attachTaggedPeople()`, which reads them from the cache in one query and used to fetch each miss over HTTP while the timeline was being built) and for the accounts a remote account's followers/following collection names (`ActivityPubFollowListSource`, read in the background; the list used to resolve up to 80 entries one after another at the federation timeout each while the reader waited). `fillFollowList()` queues that read, a `Cron\FillFollowLists`, at most once per `FOLLOW_LISTS_INTERVAL` (ten minutes) per account and direction (`social.followfill`). `refreshTimelineState()` queues a `Cron\SyncRemoteTimeline` for a remote account whose profile's first page a signed-in reader opened, at most once per `TIMELINE_SYNC_INTERVAL` (15 minutes) per account, stamped in `DurableCache` (`social.outboxsync`) when queued; the profile route reuses its returned queued/pending/failed/idle state instead of rereading the same pending and failure markers for response headers. `syncTimeline()` retains the boolean queued/not-queued contract for other callers. The profile route used to read the outbox and import up to 20 posts before answering, on every page including each scroll
- **CacheActorSweepService** — The other half of retention, for accounts rather than posts: evicts the cached remote actors nothing here refers to any more, with their avatars and headers. A row is written the first time this instance meets an account — a like on a local post, a boost seen in a timeline, a reply in a thread — and until this existed nothing removed one but the account's own instance sending a `Delete` (`PersonInterface`) or a moderator purging its domain (`ModerationService`), so a year of federating left tens of thousands of rows and a picture each for accounts nobody here has anything to do with. An actor goes when nobody here follows it, it follows nobody here, no post of its is stored, no follow request or block/mute/endorsement names it either way, and it has been neither seen nor tried for `cache_actor_days` (default 180; 0 disables). Paged like `StreamPruneService` and bounded per cron pass (`Cron\Cache::SWEEP_BATCH`, 500). What is swept is fetched again the moment it is needed, so what is lost is a request and never a relationship or a post. A like or a boost of a local post is deliberately not one of the conditions — the same line `tootctl accounts prune` draws: the `social_action` row stays and names the actor, and the profile is fetched again when the list of who liked the post is opened
- **BoostService** — Creates and undoes Announce (boost/reblog) activities. One Announce stream row per (post, booster), looked up with `StreamRequest::getAnnounceBy()`: a second booster gets a row of their own rather than being folded into the first one's, so the row names who boosted and an Undo names an Announce its signer made; a boost is counted from the per-booster `social_action` rows. Rows stored before boosts had one row each — attributed to one booster, carrying the others' followers in `cc` — are left as they are. Two followers boosting the same post are two cards in the home timeline, each naming its booster; `filterDuplicate()` only hides the viewer's own boosts
- **ActionService** — Dispatcher for the Mastodon-style status actions. favourite/unfavourite create and delete a Like, reblog/unreblog an Announce, and bookmark/unbookmark toggle the viewer's local `bookmarked` flag (never federated, served by `/api/v1/bookmarks`), and pin/unpin hand off to `PinService`; `mute`/`unmute` mute the conversation. `translate` is deliberately **not** one of these: it used to be, returning the status unchanged, which a client cannot tell from a translation — it is `StatusApiController::statusTranslate()` now, answering a Translation entity from a real provider
- **TranslationService** — One status in the reader's language, through whatever translation provider this Nextcloud has (`OCP\TaskProcessing`, the same one Talk, Mail and the assistant use). There is no translation engine in this app and there should not be one. A server with no provider announces `configuration.translation.enabled: false` and the route answers 503; it never hands back the original text, which is what the old stub did and what a reader could not tell from a translation. The body and the content warning are always translated, then poll options and alt texts while `MAX_TEXTS` lasts — each text is a round-trip — and what is past the budget is left out of the entity rather than returned untranslated
- **NotificationGroupService** — Mastodon 4.3's grouped notifications: favourites and boosts of one post, and follows, become one group with a count and a sample of accounts; mentions never group. The `group_key` names what the group *is* (`favourite-{status id}`), never the notifications in it, so it still names the same group after more arrive and a client's dismiss still lands
- **NotificationPolicyService** — The five questions an account may ask about whoever is writing to it (`for_not_following`, `for_not_followers`, `for_new_accounts`, `for_private_mentions`, `for_limited_accounts`), and the requests inbox the held notifications are gathered into, one row per sender. Everything starts at `accept`, and an account that has not touched the policy pays no query for it. `drop` behaves as `filter`: the row is written by the inbox long before anybody reads it, and the policy is applied when the list is read, so a policy loosened next week can still show what it caught this week. The hold rules (`isHeld()`) are applied in three places and are one piece of code: `partition()` for a page when the list is read, `isHeldFor()` for one notification as it is stored, which `NotificationService::emit()` calls before anything is raised, and `heldDirectSenders()`, which `ConversationService` asks about the people who started the reader's conversations when the reader takes direct messages from nobody (`holdsConversations()`): a conversation started by somebody a direct message from is held, which the reader has not written in, is left out of `/api/v1/conversations` (and so the Direct messages page and the streaming `conversation` event) and out of the unread count, while its first message waits among the requests as the mention it raised. Any other answer holds only the notification, as Mastodon does, so a stranger's message is still in the reader's direct messages. It is listed once the sender is accepted. A held notification is stored and raises nothing — no Nextcloud notification (bell, push, mail), no Activity entry — and so never reaches the digest/quiet-hours check either. An accepted sender is never held. A new local account is given a stored policy at creation (`startCalm()`, called from `AccountService::createActor()`, the one path every way of creating an account goes through; not for team or channel actors): the administrator's `notification_policy_defaults`, else `NotificationPolicy::CALM`. An account without a stored policy accepts everything, which keeps the accounts from before that unchanged, and its policy carries `notice: true` until it saves one or dismisses the pointer (`notification_policy_notice_dismissed`). `allowed()` / `stopAllowing()` are the always-allowed list. Accept, dismiss and stop-allowing move the reader's timeline revision, which tags the unread count
- **CountsService** and **`Middleware\HideCountsMiddleware`** — Whether a reader is shown how many favorites, dislikes, boosts and followers things have, hidden unless they turn the numbers on (`show_counts` user value, stored as *showing* so the default needs no migration). The numbers ride on every status and every account the client APIs hand out, so they are taken out in one place rather than route by route: the middleware runs after every `ClientApiController`, `MastodonApiController` and `LocalController` route with a 2xx JSON answer (a `JSONResponse` by then — Nextcloud renders a route's `DataResponse` before the after-middlewares run), finds the reader (the token's account for a bearer request, the session's otherwise), and for one who hides the numbers re-encodes the body and sets `favourites_count`/`reblogs_count`/`replies_count`/`dislikes_count` on statuses to 0 at any depth — a status is an object with `favourites_count` beside `reblogs_count`. An account's `followers_count` is never touched: it describes the account rather than ranks a post, a reader's own is theirs to know, and a client told 0 shows "0 followers" as a fact. Decoded as objects, not arrays, so `{}` stays `{}`. ActivityPub documents are answered to other servers and are not touched. The web app also hides the elements that would draw them (`serverData.hideCounts`), since it counts optimistically when the reader likes something; on a profile it leaves another account's follower number off and shows the reader their own. A new account's counters go into its first cached row (`CacheActorsRequest::save()` writes the three `count_*` columns from the counts `AccountService::addLocalActorDetailCount()` has just taken), so the follows that come in move them from 0 rather than being skipped on a row that was "never counted" (-1) until the cron's walk
- **AiContentService** — Whether a post says it was made with AI, and whether a reader wants such posts hidden. Three signals, all of them labels the post carries: a specific hashtag from `DEFAULT_TAGS` plus the administrator's `ai_tags` (the generic `#ai` tag is always ignored); the author's own mark, which on the wire is the same `#AIgenerated` hashtag the composer adds; and a picture whose stored row says its metadata stated machine-generation provenance (`social_cache_doc.ai_source`, read by `ImageMetadataService::digitalSourceType()` before the metadata is stripped). Nothing looks at pixels or prose. The per-user switch (`hide_ai_content`) is applied in `FilterService::apply()` and `applyToNotifications()` — every context, lists included — and every `Status` and `MediaAttachment` entity carries `ai_generated` regardless, for clients that label rather than hide
- **BackupService** — The scheduled backup of an account into its owner's own Files: the export archive, written daily or weekly into `Aloha Social Backup`, the newest four kept, a failure kept in the person's words for the apps to show. See "Scheduled backups into the person's Files" under Migration
- **NotificationDeliveryService** — *When* a Nextcloud user is told, as opposed to the policy's *whether*: the per-user `NotificationDelivery` setting (`instant`, or `digest` at one to four local times a day, with direct messages and mentions from followed accounts passing through on their own switches, and optional quiet hours in either mode), stored as one JSON user value. `NotificationService::emit()` asks it before raising the bell — after the policy and the conversation mute, which raise nothing at all; so does the 21st new follower within an hour (`FOLLOWS_TOLD`), as an account that moves here brings thousands within minutes: it begins a wave, and everybody who follows within a day of it (`FOLLOWERS_WAVE`) is counted by one `followers` notification, raised for the first of them and again at ten, a hundred and so on because each time sends a push, while `Notifier` counts the follow rows of the wave whenever it is shown; who a single follower is (handle, whether the reader follows them, counts, bio) is likewise read when it is shown, by `FollowerDetails`, a page at a time through `preloadDataForParsing()` and only from what is cached, and following somebody back takes their entry down (`onFollowedBack()`); the stored notification row is written regardless, because it is the hold — the in-app list, `/api/v1/notifications` and the markers read it as before, and only the Nextcloud notification waits. `digestFor()` raises one `digest` notification with the unread rows since the last digest counted per kind (`StreamRequest::countNotificationsBySubType()`, past the notifications read marker, inside the window, muted conversations left out by the query and what the policy holds subtracted using `NotificationInboxService::held()`), adds `waiting` — how many senders are in the requests inbox, which `Notifier` reads out as a last line — and is never raised for requests alone, takes the older digest off the bell first, and moves the clock to the digest's cut. Switching a digest on starts the clock at that moment, so the first digest is not a dump of the backlog; switching it off raises what it was holding as one last digest. A flag user value (`notification_delivery_scheduled`) marks the users the job has to visit, because Nextcloud can find the users holding a given value but not the users holding any value for a key
- **HashtagService** — Recomputes hashtag trends over 1h/12h/1d/3d/10d windows and searches hashtags. The windows are counted off hourly buckets (`StreamRequest::countHashtagsInWindows()`, see **Hashtag trend buckets**)
- **InterestService / InterestScorer / InterestFeedService** — The hashtag interests, one of For you's sources and signals (`RecommendationTimelineService` takes the top of this ranking and `recommendationSignals()` from it). `InterestScorer` is the arithmetic and nothing else — no database, no clock, every number handed to it: how long a post takes to read at an ordinary pace (1.2 s, 35 ms a character, 1.5 s a picture, at most 20 s), a look judged against the reader's own usual ratio of looking to reading time (twice it is +1, at it +0.3, less is nothing, a skip −0.2), a signal shared evenly among a post's hashtags (none past fifteen), a half-life decay worked out on read, and the list: pinned tags at the rank they were pinned to, everything else — manual and followed tags floored at the listing threshold, learned tags above it — filling the free ranks by score up to the cap. `InterestService` is whose interests they are: it reads the posts a signal names **as the viewer**, through the timelines' visibility filter (`StreamRequest::getVisibleByNids()`), so a client can neither teach a tag no post carried nor learn the hashtags of a post it may not read; it learns from a favourite, boost and bookmark in `ActionService` and a reply in `PostService`, so a Mastodon app's actions count too; it never throws from those hooks; each (post, kind) counts once a day through a distributed-cache key. No signal is stored — each is folded into its tags' scores as it arrives. `InterestFeedService` ranks: candidates are one query (`StreamRequest::interestCandidates()`) over `social_stream_tag` bounded by the nid of the window's start, the reader's tags, the viewer filter, silences, hides and languages; each is scored `relevance × 2^(−age/1 day)` with relevance the sum of the three best matching rank weights (`1/(1+0.15·rank)`) plus −0.5 per tag the reader turned away from; then spread — no author twice in any twenty, no hashtag more than eight, the hashtag limit giving way first — with every tenth slot a post carrying a tag that often travels with the reader's own. `page()` is the top of a fresh ranking; nothing pages it. **Media rankings.** `page()`/`rank()` take a kind — `photos`, `videos`, or `media` for Mastodon's `only_media` — which `interestCandidates()` turns into the Photos and Videos timelines' own filters (`limitToMediaType('image')`, `limitToVideo()`, `limitToMedia()`, all on `media_kind`); such a ranking looks back `MEDIA_WINDOW_FACTOR` (2) times the window, and hides are kept that long too. Short of `POPULAR_FILL` (40) posts it is topped up from `TrendService::trendingStatuses()` in the same kind — the reader's own, hidden and already ranked posts left out — each with reason `popular`. In a `shorts` signal (or `reels`, what older bundles send) a dwell is watch time: `InterestScorer::classifyWatch()` weighs it against the video's running time (`expectedWatchMs()`, capped at 30 s) rather than `expectedDwellMs()`, and leaves the reading pace alone. `InterestService::pageState()` also says whether a reading pace has been written (`profile`), which is when the Shorts stack opens on For you. `InterestService::settingsFor()` carries `active`, the one answer to whether this reader is learned from right now: For you on, learning on, no pause by the reader or the instance, and the notice acknowledged when learning comes only from the administrator's default. `isLearning()` is `active`; the signals route answers 403 with the reason when it is false, `/api/v1/preferences` echoes it as `reading:learn`, and the instance configuration carries the two instance-wide switches as `configuration.interests`, so a client never collects what will not be learned from.
- **For You candidate discovery (F1)** — the automatic timeline retrieves candidates from the existing stream through `StreamRequest::recommendationCandidatesByTerms()`: it uses `social_search_term` when its backfill is complete, otherwise a capped public scan. Candidates are filtered through the same public-recipient, visibility, hidden-actor and duplicate rules as timelines, then hydrated again through viewer-aware reads. Own posts, age, configured languages and internal exclusions are applied before features are emitted. When a reader has no learned topics, the bounded public discovery sample fills otherwise unused topic-retrieval capacity so a cold-start page can still include uncaptioned media. `RecommendationFeatureExtractor` uses bounded local text and hashtag matching plus stored media/language facts; it intentionally omits sensitive topics and does not build a behavioural profile. Automatic retrieval can ask `RemoteFetchQueue::fillPosts()` for rate-limited ActivityPub and Bluesky fills; the HTTP request never contacts either protocol.
- **For You ranking baseline (F2)** — `RecommendationRanker` applies one finite, clipped and versioned score to a bounded union of candidates. Automatically learned hashtag relevance and recency from `InterestFeedService` become the `automatic_interest` feature; content classification, freshness, follows, explicit post feedback and separately consented behavioral signals contribute to the same score. Reader topic choices are not exposed by the API and do not configure the feed. Coefficients are hypotheses, not validated engagement weights. `RecommendationFreshness` adds local content-aware decay shared by ActivityPub and ATProto posts. All candidates pass public visibility, language, duplicate and hidden-actor checks. `RecommendationReRanker` applies a rising concentration cost after three placements of a topic and a two-post story cap within a page, plus author diversity, over a bounded look-ahead. A post yields to topic saturation only when all its classified topics have reached the cap, so a saturated broad parent does not hide a candidate with an unsaturated specific topic. The story cap admits one additional post from a story only when no diverse candidate remains, so small federated candidate pools do not leave the page sparse. It deduplicates canonical keys. The timeline snapshots one final order for an hour (`RecommendationSnapshotStore`, through `DurableCache::setBuffer()`: a shared memcache, else the `social_durable_cache` table, so every worker can continue a page another made); cursors are HMAC signed and bound to the viewer, mode, media kind, profile revision and reset generation. Each page rechecks current visibility and boundedly fills from later snapshot IDs when posts have become unavailable, then gets what every timeline shows on a post (`PostDecorationService`) and queues remote counts that are due (`CountService::seen()`). `filteredPage()` applies the reader's filters (`FilterService`, public context) and reads on in the snapshot while they leave the page short; both `/api/v1/recommendations/timeline` and `/api/v1/timelines/interests` answer with it.
- The hashtag ranking uses the same transient story terms while spreading its posts. It prefers at most two posts from one story whenever another identifiable story remains, including among related-tag exploration posts, then relaxes that preference by one post only when the alternatives run out. Story terms are never persisted with a ranking.
- **For You recommendations explicit feedback (F3)** — `RecommendationFeedbackService` accepts only a post the signed-in viewer can currently read. Similarity clusters, authors and formats are derived server-side; clients cannot submit a topic ID or topic-specific action. The separate feedback table stores owner-scoped, event-idempotent actions, caps active scopes at 50, and permits exact Undo for ten minutes. `HIDE_POST` filters both newly generated candidates and later pages of an existing snapshot; similarity/author/format feedback affects new rankings without moving posts already delivered. Reset and account deletion purge this state, and the endpoints require `write:statuses` with user rate limits. Legacy topic feedback rows are inert.
- **For You recommendations behavioural learning (F4)** — `RecommendationSignalService` accepts bounded, idempotent events only when the account's separate learning consent is `on`; pause and off both reject writes. Browser impressions require at least 750 ms of visible time, dwell is capped, video watch ratio is recorded separately from card visibility, and backgrounded tabs stop accumulating time. Likes, saves, follows, profile visits, media opens and reversals update owner-scoped fast/slow topic, author and format aggregates; replies count only as engagement and never as inferred stance. Generation checks invalidate late events after consent transitions and resets. The events of one request are recorded in one transaction (`RecommendationSignalRequest::recordMany()`), with consent, the generation and the global epoch checked once for the batch and the epoch row locked once, just before the commit; a batch that fails the check is refused whole, and an event already recorded or named twice is a duplicate. The event ledger (a week, at most 10,000 events a reader) and the exposure counts (a month) are trimmed once a day by `Cron\InterestHides` (`trim()`), each by a time threshold on an index (`social_rec_event (actor_key, created_at)`, `Version1000Date20261108300000`), not after every event. Ranked sessions use learned scores only for consenting owners, and chronological feeds are unchanged. The three recommendation tables contain no post text or raw actor identifiers; reset and account deletion clear their aggregates and event ledger.
- **For You recommendations discovery health and operational limits (F5)** — `PostDiscoveryService` records bounded provider call, request, failure, 429, post-seen/stored and duration counters in hourly instance-wide buckets. ActivityPub requests are batched across the configured directory peers, use the fetch circuit breaker (`FetchHostBreaker`) and `Retry-After`, and hydrate each origin post under a short per-request and total budget. All optional remote post-discovery paths reserve from one shared 120-request-per-hour ceiling before making network requests. Each request claims a unique expiring slot in `social_durable_cache`, so the cap remains shared across processes even when Nextcloud has only local APCu rather than a distributed cache. If the slot store is unavailable or the budget is exhausted, new remote discovery stops while local cached candidates and the legacy timeline remain available. The admin emergency pause is enforced by the shared discovery service and therefore also stops legacy hashtag fills and followed-tag refreshes. Administrators can also pause behavioral learning. The admin-only health endpoint reports provider state and coverage without query, topic, reader or post identifiers; hourly rows expire after seven days. A metrics-storage failure is logged and never fails discovery.
- **For You recommendations offline evaluation (F6)** — `RecommendationOfflineEvaluator` compares legacy hashtag, chronological-following, topic-only, topic-plus-follow, H0 and H0-plus-rerank baselines using synthetic cross-protocol scenarios. It reports NDCG@20, candidate/source coverage, hard-control compliance, topic diversity, duplicate rate, local runtime and profile-cluster uncertainty. Run `composer run recommendations:evaluate`; see [For You offline evaluation](ForYouEvaluation.md). Fixture labels are explicitly single-author synthetic judgments and do not validate serving weights.
- **For You controls and topic catalog** — `RecommendationTopicCatalog` is an internal content-classification vocabulary, not a user-facing setup checklist or API. Deterministic post classification maps known narrower matches to their parents, and sensitive entries are excluded. The web presents one feed and one automatically learned profile; legacy topic preferences are not exposed or writable through the API. Learned hashtag interests provide an automatic starting profile, while separately consented activity learning can add more signals.
- **For You explanations in the timeline store** — The timeline response carries a viewer-specific explanation for each recommended post; a normal status refresh can omit that field. `indexStatus()` keeps the existing explanation when it indexes such a response, so count and reaction refreshes do not make the “why this post” label disappear.
- **StreamActionService** — Writes the per-viewer flags in `social_stream_act`
- **PinService** — Pinned posts: the own posts an account keeps at the top of its profile. A pin is a row in `social_action` (type `Pin`), so there is no schema change, and it is never federated as an activity of its own — remote servers read pins from the actor's `featured` collection. Only a public or unlisted post can be pinned (`pin()` refuses the rest with `InvalidActionException`), and pins are read back through the visibility filter like any other status, so a post that stopped being readable stops being served: both readers of this collection — the `featured` route and `?pinned=true` on the account statuses route — are public pages, and reading these unfiltered served a pinned followers-only post in full to the anonymous internet
- **ReaderFeedService** — A page of the home, public or hashtag timeline as its reader is shown it: the timeline, the feed rules of `FeedDisplayService` (`FeedRules`) and the keyword filters, with how far the read got (`FeedPage`). The client API, the first page in the HTML and `MastodonStreamingDaemon` all read through it.
- **PostDecorationService** — What a client is shown on a post that is not part of the stored post: its link preview, its place, its reaction bar (with `me` for the reader) and the people named in its pictures. Every route that serves posts to a client goes through `decorate()` — the timelines and For you (`StreamService`), a single status and the statuses a status route answers with, a thread, a list, a place, a collection, memories, the trends and discover, a Bluesky feed, the photos somebody is in, the archive, the videos to continue and an annual report's top posts — so a post looks the same wherever it is opened. One query per kind for the whole list. It also has `Stream::prefetchReferences()` read what the export would look up post by post — the quoted posts as the reader may see them (`getVisibleByIds()`), the two ids of each parent, taken from the list itself where it is there (`getNidsOf()`), and the follows an author's interaction policy asks about. It depends on nothing that depends on `StreamService` or `MediaTagService`, which both call it. `DELETE /api/v1/statuses/{nid}` alone answers an undressed status: a redraft takes the text and media.
- **LinkPreviewService** — Builds the link-preview card of a post from what the linked page says about itself (OpenGraph, falling back to the HTML title/description), fetched once per post from the inbound queue through `CurlService`, and only for a public or unlisted post: a followers-only or direct post is neither queued (`NoteInterface::save()`) nor fetched (`generate()`). Cards are never federated, so every instance reads the page itself. The card's picture is served from here like any other remote media: `generate()` registers it as a public `Image` row of `social_cache_doc` hanging off the post (`registerImage()`; its id is the post's with a `#card-{md5 of the picture's address}` fragment, so it is found again by the indexed id; nothing fetched), and the media item queued after the card (`StreamQueue::TYPE_MEDIA`, `RemoteMediaPrefetcher::prefetchPost()`) or the `Cron\Cache` sweep fetches it through the usual guards and limits. `serveImages()` gives the cards of a page their picture in one query (`CacheDocumentsRequest::getByParentPrims()`): the cached copy through `/media/{uuid}`, its resized copy where there is one, and only a copy whose type is an image. `attachCards()`, `attachCard()` and the trending links (`TrendService::trendingLinks()`) go through it, and it registers a picture no row names yet, such as that of a card stored before pictures were cached or by a path that stores cards itself (a local post's card from a client, a Bluesky feed's). The card's `image` column keeps the address on the page's server, which is what is fetched; `StreamCard::jsonSerialize()` hands out only the served copy (`servedImage`), and null while there is none, never that address: the web interface's content policy will not load it, and a Mastodon client would hand that server the reader's IP address. The media cache purge treats the copy like any cached remote file, and the row goes with the post (`MediaPurgeService`'s sweep of documents whose parent is gone)
- **MarkerService** — How far through a timeline someone has read (Mastodon's markers), stored as a per-user config value rather than a table; the unread badge is the only thing the app itself needs one for. `markUnread()` keeps positions behind the marker counting as unread (user value `markers_unread`) until the reader next sets that marker: what accepting a request releases sat behind a marker the reader moved while it was hidden
- **NotificationInboxService** — The notification list once the policy has had its say: the page (`timeline()`, the one query the grouped list, the requests inbox, the unread count and the digest all read), what is held (`held()`, nothing read at all for an account whose policy holds nothing), the requests inbox (`requests()`), accepting a sender (`release()`: records the decision and marks what they sent while held unread, raising nothing), and the unread count (`unreadCount()`: the database's count when the policy holds nothing, else the page past the marker less what is held, plus what was released behind the marker). Apart from `NotificationService` because the digest needs it and the digest is a dependency of that service
- **SearchService** — Backing searches for accounts, hashtags, URIs and status content; `searchStreamContent()` backs the client API search, the local API and the unified search provider. Each search takes an optional row limit, for a caller that pages; without one it returns whatever the query returns. `searchUri()` and `searchAccounts()` ask other servers (WebFinger, Bluesky's typeahead) only when the caller passes Mastodon's `resolve`; without it they answer from the cache and queue an unknown address or whole `user@host` for `Cron\ResolveActor`, unless the caller also passes `queue: false`. The Pixelfed mention autocomplete never passes `resolve`, since it is asked once per keystroke. The unified search provider passes neither: Nextcloud asks it about every search in every app, so an e-mail address typed into the search bar in Files or Mail would otherwise be a WebFinger lookup at that domain a few minutes later. An untyped explicit URL search with `resolve=true` creates a `SearchUrlDocument` for that invocation: the actor and post resolvers can inspect the same successfully fetched document without a second HTTP GET. The exact URL alone is shared, not a parsed actor or post or a cache entry across requests. Ordinary failed requests are not reused, but an explicit HTTP 429 or positive `Retry-After` is remembered within that invocation so the second resolver does not immediately retry a peer that asked it to wait. Canonical alias lookups still fetch the claimed id independently, use the same signed and pinned `CurlService` transport, and perform their own media-type, origin and type checks. Statuses are still read back as the viewer before they are returned.
- Every timeline query filters actors the viewer has blocked or muted (and actors who blocked the viewer) through one anti-join, `SocialLimitsQueryBuilder::filterHiddenActors()` — blocks apply everywhere, mutes to aggregated timelines and threads but not to a muted account's own profile or a directly opened post, and muted-with-notifications to the notification stream.

### Federation

- **ActivityService** — Wraps items in Create/Update/Delete activities, LD-signs them, resolves target inboxes, and drives the delivery queue. A reply whose parent exists only on Bluesky keeps its native `inReplyTo` on the stored stream for ATProto, while the ActivityPub copy is standalone, links the Bluesky post, and drops the synthetic Bluesky actor and its delivery path. Create, Update and rebuilt held deliveries use the same adaptation. `request()` sends the single highest-priority entry synchronously and kicks off an async request for the rest
- **ImportService** — Parses incoming ActivityPub JSON into typed model objects (`AP::getItemFromData()`) and dispatches to the matching handler in `lib/Interfaces/`
- **SignatureService** — RSA-2048 key generation, HTTP Signature verification (checking `date` freshness, then the body against `Content-Length` if the sender sent one and against `Digest`/`Content-Digest`, before the signature itself) and RsaSignature2017 Linked Data signatures. The signing itself is delegated to `HttpSignatureService`. Fetching a signing key this instance does not already hold is bounded — `UNKNOWN_KEY_CONNECT_TIMEOUT` (5 s) for DNS, TCP and TLS within `UNKNOWN_KEY_TIMEOUT` (10 s) overall, what Mastodon allows a peer of its own — and a fetch that failed is remembered so a burst naming the same unknown key costs one fetch and not one each: 300 s (`KEY_FAILURE_TTL`) when the peer answered and the answer was not a usable actor, 30 s (`KEY_UNREACHABLE_TTL`) when it never answered, because that says the peer was having a bad minute rather than anything about the key
- **HttpSignatureService** — The one place an outbound HTTP signature is produced. Both entry points take the URL the request will actually be sent to and the body it will actually carry, and answer with the headers to send: `(request-target)` is the path and query of that very URL and `host` its authority, so the signature and the request cannot drift apart. A delivery is signed by its own author over `(request-target) content-length date host digest`; an ActivityPub GET is signed over `(request-target) host date` by `signFetch()`, as the instance's own `Application` actor. Never as a person: the owner of a signing key is dereferenced by every peer that checks it, so a borrowed account would appear in every peer's logs as this instance's reader and a block or suspension of it anywhere would stop every signed fetch from here — and an instance whose users have no Aloha Social accounts yet would have nobody to borrow. A key that cannot sign raises rather than sending an empty signature, and an instance that cannot produce one at all fetches unsigned, which is what the request was until now
- **InstanceActorService** — The instance's own actor and its key pair, served at `/actor`, discoverable as `acct:<host>@<host>`. The key pair lives in two app config values rather than in `oc_social_actor`: a row there is a local account — listed by the directory, resolved by webfinger, offered to the client API, counted in the statistics, handed a followers collection and an outbox — and the instance actor is none of those, so every one of those places would have needed a clause excluding it. The private half is sealed with the instance secret the way an actor's is, so a config dump alone is not enough to sign as this server. Generated on first use; when two requests race, both adopt whichever pair was written last, because that is the one the actor document publishes
- **LinkifyService** — The plain text somebody types, turned into the HTML every other implementation publishes: `<p>` paragraphs, `<br />`, and links for URLs, mentions (`u-url mention`) and hashtags (`mention hashtag`, `rel="tag"`). Content used to leave as `nl2br(htmlentities(…))`, and peers render `content` without looking for anything to linkify, so every link, mention and hashtag written here arrived everywhere as dead text. The text is escaped first and markup is only ever built around the escaped pieces — nothing is un-escaped and no markup is assembled by interpolating input. A mention is emitted as Mastodon's `h-card` markup: the visible label is `@username` and the `href` is the account's public profile URL (`Person::url`, falling back to the actor id), while the `tag` entry keeps the actor id and full handle and the post's `mentions` list supplies the profile URL. A remote Mention tag whose name carries no host takes its host from the actor URL, so WordPress-style tags of `@username` still resolve to a full account. The entities are found once, and that same list is what `PostService` addresses the post from and what `StreamService` builds the `tag` array out of, so the markup can never link somebody the `tag` array does not name — which is the list a receiving instance checks a mention against before it notifies anybody
- **ForwardService** — Inbox forwarding (ActivityPub §7.1.2); see below
- **FollowGraphService** — "Whom to follow", asked of the fediverse instead of this database. `SuggestionService` answers the same question from `social_follow`, which on a small instance is nearly empty because the only follows it holds are the ones that happened here; this fetches the `following` collection of each account the viewer follows (at most `SAMPLE`, one page each, inside a `BUDGET`) and counts the names in them. A suggestion carries `followed_by` and a few of the handles behind it, because a count somebody can check beats a ranking they cannot. Exclusions are `SuggestionService::excludedPrims()` rather than a second copy — one list, or a blocked account eventually gets recommended. Below `MINIMUM_FOLLOWS` it walks nothing and answers `needs`, which is what the page shows a new account instead of an empty list; `probe()` answers that without touching the network, and is what the page asks on open
- **ProfileLinkVerifier** — The tick next to a profile link: the page a field names is fetched (through the guarded client, http(s) only, no local hosts unless allowed, `MAX_SCAN` of it read) and has to link back to the actor id or profile URL with `rel="me"`. Verdicts live in the cached actor's details (`fields_verified` keyed by the field value, `fields_checked` for when), which `Person::exportAsLocal()` reads as `verified_at`; a verdict stands `RECHECK_SECONDS` (a day) before the page is asked again. Local accounts are checked by `Cron\Cache` (`verifyLocalActors()`, `LOCAL_BATCH` per pass, walking only the accounts whose fields contain `http` a page at a time from the `profile_link_cursor` the last pass left; the deleted-account reaper likewise asks for `getDeletedBefore()` rows only, never the whole table), remote ones with their details refresh in `CacheActorService::manageDetailsRemoteActors()`
- **FeaturedCollection::refresh()** — Reads a remote actor's `featured` collection (the first page of a paged one) with its details refresh and makes the stored pins match: known posts are pinned, an embedded Note by the actor is stored first when this instance does not hold it, a post the collection names by id only (GoToSocial lists its pins that way) is fetched from the actor's own server through `StreamQueueService::fetchNow()` — at most `MAX_FETCHED_PER_REFRESH` (5) a refresh, none once a fetch to that server fails or its breaker is open, the rest on later refreshes — and pins no longer in the collection come down. Before this an `Add`/`Remove` was applied when it arrived and nothing asked for the pins an account already had. Mastodon sends both without an `id`: `ImportService::parseIncomingRequest()` then holds the actor's host to the origin, for these two types only, and refuses any other activity without one
- **PinService** — Pinned posts, and the `Add`/`Remove` that tell the fediverse about one. A pin is not an activity of its own on the wire: what travels names the actor's `featured` collection as its `target`. Without that pair a pin was visible only to a peer that re-read the collection, which nothing prompts it to do — so a pin appeared elsewhere late or never, and an unpin never at all. The row is stored first and a failure to federate is logged rather than raised: the profile here is right either way, and a pin is not worth failing a request over
- **ReportForwardService** — Passes a local report on to the instance that hosts the reported account, as a `Flag`. Anonymised: the activity names this instance's `Application` actor and is signed with its key, so the receiving moderators see the server and not the person who filed it — which is the point, since that person is reporting an account on the instance being told. Delivered inline rather than through `social_req_queue`, because a queued delivery is signed by `HttpSignatureService::signDelivery()` from `oc_social_actor` by the queue row's author, and the instance actor is deliberately not a row there. One report is one POST with a 3-second timeout; a failure costs the forward and nothing else, and `social_report.forwarded` is set only when the remote inbox accepted it
- **DomainPurgeService** — Removes what a blocked instance already sent: its cached accounts, their posts, the follows in both directions, the notifications they caused and the deliveries still queued towards them. A block on its own only ever stopped the *next* request. Bounded (50 accounts per step, every underlying delete already batched, no transaction held open), idempotent (each step asks what of the domain is still stored rather than counting off an offset, so an interrupted purge resumes and a repeat is free) and terminating (a step that deletes nothing stops rather than spins). Reuses `ModerationService::purgeActor()`, so a domain purge detaches exactly what a suspension detaches. What it deletes is gone — unblocking the domain lets the instance reach us again but restores nothing. Matches the exact host, not subdomains, even though `isListed()` widens a block to cover them: refusing traffic from one instance too many is undone by editing the list, and deleting one is not
- **InboxLimiter** — Per-minute rate limits on the inbox routes, one spent before the signature is checked and one after, and the ceiling on how big a delivery may be (`readBody()`, 1 MiB); see [Security](#security)
- **RequestQueueService** — Manages `social_req_queue`: creates entries, hands out the priority entry, and re-offers standby entries once they are due. The retry schedule is `Backoff::outbound()` — Mastodon's `tries^4 + 15` seconds — and it and the `MAX_TRIES` (16) give-up are applied by the query alone (`CoreRequestBuilder::limitToQueueDue()`, built by `Backoff::limitToDue()`); `RequestQueueService::retryDelay()` reads the same object, so the PHP side and the SQL cannot drift apart. A failed attempt adds bounded jitter (0 to a fifth of the next delay, at most 60 seconds) before the backoff starts, so rows that failed together do not retry in lockstep, and exhausted rows are marked `STATUS_ABANDONED` (8) before the 200-row window is read — filtered in PHP afterwards, the rows of one dead instance permanently occupied that window and starved every other delivery. A delivered row is kept as `STATUS_SUCCESS` and an exhausted one as abandoned for `RETENTION_SECONDS` (seven days), then purged by `purgeFinished()` on every cron pass and by `occ social:stream:prune`. A delivered row drops its `activity` as it is marked (`setAsSuccess()`): nothing sends it again, and one copy of the signed document per inbox for a week was the bulk of the table. An abandoned row keeps it, because `social:queue:retry` hands it back to the queue; they used to be deleted the moment they finished, which made the queue a to-do list that could never say where a post had got to. Every row carries `object_id_prim`, the md5 of the id of the object inside the activity, read off the JSON in `objectIdPrimOf()` so that forwarded third-party bytes are keyed the same way; `DeliveryService` reads the rows of one object back for the author (`GET /api/v1/statuses/{nid}/delivery`). A row whose delivery fails in a way `ActivityService` does not handle itself — a corrupt signing key, the database going away — is logged and handed back to standby by the caller (`Cron\Queue` and `QueueController`), because it was marked `running` before the attempt: left that way it was never retried, never counted against `MAX_TRIES`, and took the rest of the 200-row batch with it
- **StreamQueueService** — Manages `social_stream_queue`, the inbound side. Four queue types are implemented. `Cache`: for each Note a received stream references (a reply parent, a boosted post), it fetches that Note, caches its author, stores it, and embeds it in the referencing stream's cache — anything that is not a Note, or whose id does not match the URL it was fetched from, is rejected. `LinkPreview`: reads the page a post links to, once, and stores the card. `Media`: fetches the files of a stored post's attachments that are not here yet (`RemoteMediaPrefetcher::prefetchPost()`, `POST_SECONDS` = 120), queued by `NoteInterface` when a post is stored or edited with an attachment that has no link, no recorded refusal and an origin; the item is deleted once none waits any more and retried while some do, and the inline pass after an inbox delivery leaves it to the background drain. `QuoteAuthorization`: checks the `quoteAuthorization` of a stored quote from another server (`QuoteAuthorizationService::verify()`, see **Quote posts**). Any other type is dropped. This side has the same 200-row batch cap and the same in-query backoff (`Backoff::inbound()`, `floor(tries^4 / 3)` seconds), give-up (`MAX_TRIES`, 10 here) and delete-on-success as the outbound queue -- an item found still `running` after a dead worker (`resetStaleRunning()`) goes back to standby with one more try against it, so one whose processing takes the process down is given up on like any other; it used to keep one permanent row per activity ever cached and was never pruned, and it consults the fetch circuit breaker (`FetchHostBreaker`) before it fetches anything
- **CurlService** — Outbound HTTP for ActivityPub fetches, WebFinger and host-meta lookups, and the async self-call that drains a delivery token. The transport is the server's own client (`OCP\Http\Client\IClientService`), and a caller hands it a method, a URL and at most four options — `headers`, `body`, `timeout`, `json_headers` — which is what the client itself takes; nothing in between describes an HTTP request a second time. So the CA bundle and the proxy configuration come from the server, and what stays here is federation-specific: the local-address guard and the address pin on every hop (`pinReachable()`), the protocol fallback (an instance reachable over `http` only, via `doRequestOverUrls()`), the signed fetch and its one unsigned retry, the download size ceiling, and the mapping onto the app's request exceptions. The server's client runs on curl, which ignores Guzzle's `stream` option and writes a whole answer to the request's sink before returning, so every request is given a `Tools\Http\BoundedSink` that refuses the byte past the ceiling; curl then ends the transfer, which is a `RequestResultSizeException`. Curl writes decoded bytes, so a compressed answer is held to the ceiling as it inflates. `openStream()` takes its own ceiling (`$max`) for a caller that copies a larger file to disk. `sendMany()` and `downloadMany()` send several requests at once over the multi handler, after the same checks; `downloadMany()` writes each body straight to a file through a sink that refuses the byte past the file's ceiling, which ends that transfer, and finishes a redirect through `openStream()` one checked hop at a time. A URL somebody else wrote — an ActivityPub id, a cached-media link, a previewed page — is requested exactly as it is written rather than taken apart and reassembled, which is also what makes the path a signature covers the path the request is sent to. Every outbound request the app makes goes through it — the Bluesky PDS, handle, video-service, setup-check, GIF-pack and block-list fetches included — so the guard, the pin and the access list are applied in one place; `federation => false` is for the one URL the app ships itself (the GIF pack source), `max_redirects => 0` for a document that must be read where it is (a handle's `atproto-did`). A WebFinger answer's ActivityPub `self` link is preferred when several `self` links exist. A handle resolved through WebFinger (`retrieveAccount()`) is kept for the actor its `self` link names only when it is that actor's own (`preferredUsername@` its id's host), or when the actor's own server, asked about that handle, answers with the handle asked for as its subject and the same actor (a `WEB_DOMAIN` setup, whose handles are on another domain than its actors); otherwise the actor's own handle is kept, so a server cannot put its handle on somebody else's account. When the fetched document names its canonical actor id at another URL on the same host — as WordPress in a subdirectory does between its profile permalink and `?author=` id — that id is fetched and must serve the same actor; an id on another host is still refused Cold WebFinger discovery first asks the standard RFC 7033 HTTPS endpoint, without a separate host-meta lookup. The existing transport-only HTTP fallback is retained for legacy peers. An absent (404/405) or non-JSON endpoint, an actor lookup with no usable self link, or an OStatus remote-follow lookup with no usable HTTP(S) subscription template may discover a distinct legacy endpoint in host-meta; the already attempted standard URL is not repeated. Access-list/SSRF refusals, rate limits and other terminal responses do not trigger another path, and two failed transports do not incur further host-meta timeouts. The canonical handle and actor identity checks are unchanged.
- **FediverseService** — Instance-level access control; its CSV import batches one validated list write, then records an audit event and queues the normal purge per new domain. Import is explicitly operator-triggered and only applies in block-list mode; see [Admin.md](Admin.md#moderation-and-federation)
- **InstanceService** — Builds and returns the local instance's NodeInfo-style metadata. `stats.user_count` and NodeInfo's `usage.users.total` are the accounts of this app (`InstanceStatsRequest::countLocalAccounts()`: local actors not deleted and not suspended), remembered with the post and domain counts for five minutes; `hide_instance_counts` reports them as `0` on the client API and leaves them out of NodeInfo. The description is `extended_description`, which the administrator writes under About this server and the About page shows, else the Theming slogan, else empty; `short_description` (and v2's `description`) is its first paragraph

### Media

- **DocumentService** — Owns the cached document lifecycle: caching a remote document by id, serving originals and resized copies out of app storage, and caching the local actor's avatar and header. A cached remote copy that its row names but appdata does not have — purged by the media cache purge, or lost — is fetched again when it is asked for, through `/media/{uuid}` or the document routes, under the names the row already has (`CacheDocumentService::restoreRemoteCopy()`), so every link already served keeps working; at most once per `CacheDocumentsRequest::CACHING_TIMEOUT` per row, which `caching` records, and never for an upload from here or a row marked as refused. Serving applies a viewer bound: a cached attachment is handed to a logged-in user only if it hangs off a post they may read or is their own upload, and the unauthenticated `/media/{uuid}` route only for a row marked public
- **MediaPurgeService** — Takes stored media away: one document's files and then its row, everything hanging off a parent, the daily sweep of documents whose parent is gone, the daily sweep of uploads no post was made with (`sweepUnattached()`: an upload of somebody here with no parent, no `social_stream_media` link, no `social_atproto_blob` registration and not named by a scheduled post, older than `MediaSweep::UNATTACHED_DAYS`, 8 — longer than the composer keeps a draft), the same rules for named documents at any age (`purgeUnattached()`, for the copies of Bluesky blobs that just went; see *Blob lifecycle*), and the media cache purge (`purgeCache()`), which bounds the cached copies of other servers' media by age (`media_cache_days`, default 30) and total size (`media_cache_mb`, default 5120). The purge reads `social_cache_doc` oldest copy first by `cached`, 500 rows a page with a keyset on (`cached`, `nid`), takes only rows nobody here uploaded that name their origin and are not refused, adds the cache up from the files themselves when a size limit applies, and deletes the files through appdata while keeping the row and its names with `cached` cleared — the names are in every `/media/{uuid}` link already served, and `DocumentService` fetches the file again under them on demand. Applied daily by `Cron\MediaSweep` and on demand by `occ social:media:purge`
- **RemoteMediaPrefetcher** — Fetches the files of remote attachments in the background, so that a reader's request does not have to. Two ways in: the attachments of one post (`StreamQueue::TYPE_MEDIA`) and the sweep `Cron\Cache` runs as the backstop (`prefetchPending()`), which reads documents still waiting newest first off the indexed `local_copy_prim`, `CacheDocumentsRequest::CACHE_BATCH` (50) a page, up to `MAX_PAGES` (5) pages and `Cron\Cache::MEDIA_SECONDS` (90) a pass. Each document is claimed with one conditional `UPDATE` (`claimForCaching()`), so two workers never fetch the same file; the files go out in waves of `WAVE` (8), at most `PER_HOST` (4) from one host, through `CurlService::downloadMany()`, and each is stored through `DocumentService::storeRemoteDocument()`, the path a reader's request takes, so every size, type, pixel and refused-file check is the same. A wave is started only with `MIN_WAVE_SECONDS` (10) left, and its downloads may take the background timeout or what is left of the deadline, whichever is less. A host behind the fetch breaker (`FetchHostBreaker`) is not asked, and a host whose download failed at the network level is not asked again in the same run; such a failure does not trip the breaker, because a large file running out of time is not the host being down. A `429` or `503` does, for as long as it asked, and leaves the row as it was
- **CacheDocumentService** — Writes uploads, remote downloads and temp files into app storage, filters MIME types against an allow-list, and reads content back out. An image and a video take deliberately different paths: an image is read into a string, because the metadata stripping, the HEIC conversion and the resize all work on one, while a video is streamed to storage a chunk at a time and never held whole — `fread()` of a two-gigabyte upload is two gigabytes of memory, and PHP's limit was the only thing that ever stopped it. That split is also why there are two size ceilings (`max_size`, `max_video_size`) and why the second is applied again against the *sniffed* type: the request-time check can only go on what the client declared. An upload is created non-public; it takes the visibility of the post it is attached to when that post is created (`DocumentService::mediaAttachmentsForEdit()`, public for public and unlisted, non-public otherwise), because which post an upload belongs to is only known then. The same resolver takes `media_ids` for a new post, a scheduled or approved one and an edit: the author's own uploads only, in the order the client sent them, at most `Stream::MAX_ATTACHMENTS`, and an id that is not one of their uploads refuses the post with a 422 rather than publishing a different set from the one they chose. **An actor icon's resized copy is a thumbnail**, not the 800 px preview an attachment gets: at most `AVATAR_THUMBNAIL` (128) px across, written as WebP where GD can write it (the original's format otherwise), while the original stays the local copy. Which documents are icons is decided by the caller — `DocumentService` asks `CacheDocumentsRequest::isActorIcon()` (a `social_cache_actor` row whose primary key is the document's parent and whose `icon_id` names it) before it fetches or restores a row, and an icon read off an actor document knows by its parent `Person` — so a purged icon fetched again on demand comes back as a thumbnail under the names its row already has. The account entity's `avatar` is the original, for Mastodon apps; `avatar_small` is the thumbnail, which the web UI draws at 64 px and less (`src/utils/accountAvatar.js`). `/media/{uuid}` serves a remote image's resized copy as `image/webp` when its first twelve bytes are WebP's header. Icons cached before thumbnails existed are given one by `AvatarThumbnailBackfill` from `Cron\Cache` (`rebuildIconThumbnail()`: from the original on disk, under the resized copy's existing name; an icon whose resized copy already fits is left alone)
- **VideoThumbnailService** — One frame out of a video, so a timeline of them is not a wall of black rectangles each of which has to be downloaded before it shows anything. ffmpeg where the server has it, skipped silently where it does not (an app that refused uploads without ffmpeg would be worse than one that shows no poster), and **not transcoding**: it decodes one frame and asks ffprobe how long the video runs. The poster becomes the video's `resized_copy` — which is what that column means, the small image standing in for the file — and from there the player's `poster`, which is what lets a page of videos be scrolled without fetching one. The frame is taken from the bytes as they are written and they are only written once, so a video stored before posters existed (or while the server had no ffmpeg) would never get one: `Cron\VideoPosters` is the backfill (`VideoPosterBackfill`: five videos a run, in nid order from the `poster_backfill_cursor` app setting, each video once, nothing while the server has no ffmpeg) and `occ social:media:posters` does all of them at once. Both have to do two things rather than one, because a post keeps its own copy of its attachments. Making the poster changes the *document*; rewriting the copies the posts carry is what a reader sees
- **VideoTranscodeService / VideoTranscodingWorker / VideoDeliveryHold** — Turning a video uploaded here into H.264 in an MP4, the one format Pixelfed accepts (`video/mp4` and nothing else) and every browser plays. Local uploads only (`getVideosToTranscode()` requires a non-empty `account`, which the upload paths write and a cached remote attachment never has): a peer's video is that peer's to encode, and the worker marks one that reaches it anyway as not needed rather than converting it. `video_transcode` is on by default and a no-op without ffmpeg (`isEnabled()` is the setting *and* the binary). What is converted: the types in `CONVERTIBLE` on their type alone, and a `video/mp4` whose first video stream ffprobe does not name `h264` — HEVC, which phones write — including one ffprobe cannot read; an H.264 MP4 is never re-encoded, and without ffprobe an MP4 is left as it is. An upload is probed while its bytes are still on disk (`CacheDocumentService::saveMediaFromTemp()`), so an H.264 MP4 is written with `transcoded = 2` and nothing waits for it. The worker writes the converted file, points the row at it (`replaceVideo()`), rewrites the attachment copy of every local post that carries it (`StreamRequest::updateLocalAttachmentCopies()`, which finds those posts through `social_stream_media` by the document's nid: the copy names the file by its uuid and type, and one left alone 404'd the moment the original was deleted), and deletes the original last. `Cron\Transcode` sweeps one video a quarter-hour and reads at most five MP4s' codecs per run; `Cron\TranscodeBeforeDelivery` converts the video a new post is waiting on — see **Held for a video** under Outgoing Flow. `VideoDeliveryHold` decides which posts wait. Every ffmpeg and ffprobe of the three video services reads through `VideoTranscodeService::READ_LIMITS`: local files only, only the demuxers of the containers taken on upload — a playlist or a list of files under a video's name is refused — four threads, and no single allocation over 256 MB.
- **StoredMediaMetadataService** — `occ social:media:strip-metadata`: a local video or sound file stored before uploads lost their container metadata is remuxed by `VideoTranscodeService::withoutMetadata()`, stored under a new uuid (`replaceLocalCopy()` updates the size and sends a video back to the ladder), the posts carrying it are repointed as the transcoder does and the original is deleted. A document that is a blob in a Bluesky repository or was handed to Bluesky's video service (`AtprotoBlobRequest::hasDocument()`, `AtprotoVideoRequest::hasDocument()`) is left alone, because its CID is the hash of its bytes; so is one whose rewrite is the same bytes or that ffmpeg cannot rewrite.
- **BlurService** — Generates a blurhash string from a GD image. The 4×3-component hash is taken from a copy scaled to 32 px on its longest side (`SAMPLE_SIZE`), not from the resized preview: the encoder holds one PHP array per pixel, and an 800-px preview cost near 200 MB and a second per picture for the same placeholder. Both the picture preview and a video's poster go through it
- **GifService / GifPackService** — What the composer's GIF picker offers. Two sources behind one list: the pictures an administrator added here — with `occ social:gif add` or on the GIF library card of the admin page (`/moderation/gifs`), both through `GifService::add()` — (a row in `social_gif`, the bytes in appdata beside the custom emoji), offered first because somebody put them there on purpose, and then the 881 animated emoji every instance has. The second is the reason Giphy and Tenor were refused and the reason the picker is not simply empty: they are Google's Noto Animated Emoji, CC BY 4.0, and **only the list ships** — `data/noto-animated-emoji.json`, 70 KiB, against 642 MiB of pictures at the one size Google publishes. The bytes arrive one at a time, the first time anybody on the instance asks for one, through the instance's *own* `/gif/{slug}`, and stay in appdata from then on. So no search term leaves the instance, no reader's browser ever talks to a third party, and what an instance ends up storing is what its people actually used. `Cron\GifPack` warms the first screenful — the sixty the picker opens on, and no more, because warming all of them would be 440 MiB of appdata on every instance in the world on the chance somebody wants a hedgehog. `gif_pack` (a switch on the Features card, which names `fonts.gstatic.com` as the source) turns the whole thing off and leaves an administrator with their own, and so does Nextcloud's `has_internet_connection => false`: `enabled()` is false there, so nothing is fetched and no picker of pictures that cannot arrive is offered. `/api/v1/gifs` is paged for the same reason the warm-up is bounded: a grid of 881 is 881 fetches because somebody opened a menu
- **AnnouncementService** — The instance-wide notices an admin posts. Two reads that are not the same: a client gets the announcements that apply *now*, each carrying whether that account has dismissed it, and the administration page gets all of them including one that has not started and one that has run out. The window is a predicate of the query, so an announcement starts and stops being served on time on an instance with no working cron — the same rule a timed mute and an expiring filter follow. Dismissal is per account and never hides the announcement: Mastodon keeps serving it and flips `read`. There is no edit route, because changing a notice under the accounts that have already dismissed it is worse than posting a new one
- **DomainBlockService** — Per-account blocks of a whole instance, stored as a domain and applied to the host of an account's actor id. Not `FediverseService`, which is the admin's instance-wide access list. The timelines enforce it from inside `filterHiddenActors()`, so a domain block reaches everything a per-account block reaches. The follows with the instance end in both directions (`Cron\HiddenServerFollows`), and `FollowInterface` answers a new one with a `Reject`, as it does for a blocked account, rather than leave the follower pending for ever. No `Block` is sent, but the instance can tell from the `Undo` and the `Reject`
- **AccountRelationService** — The private note, the endorsement and the mute expiry of one account towards another, and `decorate()`, which is where `FollowService::generateRelationship()` fills in `domain_blocking`, `note` and a mute that has run out. A timed mute stops applying because the read says so, not because anything ran to delete it
- **StatusRevisionService** — The versions a status has been through. The first edit records the version being replaced as well as the new one, so the first entry of a history is always what was posted
- **StarterPackService** — Named handfuls of accounts worth following, answering the question `SuggestionService` structurally cannot: suggestions work off the follow graph, and a new account has none, so the fallback is whoever posted recently — a list of strangers sorted by luck. A pack holds Fediverse `user@host` addresses or Bluesky handles, the only durable references to accounts this instance does not own. The index resolves nobody (a handle costs a WebFinger lookup and an actor fetch) and reads a pack read in by its stored `member_count`, not its member list. An opened pack is drawn from the actor cache in one lookup and fetches nothing: a handle not held here is *reported* in `unresolved` rather than dropped — a pack that quietly shrinks looks like one somebody wrote badly — and queued through `RemoteFetchQueue` (`resolveActors()`, `resolveAccounts()`). *Follow all* resolves the pack once, fetching what is not held, and follows each account with `FollowService::followActor()`. An account `StarterPackModeration` keeps out is neither offered nor followed, and a pack read in whose curator it keeps out is neither listed nor opened. Built-in packs favor official project and institutional accounts rather than an open directory: English-language international news, science and space, weather and climate, and global health; German news, weather and civil protection, science and space, and digital security; plus photography and the projects behind this network. Their names and `language` field mark `en` or `de` as the intended language, not a filter or guarantee on individual posts. The international packs use Bluesky handles and appear only while AT Protocol is enabled. The `starter_packs` app value replaces or extends built-ins, and a configured pack whose slug matches a shipped one replaces it
- **StarterPackModeration** — Which accounts a starter pack may offer: none this instance's moderation acted on — silenced or suspended here (`ModerationRequest::amongAt()`, one query a level), on a server the access list blocks or that is silenced, or a Bluesky account blocked here (`Atproto\Moderation\Blocklist`) or limited by Bluesky's labels. Asked by `CollectionPackService` when a collection is read, and by `StarterPackService` when a pack is listed, opened and followed, since a decision may come after the pack was read
- **CollectionPackService** — Reads the starter packs other servers publish: Bluesky's suggested ones through `Atproto\Reader\SuggestedStarterPacks` (`origin` `bluesky`, while Bluesky is on and `bluesky:suggested` is a source; the AppView asked signed out, each pack's list cut at 50, an account blocked here or limited by Bluesky's moderation left out), and the collections other servers publish (Mastodon 4.6's Collections, FEP-7aa9 `FeaturedCollection`s linked from an actor's `featuredCollections`) into `social_starter_pack`, for `StarterPackService` to offer as packs with `source` `fediverse`. The curators are the `starter_pack_sources` app value (unset: the curated collections on mastodon.social). A collection is kept only when its curator published it, it is discoverable and not sensitive; a member only when its own server serves a `FeatureAuthorization` naming it and the collection, served as ActivityPub (`CurlService::retrieveObjectsMany()` gives each document the `_contentType` it came with, as `retrieveObject()` does, so any JSON file on the member's server cannot consent for it), which the FEP requires a reader to check, with an actor's numbered `/ap/users/<n>` address taken as the same actor as `/users/<name>`. At most `StarterPackService::MAX_HANDLES` (50) members a collection are checked, the ones `StarterPackModeration` admits — an account silenced or suspended here, on a server this instance blocks or silences, or a Bluesky account blocked here or limited by Bluesky is left out, and a curator it keeps out offers no pack. An authorization whose server does not answer (`CurlService::retrieveJsonMany()` reports it in `$failed`: no answer, 408, 429, 5xx) is not a refusal: a member it vouched for before stays, and a collection none of whose members could be checked, or whose page could not be read, keeps what was stored. Read once a day by `Cron\StarterPackSources` (one run at a time, five minutes at most; what the deadline leaves unread stays as it was) and by `occ social:starter-packs:refresh`, never on a page; each collection is read and stored on its own, so one that fails does not stop the run, and `StarterPacksRequest::save()` is an upsert (`insertIgnoreConflict`) that never throws on a concurrent write or a taken slug. The members not cached yet are queued through `RemoteFetchQueue::resolveActors()`, so an opened pack draws from the cache. A curator that cannot be reached keeps its packs; a collection a curator no longer lists, or whose source was removed, goes, found in SQL by `origin` (`StarterPacksRequest::staleOf()`).
- **FediverseDirectoryService** — Looking for somebody to follow when you do not know which server they are on. The app could already resolve a handle you had been given and suggest people out of a follow graph a new account is not part of; neither is how anybody finds anyone. This asks several servers' directories at once, over APIs they serve to strangers without a token — nothing here holds credentials for anyone else's instance and nothing here can be made to. **It does not aggregate**: no list of people is stored, nothing is indexed, an answer is cached for five minutes so typing is not four requests a keystroke, and the people in it are not this instance's to hold. What is stored is about servers — the `fediverse.info` list and each federated peer's NodeInfo software — written by `refresh()` from `Cron\Cache` into the `directory_known` app value (not a cache: the cron writes it and a web request reads it, and APCu is not shared between the two), so `sources()` and the Discover page never wait on a remote host. Cold peer software discovery uses bounded guarded JSON batches: one wave of NodeInfo indexes, then one wave of documents reached through same-origin schema links, up to eight peer lookups per refresh and only enough candidates to fill the configured source slots. Completed negative lookups are recorded as misses for a week. Transport and batch failures preserve previous software and retry after a one-hour cooldown (or a longer Retry-After, capped at a week); additional waves can cover other peers within the same lookup cap. The guarded batch path reports the final HTTP response status and error backoff after following a redirect, not the original 3xx. A final 404 is a completed miss, while a final 429 or 5xx, or a redirect that never gets a final response, remains a failed lookup. Eight responsive cold peers use sixteen requests in two dispatch waves instead of sixteen sequential requests. This is a dispatch-count comparison, not a measured network latency; actual concurrency depends on the Nextcloud HTTP backend. The curated search providers of the Aloha Directory's signed `search.json` replace the built-in sources while the administrator configured none (see [Aloha Directory](#aloha-directory)). Four kinds — `local` (this instance, always first, never a network request), `mastodon` (`/api/v1/directory` plus `/api/v1/accounts/lookup`, which is what Pixelfed and most forks serve too), `misskey` (`users/search`) and `lemmy` (`search`) — and the kind is configured rather than sniffed, because sniffing is a request before the request for an answer that changes once in a server's lifetime. Mastodon having no public search is a fact about Mastodon, not an omission here: an exact lookup and one page of the directory is the whole of what it will answer, and the query is applied to that page by this app rather than pretending to be a search. Each source's outcome is reported with the results, because "nobody by that name" and "that server did not answer" are different answers. Results are `DirectoryAccount`, deliberately not Mastodon `Account`: the id in a remote directory's answer is a row number in somebody else's database, and giving these the same shape would make that mistake invisible — the handle is the durable reference and the only thing a client acts on. Anybody on a domain this instance will not federate with is dropped from what is offered, which guards a different thing from the fetch guard: that one protects the server being asked, this one keeps the instance from recommending exactly what it refuses to deliver to. A result's `avatar` is the picture this instance serves of somebody its actor cache holds (`Person::servedAvatar()`), and empty for everybody else, who is drawn with an initial: the address a directory names is on another server, which the web interface's content policy will not load and which would learn who is looking
- **PeerTrendService** — What the rest of the fediverse is talking about. `HashtagService` ranks the tags used on *this* instance, which on a small server is what the handful of people here posted today and on a new one is nothing; this asks the servers `FediverseDirectoryService` already keeps the same question, since "which servers do we ask about people" has the same answer as "which servers do we ask about tags". **Nothing is fetched, ingested or stored** — what comes back is a list of strings, so no post is retrieved and no actor is cached, which is why the route needs no viewer where the people search does. Ranked by **how many servers named a tag** rather than by their counts added together: instances differ in size by four orders of magnitude, so a sum ranks mastodon.social's opinion as everybody's, while a count of servers is the model the follow graph already uses and is the one a row can explain. What each kind of server can answer is a fact about its API — `mastodon` serves `/api/v1/trends/tags` publicly but has no public tag search, so a search there matches the query against that same trending page; `misskey` serves both `hashtags/trend` and `hashtags/search`; `lemmy` and the curated directory have no hashtags at all and are reported as `unsupported` rather than asked. A peer's answer is held to what a hashtag is here before it is shown, because it is a string this instance is about to display and offer to follow. This instance's own rejection list is applied to what strangers say: a tag a moderator took off the local trending page has been decided about, and showing it anyway because somebody else's server likes it would overrule that decision
- **DirectoryService / SuggestionService / TrendService / FeaturedTagService** — Discovery. The directory is opt-in through `discoverable`, applied as a predicate of the deciding query rather than as a filter over rows already read; suggestions are counted facts (friends of friends, the accounts this Nextcloud's people named in their profile's `fediverse` field through `ColleagueService`, then locally active accounts) rather than a scoring model, and an external user is never offered the second, which would tell somebody confined to Aloha Social who works here; trends count from the rows a like, a boost and a link preview already write, so a trend cannot drift from the counts a status reports; the first 200 of a ranking are counted at most once every five minutes and kept in `DurableCache` for all readers, ids and addresses only, while a post's visibility and a moderator's rejection are looked at for every page
- **BannerService** — The banner across the top of a profile. Three routes set one — a picked file, a URL, and `header` on `update_credentials` — and all three end in the same work: store the bytes, point the cached actor at them, tell the followers. It is one service so those three cannot drift on the parts that matter, which are the banner being public where an attachment is not, and the `Update{Person}` that is the only reason anybody else ever sees it. The stored banner's `parent_id` is the account, so deleting the account removes it and its files with the rest of the documents hanging off it (`ActorCascadeService`); `Version1000Date20261012507100` gave the banners stored before that the account their handle names. A **remote** account's banner is served from here like any other remote media, never from its own server, whose address the web interface's content policy will not load and which would learn who is looking: `ActorService` registers it, whenever the account is saved or updated, as a public `Image` row of `social_cache_doc` hanging off the account (id `Person::bannerDocumentId()`, the account's id with a `#banner-{md5 of the banner's address}` fragment, so it is found again by the indexed id and a new banner is a new row), which the `Cron\Cache` sweep fetches through the usual guards and limits; an account cached before this gets its row when `CacheActorService::manageCacheRemoteActors()` next fetches it. The stored copy is noted in the account's `details` as `Details::HEADER_COPY` (`url`, the banner it copies, and `copy`, the stored name): by `DocumentService::storeRemoteDocument()` when the copy is stored, and again by every save or update, which writes `details` whole (`Person::recordBannerCopy()`). `Person::servedHeader()` hands out `/media/{copy}` while `url` is still the banner the account has, so the account entity reads it without a query, and the placeholder with `header_default: true` until then. The media cache purge treats the copy like any cached remote file, and the row goes with the account
- **RemoteEmojiService** — Other servers' custom emoji, served from here like any other remote picture, never from their own server, whose address the web interface's content policy will not load and which would learn who is reading. One row of `social_emoji_remote` per domain and shortcode (`RemoteEmoji`), the domain being the authority of the post's or account's id. `register()` reads the `Emoji` tags of what arrives — a new post or an edit (`NoteInterface`), a remote account saved or updated (`ActorService`) — and stores a new emoji, or points a known one at another picture when the tag's picture differs and its `updated` is not older than the stored one, purging the old copy. Each picture is a public `Image` row of `social_cache_doc` with no parent, its id `RemoteEmoji::documentId()` (the domain with an `#emoji-{shortcode}-{md5 of the picture's address}` fragment, so a new picture is a new row and it is fetched on behalf of the emoji's domain), which the `Cron\Cache` sweep fetches through the usual guards, held to a local emoji's limits: at most `EmojiService::MAX_SIZE` downloaded (`CacheDocumentService::downloadPlan()`), and a PNG, GIF, WebP or JPEG (`saveFromTempToCache()`), any other file being refused like a refused attachment. A client never gets the picture's address: `ACore::servedEmojis()` hands the entities (`emojis` on a status, a poll and an account) each remote emoji as `/media/{uuid}` of its copy and leaves out one with no copy yet, a refused one or one disabled with `occ social:emoji disable shortcode@domain`, so its shortcode reads as text, as on Mastodon until the picture is fetched. `PostDecorationService::decorate()` reads the emoji of a page's remote posts, the posts they boost and their authors in one query (`prefetch()`); an entity read elsewhere asks for its own, remembered for the request, and the streaming daemon forgets them every pass. An emoji read that has no row yet, from an object stored before the table or by a path that does not register, is registered then. A local post's emoji are this instance's own (`EmojiService`) and pass as they are. The copy is evicted and fetched again on demand like any cached remote file; the rows and their pictures stay until the domain is purged (`DomainPurgeService`), as Mastodon keeps its remote emoji. Emoji reactions from other servers are labels and are not affected (`ReactionSummaryService`)
- **AvatarService** — The account's picture, set from an upload, from a file this server holds or from an archive, and removed; every change re-caches the actor's icon and tells the followers (`AccountService::avatarChanged()`). Nextcloud numbers the picture's address (`?v=`) from its per-process copy of the user's settings, so the service reloads that copy from the database (`IUserConfig::clearCache($userId, true)`) before core touches the picture: another process — a web request that drew the initials again after a name change, a cron pass — may have moved the number since this one first read it, and a picture numbered from the stale copy got an address every peer had already seen and never fetched again.
- **MultipartBodyService** — The fields and files of a multipart body PHP left unparsed. PHP fills `$_POST` and `$_FILES` for a POST only, and Mastodon clients send `update_credentials` as a multipart **PATCH** whenever a picture is in it. On PHP 8.4 and later the body goes to `request_parse_body()`, which has to run before anything reads `php://input` (afterwards it finds an empty body and says nothing); PHP 8.3 has no such function, so there the service parses the body itself, writes each file to a temporary file, and remembers those paths. `isUpload()` is what `AvatarService` asks instead of `is_uploaded_file()`, so a picture from that fallback is accepted and a path the request did not upload is still refused. A body with content that parses to nothing is an error, never an empty update.

**Serving media.** `/media/{uuid}` answers byte ranges (`RangedFileResponse`), carries `ETag` and `Last-Modified`, and answers a matching `If-None-Match` or `If-Modified-Since` with `304` (`If-None-Match` takes precedence per RFC 9110 §13.1.3). It finds its row with `CacheDocumentsRequest::getByCopy()`: two indexed lookups, on `local_copy_prim` and then `resized_copy_prim`, rather than one `OR` over the unindexed copy columns, which scanned the whole table on every image. Every route that serves a stored file — that one, `/document/get`, `/document/public` and their `resized` variants, and the cached avatar route — goes through `RangedFileResponse::guardStoredFile()`: `nosniff` always, and anything that is not a picture, a video or a sound (text, Markdown, CSV, PDF, zip, office files) is a `Content-Disposition: attachment` download under `Content-Security-Policy: sandbox`, because it is somebody else's bytes on this instance's origin. Remote attachments are stored `public = 0` whatever the visibility of their post — `Document::import()` never sets the flag, and only `StatusAssemblyService::scopeMediaToVisibility()` does, for local posts — so `/document/public` serves no remote attachment.
`FileDisplayResponse`, which it used to use, sends the whole file and says
nothing about ranges — fine for a picture and wrong for anything with a timeline
in it: a browser cannot seek a video it can only receive from the beginning, so
the scrub bar does nothing, and asking for the duration alone costs the whole
file. On a page of twenty videos that was twenty full downloads before anybody
had pressed play. The rules are RFC 9110's, and an unparseable range is answered
with the whole file rather than refused, because that is always correct.

**Posting a picture that is already in Nextcloud.** `MediaApiController::mediaFromFile()`
(`POST /api/v1/media/from-file`) attaches a file out of the user's own storage,
so the one thing this app should never ask of the person running it — download
your own photo, then upload it back — is not required. The path is resolved
through `IRootFolder::getUserFolder()` and checked against that folder again
afterwards: the route names a file and returns its contents, which is the shape
a mistake here would be exploited in, so the boundary is stated twice. It is
a Nextcloud-session route: `requireWebSession()` refuses a bearer token with a
403 whatever its scopes, so only the Nextcloud session reaches it — the web
app's, CSRF token and all, or a client's Nextcloud app password with
`OCS-APIRequest: true`. A client allowed to upload media was never allowed to
read the user's files; the rule for every such route is in API.md, "Which
credentials a route takes".

Readable is not enough: a post hands a copy to anyone holding its link, which
is passing the file on. `refuseRestrictedShare()` accepts the viewer's own home
storage as it is, and holds anything else (a share, a group folder, an external
storage) to Nextcloud's share permission, and a share to its `download`
attribute, so a file shared without the right to reshare or as "view only" is
refused (`file-not-shareable`, `file-view-only`) before it is read and before it
is remembered for Files comments.

The bytes are **copied, not referenced**. A post keeps the picture it was
published with, so moving, renaming or deleting the original cannot empty a post
that has already federated, and the attachment can take the post's visibility
the way an upload does. The copy goes through a temp file into
`saveFromTempToCache()`, which is the same code an upload takes — so the MIME
allow-list, the size ceiling, the resizing and the blurhash cannot drift between
the two ways a picture gets in. `MediaApiController::storeAttachment()` is the shared
half that guarantees it.

Note what this means for where the file lives afterwards: attachments are held
in **appdata**, not in the user's file tree. A picture posted from Files has a
copy in app storage; the original stays where it was, untouched.

### System

- **ConfigService** — App/user configuration and the derived URLs (cloud URL, social URL, social address, max download size, self-signed toggle), plus ActivityPub id generation. The social URL is derived from the stored cloud URL (`derivedSocialUrl()`), never from the request that happens to find it empty. It also owns the two config-derived parts of every outbound request: `requestOptions()` (the timeout and connect timeout — reaching a peer gets `DEFAULT_CONNECT_TIMEOUT`, 4 seconds, unless a caller asks for its own, never more than the request's timeout, so a dead host fails in seconds rather than after the whole read timeout — whether the peer's certificate has to check out, whether local addresses may be reached) and `activityPubHeaders()` (the `Accept` a federation GET carries and the `Content-Type` a POST does). `withRequestTimeout()` bounds everything a call makes, overriding what the caller asked for
- **CheckService** — Installation checks (is `/.well-known/webfinger` reachable) and repair of invalid follow and note rows
- **IndexService** — Repairs missing `social_stream_dest` and `social_stream_tag` rows 500 streams per `Cron\Index` pass. It pages by ascending NID, hydrates each page in one query (`StreamRequest::getIndexStreams()`, falling back to a stream at a time when that fails), writes the cursor (`index_nid`) once per page and only past streams whose side indexes succeeded, and leaves existing rows in place so interrupted work resumes safely. It is a one-shot repair: a page that comes back short has reached the newest post — everything after it was indexed by its own save — so the pass sets `index_done` and from then on costs one config read. A failing row is logged and holds the cursor before it for up to `MAX_FAILURES` (5) passes (`index_failing` counts them), then is skipped with a warning so one bad row cannot stop the walk for good; the explicit `social:check:install --index` remains the administrator's full rebuild.
- **ClientService** — OAuth 2.0 client registration, authorization and token issuing; `DeviceAuthorizationService` implements RFC 8628 with hashed device codes, single-use account approval, polling backoff and expiry for devices without a keyboard
- **DetailsService** — Computes a `StreamDetails` object describing which local viewers a stream reaches
- **MiscService** — Logging helper and the running Nextcloud major version
- **AboutService / AboutController** — What the server says about itself to the people on it, read from the settings that already hold each fact: the rules (`InstanceService::rules()`), `contact_email` and `contact_account` (only while that is still a local actor), `extended_description`, Theming's `privacyUrl` and `imprintUrl` (http(s) only), and `appAddresses()` — the domain a Mastodon app is given, only while `CheckService::clientApiRootIsKnownGood()`, and `AtprotoConfig::pdsEndpoint()` for a Bluesky app while Bluesky is on. `GET /about/info` serves it, publicly, to the About page (`src/views/About.vue`, route `/about`, answered by `NavigationController::navigate()` so a reload works and a visitor can read it). `missingBasics()` names what of contact, rules, privacy policy and legal notice is absent, and `isOpenForSignUp()` / `isFederating()` say whether the server faces the public, which is what the `PublicReady` setup check reads: a warning when external sign-up is open and something is missing, information when the server only federates, written as one whole sentence per missing item and pointing at the About this server section (and Theming for the two links)
- **ReportService** — Moderation reports: stores what was filed locally over the client API or arrived from a remote instance as a `Flag`, and notifies the instance admins. A local report carries Mastodon's category; with `violation` the `rule_ids` it names are matched against `InstanceService::rules()` and stored in `social_report.rules` as `{id, text}` (a rule's id is its line number, which an edit of the rules shifts, so the text is kept); ids that name no rule are dropped. The web interface reports through `ReportDialog.vue`, from a post's menu and a profile's, and offers forwarding for every remote account whatever its network. `setResolved()` tells a local reporter the outcome with a Nextcloud notification (`report_resolved`, DSA Art. 16(5)): `action_taken` is whether `social_strike` holds a warning, silence, suspension or takedown against the reported account dated at or after the report, or carrying its id; the moderator is never named. Reopening marks that notification processed. An incoming `Flag` keeps at most 50 of the ids it names, and they are resolved against the actor cache only: nothing it names is fetched
- **ModerationService** — Acts on a report: silence, suspend, or take one post down. the two levels are described under ActivityPub Federation below
- **GroupListService** — Nextcloud groups as Aloha Social lists: every group a person is in **that an administrator has chosen** (`SectionsService::groupHasList()`, empty by default, so nothing until somebody chooses) becomes a list of theirs, holding the group's members that have an Aloha Social account, kept in step three ways — the lists a viewer is missing are made when they ask for their lists (`ensureForViewer()`, from `GET /api/v1/lists`), a group change is applied the moment it happens (`GroupListListener`, on the four `OCP\Group\Events`), and the cron reconciles every group list against its group (`reconcile()`, from `Cron\Cache`) for what neither saw, such as an account created after the lists were. A group larger than `MAX_GROUP_SIZE` (500) gets no list, and neither does one the administrator has not chosen — deselecting a group takes its lists away on the next `reconcile()`, which is the only place that can see it, since `ensureForViewer()` only ever looks at the groups the viewer is in. A group list is a private list like any other — same table, same timeline, same visibility — whose title and membership are the group's rather than the owner's: `ListController` refuses to delete one or edit its members (422) and keeps its title on an update
- **SectionsService** — what this instance offers: whether stories (24-hour shorts) are taken, whether the Photos and Videos timelines appear (all three on by default), and which Nextcloud groups become lists (empty by default). Read by `NavigationController` into `serverData` so the sidebar is drawn right the first time, by `GroupListService` before it makes a list, and written by `SectionsController` (`POST /admin/sections`, administrators only, all of it or none)
- **DeliveryService** — What the outbound queue looks like to an author: the rows of one post, counted as delivered / sending / waiting / failing / abandoned and listed per server, the ones that need an eye first. Only as good as the queue's retention, which the answer carries, so an old post reports nothing rather than reporting wrongly
- **FederationHealthService** — What the outbound queue looks like to an administrator: which instances deliveries are failing against, so an instance that has quietly stopped receiving anything is distinguishable from one nobody posted to. Both states, not one: what is still being retried (`getFailing()`, STANDBY with at least one failure) and what has been **given up on** (`getAbandoned()`, `STATUS_ABANDONED`), each grouped per host. The second was reported nowhere — a request on its fifteenth attempt was counted as failing and the moment it was abandoned it left every count, so the queue looked healthiest exactly when a peer had been lost for good. The abandoned figures reach back `RequestQueueService::RETENTION_SECONDS` (seven days), which is how long a finished row is kept; `occ social:queue:status`, the admin settings and the dashboard widget all read this one summary, and `occ social:queue:retry --instance HOST` and the Retry deliveries button of the admin settings are what act on it
- **QueueRetryService** — Puts queued deliveries back on standby with their attempts reset, or deletes them: the selection and the reset behind `occ social:queue:retry` and `POST /admin/federation/retry` (the Retry deliveries button). It writes the queue tables directly, as `social:debug:benchmark` does, because the queue services have no "reset this row" operation and one in the delivery path would be a footgun; a delivery's host lives in the JSON `instance` column, so retrying one instance walks the table in pages of 1000 and matches the host in PHP
- **AtprotoFiguresService** — The *Bluesky figures* section of the admin page (`GET /admin/bluesky/figures`, administrators only): identities and the switched-off ones, post records written in the last day and week, the repository heads' record and blob-byte sums, the watched Bluesky accounts and the stored Jetstream cursor's lag, and the firehose (the daemon's reported subscribers, the newest event, the events in the replay window). Every figure is a count over an index or a table of one row per local account, cached a minute in `DurableCache`; the record table has no index on `creation`, so the posts are counted from the first id of the window, found by a binary search over the primary key (`AtprotoRepoRequest::firstRecordIdSince()`). Nothing is counted while Bluesky is off.
- **TestService** — Backs the WebFinger probe of `occ social:check:install`
- **DurableCache** — Short-lived state that has to hold on an instance with no memcache. `ICacheFactory::createDistributed()` hands such an instance a `NullCache`, which forgets every write: a counter kept there reads zero for ever and a list of what was already accepted is always empty. This is the distributed cache when `isAvailable()` says there is one and the `social_durable_cache` table when there is not, behind the part of `ICache` a counter or a replay record needs, with the namespace passed on each call: `get($ns, $key)` (null for a miss), `set($ns, $key, $value, $ttl)`, `inc($ns, $key, $ttl, $step = 1)` (returns the new count; the TTL is set when the counter is created and never extended) and `remove($ns, $key)`. Values are anything `json_encode()` round-trips; a TTL of 0 is `ICache::DEFAULT_TTL`, never forever. On the table `inc()` is read-then-write, which is fine for a ceiling and wrong for anything that must be unique. APCu configured as `memcache.local` counts as a memcache and is not shared with cron or `occ`, so state a background job writes for a web request does not belong here. Used by `InboxLimiter` (namespace `social.inbox`), `RateLimitService`'s client API counters when there is no memcache at all (`social_ratelimit`, one row per caller, budget and window; `inc()` takes a cap past which the table is read and not written, so a refused request costs no write), `SignatureService`'s LD-signature and signed-request replay records (`social.ldsig`, `social.httpsig`) and its limit on fetching the key of an unknown signer (`social.keys`), `ForwardService`'s record of the replies passed on (`social.forwarded`, claimed with `addShared()` so that two copies arriving at once are forwarded once), the `Idempotency-Key` record of `POST /api/v1/statuses` (`social_idempotency`) `StatisticsService`'s computed pages (`social/statistics`), the signals `InterestService` has already counted today (`social.interests`), and what other servers answered, so that a page does not ask them each time: `NetworkFigures` (`social.network`), `PeerTrendService` (`social.peertrends`), `FediverseDirectoryService` (`social.directories`), `FollowGraphService` (`social.followgraph`), `BlueskyDiscovery`, `PermissionSets`, `LabelerService`, `XrpcService`'s identity lookups and `AtprotoStatusService`'s checks; `tests/Service/DistributedCacheUseTest.php` lists the classes that use `createDistributed()` directly and why losing that cache does no harm there; `getShared()`/`setShared()` always use the table, for what `occ` or cron writes and a web request reads, such as the Jetstream listener's cursor and last report (`JetstreamState`, `social.atproto.jetstream`, kept a year and renewed on every write; the older `atproto_jetstream_*` app-config keys are moved there once, on their first read) and the reconcile pass's position (`social.atproto.reconcile`); `getBuffer()`/`setBuffer()`/`removeBuffer()` hold what one PHP worker writes and another must read soon after — the inbox's early-update buffer (`NoteInterface::EARLY_UPDATE_NAMESPACE`) and early-undo buffer for likes and emoji reactions (`LikeInterface::EARLY_UNDO_NAMESPACE`) — in the `memcache.distributed` backend when it is one every process shares (Redis, Memcached; never APCu or the array cache, which is also what the server hands out for any configured backend while PHPUnit runs or before it is installed) and in the table otherwise, so with Redis a Create or Like costs no table read for them. An incoming Like or reaction reads the undo buffer once before its insert and once after, no more; the `MemcacheConfigured` setup check says which of the other caches are off without one
- **PushService** — on a new stream, resolves the local audience through `DetailsService` (home + direct viewers) and pushes a `social_timeline` custom event per user through the notify_push app when it is installed, and on every stored notification (`NotificationService::onNotification()`, held or not) pushes one to its local recipient; without notify_push every call is a cheap no-op and web clients keep polling. Each push says what arrived, as the body `{"kinds": [...]}` — `home`, `direct`, `notification` — and each subscriber names the kinds that can change what it shows (`onTimelinePush(handler, kinds)`): the direct messages pane hears only of direct messages, the sidebar's badges of direct messages and notifications, the Activities list and the Dashboard widget of notifications, every other timeline list of posts; a push without a body (an older server or notify_push) is every kind. The web client listens via `@nextcloud/notify_push` once per page (`src/services/timelinePush.js`, `onTimelinePush()`) and drops its 30-second poll to a 5-minute safety net when push is available. A push arrives for every post that reaches the account, so the page gathers them before any subscriber hears of them: a run of pushes is handed on once it has been quiet for three seconds (`PUSH_SETTLE_MS`), and never more than ten seconds after the first of it (`PUSH_MAX_WAIT_MS`); a hidden tab hands on nothing and catches up once when it is looked at again; and a subscriber whose last answer is still on its way is run again once that answer is in, not alongside it. The sidebar's badges, the timeline lists, the direct messages pane and the Dashboard widget all subscribe through it, and a subscriber is told which of its kinds arrived; the sidebar reads all three of its counts in one request (`GET /api/v1/social/badges`) whichever of its two kinds it was. While the poll's requests fail the wait between attempts doubles — 60 s, 120 s, 240 s, then five minutes — and the first answer puts it back; a page request still on its way when the reader switches lists is cancelled (`AbortController`) rather than answered and thrown away

---

### Mastodon Web Push

`VapidService` creates one stable instance key pair and seals the private key with `PrivateKeyCipher`; `PushSubscriptionService` keeps each access token, endpoint and browser key pair in an encrypted per-user config value, indexed by the token digest. `NotificationService::emit()` queues `Cron\MastodonPushNotification` only for a locally deliverable notification that passes the notification policy and muted-thread checks, and only for an account that has a subscription at all: `PushSubscriptionService::hasAny()` reads whether the encrypted value is there without decrypting it, and the value is removed with the last subscription, so the many accounts without one cost no job per notification. The job asks the same question first, then rechecks the recipient, applies each subscription's alert switches and followed/follower policy, and sends a 140-character plain-text content warning or post excerpt (or the followed account's profile description when no status is attached). It encrypts with the negotiated `aes128gcm` or legacy `aesgcm` format and sends through `SafeWebPushClient`, which delegates to `CurlService`'s pinned public-address request path without redirects. Expired 404/410 endpoints are removed; transient failures retry per subscription, so a retry does not resend to endpoints that already accepted the notification. The job waits for the cron unless a `social:worker` runs, which takes due ones first in every pass (`Worker::pushBatch()`, five seconds at most): it reserves them through `IJobList::getNext()` as the cron does, and a queued job leaves the list before it sends, so no notification is sent by both. The payload contains the bearer token only inside Web Push encryption; queued arguments and logs contain no bearer, endpoint or push keys.

### Mastodon WebSocket and SSE streaming

`MastodonStreamingDaemon` (`occ social:mastodon:stream`) serves the `user`,
`user:notification`, `direct`, `list`, `public`, `public:media`, `public:local`,
`public:local:media`, `public:remote`, `public:remote:media`, `hashtag` and
`hashtag:local` WebSocket streams, plus user, public, hashtag, direct and list
SSE endpoints, on a separate long-running process. It requires a user-authorized token with
`read` or `read:statuses` for public streams; user streams require `read` or
both `read:statuses` and `read:notifications`; direct streams require `read`
or `read:statuses`; list streams require `read:statuses` and owned lists. A
WebSocket subscriber may keep up to 20 lists active at once; each has its own
cursor and can be unsubscribed independently.
Once per second it reads the newest stored post id (`StreamRequest::newestNid()`,
the last entry of `social_stream`'s primary key) once for all subscribers, and
a subscriber's timelines are read only when that has moved since they were last
read. Every timeline row carries its post's nid, so no timeline can gain a row
past a cursor without it moving. Within that, the notification, direct-message,
public and hashtag probes each have their own index-only newest id
(`newestNidFor()` on the account's `notif` or `dm` rows, or on the public
collection, read once per pass) and are skipped while it has not moved. Every
30 seconds each subscriber's timelines are read regardless, which bounds the
delay of a row stored below a newest id already seen (a second post in the same
second can sort below the first). Deletions and edits are read only when the
newest deletion-event or revision id is past the subscriber's cursor. A probe
reads the same timelines used by the REST API, home, public and hashtag pages
through the same `ReaderFeedService`, and emits Mastodon's event payloads. A
stream's cursor moves to where that read got (`FeedPage::$reach`), past the
posts it hid, so a run of hidden replies is read once.
A filter is applicable when it has a keyword or explicitly names a status;
notification filters match the referenced status id as well as its text.
The filters and the AI switch, which `FilterService` and `AiContentService`
keep for a request, are dropped at the start of every pass
(`FilterService::forget()`, which also clears `IUserConfig`'s copy of those
accounts' settings), so a change applies to live streams within a pass. So is
everything the app keeps in static properties for the length of a request —
blocked instances, muted conversations, resolved parents and quotes, follow
checks: `ProcessMemos::reset()` empties them all, here, in every batch of
`social:worker` and between the batches and steps of `Cron\Queue` and
`Cron\Cache`. `ProcessMemosTest` fails for a new static property that is neither
emptied there nor listed as one that may stay.
A token is checked at the handshake and again every 60 seconds through
`ClientService::getFromToken()`, the path REST requests take, so a revoked
token, one past its idle or absolute lifetime, or an account that is suspended
or no longer exists closes the connection within a minute. Each connection is
closed after `--max-connection-seconds` (24 hours by default) and the client
reconnects.
Every five seconds it fingerprints each subscribed account's filters and
emits `filters_changed` on that account's user streams when the set changes;
the event carries no payload, as Mastodon specifies.
It also compares the account's active instance announcements every five
seconds and emits `announcement`, `announcement.reaction` and
`announcement.delete` when a notice appears, its reaction counts change, or
it expires or is removed. String event payloads such as deleted ids are sent
as raw text rather than JSON-quoted strings.
Accepting a notification request bumps a dedicated per-account revision, which
causes subscribed user and notification-only streams to emit
`notifications_merged` without confusing other timeline changes with accepted
requests. The daemon reads it with `TimelineRevisionService::current()`, which
drops the process's copy of the account's settings first (`IUserConfig::clearCache()`):
`IUserConfig` keeps what it loaded, and the bump is written by a web request.
For edits it reads the append-only status-revision cursor and emits one
`status.update` event per changed post on matching streams. The edited posts
are read once per pass for all subscribers, for what decides which streams
could hold them. Public and hashtag streams receive an edit only if
`StreamRequest::publicNidsAmong()` keeps it — the public timeline's filters:
addressed to the public collection, an author with a cached account, not
hidden by the viewer's blocks and mutes, not silenced. Home streams receive it
only if `homeNidsAmong()` finds it on the viewer's home timeline: one query
driven from the posts' keys through their recipient rows to the followed
collections and the viewer's own, with the home page's block, mute and
hidden-boost filters, plus the followed tags. Both are one batched query per
subscriber per pass, whatever the number of edits. Owned-list streams recheck
membership in the list timeline. The post is then read as the viewer for each
stream it is sent to, so a private post only reaches readers who can see it.
The direct stream resolves an edited message to a conversation visible to
that viewer and emits the current `conversation` entity; a dismissed or
inaccessible conversation is not emitted.
`WebSocketServer` keeps connection and output-buffer bounds for both
transports. Status deletions are retained as ids, visibility, and public-stream
matching metadata, bounded to the newest 10,000 events. Direct-message events
also keep the hashed recipients from the deleted post's destination rows. The
daemon emits Mastodon's `delete` event to matching public subscriptions and to
the direct stream only for an original participant. Direct-message events
carry no hashtag metadata and are never sent to user, list, public, or hashtag
streams. Unlisted and followers-only deletions are limited to authorized home/list viewers; the daemon resolves current follow state against the exact cached followers collection saved with the event.
The root Apache and Nginx examples proxy the streaming endpoints and health
path to this daemon.

## ActivityPub Federation

**Interoperability and reliability details.** Outbound requests send exactly one `User-Agent` header, `Aloha Social <version>`: the version is reduced to a single product token and header merging never comma-joins a custom `User-Agent`, because a comma there triggers CRS rule 942200 at paranoia level 2 (Nextcloud's client otherwise appended `Nextcloud-Server-Crawler/<version>` when it did not recognise a lowercase `user-agent`). Host lookups normalise internationalised domain names to nontransitional punycode, for WebFinger queries, for fetches, downloads and deliveries whose URL host has umlauts (before the request is signed, as the signature covers the host), and for each redirect; the `InternationalDomainsResolve` setup check names the Nextcloud releases whose own HTTP client cannot resolve such a name. ActivityPub content negotiation parses `Accept` by media range and quality: `application/activity+json` always selects ActivityPub, `application/ld+json` only with no profile or the ActivityStreams profile, `q=0` ranges are ignored, and media types are case-insensitive. ActivityPub GET responses carry an `ETag` and `Vary: Accept`, answering a matching `If-None-Match` with 304. Public ones (actor, outbox, featured, followers, following, replies, likes, dislikes, instance actor and public posts) use `public, no-cache` to require revalidation before reuse, including after a change of access policy, only while `secure_mode` is off and the response does not depend on who signed the fetch: with `secure_mode` on, answers are `private, no-cache`, and a public video post whose `Note`/`Video` representation follows the signer's known software (PeerTube or Pixelfed) is `private, no-cache`; both carry `Vary: Accept, Signature, Signature-Input`. Private posts stay uncached. Actor lookups on ActivityPub routes rebuild a missing cache row through `AccountService::getCachedLocalActor()` instead of turning a transient cache miss into a 404 for peers. Replies collections resolve relative `first`/`next` and item URLs, unwrap `Create`/`Announce` references, accept `url`/`@id`/`href` reply references, and carry `totalItems` only when the reply count is above zero. OAuth token and revocation responses are answered with `Cache-Control: no-store`, `Pragma: no-cache`, RFC 6749 error names (including `invalid_client` with a `WWW-Authenticate: Basic` challenge), while server failures keep the fixed `server_error` body.

ActivityPub is the federation protocol this app speaks; it is also a Bluesky host (AT Protocol), with every local account a `did:plc` identity whose repository, firehose and XRPC surface live in `lib/Atproto/` — [Atproto-Compatibility.md](Atproto-Compatibility.md) summarizes the current supported surface and its limits. Reading Bluesky (`lib/Atproto/Reader/`) goes through the ActivityPub import path: a Bluesky account is a cached actor with id `https://bsky.app/profile/<did>` and the bare handle as account (`BlueskyActorService`, `ActorMapper`), a post read off the public AppView by `FeedPoller` arrives as the `Create` of a `Note` from that actor (`PostMapper`, `FacetRenderer`, `PostStore` — `ImportService::parseIncomingRequest()` with origin `bsky.app`; image galleries, video playlists and external link cards are retained), a repost as the reposter's `Announce`, and what Bluesky did to a local account — follows, likes, reposts, replies, mentions, quotes — comes from the AppView's notifications asked for as that user (`NotificationPoller`, `AppViewClient::queryAs()` with a token `ServiceAuth` mints; on `BadJwtAudience` it retries with the legacy bare AppView DID for older deployments) and arrives as the `Follow`, `Like`, `Announce` or post it stands for. A Bluesky profile's author feed is fetched on demand through `BlueskyFeeds::authorPage()` before the ordinary account-status query, authenticated as the current reader when they have a linked Bluesky identity and public otherwise; one post beyond the requested page is fetched to cover posts already ingested by the firehose, and each opaque AppView cursor page is expanded once while local statuses are paged by `max_id`. An interactive profile request reads at most two cursor pages with a three-second timeout per page; posts beyond them are fetched as scrolling supplies the next `max_id`. AppView failures leave cached profile posts readable. Bluesky apps signed in here read through the same authenticated AppView, with `AppViewProxy` applying the same one-time audience fallback. It passes back the AppView headers an app reads (`atproto-content-labelers`, `atproto-repo-rev`, `Content-Language`, `Cache-Control`, `Retry-After`, captured through `CurlService`'s `response_headers` option), answers without a `Cache-Control` of the AppView's as not to be kept, so a read right after a write is not served from the browser's cache, and does the reference PDS's read-after-write for the account's own profile: where the AppView's `atproto-repo-rev` is older than the repository head, `getProfile` and `getProfiles` show the name, description, pronouns, website and pictures of the profile record (a changed picture as the blob `getBlob` serves). Posts written since are not merged into `getAuthorFeed`, `getPostThread` or `getTimeline`. A local follow, like or boost of something that exists on Bluesky is a record in the local repository (`BlueskyGraphService`, `InteractionPublisher`, through the queued `AtprotoPublish`). `LocalRecordResolver` turns an `at://` reference to one of this instance's own records back into the local post or account.

Outbound Bluesky posts with up to four pictures keep the existing
`app.bsky.embed.images` record. Posts with five to ten pictures use
`app.bsky.embed.gallery`; each gallery item includes alt text and an aspect
ratio, falling back to a square when image dimensions are unavailable. The
20-item Lexicon ceiling is not treated as the authoring limit.
A record's `langs` is the post's language, then the other languages a Bluesky
app named when it wrote or edited the post (`Details::ATPROTO_LANGS`, at most
three in all); a post whose language was changed since names only its own.

Sensitive media carries a self-label: the one its author chose
(`bluesky_label` on `POST /api/v1/statuses`, kept in the post's
`Details::ATPROTO_SELF_LABELS`; the composer offers it beside the content
warning of a public post with media from an account on Bluesky), otherwise
`porn` (`RecordMapper::DEFAULT_MEDIA_LABEL`), the one Bluesky apps hide by
default. A media label goes with the sensitive mark: taken off in an edit, the
record loses it.

The AT Protocol admin checks compare the public relay and AppView views with a sampled local DID and post. If a relay cannot find the PDS host, the diagnostic distinguishes a crawl that has not happened yet from a private/reserved endpoint that cannot be crawled from a public relay; the latter requires public DNS, HTTPS and an externally reachable web server before retrying.

The public `com.atproto.server.describeServer` answer advertises the same
handle suffix the instance issues (`.<handleHost>`) and the upload ceiling
enforced by `ClientXrpc` (100,000,000 bytes, the video ceiling). Open registration stays disabled because local
Bluesky identities are Nextcloud accounts; the app page is not advertised as
a privacy policy.

`com.atproto.identity.resolveHandle` and `resolveIdentity` answer a handle
from `social_atproto_identity` when it is an account's here, and otherwise
resolve it through DNS and `/.well-known/atproto-did` like any other
handle; so is a custom handle that failed its last two daily checks
(`Identity::customHandleBroken()`), whose domain may name another DID now.
`resolveDid` and `resolveIdentity` take the document of an account that
moved away from the directory, as for any DID that is not here.
`com.atproto.repo.describeRepo` reports `handleIsCorrect` when the account's
DID document names its handle and a custom handle has not failed its last
checks.

App passwords are made and revoked in the account's Bluesky settings
(`AtprotoAccountController`), never by an app: `ClientXrpc` refuses
`com.atproto.server.createAppPassword` and `revokeAppPassword` (**403**
`InsufficientScope`) to every session. An OAuth app's password would outlive
its sign-in, and a leaked app password could make or revoke the others.
Bluesky's PDS takes `createAppPassword` only from a sign-in with the account
password, which no app has here. `listAppPasswords` answers a session an app
password opened (`ClientSession::$appPassword`) and refuses an OAuth app
whatever it was granted, as Bluesky's PDS does; it exposes names, creation
times and `privileged`, without database ids. `com.atproto.identity.updateHandle`
takes an app-password session, or an OAuth grant of `identity:handle` or
`identity:*`; `transition:generic` does not include it.

The account methods of a Bluesky app's settings are `AccountProcedures`'.
`deactivateAccount` and `activateAccount` are the person's switch for their
presence on Bluesky (`PresenceService`, below); `requestEmailConfirmation`
and `confirmEmail` confirm the Nextcloud address for Bluesky with a code
`EmailedCode` mails (as `PlcSignatureService` does for a PLC signature:
stored hashed in a user setting, bound to the DID, good once for fifteen
minutes). The address confirmed is kept in the user value
`atproto_email_confirmed` (`EmailConfirmation`), apart from Nextcloud's own
verification; `getSession` reports `emailConfirmed` when either holds for the
address the account has now. Both need an app password, or an OAuth grant of
`account:status?action=manage` and `account:email?action=manage`; no
transitional scope includes them. A change of address, a password reset and
a deletion are refused to everyone, naming where they are done: the
reference PDS deletes an account only with the account password, which no
app has here, and a Bluesky account here ends with its Aloha Social account.

An app's `app.bsky.actor.profile` writes update the same local profile the
Fediverse reads. `WriteService` validates a non-empty website before it
changes any account fields or pictures, and normalizes pronouns with the
profile lexicon's grapheme and byte limits before writing the shared field
row. `RecordMapper` uses that same pronoun limit when publishing the local
profile back to Bluesky.

Blob registration uses a conflict-skipping insert per DID and CID. Concurrent
registrations keep the first document mapping and report whether a new mapping
was inserted; image/video publishers and both migration paths increment
repository blob-byte accounting only for that winning insert. An XRPC upload
that loses the race, or whose registration fails, removes the document it
stored (`BlobUploadService`, through `MediaPurgeService`). Blobs registered
before an account's first commit have no repository row to count against; the
first commit's head row starts `blob_bytes` at the sum of the account's
registered blobs (`AtprotoRepoRequest::setHead()`).

**Blob lifecycle.** `BlobLifecycle` keeps a repository's blobs the way the
reference PDS does. A blob is registered temporary (`temp_since`, the time
it became so) unless a record names it already, which is the case for a
repository imported before its blobs arrived. Every commit goes through
`BlobLifecycle::commit()` inside the commit's transaction, after the tree
change is computed and before any record row is written: the blob CIDs of
each created or replaced record (`BlobRef::cidsIn()`: typed `$type: blob`
references and the legacy `{cid, mimeType}` form) are made permanent and
must all be registered for the account, else the commit is refused with
`BlobNotFoundException` (`Could not find blob: <cid>`, XRPC `400 BlobNotFound`,
as the reference answers); then the references of every written path are
replaced in `social_atproto_blob_ref`. A blob a dropped reference named and
no record names any more is deleted, its bytes leave `blob_bytes`, and its
stored document is handed back once the commit is in
(`RepositoryService::releaseBlobs()` → `MediaPurgeService::purgeUnattached()`,
which removes it only when it is an upload nothing else holds
(`CacheDocumentsRequest::isUnattachedUpload()`, the unattached sweep's rule
whatever its age, and no scheduled post naming it); a commit inside an outer
transaction leaves the document to that daily sweep). The registered-CID check
updates before it reads, so in a transaction it holds the rows and the expiry
cannot delete a blob between the check and the commit. `import()` writes down
what the imported records name (`BlobRef::cidsInBytes()`, which decodes only
records carrying a `mimeType` key), makes those blobs permanent and the
account's other blobs temporary. `AtprotoMaintenance` calls
`BlobLifecycle::expire()`: a temporary blob older than `GRACE` (86400
seconds, a day; the reference's is about an hour) that a record names after
all is made permanent, any other is deleted with a conditional delete that
only matches a row still temporary and still older than the cut-off, its
bytes subtracted in the same transaction, and its document released. Nothing
goes while a move of the account is open (`AtprotoMoveRequest::hasOpen()`),
nor a blob a video upload still waits on
(`AtprotoVideoRequest::pendingBlobCids()`: the blob the video service stored,
until the upload row fails or is pruned): a blob whose last record goes
becomes temporary instead, and the expiry starts a held-back blob's grace
period again rather than skipping it, so it does not block the batch. An
upload of bytes already registered restarts a temporary blob's grace period
(`AtprotoBlobRequest::touch()`). `getBlob` serves and `listBlobs` (and the
account archive) lists only permanent blobs; a temporary blob is
`404 BlobNotFound` to everyone, its owner included. Deleting a repository
deletes its references; deleting an identity also deletes its blob rows.
`RepositoryService::replace()` performs that deletion and the new repository
import in one transaction during moves; a failed replacement leaves previous
records, blob references, blocks and head intact. Both imports and ordinary
commits lock the repository head inside their transaction before changing its
records or blocks, so a replacement cannot interleave with a live commit; an
initial import rechecks that no head exists while holding the same lock.

Repository writes for social collections are projected through their native
Social services. The Bluesky posts a write replies to, quotes, likes or reposts
and that are not stored here yet are fetched from the AppView before the
repository lock is taken (`WriteService::fetchNamedPosts()`), so the batch does
not hold the head row `FOR UPDATE` across those requests. Projected `createRecord` operations lock the repository and
check `swapCommit` before changing Social state, reject an occupied requested
key, and commit the projection and repository together. Their queued
federation delivery starts only after commit and is discarded on rollback.
`putRecord` uses the same delivery deferral around its transaction, including
when it creates a missing post, so a rolled-back edit cannot escape over
ActivityPub before the repository accepts it.
Other valid NSID collections are stored as protocol-native
records by `WriteService`; the signed repository, CAR export and firehose carry
them without converting them into ActivityPub objects. Vendored Lexicons are
schema-validated. Unknown Lexicons receive bounded DAG-CBOR structural and
size validation, but their application-specific schema and semantics are not
known to Aloha Social. OAuth collection scopes and own-repository checks still
apply to each write. Records outside the collections Social has a role for
(`WriteService::isOpaque()`) are capped per account by `OpaqueRecordQuota`:
before a write, the account's count and byte total of such records
(`AtprotoRepoRequest::usageOutside()`) plus what the write adds, less what it
removes, must stay within `atproto_opaque_records` and `atproto_opaque_mb`.
The known collections kept as written (`WriteService::KEPT_AS_WRITTEN`) are
checked the same way against `atproto_kept_records` and `atproto_kept_mb`.
The check reads committed rows, so the writes of one mixed `applyWrites`
batch are each checked against the usage before the batch. Every record
written through `RepositoryService`, schema-checked or not and whoever wrote
it, is at most `MAX_RECORD_BYTES` (1,000,000) bytes of DAG-CBOR, the sync
protocol's limit, and the records of one commit (a staged batch included) add
up to at most `MAX_COMMIT_RECORD_BYTES` (1,500,000), which leaves room for the
commit and tree nodes in a `#commit` frame's 2,000,000 bytes of blocks; both
are checked before anything is signed and refused as `InvalidRequest`. Empty objects and objects with numeric string keys retain
their map identity through XRPC JSON parsing, DAG-CBOR storage and readback;
JSON arrays remain lists, so decoding and re-encoding preserve record CIDs.
Record reads with an explicit `cid` return only that version of the named
record, or `RecordNotFound` when it is not retained. Omitting `cid` reads the
current version; an invalid CID is rejected before the record lookup.
`BlobUploadService` hashes and stores XRPC uploads without changing their bytes,
using `DocumentService::storeAsIs(..., false)` with the existing type, size,
quota and moderation checks. Duplicate CIDs reuse their registered document.
Registration and repository-byte accounting share a database transaction.
Social's ordinary upload and publisher conversion paths remain separate, so
native ATProto uploads retain metadata that Social uploads normally remove.
The ordinary Social media route is not made public by this storage call, and
`getBlob` does not serve the upload until a record names it (*Blob lifecycle*).
`validate: true` requires a known schema; `false` keeps protocol structural
checks but skips schema validation; omission validates known schemas and
retains unknown ones structurally. The mode travels with each `RepoWrite` into
the repository transaction. Responses report `valid` only for schema-checked
records and `unknown` for opaque or explicitly unvalidated records.

`social_atp_chat_message` retains each account's local-to-Bluesky message
identifiers without expiry, readable both ways: the Bluesky message of a local
one, and (by `message_prim`, the md5 of the Bluesky id, indexed with the DID)
the local message sent from here as a Bluesky message, which is how the log's
copy of it, and Bluesky reactions and read markers on it, are recognised
(`ChatStore::sentHere()`, `convoOf()`). `Version1000Date20261108500000` adds
the column and computes it for the rows already there. `StreamDeletion` removes these rows when their
local messages are deleted, including author and batch deletion. Existing
unexpired cache mappings are promoted on lookup. Unrecoverable old mappings
fail closed rather than falling back to ActivityPub reaction delivery.
An interrupted initial chat backfill retains its original unread window and
log revision while new messages arrive; subsequent log synchronization picks
up activity beyond that revision. A history that ends before the unread count
is reached (messages deleted since Bluesky counted them) is imported as found
and the conversation counts as complete.
For records retained as written, `createRecord` always uses a repository create
operation and refuses an existing key, including under concurrent writes.
Its optional `swapCommit` is checked under the repository lock; `putRecord`
continues to create or replace records with its existing conditional guards.

### Resuming Bluesky synchronization

`ChatBackfillPages` keeps small staged history pages in the existing format and
splits larger pages into base64 blocks whose JSON representation stays below
the MySQL TEXT limit. A manifest is published after all blocks are written;
its SHA-256 is checked before any message on that page is imported. Missing or
corrupt blocks leave the import checkpoint untouched, and cleanup removes the
manifest and its blocks.

`ChatPoller` coordinates account snapshots and incremental logs. `ChatBackfill`
handles the bounded durable history pages and imports them oldest-first;
its checkpoint namespace remains compatible with in-progress imports.
Malformed conversation, message or participant pages are retried before the
account cursor is committed. Complete participant pages are authoritative;
summary members are not merged back in after a member has left. Importing
own messages fetches that participant list directly once per conversation,
without an additional `getConvo` request.

`Cron\AtprotoSync` runs once a minute and spends its 45-second budget on
notifications before feeds and direct messages, so a slow feed cannot keep
likes, reposts and replies to local posts waiting behind it. Notification
cursors stay on that one-minute cadence even when an inbox is empty; the
empty result is not evidence that the next event will arrive soon. The
effective delay still depends on how often Nextcloud runs background jobs and
how quickly the Bluesky AppView indexes an event. `FeedPoller` and
`NotificationPoller` read at most one older AppView page per due account and
pass; while a feed's walk is unfinished it reads its newest page as well, so
posts written meanwhile are stored on the next pass rather than after the
walk, and the newest of them count for the walk once that page reaches it.
A feed's first read walks back from the newest page, so its cursor
starts without a committed timestamp and advances only when the walk finishes;
a feed walk goes back at most 30 days (`FeedPoller::BACKFILL_AGE`) and at most
ten pages of 50 (`WALK_PAGES`), and then commits what it read, so following
an account imports its recent posts rather than its whole history.
Notification polling starts with a snapshot of its newest page. `Reader\PollCursor` keeps their committed timestamp separate
from the AppView's opaque pagination cursor. While walking a backlog, the
existing cursor column holds JSON with `since` (the previous committed
timestamp), `newest` (the newest timestamp seen in this walk) and `page` (the
next AppView cursor). Only reaching `since` or the end commits `newest` and
returns the column to its legacy timestamp format. AppView timestamps are not
unique: an event exactly at the committed timestamp is still read, and only
a strictly older event ends the walk. If equal-time events span pages, the
opaque page cursor carries the walk across them. Re-reading an event at the
boundary is safe because imports are idempotent. No schema change is needed.
Empty intermediate pages still continue, while malformed responses and
failed reads retain the existing checkpoint and use failure backoff. A cursor
the AppView hands back unchanged means it has no older page, and ends the
walk. A pending walk stays on the ordinary two-minute interval even when
its current page stores no new rows. The initial feed read is bounded to one
older page per pass and continues until the AppView has no older page or the
age or page limit is reached.

An account the AppView refuses with a status (`AccountDeactivated`,
`RepoSuspended`, `AccountTakedown`, `RepoNotFound` …) is acted on by
`Reader\AccountStatus` once it has said so three times with no successful
read between; network errors and plain not-founds in between neither count
nor reset the count (kept as a `[status n]` prefix of the watch's
`last_error`). Jetstream's `#account` event is a claim, as everything
Jetstream sends is (it carries no signature): `JetstreamEvents` asks the
account's own PDS, found from a freshly read DID document, with
`com.atproto.sync.getRepoStatus` (`Reader\RepoStatusCheck`), at most once a
minute per account, and applies what the PDS says, not what the event said.
A Jetstream WebSocket upgrade is refused if its response headers exceed 64 KiB;
the client closes the connection rather than buffering an unbounded handshake.
The configured URL must be a `ws`/`wss` address without userinfo, fragments,
raw control characters or an invalid port; IPv6 literals retain brackets in
the connection authority and `Host` field, but not in TLS peer verification.
It also validates the exact HTTP 101 status, required upgrade tokens and the
single matching accept value; unrequested extensions and subprotocols are refused.
Reserved, fragmented or over-125-byte control frames are rejected and close
the connection. A binary frame, reserved data opcode, orphan continuation or
a new text frame during fragmentation also closes it.
The handshake request and response share one absolute ten-second deadline,
including partial socket writes; bytes of the first frame received with the
upgrade headers remain buffered for the WebSocket reader. Server frames must
be unmasked, reserved bits clear and extended lengths canonical. A message is
limited to 4 MiB and 1,024 fragments, and an incomplete frame or fragmented
message must finish within 120 seconds. Text payloads and Close reasons must
be valid UTF-8, and Close codes must be defined or registered. Client frame
writes, including Pong responses, also have a ten-second deadline.
The listener resumes from `witnessed_at_us` when present, falling back to
`time_us` for Jetstream v1; the v2 display timestamp is not a resume cursor.
Microsecond cursors stay decimal strings in durable state and are compared and
rewound without native-integer arithmetic, so 32-bit PHP does not restart at
cursor zero.
The cursor does not advance for timestamps more than one second ahead of the
local clock, though the event is still processed. Events without string-valued
`did` and `kind` are discarded before cursor advancement.
A repository the PDS no longer holds is hidden and the poller woken; the
purge waits for the AppView to say the same. A PDS that does not answer is
asked twice more and the account is then left to the poller. A
deactivated, suspended or taken-down account is hidden and kept: its posts
leave the timelines, the follows of it stay, and when Bluesky serves it again
everything is restored. Only a deleted account (`RepoNotFound`, or
`status: deleted`) is purged with its posts and follows.
Pinned feed entries do not participate in chronological synchronization:
`BlueskyPins` handles them separately, and an old pin must not end the walk.

Custom-feed and list timelines (`BlueskyFeeds`) keep the AppView continuation
for one hour, keyed by viewer, feed URI and the last visible post. They use
`DurableCache`, including its database fallback on instances without a
memcache, so subsequent web requests can read the next page. A cursor from
another viewer or feed cannot be reused, and an expired cursor ends the list.

The app is an ActivityPub **Server** that both produces and consumes ActivityPub messages.

### Actor Identity

Each Nextcloud user that has been given an Aloha Social account gets a Person actor:

- **ID:** the configured social URL plus `@username`, e.g. `https://cloud.tld/apps/social/@username`. It is derived on every read, while the `social_actor` row keeps the `id_prim` of the id it was made under, so after the social URL changes the two differ: the model carries the stored prim (`Person::getStoredIdPrim()`), every write to the row is keyed on it (`ActorsRequest::limitToRow()`), and the walks that page the table by `id_prim` — the local actor refresh, the profile-link check and `walk()` — carry on from it (`ActorsRequest::rowPrimOf()`)
- **Keys:** RSA 2048-bit key pair, generated per actor by `SignatureService::generateKeys()`
- **Endpoints:** `/@{user}/inbox`, the shared `/inbox`, `/@{user}/outbox`, `/@{user}/followers`, `/@{user}/following`, `/@{user}/collections/featured`
- **Profile fields:** `attachment` entries of type `PropertyValue`. A local value is stored as typed and served as the HTML the wire expects: escaped, and an address on its own linked with `rel="me"` the way Mastodon's own fields are, since Mastodon verifies a remote field only from a link in it. A remote actor's fields are served, to clients and on the wire, with the name as plain text and the value as sanitised HTML
- **Media type:** `ActivityPubController` answers in the type the peer listed first — `application/activity+json` or `application/ld+json; profile="https://www.w3.org/ns/activitystreams"` (GoToSocial asks for the latter first and refuses any other answer). Both responders are built on the framework's `json` responder, so a 401, 404 or 410 reaches the peer with its status
- **Collections:** followers, following and outbox answer with an `OrderedCollection` whose `first` and `last` point at `?page=N`, and with `?page=N` they answer with a real `OrderedCollectionPage` of `OrderedCollection::PAGE_SIZE` (40) items linked by `next`/`prev`, so a consumer can enumerate them. Followers and following list `type = Follow` rows only: the accepted `Loopback` row every actor has on itself, which the home timeline reads (`getHomeCollectionPrims()`), is not a follow. `featured` — the actor's pinned posts, which is how a remote server learns about a pin — is a single unpaged collection. The posts in the outbox and in `featured` are exported with complete details off, as `displayPost()` exports one: their rows are read with the author joined, which flags them for this app's own bookkeeping (`source`, `actor_info`, `details`, `cache`), and none of that is a peer's business

Alongside the per-user actors, the instance has one `Application` actor of its own at `<social url>actor`, with its own RSA key pair in app config. It is what signs every outbound ActivityPub GET and what `ReportForwardService` files a `Flag` as; it is not an account and appears in no directory, no client API and no statistic. Its `inbox` is the shared `/inbox` — anything addressed to the server is addressed there — and it names no outbox, followers, following or featured collection, because an actor document naming a collection no route serves is worse than one that omits it.

**A 24-hour short is a story.** The web client offers one feature, **Shorts**, with two lifetimes: a *kept* short is an ordinary post with a video, stored in the stream and federated as a `Note` (or a `Video`) like any other; a *24-hour* short is what the client API, the tables (`social_story*`), the OAuth scopes and the wire call a **story** — Pixelfed's `Story` object, fetched through a bearcap and answered with `View`, `Story:Reaction` and `Story:Reply`. Everything below this line, and every route and identifier, keeps the name story; only what a person reads says short.

**A like is a favorite.** What a person reads calls the heart *Favorite*, taking it back *Remove from favorites*, and the list, the counts and the filter *Favorites*, in the same words as the phone, desktop and terminal clients. The routes keep Mastodon's `favourite`, the tables, events and services `like`, and the wire ActivityPub's `Like`. `TranslatableStringsTest::testMessagesKeepToTheGlossary()` keeps the retired words out of the messages.

A story is the one object here that is neither a post nor a collection. It is published to the author's followers as an `Add` whose object is a `Story` and withdrawn with a `Delete` — Pixelfed's verbs, because Pixelfed is the network that has stories — and it resolves at `/@{username}/stories/{id}` for a peer that would rather fetch it than trust the copy it was handed, under the same rule the client API keeps: the author, or a signed reader who follows them. `StoryInterface` takes the incoming side and keeps a story only when somebody here follows its author, for no longer than a day whatever the sender's `expiresAt` says. The published shape is Pixelfed's down to the field names, because Pixelfed is the only network that has stories: its `StoryFetch` reads nothing out of the activity, requiring `object.object` as a **bearcap** (`bear:?t=…&u=…`, FEP-d8c2) that it then fetches with the token, so the `Add` carries the capability beside the fields, `attachment` is one object typed `Image`/`Video` rather than a list, and `published`, `expiresAt` and `can_reply`/`can_react` are all stated. The token is an HMAC of the story's address under an instance secret made on first use — derived rather than stored, because a story lives a day and a row per story to write and expire is a table for a value that can be recomputed — and `ActivityPubController::story()` accepts it as a bearer token beside the signed-follower rule, since a bearcap fetch signs nothing. An incoming `Add` that carries only a bearcap, as Pixelfed's own does, is followed the same way (`StoryService::fetchByBearcap()`): only when somebody here follows the author, only to an address on the story's own origin, with the token as a bearer token, and the answer has to be that story by that author. What cannot be fixed from this side: Pixelfed fans stories out with `FollowerService::softwareAudience($id, 'pixelfed')`, which reads the `software.name` of the follower's NodeInfo, so it delivers them only to instances it has identified as Pixelfed (this one says `aloha-social`) and none of its stories arrive here; the incoming path serves any other sender that uses bearcaps. A `Create` is deliberately not used: it would put a story where posts go, and a server that does not know the type ignores an `Add` of one, which is the outcome to want.

Every local note carries a `replies` collection at `<post id>/replies`, served paged by `ActivityPub#replies`. A reply reaches the instances that hold the post it answers and nowhere else, so without it a reader on a third instance sees a post with no replies. It lists the ids of the **public** replies only, and remote notes are not given one: their replies live on the server that holds them.

### Outgoing Flow

1. A user action (post, edit, delete, follow, unfollow, like, boost) has a service build the activity
2. `ACore::clearSignature()` removes both the signature property and any previously exported signature entry before a changed representation is re-signed. `SignatureService::signObject()` adds a Linked Data Signature to an activity addressed to the public collection (`SignatureService::isDistributable()`: the activity or the object it carries is public or unlisted) — the Create, Update and Delete of a public or unlisted post, an Announce and their Undos. A signature is what lets a recipient forward the document as the author's own (see **Inbox forwarding** below) and a relay pass it on, so an activity addressed more narrowly — a followers-only or direct post, a poll vote, a Like, Dislike or emoji reaction sent to one author, a Move to the followers — is **not** LD-signed, as Mastodon signs only public and unlisted statuses; neither are Follow, Accept, Reject, Block and `Undo{Block}`. Those travel with the HTTP signature only
3. `ActivityService::request()` expands the activity's instance paths into concrete target inboxes. An activity addressed to everybody — an account deletion — goes to one shared inbox per server heard from in the last `ALL_SEEN_DAYS` (90: a refresh of one of its accounts worked, or one of them was made, inside the window; `CacheActorsRequest::getSharedInboxesSeenSince()`, grouped on the indexed `host`), less the servers whose breaker is open, rather than to every shared inbox ever cached
4. Targets on this instance are dropped: everyone here already has the item, because recipients are written into `social_stream_dest` when it is saved, which is what puts it in a local timeline. Posting to our own inbox would only hand us back what we wrote, and it is a request the server has to be able to make to its own public address — behind a reverse proxy, split-horizon DNS or an SSRF guard it often cannot, and the delivery then fails its way to being abandoned while remote instances queue up behind it. This holds only for activities whose effect is already applied when the item is saved. A **Follow** has no such path, so `FollowService::followAccount()` detects a local target and runs `FollowInterface::processIncomingRequest()` in process instead — setting the activity's origin to this host first, because that handler is the inbox's and checks it. Without that the row stayed `accepted = 0` for ever and no local follow ever completed
5. `RequestQueueService::generateRequestQueue()` writes one `social_req_queue` row per remaining target — for a post waiting on its video, held until a given time and not delivered by steps 6 and 7 before then (see **Held for a video** below)
6. At most one row is delivered inline: `RequestQueueService::getPriorityRequest()` hands back the first row only when its priority is `TOP`, or `HIGH`/`MEDIUM` under narrow conditions, and otherwise throws `NoHighPriorityRequestException` so nothing is sent synchronously. If rows remain on standby, `CurlService::asyncWithToken()` fires a request at the app's own `/async/request/{token}` route to drain them, signed with an HMAC of the token and the time of the call under the instance secret (`AsyncRequestSigner`; a signature older than five minutes is refused, and every log line about a queued delivery — a failed self-call, a deferred start, a failed or unreleased row in the worker, the cron or the drain — names the token only by `AsyncRequestSigner::fingerprint()`, an 8-character SHA-256 prefix) — the route is public, and an unsigned call would otherwise have a worker deliver on anybody's say-so. That drain runs in **bounded rounds**: each round, `QueueController::drain()` delivers the first `ASYNC_ROWS` (40) of the rows due, several servers at a time, for at most `MAX_DURATION` (20 seconds). When rows that are due and were never tried are still on standby afterwards, `QueueController::nextRound()` starts the next round as a new signed self-call carrying its number (`AsyncRequestSigner::ROUND_HEADER`, signed with the token, so a signature for one round starts no other), up to `MAX_ROUNDS` (10) per token: a post followed from 150 servers reaches them all within a minute or two rather than after the cron. A follow-up round takes only rows never tried, so a row that failed waits for the backoff and a token whose remaining hosts are down does not spin; whatever is left after the last round is step 7's. `social:worker` and `Cron\Queue` are unchanged. Every local post starts one, in a PHP-FPM worker holding a database connection; when the drain took the whole fan-out for up to 90 seconds, a few posts a minute from accounts followed across many servers held enough workers that the web interface and the inbox stopped answering, while the cron would have delivered the same rows in the background
7. `Cron\Queue` (12-minute interval) retries whatever the query says is due, with the backoff above, after returning rows a dead worker left `running` to standby with the attempt counted against their tries
8. Every delivery is an HTTP POST to the queue row's inbox URI. `SignatureService::signRequest()` is given that URL and the body about to be sent and answers with the signed headers; `CurlService::retrieveJson()` sends both

`HttpUrl::resolve()` resolves relative redirects, thread pages, reply IDs and preview images against their source URL. Absolute HTTP(S) identifiers retain their original spelling. Repeated reply IDs consume one slot in the fetch budget. Direct replies address and tag the parent author even without an inline mention. When explicit direct recipients all fail to resolve and the reply has no addressee, creation fails before publication.

Remote outbox sync looks up known post IDs once per batch before spending its fetch budget. Updates and deletes still pass through their handlers. Newly stored posts enqueue pending media. When an embedded post advertises attachments but the remote row has none, the importer retries media metadata from the stored source. The write requires an unchanged source and an empty attachment list. The background document sweep handles missing file copies. Thread traversal reads collection pages on demand, visits each post once and counts remote attempts against the fetch budget. Replaying a recorded boost skips both the recount and the notification. A boost by another account or a new boost after Undo can still notify.

**Federated events.** A locally authored event is serialized as an ActivityStreams
`Event`, with normalized UTC `startTime`/`endTime` and a structured `Place` when
available. Mastodon turns an `Event` into an ordinary status and uses `content`
when present, so the serializer appends an escaped title, UTC schedule and
location to the post body while retaining those structured fields. This keeps
the event details visible on Mastodon without changing the local/client API
representation.

**Held for a video.** Pixelfed checks an attachment's type when the `Create`
arrives and drops a `video/quicktime` there and then; nothing re-sends a post
after its video is converted. So `PostService::createPost()` asks
`VideoDeliveryHold::holdUntil()` first: for a post carrying a local video that
has not been through the transcoder (`transcoded = 0`) and may need it, on a
server where `isEnabled()`, the answer is now + `HOLD_SECONDS` (600), and for
every other post 0 — a post with no video attachment costs no lookup at all.
`ActivityService::request()` with that time writes the rows as usual but with
`last` set to it and `tries = 0` (bound in the same insert, so no drain sees them
due for a moment), and delivers nothing inline and starts no async drain.
`last` in the future is what `limitToQueueDue()` already treats as not due —
the same hold `postponeRequest()` puts on a row whose host has an open breaker —
and `QueueController` skips such rows too. Then `convertSoon()` queues
`Cron\TranscodeBeforeDelivery` with `{post}`, which on the next cron run
converts the post's awaited videos and calls `ActivityService::releaseHeld()`
**whatever happened** — converted, not needed, failed, or the setting switched
off since. `releaseHeld()` reads the post again, builds each held `Create` or
`Update` afresh from it (re-signed: the linked-data signature covers the
document, so the stored body cannot be patched), writes that body and
`last = NULL` onto every row still on standby, and hands each token to the async
drain; the activity then names the converted file and `video/mp4`. While the
rows wait, the author's own `Status` carries `delivery: "held"`
(`Stream::isDeliveryHeld()`, through `VideoDeliveryHold::isHeld()`): looked up
for the reader's own local posts only, and the attachments are checked before
the queue is asked, so a post without a video costs no query; the key is
absent on everybody else's copy and once the post has gone out. If the job
never gets that far the rows fall due at the deadline and `Cron\Queue` or
`social:worker` sends them as they were queued. An **edit** made while a post
waits is held the same way (the same job, found already queued) and rebuilt as
an `Update` at release, so it cannot overtake the `Create` or carry the old
file. A **delete** drops the post's held rows first (`deleteActivity()`); a post
deleted before the release is found gone and its held rows are dropped there.
A **scheduled post** is held when it is published, by then often already
converted by the sweep.

**An edit can add recipients.** `PostService::editPost()` reparses the new text,
adds only newly named actors to the audience, mention tags and inbox paths, and
then persists the changed post. `StreamRequest::update()` writes those paths
back to `social_stream.instances` and, for a local edit, regenerates
`social_stream_dest` in the same transaction. The `Update` is built from the
reloaded post, so a newly mentioned instance is not lost between editing and
queueing. The followers path is added only when the post's visibility reaches
followers; this keeps an edit to a direct message from widening its audience.
The client's `mentions` follow the new text: a name written in is listed, and a
name taken out leaves the list while keeping its tag and its place in the
audience, as Mastodon keeps a silent mention. An `Update` from another server
replaces the stored `mentions` with those of its tags; `update()` writes that
one key into `details` and leaves the rest of the blob as it was.
If queue creation fails after the local transaction commits, the Mastodon API
answers `503` with an explicit message that the post was saved locally; clients
must not ask the author to submit the edit again merely because remote delivery
failed.

**Reading edit history.** `PostDetails` opens `EditHistoryDialog` with the
status's numeric `nid` and actual `edited_at` value. The history route resolves
that NID through `StreamRequest::getStreamByNid()` before reading revisions,
so visibility rules remain the same as for the post. NIDs can exceed both
32-bit integers and `PHP_INT_MAX`; `ExtendedQueryBuilder::limitToNid()` keeps
those decimal values as strings when binding the BIGINT predicate. The dialog
accepts either the Mastodon array response or Nextcloud's `result` wrapper,
reports malformed or failed responses as errors, lets readers retry, and
ignores a slow response when the dialog has switched to another post.

A delivery is retried when the peer's answer says it might accept the activity later — 408, 429 and any 5xx — and the row is dropped only on an answer that says it never will, or once `MAX_TRIES` is reached. A host that has just answered with a transient status is added to the run's failing set, so the rest of the run does not ask it once per queued activity.

**Activities the app emits:** Create, Update, Delete, Follow, Accept, Reject, Like, Announce, Block, Undo. Every `Undo` embeds the activity it takes back rather than naming it by id — PeerTube decides what is undone by `object.type` and ignores a bare id; an `Undo{Announce}` carries a fresh `Announce` with the id, actor, object and audience of the stored one (`BoostService::undoneAnnounce()`), not the stored row's export. An `Update` is `<object id>#updates/<n>`, `n` being the post's `updated` as a Unix time (the time in milliseconds for an object without one), so two edits are two activities and a redelivery of one version keeps its id. Its object is always the ActivityPub document: an edit is read back from the database in the client format, whose `id` is the nid and which carries no `type` or `updated`, and wrapped as it was, the Update named no post any peer held, so Mastodon took every edit in with a 202 and dropped it. `updateActivity()` serialises the object as ActivityPub and hands the caller its post back in the format it came in.

Reject goes out when a follow request is refused (`FollowInterface::rejectFollowRequest()`, also used to answer a `Follow` from a blocked actor) and when an accepted follow is severed by a block. Block and `Undo{Block}` go out from `RelationshipService`, unless the `federate_blocks` app setting is `0`.

The app never emits Add, Remove or Move. It can parse all three — `AP::getItemFromType()` constructs each one for an incoming document — but no service builds one to send: a pin is a local row that remote servers read from the `featured` collection, and nothing here migrates an account away.

### Incoming Flow

1. A remote instance POSTs to `/@{username}/inbox` or the shared `/inbox`
2. `InboxLimiter::assertAllowed()` spends the per-address bucket, before anything is read, and `readBody()` reads at most 1 MiB of body — refusing more with `413`
3. `SignatureService::checkRequest()` checks the `date` header for freshness, that `content-length` matches the body, that `digest` matches the body, and then the HTTP signature. It returns the verified origin host, or throws — a request whose signature does not verify never reaches step 4
4. `FediverseService::authorized()` is called with that origin, then `InboxLimiter::assertOriginAllowed()` spends that origin's own, looser bucket. The per-origin ceiling is spent here rather than at step 2 because before step 3 the origin is only what the sender wrote
5. `ImportService::importFromJson()` parses the body into a typed object. A property that may be one value or a list (`attachment`, `tag`, `to`, `cc`, an actor's `alsoKnownAs`) is read through `ACore::listOf()`, so a single object or string counts as a list of one, and in `to`/`cc` the short spellings of the public collection, `as:Public` and `Public`, are read as its full IRI, and an `inReplyTo` that embeds the post it answers is read as that post's id; a document the models still cannot read — a `TypeError` inside one of them — is an `ActivityPubFormatException`, answered 400
6. An activity whose actor is on this instance (`SignatureService::assertRemoteActor()`, comparing `host[:port]` with the cloud address and the social URL) is refused with a 401 before anything else is read: delivery never posts to this instance, so it can only be a forgery. If the body carries a valid Linked Data Signature the origin is taken from it, and an activity that signature alone vouches for is read from what it covers (see **Linked Data Signatures** under Security), otherwise the HTTP-signature origin is used — and then the key that signed the request has to be the activity's actor's own (`SignatureService::assertSignerSpeaksFor()`). When it is not, the activity is a forward with nothing to vouch for it and is handled by `ActivityPubController::acceptForwarded()` instead of steps 7–8: see **Receiving a forward** below. The origin is kept as `host[:port]` (`Item::getOriginAuthority()`, the port only when it is not the scheme's default), and `ACore::checkOrigin()` holds ids to host and port, so a service on another port of a Fediverse host cannot speak for the instance on its default one; `Item::getOrigin()` answers the bare host, which is what block lists, rate limits and host comparisons read
7. `ImportService::parseIncomingRequest()` looks the handler up with `AP::getInterfaceForItem()` and calls `processIncomingRequest()`. Every exception from the handler is logged and swallowed
8. The controller answers 200 and then drains the inbound stream queue for that request token

**What a refused delivery is answered with.** The status is the only thing a peer reads to decide what to do next, and Mastodon re-queues a 5xx with backoff for about two days — so answering every rejection 500, which a catch-all used to do, turned one refused delivery into a dozen and made blocking an instance *multiply* its traffic. `ActivityPubController::statusForRejection()` maps the failure instead:

| Status | When |
|--------|------|
| 401 | Nothing about the request proves who sent it: no signature, one that does not verify, a replay, a `Date` outside the window, a `Signature` header missing its parts, or an activity whose actor is not the origin that signed for it (except a forwarded `Create`, `Update`, `Delete` or `Announce`, answered 202 — see **Receiving a forward**) |
| 403 | The instance access list refuses this origin — a decision about who may talk to this instance, not a failure |
| 400 | The bytes could not be read as an activity, or the `Date` could not be parsed. Redelivering the same bytes cannot help |
| 404 | Addressed to a local actor that does not exist |
| 429 | A rate limit, either bucket |
| 503 | The signature could not be *checked*: the host holding the signing key was unreachable, or its last fetch failed recently enough to still be in backoff. This is the one rejection that invites a redelivery |
| 500 | A fault of this instance's own, and nothing else |

An activity that is understood but has no handler is still answered 200 (see below), as is one whose signature says the key is gone.

**A delivery that arrives twice.** The replay guard in step 3 only knows the signatures it has seen; a peer's own retry is signed afresh, so it reaches the handlers, which look the row up before writing it and treat a hit as the delivery already taken in. A retry that overlaps the first copy — a Follow spends seconds between its lookup and its write, fetching the follower and delivering the Accept — passes that lookup too, so the follow, action and stream rows are written with the database's own "skip if there" insert (`insertIgnoreConflict`): the second copy finds its row refused, counts and notifies nothing, and for a Follow hears the Accept again.

**Receiving a forward.** The other end of §7.1.2: Mastodon passes a reply on to the followers of the post it answers, signed with its own user's key, and a reply written on a server that makes no Linked Data signatures (GoToSocial, Pleroma, Pixelfed, PeerTube, Lemmy and most others) arrives signed by somebody other than its actor with nothing on it to say the actor wrote it. That used to be a 401, which is final for the forwarder, so the reply never reached this copy of the thread. The body is still not believed, and is never stored: a `Create` or `Update` whose object is on its actor's own host — and not on this one — is answered `202` and the object is queued by its id as a `StreamQueue::TYPE_FETCH` item under a fresh token, drained inline like any other queue item. `StreamQueueService::fetchFromOrigin()` fetches it signed through `CurlService::retrieveObject()`, requires the document to be served as ActivityPub (`CurlService::servedAsActivityPub()`: `application/activity+json`, or `application/ld+json` with the ActivityStreams profile, as Mastodon requires since CVE-2024-25623 — otherwise anybody who can put a JSON file at an address on a host, a public share link for one, speaks for every account there; the same holds for every other fetch that stores a post or an actor: a boost's object or a reply's parent, a pasted link, a pinned-posts collection, an outbox reference and the actor a WebFinger answer names, and for a starter-pack member's consent), to carry the id it was fetched from and to be a post, sets the origin to the URL's host, and hands it to `ImportService::parseIncomingRequest()` as a `Create` of its `attributedTo` — or an `Update` when a stored copy exists and the fetched `updated` differs, and nothing at all when it does not — so the author-on-the-object's-host checks of `NoteInterface` apply to what that server served. An unreachable origin is retried by the queue. A forwarded `Delete` or `Announce` is answered `202` and dropped, the way Mastodon drops what it cannot verify; any other activity signed by somebody else is still a 401. The same fetch takes in a `Create` whose `object` is only an id, which the vocabulary allows and `CreateInterface` used to drop: the id is queued when it is on the host the activity came from and its actor is on.

**Incoming activities that are actually acted on:**

| Activity | Effect |
|----------|--------|
| `Create` (Note) | Post is stored in `social_stream`, notification generated |
| `Update` (Note) | Stored post is updated. It counts as an edit — a revision in `social_stream_rev`, an "edited a post you boosted" notification for local boosters — only when the text, the content warning, the sensitivity, the attachments or the poll's options changed: Mastodon sends `Update{Question}` as votes come in, without `updated`, and one carrying only new tallies just stores them and keeps the edit time the post had |
| `Update` (Person) | Cached remote actor is refreshed |
| `Delete` (Note, Person) | Item is deleted; also handled when only an object id is given |
| `Follow` | Saved and auto-accepted — an `Accept` is queued straight back |
| `Accept` (Follow) | Local follow row marked accepted |
| `Reject` (Follow) | Local follow row deleted |
| `Undo` (Follow, Like, Announce, EmojiReact, Block) | The wrapped relation or action is deleted. An `Undo` naming its object by id alone is resolved against what is stored (`ActivityObjectResolver`): a follow, a post, an action, an emoji reaction (by its id), a block (by the id of the `Block`, kept in `social_actor_relation.activity_id_prim`), a cached actor. A block stored before that column existed has no id to be found by, and is lifted only by an `Undo` that embeds the `Block` |
| `Like` | Stored as an action, notification generated |
| `Announce` | Stored as a boost, notification generated — unless the announced object is one this instance holds and is not public, in which case the activity is dropped. A boost carries the *booster's* audience, so storing it would republish a followers-only post to everyone the booster reaches; the local boost path has always refused to create one |
| `ReplyRequest` | GoToSocial's conditional reply request is checked against the local target post's reply rule. Public and unlisted targets can receive `Accept` with a signed `ReplyAuthorization` URI when permitted; private/followers-only targets receive `Reject`, so the public verification URL never grants a permission the anonymous endpoint cannot retrieve. A refused reply also receives `Reject`. The URI serves only the reply and target identifiers. A reply that later arrives carrying a `replyAuthorization` (or GoToSocial 0.20's `approvedBy`) this instance issued for exactly that reply is kept by `NoteInterface` even where the rule would now refuse its author; any other authorization approves nothing (`InteractionAuthorizationService::issuedHere()`). |
| `LikeRequest` / `AnnounceRequest` | GoToSocial asks before it likes or boosts (`InteractionRequestInterface`). A request whose embedded instrument is the requester's `Like` or `Announce` of a public or unlisted local post, addressed to its author, is accepted at once: the interaction is stored from the instrument through `LikeInterface` / `AnnounceInterface`, and the `Accept` names a `LikeAuthorization` / `AnnounceAuthorization` served at `/@{username}/{token}/like_authorizations/{stamp}` / `announce_authorizations/{stamp}`. Anything else (a URI-only instrument, somebody else's interaction, a post that is not public) is rejected. Authorizations are not stored: the stamp is the interaction's id and an HMAC under the instance secret over the kind, the post and the interaction (`InteractionAuthorizationService`; a reply's keeps the form its first stamps were issued in). |
| `QuoteRequest` | Somebody asks to quote a local post. Answered with an `Accept` carrying the approval, or a `Reject`, according to the post's own policy — see **Quote posts** below |
| `Accept` / `Reject` (QuoteRequest) | The answer to a request of ours: the approval is written onto the quoting post, or the quote is marked rejected |
| `Accept` / `Reject` (our Like/Announce/ReplyRequest) | The answer of a GoToSocial author to an interaction of ours its policy lists under `manualApproval`. Our side asks with `InteractionRequestService` (from `LikeService`, `BoostService` and `PostService`): a `LikeRequest`, `AnnounceRequest` or `ReplyRequest` to the author's inbox alone, the interaction embedded as `instrument`. The like is stored at once and reaches nobody else anyway; the boost is not published and only its id is kept (`StreamAction::BOOST_REQUEST_ID`); the reply is stored with `reply_state` pending and sent to nobody (`ActivityService::storeWithoutDelivery()`). `InteractionApprovalService::answered()`, called first by `AcceptInterface` and `RejectInterface`, takes an answer only from the post's author about an interaction this instance asked about, in either shape GoToSocial sends (the request embedded, or the interaction's id): approved, the boost is published and the reply delivered, each carrying the authorization from `result` as `announceAuthorization` / `replyAuthorization`; refused, the like or boost is taken back here and the reader's state says `rejected`. A GoToSocial older than 0.21 (a policy with `always` / `approvalRequired`) takes no requests: a like is sent as it is, which that version holds as pending, and a boost or reply that would need approval is refused before it is made |
| `Move` | The moving actor's relationships are repointed to the target actor — its followers, the accounts it follows, and the recipient rows of posts addressed to it or its collections — but only after the target actor (refreshed from its server) lists the moving actor in its `alsoKnownAs`; a Move whose target does not acknowledge the actor is refused. What the old account did stays its own, as on Mastodon: its posts, likes, boosts, reactions and documents keep their author, so its server can still edit and delete them, and an actor `Delete` of it removes them. The usual migration has the new account follow and be followed before the Move arrives, so a repointed row can meet one already there: a follow between the two accounts is dropped; for a follower of both, the follow of the new account stays (it is the id that account's server knows) and is accepted if either was; a follow the new account already made stays as it is, pending included, because its server waits for the Accept only the followed account here sends; a post addressed to both keeps one recipient row. All of it, with the moving actor's cached document marked `movedTo` the target (`CacheActorsRequest::markMoved()`), is one transaction, so a Move that fails leaves nothing half done and a retried one finds nothing left to move. `movedTo` is what the old profile here shows the redirect from — written from the Move, as Mastodon does, not fetched: the old server keeps serving the pre-move document for minutes (Mastodon caches the rendering for three). Local followers of the old account are then followed over to the new one, unless they already follow it or asked to. The new account gets as far as it would by asking itself: where a personal block, of the account or of its instance, stands between it and the other end, made by either (`BlockedBy\BlockSeparation`), the follow is dropped, nobody is followed over, and the posts that account wrote keep the recipients they have; a follow of a local account that approves followers by hand becomes a request with its notification, unless that account had already let the new one in — the same for the followers of an account that moves here to such an account. A Move whose target is suspended here, or on an instance this one does not federate with, is acknowledged and changes nothing (`MoveInterface::isRefusedTarget()`), as is one that names the moving account itself |

**OAuth: one authorization per account.** `social_client` is the app registration — the name, the redirect URIs, the client id and secret — and nothing else. Everything about *who authorized it* is a row of `social_client_auth`: the code, the token, the scopes granted and the account they were granted to, unique on (client, account). Before that, the app row held one `auth_user_id` and one `token`, so an app registration belonged to exactly one person at a time and the second person to sign in with Elk or Phanpy — which register one app per instance — signed the first one out, silently. Re-authorizing replaces that account's row and nobody else's; revoking takes one authorization, where it used to take the app row's only token and sign out everybody; and the expiry sweep deletes authorizations rather than the whole `social_client` row, which used to take the app's registration with an idle token and make the client register again. An authorization unused for `token_idle_days` (90 by default; every request and every refresh is a use) is removed, and an access token, however much it is used, stops working `token_max_days` after it was issued (365 by default) or `refreshed_token_hours` after it was issued by a refresh (24 by default; `ClientService::expiresAt()`) — use alone kept a token alive for ever. **Refresh tokens** (`grant_type=refresh_token`, `ClientService::refresh()`) are issued with every account token, stored hashed on the same row and **rotated on every use**: `ClientAuthRequest::rotate()` swaps both tokens in one statement conditioned on the presented refresh token still being current, so of two requests racing with one token only one wins (the other gets `invalid_grant` and nobody is signed out), and records the presented one in `social_client_refresh_spent`. A spent refresh token presented again means two parties hold the authorization, so the whole row goes (RFC 9700 §4.14.2). A refresh may narrow the scopes, never widen them, and moves the Web Push subscription to the new access token (`PushSubscriptionService::rebind()`); a streaming connection on the old one is closed at the daemon's next minute check. An access token past its lifetime is refused but its row kept, so its refresh token still works; a row without a refresh token (from before) is revoked as before. **Why these defaults:** Mastodon issues tokens that never expire and no refresh tokens, so virtually no Mastodon client refreshes, and nothing tells the server in advance which client will. For a non-refreshing client the absolute cap *is* the re-login interval, so it stays at a year, where it was: shorter would sign every person out of every app several times a year with no client able to avoid it. What protects such a token instead is the sliding 90-day idle limit (an abandoned or lost device), the password-change revocation and the Authorized apps page. Short lifetimes apply only once a client has refreshed once (`refresh_count > 0`), which shows it can, and from then on its access tokens live a day. The Authorized apps page reports such an app as not signing out by itself (`ClientService::signsOutAt()`). A token whose Nextcloud user is disabled is refused on every use (`ClientService::getFromToken()`, through `EnabledUserService`) and kept, as Nextcloud keeps a disabled user's app passwords: enabling the user brings the app back. The Bluesky credentials check the same: `SessionService` (sign-in, refresh, every call), `AuthorizationServer` (approval, code exchange, refresh, every call), `ServiceAuthGrant::uploader()` and the session of an account moving here (`InboundMoveService`). `Cron\MastodonPushNotification` sends nothing to a disabled user's devices. Nothing is deleted: the account and its federation identity stay. A code is spent in the same statement that writes the token, so two requests arriving together cannot both exchange it, and it is exchangeable only under the `redirect_uri` it was sent to (RFC 6749 §4.1.3), which `Version1000Date20261003000001` records on the row. Every read joins the app row, so the rest of the app still sees one `SocialClient` carrying both halves. A browser arriving from an OAuth app without a Nextcloud session is sent through Nextcloud's login page and returned to the same authorization URL, preserving the client's validated request before consent is shown.

**Notifications that are not activities.** Six of the nine notification types are an activity somebody sent — a Like, an Announce, a Mention, an Update, a Follow, a follow request — and `Stream::NOTIFICATION_TYPES` maps each to its Mastodon name. The other four are events this instance raises itself, with no ActivityPub verb behind them, so the subtype is this app's own name for the event: `poll` (swept by `PollService::announceClosedPolls()` from the cron, because a poll closes by its end time passing and nothing happens at the moment it does), `status` (the bell on a profile — a `notify` row in `social_actor_relation`, written by `POST /accounts/{id}/follow` with `notify`, and raised for local subscribers only since a remote one is told by their own server), `moderation_warning` (raised beside the Nextcloud notification a strike already sends, because a Mastodon client cannot see that one) and `severed_relationships` (raised by `DomainPurgeService` for the local accounts a block cuts off, counted *before* the purge because afterwards there is nothing left to count). The web app's `NOTIFICATION_TYPES` (`src/services/notifications.js`) lists every type `Stream::NOTIFICATION_TYPES` serves, a vitest test keeps the two lists the same, and each type has a summary and an icon in `TimelineEntry`.

**Who may moderate.** Nextcloud's own settings delegation, and nothing beside
it. `AdminSettings` implements `IDelegatedSettings`, so an administrator can
hand the Aloha Social section to a group under *Administration privileges*; the page
then opens for that group because core gates it on the delegation, the buttons
on it work because every `ModerationController` and admin `AnnouncementController`
method carries `#[AuthorizedAdminSetting(settings: AdminSettings::class)]`, and
the Mastodon admin API agrees because `AdminApiService::isAdministrator()` asks
`IManager::getAllowedAdminSettings('social', $user)`. Before this, moderating
meant administering the whole server — a great deal of power to hand somebody
so they can act on a report — and a second list of moderators kept somewhere of
this app's own would have been one more thing to disagree with the page.
`getAuthorizedAppConfig()` is deliberately empty: a delegate writes the
retention period and the access list through the validating routes above, not
through core's raw app-config endpoint. The check is asked of the *user id*,
never of the token: a scope on an OAuth token says only that some client asked
for it, since registration stores whatever scope string arrives.
Being a moderator is not being an administrator of the server, and nobody
moderates themselves: every write about an account or one of its posts —
`ModerationController`'s decide/lift, forced-sensitive, the takedown of a post
and the approval or refusal of a held one, the Mastodon admin API's `action`, `unsilence`,
`unsuspend`, `unsensitive` and `DELETE`, and the Pixelfed admin app's user
actions and its approval or refusal of a held post — first asks `AdminApiService::assertMayActOn()`, which refuses (403) an
action on the caller's own account, and an action on a Nextcloud administrator's
account unless the caller is one too. A remote account has no Nextcloud user
behind it and is never refused there.

**Setup checks.** The `OCP\SetupCheck\ISetupCheck` classes in `lib/SetupChecks/`, registered in `Application::register()` and shown in **Administration → Overview**: `WebFingerReachable` (the `CheckService::checkWellKnown()` probe, asked about the oldest live local account rather than about the viewer, who may never have opened Aloha Social), `CloudAddressMatches` (the stored `cloud_url` against what the server now reports, with and without `/index.php` counting as the same address, and the origin of `social_url`, which ids are minted from, against `cloud_url`), `CronRanRecently` (`Cron\Queue`'s last run, read off the job list), `OutboundQueueNotStuck` (abandoned rows, and standby rows last tried more than a day ago — past anything the retry schedule would wait on purpose), `ClientApiAtRoot` (whether `/api` and `/oauth` at the domain root reach the app; on Nextcloud AIO it links to the rules for AIO), `ProxyForwardsTheScheme` (whether the proxy in front of those rules tells Nextcloud the scheme), `ReachableByStrictPeers` (https and a public name, which Pixelfed insists on; information when the server's own DNS gives only private addresses, since public DNS may differ), `UploadLimitsAgree` (PHP's upload ceilings against the app's own), `VideoConverter` (a warning when ffmpeg is missing, since iPhone `.mov` and HEVC videos then play neither on other servers nor in Chrome and Firefox; information when it is there and `video_transcode` is off), `MemcacheConfigured` (what is kept in the database, off or recomputed without a memcache, and what each web server keeps on its own with APCu alone) and `InternationalDomainsResolve` (information on the Nextcloud 34 and 35 releases whose DNS pinning cannot resolve a punycode name). `SetupChecks\Checks` lists them all, for the registration and for `occ social:check:install`, so the console and the settings page cannot drift apart. The command leaves out the two about PHP's settings (`Checks::WEB`), which the command line has its own set of, and with `--offline` the ones that go out on the network (`Checks::NETWORK`). Each links to [Admin.md](Admin.md), through `SetupChecks\Docs` so a moved guide is one edit.

**The Server and About cards.** `ServerSettingsService` is the one place that reads and validates the instance-wide settings the page can reach: `saveAbout()` the description, contact email and local contact account (`POST /admin/about`, the About this server card), `save()` the media limits, inbox throttling, federation policy, and video processing (`POST /admin/server`, the Server card); each writes only its own keys (`ABOUT_KEYS`, `KEYS`), so saving one card never resets the other. The About this server card (`AboutSection.vue`, in the Server group) also embeds `RulesSection` and shows Theming's name and legal links with a link to Theming, from the `about` initial state. An account entered as the contact is resolved against the local Aloha Social actors table and stored by its Nextcloud user id; a remote account or a local team actor without a Nextcloud user is refused. `InstanceService` resolves the saved owner to its cached account on every `/api/v1/instance` and `/api/v2/instance` read, so clients see current account details, and a deleted account is omitted rather than breaking instance discovery. `ServerSettingsController` is deliberately *not* delegated: it carries no `AuthorizedAdminSetting`, so a group holding the Aloha Social section is refused, and `AdminSettings` does not render the Server card for one; the About card shows a delegate the rules, which moderators keep, and the rest read-only.

**The Advanced settings and Starter packs cards.** `AdvancedSettings` holds one table of the settings few servers change, each with its type and range; `current()` and `save()` are driven by it, and `AdvancedSection.vue` names and groups the keys it is sent (a test checks that it names every one). `save()` takes only the keys that change, refuses all of them when one is out of range, and deletes a key put back to its default, so a later default applies. `StarterPackSettings` does the same for `starter_packs` and `starter_pack_sources`. Both are reached through `AdvancedSettingsController`, which is not delegated either. A new app config setting belongs in one of these services, so that nobody needs `occ` to change it.

**The Tools card.** `AdminTools` holds one table of tools, each a command class of this app with the options the page may set, so the page and `occ` run the same code. `start()` checks the values, builds an `ArrayInput` (no shell, and no option that is not in the table) and runs the command with a buffer for its output. A tool marked `background` is added to the job list instead: `Cron\RunAdminTool` runs it, and the state and output of the last run are kept in the lazy app value `admin_tool_<id>`. A secret is handed over in the environment variable the command reads and is never stored, so a tool that takes one cannot run in the background. `ToolsSection.vue` names the tools and their fields (a test checks that it names every one, and another that each command has the options the table names). A new maintenance command belongs in the table.

**When public posts have no remote recipient.** A Public address is a visibility declaration, not a server-wide broadcast request. Outbound delivery resolves the author's followers, explicit mentions, and accepted relays; if none resolve to a remote inbox, the queue correctly creates no delivery rows. `ActivityService::request()` now records a notice with the actor, object, activity, and requested path types for that zero-inbox outcome. The author's Delivery status panel explains which audiences receive public posts and why a public status is not sent to every known peer. Deletes retain the post's original saved recipient paths and add the follower and booster/replier destinations, so a retraction follows the same paths that carried the original status. The first resolved remote path on a Delete is promoted for an inline attempt before the remaining fan-out is handed to the detached queue worker; this preserves asynchronous delivery for large audiences while avoiding dependence on self-queue dispatch for every remote copy.

**The audit trail.** `AuditService` dispatches `OCP\Log\Audit\CriticalActionPerformedEvent` for the decisions that are worth keeping longer than `social.log` keeps them: suspend, silence, lift, takedown, and an instance going on or off the access list. Each event carries an operation id from `OCA\Social\AuditLog\Operation` on Nextcloud 36 and later. It is called from `ModerationService` and from `FediverseService::addAddress()`/`removeAddress()` rather than from the controllers, so the settings page, the Mastodon admin API and `occ social:fediverse` all record the same thing. A lift and a takedown also write a `social_strikes` row now (`Strike::LIFT`, `Strike::TAKEDOWN`) naming the acting moderator; both used to be an info line and nothing else. `Strike::COUNTED` is what the browser's strike column counts, and a lift is not in it.

**Moderation.** `social_moderation` holds what the *instance* has decided about an account, as against `social_actor_relation`, which holds what one of its users has. Two levels: `silence` keeps the account reachable for its followers and drops it from the public and global timelines (`StreamRequest::filterSilencedActors()`, a small NOT IN rather than a join, because a moderator acts rarely); `suspend` deletes the account's streams and cached actor, makes `ImportService::parseIncomingRequest()` refuse everything it sends afterwards, and — for a local account — stops it acting at all: posting, editing, boosting, liking and following each ask `ModerationService::assertNotSuspended()` first, so the refusal holds for every entry point rather than for whichever controller was remembered — without that last part a suspension would undo itself the next time the account posted. The client API refuses a suspended local account outright as well: both controller bases (`ClientApiController::initViewer()`, `MastodonApiController::initViewer()`) ask `ClientService::isSuspendedAccount()` of the account they have just read, for a token and for a session alike — one query a request, the decision itself — and answer 403 `Your login is currently disabled`, as Mastodon does, and the session routes of `MigrationController` ask `ClientService::isSuspendedUser()` the same, as do the `LocalController` routes that change the account or act as it (banner, profile fields, follow and unfollow, deleting a post or the account itself), which answer 403 with the code `account-suspended`; only the data export (`/api/v1/migration/export`, `/api/v1/migration/export/{kind}`) stays open, so the person can still take their data with them. Lifting removes the record and the account works again on its next request; it cannot undo a deletion, and the admin panel says so before suspending.

**Admin metrics.** `MetricsService` answers Mastodon's three metric shapes — a measure (one number a day over a window), a dimension (the ranked list behind one number) and retention (how much of each month's new accounts is still posting later) — plus the three admin trend routes, which answer exactly what the public ones answer because a trend here is what the counts say and there is no review queue to report on. A key this instance cannot answer is **refused with a 422 naming the ones it can**, never answered with zeroes: most of Mastodon's keys describe a sign-up, an invite system, an email address or a media store this app does not own, and `0` reads as "none", which is a different claim and the one an admin acts on. The window is snapped to whole days and capped at 370, because these are full scans of a date range rather than index probes. The SQL lives in the service in `protected` methods, as `AdminApiService`'s does and for the same reason: what decides which question gets asked is then testable without a database. `active_users` counts accounts that **posted**, not accounts that logged in — this app has no session of its own to count.

**Blocks that are about an address.** Mastodon keeps three lists for this — IP blocks, email-domain blocks, canonical email blocks — and all three exist to police a sign-up. This app has none of its own for internal users, whose account is a Nextcloud account the server decided to give them, and an optional one for [external users](#external-users). So two of the three are given the only meanings they can honestly have, and the third is not implemented rather than stored and never consulted. An **IP block** at `no_access` is enforced in `AccessBlockMiddleware`, which every request this app serves passes through — "no access" is a statement about the whole app, and a block that held on the inbox but not on the API, or on last month's routes but not on the ones added since, is not what an admin switched on; it answers **403**, so a peer stops redelivering. Because that covers the admin API that lifts a block too, `AccessBlockService::blockIp()` refuses a range wider than a /16 (IPv4, `WIDEST_V4`) or a /32 (IPv6, `WIDEST_V6`) and one holding the caller's own address as the middleware sees it (`IRequest::getRemoteAddress()`, which is the proxy's behind an untrusted reverse proxy); the middleware lets a Nextcloud administrator through to `AdminApiControllerBase` and to every administrator-only route (no `NoAdminRequired`, no `PublicPage`); and `occ social:ip-blocks:list|remove` (`Command\IpBlocksList`, `Command\IpBlocksRemove`) lists and lifts blocks without any request at all. The two sign-up severities are refused at the API rather than stored. An **email-domain block** is checked in `AccountService::createActor()`: whether a Nextcloud account gets a fediverse identity at all, which is the same question Mastodon asks one step earlier. For a self-registered external user it is asked at the registration form too (`ExternalUserService::assertEmailAvailable()`), which is exactly Mastodon's question. An IP block at `no_access` covers the registration routes like every other route of this app. A **canonical email block** is a hash of the address of a deleted Mastodon account, kept so the same person cannot sign up again; nothing here holds an account's address after deletion, because the address is not this app's to hold. Ranges are matched on packed bytes (`inet_pton`) rather than on text, which is the only way `::1` and `0:0:0:0:0:0:0:1` are the same address and the only way a prefix that falls inside a byte means anything. The middleware reads the IP blocks on every request, inbox deliveries and `/media/{uuid}` included, so `AccessBlockService` keeps their ranges and expiries in Nextcloud's distributed cache (`social.access_blocks`) rather than querying `social_access_block` each time; an empty list is cached like any other. The list is stored under a version key that every `blockIp()` and `unblockIp()` replaces after its write, and a reader settles the version before it reads the table, so a list read just before a write is stored under a version nobody asks for again. **When a change takes effect:** on every server sharing the distributed cache (Redis, Memcached), from the next request; where each server has only a cache of its own (APCu alone, also what `occ` runs with), at once on the server that made it and within `IP_CACHE_TTL` (60 s) on the others, which is how long a cached list is kept. Expiry needs no write — the cached copy carries the end date and `isLiveAt()` is applied on read — and `occ social:reset`, which empties the table without going through the service, is covered by the same TTL. Without any memory cache every request reads the table, as before.

**The timeline switcher.** `TimelineSwitcher.vue` sits above the posts on the three timelines that are the same place seen from three distances — the home timeline (`My Feed`), `timeline` (Local) and `federated` (Global) — and on no others: everywhere else it would be a switch between three places the reader is not. It sits in a sticky band (`.feed-scopes`) at the top of the column, translucent with a backdrop blur over the posts passing under it, opaque for `prefers-reduced-transparency` and in a forced palette. Beside it a (?) (`FeedHelp.vue`) says in one sentence what the chosen feed shows; on For you it also says when the feed is still learning (`thin` from `/api/v1/social/interests`, or a page the server reports as `UNDERFILLED`) and links to its settings. The only card above the posts is the one-time learning notice (`InterestsNotice`), on the first feed of a session until it is answered. It routes rather than fetching, so `Timeline.vue` and the store go on being the single answer to "which timeline is this". The values are the route's own words rather than the labels, because `timeline` is what the store calls the local one and `federated` the global one, and a second vocabulary in a component that only routes would be one more place for the two to disagree; `home` is the route with no `type` at all, so it is pushed as the bare route rather than as `type: 'home'`, which names a timeline nothing serves. Local and Global have **left the sidebar**: they are scopes of the page the switcher sets rather than places of their own, and two entries that lead to the same list while saying it is somewhere else are two too many. The Home entry stays lit while either is being read — `isActive()` honours a `covers` list on a menu entry, which is the set of `type` params that entry owns — so the sidebar never shows nothing chosen.

It is built from plain buttons rather than from `NcCheckboxRadioSwitch`, for the one thing that component cannot do: a single indicator that *travels* between the three. Three controls that light up tell you where you landed; one pill that slides tells you where you came from, which is what makes a switch feel like a switch. The cost is that the accessibility is hand-written rather than inherited, so it is written in full — a `radiogroup` of `radio` buttons, `aria-checked`, arrow keys in both axes that wrap at the ends, a roving tabindex so the control is one tab stop rather than three, and the focus following the selection the way it does in a radio group. The pill itself is `aria-hidden`: what it shows is already on the options. The track is 42px — 30 for an option, 3 of padding either side — which is a little under a Nextcloud button, because the control labels a timeline rather than competing with it. An option is as wide as its own words and does not shrink (`flex: 0 0 auto`); the track sits in a scroll container, so seven translated labels stay readable in a reading column and the edges fade where more options are off screen. The pill is measured off the option it sits under, and the chosen option is scrolled into view as it changes. How much of each option is drawn follows from the control's own width, not the window's (`updateFit()`): icon and label, the label alone, then icons with the label of the chosen option (`named`: the others give up padding for it and a long label is cut short, so the row still fits at 320px), and icons alone only where not even that has room. Options with a `short` word show those words instead. The states are written as `.switcher .switcher__option` rather than as one class because the server styles bare `button` elements and its `button:not(.button-vue, [class^="vs__"]):hover` is the more specific selector — left alone, Nextcloud's hover colour paints over the pill on the option you just chose. The movement — the slide, the overshoot, the kick the chosen icon gives, the turn the globe makes — is all inside `@media (prefers-reduced-motion: reduce)`, which switches every bit of it off.

**What a switch looks like.** Changing scope changes the posts and nothing else. The scopes are one page to `pageOrder.js` (`isSamePage()`), so the view transition that animates a move between sidebar entries is not run for them: sliding the whole column moved the switcher out from under the pointer that had just used it. When the reader points at another scope on the switcher — the pointer entering it, focus, or a touch (`TimelineSwitcher`'s `intent` event) — `Timeline.vue` has the store fetch that scope's first page (`prefetchTimeline()`), and only then: most readers never switch, and the federated scope is the slowest and largest page there is, so fetching every scope on a timer after the first paint cost every visit three requests for pages almost nobody looked at. Those pages join the remembered lists — five of them, which covers the four scopes and wherever the reader came from — and a switch puts one on screen in the same render, without a request. A page fetched ahead is put back for three minutes; older, the switch asks the server as before, holding the list being left on screen dimmed while it does. Entries that replace a list already on screen appear in place rather than rising in, and the Shorts bar and the memories are kept alive (`<KeepAlive>`) while the reader is on another scope, so coming back to My Feed does not draw them from nothing and push the posts down when each one's request answers; the Shorts bar is read again on the way back only when it is more than a minute old.

It chooses between whatever it is given rather than between three timelines it knows about: each option carries a `value`, a label, an icon and the route it stands for, and the component routes and animates. That is why a **profile** carries the same control — Posts, Photos and Videos are the same shape of choice, one account seen three ways rather than three places — and why the words in those routes are the route's own (`timeline`, `federated`, `image`, `video`) rather than the labels beside them.

**New post.** The one thing in the sidebar that is not a place to go, so it is not a row among rows: an `NcButton` in the primary colour across the width of the sidebar, above the places. It carries the app's resting elevation, lifts on hover, presses in, gives its `+` a disc that kicks the way the switcher's icons do, and lets one band of light cross it on the way in — all of it inside `prefers-reduced-motion: reduce`, which switches every bit of it off. It was an `NcAppNavigationItem` with no `to`, which renders `href="#"` and needed a `.prevent` to stop the bare fragment becoming a history entry; a button has nowhere to go by construction. `NcButton` rather than a bare `<button>` because the server's own rules for bare buttons all exclude `.button-vue`: a hand-rolled one has to win an argument with them in every state, and loses the pressed one — Nextcloud's `button:not(.button-vue, [class^="vs__"]):not(:disabled, .primary):not(.app-navigation-entry-button):active` sets the background back to the page colour, and outspecifies anything a single class can say. Its class is `navigation__compose` rather than `new-post`, which the composer card already is.

**Discover.** One compass `NcAppNavigationItem` links to Discover and has a
separate collapse chevron when there are saved or trending entries. Its children
are the hashtags the reader follows, their lists, saved Bluesky feeds and lists,
and what the instance is trending. It replaced two captions that each grew without limit —
somebody who follows forty tags pushed their own feed off a laptop screen —
and, since 0.26.70, the trending section that used to sit above it as a caption
of its own. The three are not equal and the order says so: a followed tag and a
list were *chosen*, a trending tag is merely popular, so trending fills what is
left after the chosen ones have their places (`chooseEntries()` in
`src/utils/explore.js`) and never takes a place from them. A trending tag the
reader already follows is dropped rather than drawn twice under the same name.
How many children fit is measured from the rail rather than assumed:
`measureRail()` reads the space between where the children start and where the
rail ends, takes the row pitch from two consecutive rows (`offsetHeight` misses
the margins), and re-measures on a `ResizeObserver` — so it copes with browser
zoom, a denser theme and an error entry appearing. `entriesThatFit()` is the
answer for the first paint and for jsdom, before there is anything to measure.
The open/closed state is a `localStorage` key. Clicking the main compass link
navigates to Discover without toggling its children; the chevron changes only
the saved expansion state. Without children the link and Manage lists action
are still available. When the child list is hidden or has no rows, capacity is
measured from the Discover header (including margins and the child-row gap)
so a collapsed or previously empty list can recover after a resize.

Bluesky suggestions on Discover are marked as native Bluesky accounts before
rendering the shared `PersonCard`, so a domain-shaped Bluesky handle is not
mistaken for a local Nextcloud user. Unknown remote avatars render initials
without requesting third-party images; the linked account still opens its
profile here. The cards have separate surfaces, spacing and up to two visible
lines of bio, while the follow action wraps if the available width is narrow.
Discover requests eight suggestions at a time and appends them using the
opaque AppView cursor, stopping when it is absent or repeated. Each page keeps
the previous rows and deduplicates by DID and handle. The server bounds page
size and distinguishes an unavailable AppView from an empty page; an error
keeps its cursor so the reader can retry. A larger response from an older server
is revealed eight at a time locally, without refetching.

**The account at the bottom.** The way out of every app in Nextcloud is the thing at the foot of the sidebar with your face on it, so the Aloha Social sidebar ends the same way: the **More** menu hangs off the reader's own account — their portrait, and the name they publish under — rather than off the word "More" next to a cog. `NcAppNavigationSettings` renders that cog from a hard-coded path and offers no slot to replace it, so the picture is handed to the stylesheet as `--social-face` and set as the icon box's background with the glyph hidden inside it. The picture comes from the server's own avatar endpoint rather than from the account's `avatar` field, because that endpoint answers for every account — generated initials when nobody has uploaded anything — so the button is never a blank circle, and it is the same face the rest of Nextcloud shows.

The account used to be a row of its own above the footer. It is not one any more, because it would be the same face twice. **My profile** opens Nextcloud's native `/u/{uid}` page, where the Aloha Social posts section uses Nextcloud's profile layout. **Aloha Social profile** sits immediately below it when the reader has an Aloha Social actor; it opens the app's own `@{acct}` profile, whose edit dialog manages the ActivityPub display name, bio, metadata links and banner. Keeping both links makes the native profile experience and the Aloha Social-specific editing controls independently reachable.

The account used to be a row of its own above the footer. It is not one any more, because it would be the same face twice. **My profile** opens Nextcloud's native `/u/{uid}` page, where the Aloha Social posts section uses Nextcloud's profile layout. **Aloha Social profile** sits immediately below it when the reader has an Aloha Social actor; it opens the app's own `@{acct}` profile, whose edit dialog manages the ActivityPub display name, bio, metadata links and banner. Keeping both links makes the native profile experience and the Aloha Social-specific editing controls independently reachable.

**Migration.** A page of the app's own, in the menu behind the account, for taking your data out and putting it back. Nextcloud can already export a whole account with `SocialMigrator` in it, but only if the admin installed the user migration app and only from `occ` or that app's page; taking a copy of what you wrote should not depend on either. `MigrationArchiveService` therefore drives **the same migrator** into a zip a person can download, and reads one back — so what travels, and what deliberately does not (the private key, above all: see the class comment on `SocialMigrator`), is decided in one place for both. `ZipExportDestination` and `ZipImportSource` are the two adapters that make a zip look like the framework's `IExportDestination` and `IImportSource`; they implement what the migrator actually calls and refuse the rest — `copyFolder()` throws rather than quietly producing an archive that claims to hold files it does not. `ZipStreamDestination` is a third, for "Download your Bluesky account": a zip written while it is sent (`ZipStreamWriter`, through `StreamedWriterResponse`), so the download starts at once and is never whole on disk or in memory. A file added as a stream is copied to a temporary file and handed to `ZipArchive::addFile()` rather than read into a string: what arrives that way is as often a video as an outbox, and `stream_get_contents()` of a two-gigabyte upload is two gigabytes of memory. `ZipArchive` reads those copies only at `close()`, so `MigrationArchiveService::export()` removes them (`ZipExportDestination::removeTemporaryFiles()`) right after closing the zip, and the migrator removes the temporary files it writes `outbox.json` and `direct_messages.json` through once they are handed over: one cron run writes the backups of many accounts, and `ITempManager` cleans up only when the process ends. The finished archive is sent the same way: `GET /api/v1/migration/export` answers a `StreamedPiecesResponse` that reads the temporary zip a megabyte at a time and removes it once it is sent, with its `Content-Length`, so the download never holds the archive in memory. Reading back is bounded the same way: a file the migrator reads whole (the profile, the lists, `outbox.json`) is refused past `ZipImportSource::MAX_FILE_BYTES` (128 MB) before it is read, and a media file is copied out no further than the largest file this instance stores (`CacheDocumentService::largestFileBytes()`, the video ceiling), so a crafted entry cannot fill memory or the temporary directory. The file names are the migrator's, so an archive from this page and one from `occ user:export` are interchangeable; the extra `social/export.json` names the app version, the account and the migrator version, and an archive that holds the data but no manifest is read as version 1, which is what the server's own exporter wrote.

The import is **additive**: the profile, follows, blocks, mutes, bookmarks and favourites are restored alongside what is already there, and the posts in `outbox.json` are reported rather than re-published, so importing cannot flood the timelines of people who follow you. An archive with no `social/actor.json` is refused by name, because the likeliest mistake is picking the wrong zip.

**Scheduled backups into the person's Files.** `BackupService` writes the archive `MigrationArchiveService::export()` makes into `Aloha Social Backup` in the person's own Files, daily or weekly as they chose, and removes the oldest beyond four — counting and removing only files named as it names them (`social-<uid>-<date>-<time>.zip`), so nothing else in the folder is touched. The setting and the bookkeeping are user values: `backup_enabled` is `1` while backups are on, because Nextcloud can find the users holding a value but not the users holding a key; `backup_frequency`; `backup_last_at` and `backup_attempt_at`; `backup_last_error`, the reason the last one failed in the person's language (`BackupFailedException` carries it: no space, the folder not writable or not a folder, the folder not the person's own, Files not available, the export failing), cleared by the next that works; and `backup_running_since`, which stops counting after two hours so a process that died does not block the next backup. `Cron\Backups` queues one `Cron\RunBackup` per account that is due — at once after turning backups on, one interval after the last that worked, six hours after one that failed — and `POST /api/v1/social/backup/run` queues one at once; the archives are therefore written one job at a time, not all inside the scheduling job. The folder is checked before the export is made and the free space before it is copied, so a backup that cannot land costs no export. A node already at that name is written into only when it is a folder the person owns on their own home storage (not an incoming share, not `isShared()`, its owner the person, its storage an `IHomeStorage`): a folder of that name shared with them, a group folder or an external storage would put the whole account, direct messages and followers-only posts included, where others can read it, so the backup fails with that reason instead. The Migration page and the mobile apps read and change it through `/api/v1/social/backup` (see `docs/API.md`).

**The Export button of a large account.** Writing the archive of an account with thousands of posts or many videos outlives a web request, so the button asks `POST /api/v1/migration/archive` first. An archive the migrator estimates at `MigrationArchiveService::SMALL_AT_MOST` (50 MB, by a typical size for each picture and video and 1 KiB a post) or less is downloaded as before; a larger one is a backup the person asked for (`BackupService::startArchive()`): the same job, folder, checks and limit of four, plus `backup_asked`, set while they wait and consumed at the end of the run, when they get a notification (`archive_ready` with the file, `archive_failed` with the reason). `backup_last_file` is the file id the page offers for download. `GET /api/v1/migration/export` stays as it is for clients and as the way around a failure, such as a full quota.

**Every import runs in the background.** `ImportQueueService::queue()` copies the upload into appdata, writes a `social_import` row and adds a `Cron\RunImport` for it; the request answers 202 with the row, and the page polls `GET /api/v1/migration/imports` while anything is `queued` or `running`. The job hands the kept file to the very same `MigrationService` and `PostImportService` calls the request used to make, and an archive from the export button (kind `archive`, `POST /api/v1/migration/import`) to `MigrationArchiveService::import()`, which the request checks first (`assertArchive()`: a zip with `social/actor.json`) so the wrong file is refused at once; all with a progress callback that writes `done`/`total` to the row every ten items or two seconds, so what an import does and what it federates is decided where it always was. For an archive the callback reaches the follows, its long part, through `SocialMigrator::reportProgressTo()`, and the migrator's log (its first `ImportQueueService::REPORT_LOG_LINES`) is kept as the row's `report.log`. The posts importer runs uncapped there (`$limit = 0`): the 2000-a-run cap kept a request within its time limit, and a job has none. One import of a kind at a time per account, so a second press of the same button is a 409 rather than the same file twice; a failure is a status and a code on the row (`ImportQueueService::failureOf()`: a refusal's own code and English sentence, otherwise `import-failed` with the exception in the log and not on the row, where the page would show it), never an exception out of a cron job; and the kept upload is deleted once read, whatever happened, or with its row when it is dismissed or the account is deleted (`ImportQueueService::forgetUploads()`, a step of `ActorCascadeService`, as only the row knows the file's name). A run whose process dies (memory limit, time limit, a restart) never reaches that bookkeeping, and its job is gone from the job list, as Nextcloud takes a `QueuedJob` off before running it. `Cron\ResumeImports` (every five minutes, `ImportQueueService::resumeInterrupted()`) puts a `running` row that has not written its progress for `STALE_SECONDS` (a quarter of an hour; `STALE_SECONDS_WHOLE`, an hour, for the kinds that work in long steps) back in the queue, and gives a queued row without a job a new one. After `MAX_RESTARTS` such restarts without getting any further the import is failed with `import-failed`. Listing, queueing or dismissing imports looks after the account's own dead runs too. Each list import (blocks, mutes, lists, bookmarks, blocked domains) works through at most `MigrationService::MAX_IMPORT_ENTRIES` entries, 5000, and a follows import through `MoveInService::MAX_FOLLOWS`, 20,000; the rest is counted as skipped, whether it came from the Migration page, the account-archive restore or `occ`, because every entry can be a lookup, a fetch and a delivery to a server the file names; their uploads are refused over 10 MB. The posts importer checks a JSON list's size before reading it (`PostImportService::readJson()`) against what the memory limit leaves room to decode (a tenth of what is free, at most 256 MB), and refuses a larger one with `file-too-large` and its name.

**A long import waits and goes on.** Following accounts (`follows`, `bluesky_follows`, `move_in`, and the follows of an `archive`) is held to `import_follow_limit` an hour, and mastodon.social answers 300 pages in fifteen minutes, so a large account cannot be brought over in one go. The progress callback the importers are handed is an `ImportRun`, which also keeps where the run is: small things in the row's `state`, long lists as files beside the uploads (`run-<id>-<name>.json`, named in the state so they are deleted with the run). To stop, an importer throws an `ImportPausedException` with when to go on and why; `ImportQueueService::run()` puts the row back to `queued` with its `resume_at` and schedules the job for then (`IJobList::scheduleAfter()`). The reasons are the end of a slice (`SLICE_SECONDS`, ten minutes, so other jobs get their turn), `follow-limit`, `server-busy` and `unreachable`; the last three are the `waiting` the API answers. `ImportedFollows` follows a list this way for all of them: at the limit it waits, a server that answers 429 is waited for, and whoever could not be reached is tried once more after ten minutes. `TemporaryFailure` decides what is worth repeating; Mastodon's 429 names no `Retry-After`, so it is taken for its fifteen-minute window. `MoveInService::run()` reads the `following` collection into files, follows from them, reads the `outbox` into files without the boosts, and writes the posts from the last file to the first, oldest first, so a reply finds the post it answers (`PostImportService` also looks up parents an earlier batch wrote). While the follows wait, the posts go ahead, so `done` of `total` says little about either: `ImportJob` works out from the state how far each half has got (`parts`), and `ImportProgress.vue` draws a bar for each, filled lightly as the list is read and fully as it is worked through. Pictures are fetched before their post is written, so a media server that is only busy pauses the run instead of leaving the post without them. The report says whether each collection was read to its end, and if not, why. `ImportedFollows` also counts whom it could not follow by reason and server (`reasons`); `MoveLastStep.vue` warns before the last step and folds it away when that report names servers this one blocks, since followers there could not come along. It goes by the report, not by the block list of the moment: a later block is not noticed, and an unblock only once the follows are imported again. An import without an `ImportRun` (`occ`) cannot wait, and reports what it could not do.

**The last step is checked first.** `MoveReadinessService` answers `GET /api/v1/migration/move-in/readiness`: whether the delivery job runs, other servers find the account over https, the alias is set and the import has ended, whether the old account points here already, and where Mastodon's own form is (`MoveFinishService::moveUrl()`). A `Move` cannot be taken back, and every follower's server acts on it within minutes.

**Moving here from the old handle.** `MoveInService` is the first thing on the page for somebody arriving from another server, and it starts from the one thing they are sure to know: the handle. `inspect()` resolves it (`MigrationService::resolveActor()`, WebFinger or actor id), fetches the old account's `following` collection and `outbox`, and says what each holds and whether it can be read — a server that hides a collection answers a count and no `first` page, which is Mastodon's "hide your social graph" and Pixelfed always, and the page then points at the file import instead of letting a run come back empty. `prepare()` sets the `alsoKnownAs` alias synchronously, because it federates nothing and is what the old server will demand before it accepts a `Move`, and hands the queued run its options. The run (`ImportQueueService` → `MoveInService::run()`) walks both collections page by page (`first`, then `next`, capped at 5000 entries and 500 pages each, keeping what was read when a page stops answering), follows each account through `FollowService::followActor()` exactly as the CSV import does, and hands the outbox items to `PostImportService::importItems()` — the archive importer's own parsing and writes over a collection already in hand, so a boost or a direct message is skipped, a post brought over from an archive earlier is `already`, and nothing is federated. What the wizard cannot do is move the followers: that is the old server's `Move`, and the page names the menu it is in once the run is done.

**Moving away is the person's own, with what stands in front of it.** `POST /api/v1/migration/move` is what `occ social:account:move` does — `MigrationService::move()`, the `Move` to every follower's inbox and `movedTo` on the actor — behind Nextcloud's `#[PasswordConfirmationRequired]`, the own handle typed back, and the target's `alsoKnownAs` checked against a fresh fetch. Thirty days between moves (`COOLDOWN_SECONDS`, Mastodon's), recorded as the `moved_at` user value when a move goes out; the command skips the cooldown, since an administrator can judge why, and the button cannot. **A moved account behaves moved**: `ModerationService::assertNotMoved()` refuses a post, an edit and a follow from a local actor with `movedTo` set (`AccountMovedException`, a **403** — the request was fine, the account may not), the sidebar takes the compose button away and says where the account went, and the profile shows the redirect every other server shows, for a local and a remote moved account alike (the account entity's `moved`). `DELETE /api/v1/migration/move` clears `movedTo` and nothing else: the followers do not come back, because their servers acted on the Move, and the cooldown stays, because the move happened.

**Between two Aloha Social servers the last step is done from the new side.** A `Move` is sent by the old server and Mastodon has no API for it, so a person moving from Mastodon always ends in Mastodon's own form. Another instance of this app is an OAuth server like any Mastodon, so `MoveFinishService` has the new instance register itself there as an application (`POST /api/v1/apps`) asking for **one scope, `write:migration`**, sends the person to the old instance's consent page (where they log in to their *old* Nextcloud), and with the code they come back with (`GET /migration/move-in/callback`, checked against a random `state` kept on the user for fifteen minutes) exchanges a token at `/oauth/token` and calls the old instance's `POST /api/v1/migration/move/authorized` naming this account. That route (`MigrationApiController`, a `ClientApiController`) performs `MigrationService::move()` exactly as the button does — cooldown, the target's `alsoKnownAs` checked — but accepts the scope **spelled out only**: the base class takes the broad `write` for any `write:*`, and `write` is what every phone app holds, so a token that can post must not be a token that can move the account away; a session without a token is refused too, because the button, with its password step, is for sessions. **Nobody else can hold the scope.** `POST /api/v1/apps` stores unknown scopes as sent, for Mastodon clients, except `write:migration`: `ClientService::migrationScopeProblem()` refuses it beside any other scope and for anything but exactly one redirect URI that is a move-in callback (`ClientService::isMoveInCallback()`, a path ending in `/apps/social/migration/move-in/callback`), at registration and again in `confirmData()` for a registration stored before the rule. It is granted only through the authorization code flow (`confirmData()` refuses it without a `redirect_uri`, and `/oauth/device_authorization` answers `invalid_scope`), and only through `POST /oauth/authorize/confirmed`, which is `authorizing()` behind `#[PasswordConfirmationRequired]`; `OAuth2Authorize.vue` names the scope with a warning, asks for the password and posts there. `MigrationApiController` then moves the account only to an actor whose id is on the host of the callback the token was sent to (`MigrationService::move()`'s `$targetHost`, **422** `move-target-host`), so a consent given to one server cannot move the account to another. The old server is recognised by its NodeInfo `software.name` (`Application::SOFTWARE_NAME`), asked at the old account's host and port (`ConfigService::authorityOf()`: a server on a port of its own answers there), which `MoveInService::inspect()` reports as `finishable` and `prepare()` keeps with the run, so the finished row can offer the button. The outcome is kept on the user (`move_finish`) for the page the person lands back on, a failure as a code with a refusal's English sentence (`move-failed` alone when the cause is only in the log). The HTTP calls go through `CurlService`, so the federation and local-address guards apply to the old server's address as to any other.

The third part of the page is about arriving from somewhere else, and it is deliberately honest about what that means: what travels between servers is the **list of people you follow**, because a follow is a relationship two servers agree on rather than a row in a file. `POST /api/v1/migration/follows` re-follows each handle in a `following_accounts.csv` — the file Mastodon, Pixelfed, GoToSocial and Akkoma all export, and the one in this app's own archive — through the ordinary follow path. The networks that do not federate are named as such rather than promised. Moving a whole account is not a button: a `Move` federates to every server that knows you and cannot be undone, so the page points at `occ social:account:alias` and `occ social:account:move`.

**Switch wizard.** The same queued posts and follows routes return an import row with HTTP 202. The wizard binds to the returned job ID and kind, uses the shared import progress and outcome helpers, and polls the current account's import list until the matching row is done or failed; another job or a temporary status error cannot become its result. Large archives can be selected from Nextcloud Files through the existing session-only path, without a second browser upload. Instagram contact discovery opens that same zip read-only and decodes only its following JSON list(s), bounded by the list-size and memory limits. It does not read media or automatically select the suggested Threads handles. The post reader recognizes numbered posts and reels in the legacy content and newer media directories, even beneath a repackaged archive folder. Corrupt recognized post shards fail the import with the shard name before writing a partial archive.


The fourth part brings the **posts**, which is the thing a `Move` has never carried, and `PostImportService` is where the rules of that live: each post is written as a *new local post* of the importing account (`StreamRequest::save()`, never the delivery path — not one request is queued, because re-publishing somebody's five years of posts would put five years of posts into every follower's timeline in one afternoon), dated when it was written, with its pictures through the ordinary upload path so an imported picture is stripped of its metadata like any other. The original id is remembered in `social_import_post`, which makes a second run of the same file a no-op and lets a reply find its parent. Five shapes are read: this app's archive, Mastodon's and GoToSocial's, a bare `outbox.json`, Pixelfed's `pixelfed-statuses.json`, and **Instagram's** "Download your information" — the one most people arrive at Pixelfed by. Instagram's archive has no ids, no visibility and no hashtags as data, so an id is derived from the file a post carries, the importing account's **own default visibility** is used for every post in the run, and the hashtags are read out of the caption; its captions are mojibake by construction (the exporter escapes each UTF-8 byte as a character) and are converted back, guarded so that a caption genuinely containing an accented character is left alone. `stories.json`, `archived_posts.json` and `recently_deleted_content.json` are deliberately not read: an importer that quietly republished what somebody put away would be worse than one that imported nothing.

The exports, the imports and moving in are **client-API routes** (`ClientApiController`), so a client app reaches them with the token it signed in with: the whole archive asks for the broad `read`, one list as CSV for the scope that reads that list, and every import and the move-in for the broad `write`. Moving away and undoing it stay session routes, behind Nextcloud's password confirmation. The export answers with a `DataDisplayResponse` whose `Content-Disposition` is set after construction — `DataDownloadResponse` builds that header through Symfony's `HeaderUtils`, a class the server has and this app does not depend on, so the download would work on a server and be untestable here.

**Writing a post's recipients once.** A post names the same account more than once as a matter of course: `Item::getToAll()` returns `to` alongside `toArray`, the author is appended to the `to` side, and an account addressed in both `to` and `cc` appears in each. The unique index `sat` is on `(stream_id, actor_id, type)` *without* the subtype, so every one of those is the same row. They used to be sent to the database one at a time and refused there. `insertIgnoreConflict()` keeps a refusal from failing the transaction the save runs in, but InnoDB allocates the auto-increment value before it notices the conflict, so each duplicate burned an id and dirtied the index that was about to reject it — on a development instance `social_stream_dest` had reached 882,837 ids for 4,976 live rows, with a 20 MB index over 1 MB of data. `StreamDestRequest::uniqueRecipients()` now names each account once before any of them is written, and the first subtype to name an account wins, which is the row the database kept when the duplicates were still being sent. What is left goes in as one multi-row conflict-skipping insert per post (`CoreRequestBuilder::insertIgnoringConflicts()`), row by row only on a database other than MySQL/MariaDB, PostgreSQL and SQLite.

**Which collections a post's recipient rows name.** The home timeline reads every post with a recipient row naming a collection its account follows (`social_follow.follow_id`), or its account's own followers collection, and nothing there asks whose collection it is, so the rows decide it. `StreamDestRequest::generateStreamHome()` drops a recipient that a follow of another account targets, or that is the followers collection of another local account (its Loopback row), in one lookup on `social_follow`'s `(follow_id_prim, object_id_prim, actor_id_prim)` index, asked only when the post names anything beyond the public collection, its author and the author's own collections: a stranger's post naming a popular account's followers, or a local account's, would otherwise reach all of them. Kept are the public collection, accounts by id (a mention, cached or not), the author's own followers and following collections — only where they are on the author's own server, as an actor document can name any URL — the followers of the account behind a channel (`Person::isRunBy()`, PeerTube's addressing of a channel's video), and any URL no follow here targets. For a boost the author is the booster. Rows written before this stay as they are, and a collection first followed after a post arrived is not checked again.

**Reading a timeline in two queries.** A page is chosen as a list of `nid`s and the rows are fetched afterwards by id — `getStreamNidsSelectSql()` then `streamsByNids()`. The reason is the recipient join: a post can match `social_stream_dest` more than once, so the page query needs `SELECT DISTINCT`, and a `DISTINCT` over the full stream column set makes the database sort or hash several kilobytes a row to deduplicate integers. Two rules keep that honest. First, a page query **joins** the cached actor without selecting it (`joinCacheActors()`), because it only needs the author to constrain on, never to read. Second, `DISTINCT` is asked for only where a page can actually duplicate: `social_stream_dest` is unique on `(stream_id, actor_id, type)`, so a query that fixes the actor and the type — public, notifications, direct messages, the marked timelines — cannot match a post twice and selects without it. The home timeline does duplicate, by design, and keeps it. `getNidsFromRequest()` also deduplicates the twenty integers in PHP, which covers the one case the unique index does not: the left join on expired mutes can match twice for a viewer who timed-muted both a booster and the account they boosted.

**A domain block is not a join.** The viewer's blocked instances are read once per request (`CoreRequestBuilder::blockedDomainsOf()`, memoised and dropped when `DomainBlockService` writes one) and compared as constants in the `WHERE`. It used to be a `LEFT JOIN` against the block table whose `ON` clause held four `LIKE`s against `LOWER(attributed_to)`, evaluated for every candidate row of every timeline read — including for the overwhelming majority of accounts, who have blocked nothing and now add no clause at all. Each is compared with `author_host` — the lower-cased host of the author's actor id, which `saveStream()` writes beside `attributed_to` (`DomainBlocksRequestBuilder::authorHostOf()`) — as one `NOT IN`, for the post and for the post it boosts. A row stored before the column has it NULL until `Cron\StreamAuthorHosts` reaches it; until that job sets `stream_author_hosts_filled`, such a row is matched by the old patterns (`domainPatterns()`: the exact host, both schemes, closed by the `/` that ends it) instead. What a block matches is the exact host either way, whatever port the id names. A subdomain is a separate block, which is what `DomainBlockTimelineTest` pins — the silenced-instance filter next door reads subdomains, and the two are easy to confuse.

**The moderation panel.** The Aloha Social section of the administration settings is one Vue application (`src/adminSettings.js`, components in `src/components/admin/`), built out of the same `NcTextField`, `NcSelect`, `NcCheckboxRadioSwitch`, `NcButton`, `NcNoteCard` and `NcDialog` components as the rest of the administration settings. `AdminSettings.vue` describes its sections as data — id, group, icon, title, a one-line description, search keywords, the component and its props — because the group list, the search, the Needs attention list and the page all need the same names; the section components draw only their body. One of six groups is shown at a time, `#<section id>` in the address opens the group a section is in, and the Needs attention list is computed from the initial state alone (open reports, the review total, sign-ups awaiting approval, the federation and background summaries, and `publicBasics` — what `AboutService` says the "ready to be public" setup check would ask for, for an administrator proper), so it costs no request. `templates/settings/admin.php` is the element it mounts on and nothing else; what the server knows when it renders — the first page of the open reports, the resolved count, the federation summary, the access list, the retention window and, for an administrator proper, the Server card — travels as initial state from `AdminSettings::getForm()`, in the same shape the routes answer in, so a row that arrived with the page and one fetched afterwards are the same thing to the table that draws them. It was three hand-written plain-DOM scripts, on the reasoning that mounting Vue on a server-rendered page would pull the runtime into a page that had none; the shared `social-framework` chunk ended that, and the page had stopped looking like the rest of the administration settings. The account browser reads `GET /moderation/accounts`, which is `AdminApiService::accountPage()` — the same read the Mastodon admin API answers — narrowed to the six fields a table draws; before it, only a *reported* account could be acted on from the web, and everything else needed a moderation client and a token. Nothing on the page uses `v-html`, and `tests/js/components/admin/AdminSettings.test.js` pins that: a handle, an instance name and the comment on a report are whatever a remote server sent, and this is the page whose buttons delete accounts.

**Custom emoji.** `/api/v1/custom_emojis` answered `[]` unconditionally and outbound posts carried no `Emoji` tags, so emoji from every other instance rendered here and this one could publish none — the asymmetry somebody moving here notices first, because their own instance's emoji stop working. `EmojiService` holds the set: the row is in `social_emoji`, the picture in appdata under `emoji/`, and both a local client and a remote server dereference the same URL (`/emoji/{shortcode}`, unauthenticated like `/media/{uuid}` and for the same reason). What a post carries is the shortcode as text plus an `Emoji` tag saying where the picture is, added by `StreamService::addCustomEmojis()` on creation *and* on edit — rebuilt rather than appended to, so an edit that removes a shortcode removes its tag. The scan is Mastodon's own pattern: a colon on each side, neither of them against a word character or another colon, which is what stops `12:30:45` carrying an emoji called `30`. A shortcode this instance has no picture for stays the text it already was. Managed with `occ social:emoji`. Another server's emoji is drawn from the copy cached here, never from that server (see **RemoteEmojiService**).

**Strikes.** `social_moderation` is what stands *now*: one row an account, replaced by the next decision and deleted when it is lifted. `social_strike` is the history it used to throw away. Every `ModerationService::decide()` writes one, `warn()` writes one that applies nothing — Mastodon's `none`, and the step the ladder was missing between doing nothing and taking an account out of the timelines — and nothing removes one. A lift says the decision no longer stands, not that it was never taken; without that, the third silence in a month looked exactly like the first, because whoever lifted the last one took the only evidence it had happened. A strike carries the moderator who took it and the report it came from, so a history names somebody. The account is told through Nextcloud's notifications (`moderation_warning` in `Notifier`), and only a **local** account can be: telling a remote one means telling its instance, and no ActivityPub activity says "your user has been warned". The count is what the account browser shows and the history is what opens behind it; `StrikesRequest::countForActors()` answers a whole page in one query, because asking per row turned a forty-account page into forty-one.

**Silencing an instance.** The same middle tier, applied to a whole server. A domain block (`social:fediverse add`, followed by `social:domain:purge`) cuts the instance off in both directions and deletes what it already sent, which also cuts off the local users who deliberately follow somebody there — so the tool was too blunt to reach for and the nuisance stayed. `social:fediverse silence <host>` adds the host to a second list (the `silenced_list` app value, read by `FediverseService::getSilencedAddresses()`) and changes exactly one thing: `StreamRequest::filterSilencedInstances()` drops the instance's posts from the **public**, **global**, **hashtag** and **followed-tag** timelines. Delivery, fetching, webfinger, following, and the home timeline of somebody who already follows the account are untouched — a silence is deliberately not enforced in `authorized()`. The clause is on `s.author_host`: the host itself by `NOT IN`, and everything under it by a `NOT LIKE '%.<host>'` suffix, read the way a domain block reads subdomains — a comparison against a short column rather than a scan of the id's text, but a suffix is still not indexed, which is why it runs only on the timelines that need it and why the list is meant to stay an admin-written handful. A row `Cron\StreamAuthorHosts` has not reached yet is matched by its id as a prefix instead, as it always was. The silenced *accounts* beside it (`ModerationRequest::getActorIdsAt()`) are read through the distributed cache, dropped whenever a moderation decision is written. Nothing is deleted, so `social:fediverse unsilence` brings the posts back — the difference between this and a block, whose purge does not come back. The admin page offers both tiers (*Block* or *Silence* on the Allowed and blocked servers card, and **Edit** to switch an entry) through `AdminApiService::blockDomain()`/`updateDomainBlock()`, the same two methods the Mastodon admin API calls. A move between the tiers writes the new list before it lifts the old one: each entry may carry a private and a public reason in `social_server_block`, and `FediverseService::removeAddress()`/`unsilenceAddress()`/`resetAddresses()` delete them once a domain is on neither list, so a block made again later does not inherit an old reason. `/api/v1/instance/domain_blocks` publishes both tiers with the public reason as `comment` (`AdminDomainBlock::published()`), and a CSV import or a followed list records the `#public_comment` (or Mastodon's `comment`) of the instances it adds.

**Inbox forwarding (ActivityPub §7.1.2).** A reply to a local post arrives from the replier's instance and from nowhere else, so the followers of the local post would never see it: everyone would read a different, shorter thread. `ForwardService::forwardReply()` therefore passes such a reply on to the followers of the post it replies to, and `NoteInterface::activity()` offers it every newly stored note (a re-delivery finds the note already stored and is not offered again, so nobody is sent the same reply twice).

**Edits out of order.** Authenticated Updates buffered before their Create retain their original ActivityPub source when available, including remote Event dates, location and cancellation status. Rebuilding these buffered inputs from a local presentation model would lose fields before replay. Edits are delivered out of order as readily as anything else, so `NoteInterface` drops an `Update` whose `updated` is earlier than the one already stored, as Mastodon does; an edit without a date, or of a post never edited, is applied as before.

**A Delete that overtakes its Create.** A `Delete` that finds nothing to delete is remembered for six hours in `DurableCache` (`DeleteInterface::EARLY_DELETE_NAMESPACE`), keyed by the object and holding the deleting actor; a `Create` of that object by that same actor in that time is dropped (`DeleteInterface::deletedBeforeArrival()`), as Mastodon drops one, so a late Create cannot put back a post its author already took down.

**An Undo that overtakes its Like.** If an `Undo{Like}` arrives before the Like row, its actor, target and Like id are remembered for six hours. A later delivery of that same Like is ignored, so a network retry cannot restore an interaction its actor already removed. For URI-only `Undo` activities, the origin-checked Like id and actor are remembered until the Like reveals its target.

A reply is forwarded only when all of this holds: it arrived with a **valid linked-data signature** (`SignatureService::ORIGIN_SIGNATURE`), because the recipients must be able to check the author's own signature rather than take our word for it; the post it replies to is **local**, since only the instance holding a post owes its followers the thread; and both the reply and the post are **public or unlisted**, so a private audience is never widened. The body sent is `getSource()` — the document exactly as it arrived, since re-encoding our model of it would drop the signature and change what was signed. Delivery goes through the normal request queue at `PRIORITY_LOW` via `RequestQueueService::generateRequestQueueFromSource()`, so nothing about it holds up the inbox response. The sender's instance and this one are left out of the recipient list.

**`Add` and `Remove`** are handled by `FeaturedCollection`, which is how a remote account's pinned posts arrive: the activity's `object` is resolved against the local store (Mastodon sends a bare URI, not an embedded object), `target` must be the actor's own `featured` collection, and the post must be one this instance holds and that actor authored. A pin is stored as an action row, capped at `MAX_REMOTE_PINS`. `BlockInterface` records the incoming block as an `ActorRelation` of type `TYPE_BLOCKED_BY`.

**Actor types:** `Person`, `Service`, `Group`, `Organization` and `Application` all resolve to a handler, so all five are cached and can be followed — which is what Lemmy communities, Friendica and a.gup.pe groups, and Mastodon's instance and relay actors need. `OrderedCollection` and `Stream` have no handler, being containers rather than things an activity is about.

An activity whose type this app does not implement is logged at `notice` with its type, activity id, object id, actor and origin, and answered `200 OK` so the sender does not redeliver it forever. It used to be discarded without a word, which made "posts from that instance never arrive" impossible to diagnose from this side.

`Tombstone` has no interface either, and deliberately so: it names a deleted object rather than being one. `DeleteInterface` handles it by id — when an embedded object has no handler it looks the id up as a note, then as an actor, the same path a `Delete` carrying a bare id string takes. This is how a deletion from Mastodon, which sends `Delete` with an embedded `Tombstone`, is applied. Aloha Social sends the same shape. The note row is removed under a guard on its type, which is `Question` for a poll and `Note` for everything else a post is stored as.

An incoming `Block` targeting a local user is remembered as a `blocked_by` relation and severs the follow relationship in both directions; `Undo{Block}` lifts it. A block between two accounts of this instance never arrives as an activity, so `RelationshipService::block()` writes the same `blocked_by` row for a local target itself and `unblock()` removes it. A `Follow` from an actor the target has blocked is answered with a `Reject`.

A Bluesky account's block of a local one is a record in the blocker's repository that nothing delivers, so `Service\BlockedBy\BlockedByService` learns it through a `BlockedBySource` — today `Atproto\Reader\BlueskyBlockedBy`, which asks the AppView as the local account (`app.bsky.actor.getProfiles` → `viewer.blockedBy`) — and writes the same `blocked_by` row, so the readers of that row need nothing of their own. It asks before a reply, quote or follow (in the request), before a like, repost or new post's mentions go out (in `Cron\AtprotoPublish`), and for the one account a relationship is asked about; an answer is believed for five minutes (`DurableCache::setShared`, since the queued job and the web request share it). Profile batches are isolated: a failed AppView batch is left unanswered while successful batches are retained, so the existing relation remains the fallback for unknown results. The reads already made as the person (custom feeds, post search, suggestions, starter packs) pass their answer to `BlueskyBlockedBy::learn()`, and `JetstreamEvents`, for a watched account's `app.bsky.graph.block` of a local DID, asks the AppView as that local account (`ask()`, which records the answer) a moment later and twice more while it does not know of the block yet, and asks again, through `BlockedByService::recheck()`, about the local accounts a blocker held when one of its block records is deleted. `BlockedByService::record()` writes only what changed and bumps the local account's timeline revision when it does. `assertMayReply()` (the post's author and, for a Bluesky post, its thread's first author) and `assertNotBlocked()` throw `BlockedByException`, an `InvalidActionException` the client API answers 403 with the reason; `PostService` checks a reply before the thread gate and the reply rule and a quote before the post gate, and `FollowService::followActor()` checks a new follow, whatever network the account is on.

### PeerTube and federated video

A `Video` is one of the note-like types in `AP::NOTE_LIKE_TYPES` — object types
other servers `Create` into a timeline that this app has no model of its own for
— and like the rest of them it is stored as a `Note` carrying its wire type in
`subtype`. That is what makes it storable, queryable and readable by a Mastodon
client without a second kind of post existing anywhere downstream.

It is the one of the five that is read in detail, because it is the one whose
whole point is a file to play. PeerTube writes four things where an ordinary
`Note` does not look, and `PeerTubeService` is where each is read:

- **`url` is a list**, not a string: the watch page (`text/html`), one link per
  transcoded resolution (`video/mp4`), the HLS playlist
  (`application/x-mpegURL`), a torrent and a magnet URI. The best playable
  file wins — `video/mp4` up to 1080p, by height — and the playlist is taken
  only when there is no file at all, since Safari is the only browser that
  opens one. `magnet:` and the `rel: ["metadata"]` links are not something to
  hand a `<video>` and are dropped. The list is also **nested**, and that is
  not decoration: an instance transcoding to HLS — the default, and what a
  public PeerTube actually federates — publishes *one* top-level link, the
  playlist, and hangs the playable file for each resolution off that link's
  `tag`. Reading only the top level found a playlist and nothing else on the
  majority of real videos, so `tag` is walked as well.
- **`attributedTo` is a list of two actors**, the channel (a `Group`) and the
  account behind it (a `Person`), where every other server sends one id as a
  string. The channel wins: it is what the `Create` is signed by, what a reader
  follows, and what the video is listed under on PeerTube itself. `Stream::import()`
  asks for a string and got neither, so a federated video used to arrive
  attributed to nobody. A channel also announces its own
  video to its followers the moment it publishes it, so a followed channel
  arrived **twice** — once as the video, once as "the channel boosted the
  video". That `Announce` is skipped, narrowly: only a video, and only where the
  announcer is the account the video is already attributed to, because somebody
  boosting their own post to resurface it is a thing people do and this must not
  swallow that.
- **An account's `icon` and a channel's `image` are lists** of `Image`s, one
  per size, where Mastodon sends one. `Person::largestImage()` keeps the
  largest by `width` × `height` (and a single object as it is), so a PeerTube
  account arrives with its avatar and a channel with its banner.
- **The title is in `name`**, which a `Note` has no use for — and must not be
  copied into, since `name` on a note means the option a poll vote chose. So the
  title becomes the first paragraph of the content, linked to the watch page.
- **The description is markdown**, and the object says so in its own
  `mediaType`. It is escaped and paragraph-split when the object declares
  `text/markdown` or `text/plain`, and read as html and sanitised otherwise,
  which is what every other object's `content` is. Believing the declaration in both
  directions is the point: escaping html would show somebody their own tags, and
  rendering markdown as html would hand a remote server a way to put markup in a
  post that went through no sanitiser.

  The little of markdown a description actually uses — links, bare urls, bold
  and italic — is then rendered, because left alone it reads as asterisks and
  brackets in the middle of a timeline (which is what Mastodon shows). The
  order is the safety: the text is escaped *first*, so every tag in the result
  is one this app wrote, and a link is only made of an `http(s)` target.
  Headings, lists and code fences are deliberately not handled — rare in a
  video description, and each one a way to get this wrong.

- **Whether replies have to be approved.** PeerTube ≥ 6.2 moderates comments
  (FEP-5624): a video whose `commentsPolicy` is 3 takes a reply in and shows it
  to nobody until a human has looked, then sends an `ApproveReply` back to the
  server the reply came from. Read in both spellings — the numeric
  `commentsPolicy` PeerTube sends and the FEP's own `canReply`, which names who
  may reply *without* being approved — because the two arrived a version apart
  and instances run both. Without it a reply written here looked posted, sat in
  a queue on the other side, and either appeared a day later or never, with
  nothing anywhere to say which. It is kept on the post as
  `Stream::DETAIL_REPLY_POLICY`, and a reply written to such a post carries
  `DETAIL_REPLY_STATE` — `pending` until the `ApproveReply` arrives. The
  approval is taken only from the author of the post replied to, on its own
  server: the actor it is stored under or one its own document names in
  `attributedTo` (PeerTube approves as the account behind the video's
  channel). One from any other account is refused. Both are
  local, derived facts, which is what the details column is for: neither is a
  property of the wire object, and the second is about somebody else's document.
- **Whether replies are taken at all.** `commentsPolicy` 2 (disabled), or a
  plain `commentsEnabled: false` from a PeerTube older than 6.2, means
  PeerTube drops a comment without answering. `PeerTubeService::commentsClosed()`
  reads it and `Stream::closeReplies()` stores it as the reply policy an
  `interactionPolicy.canReply` naming nobody leaves, so the client gets
  `interaction_policy.reply: false` and `StreamService` refuses a reply when
  it is written (422) instead of sending it to be lost.
- **`Dislike`**, which Mastodon has never had and which therefore had no model
  here at all: every one that arrived was logged as an unknown type and
  dropped, so a video whose author cared about the number showed none of them.
  Stored the way a `Like` is — a row in `social_action` keyed by (actor,
  object, type) — and counted onto the post as `dislikes`. **It never
  notifies**: a like tells an author somebody liked them, and a dislike
  arriving as a notification would be a way to needle somebody from anywhere,
  one activity at a time.
- **`View`**, which PeerTube sends to the owner of a video for every watch,
  naming the video itself as `object` (a Pixelfed story receipt wraps it as
  `{"type": "Story", "object": …}`; `View` reads both). PeerTube signs every
  viewer's `View` with its **instance actor** and gives each viewer its own
  activity id (`<actor>/views/videos/<video>/<viewer>`), so the actor cannot
  tell viewers apart. `ViewCountService::receiveView()` records the actor in
  `social_stream_view`, one row per (post, actor), as a local opening is, and
  `VideoViewService::countRemote()` moves the video's **public** count
  (`social_video_views`, the `views` our `Video` publishes) once per activity
  id and day. The ids are the sender's to choose, so one server adds at most
  `REMOTE_DAILY_CAP` (500) views to a video a day: its rows in
  `social_video_seen` share a 16-character prefix keyed on (day, video, host),
  counted with a range on the unique index. A `View` with `expires` is
  PeerTube's presence ping for its live viewer count, repeated while somebody
  watches, and counts nowhere. Only ever on our own posts: a view of somebody
  else's video is their server's business, and arrives as its `views`.
  Outbound, a `View` naming the video as its `object`, the only shape
  PeerTube's validator takes, goes to the origin the **first** time somebody
  here opens a federated video and not afterwards, because `seen()` is
  idempotent on (post, viewer) and one press of play is not a second view. An
  instance whose readers watch without ever saying so is a freeloader on
  everybody else's counters.

- **Everything else the object says.** A video is not a post with a rectangle
  in it: it has a category, a licence, a language, chapters (FEP-6f7d's
  `hasParts`), subtitle tracks, a "support the author" line, `downloadEnabled`
  and three counters. None of it was read, so a federated video arrived as a
  paragraph and a player with all of that thrown away. It is kept together in
  one block on the post's details (`Stream::DETAIL_VIDEO`) rather than spread
  over a dozen columns — it is local, derived data about somebody else's
  document, and a watch page wants all of it or none — and reaches a client as
  `video` on the status, null for every post that is not one. Category,
  licence and language arrive as `{identifier, name}` (PeerTube's ActivityPub
  shape) and are read as their **name**; `{id, label}`, PeerTube's REST shape
  that its archives carry, as its label. A category or licence identifier
  without a name is looked up in `PeerTubeService::CATEGORIES` and `LICENCES`,
  as PeerTube's ids for those are the same on every instance. An absent
  `downloadEnabled` is PeerTube's own default of "yes", so only a stated
  refusal is recorded.
- **HLS.** An instance transcoding to HLS — the default — publishes an `.m3u8`
  that only Safari opens, so those videos showed a poster and a player that did
  nothing. The client now loads **hls.js**, lazily and only when such a video is
  actually opened, because it is a few hundred kilobytes and almost every post
  is not a video. The playlist it is given is the **proxied** one
  (`/media/playlist/{nid}`): a playlist names its segments relative to itself,
  so pointing a player at the origin's copy would have every segment fetched
  from there — the very thing the byte proxy exists to prevent, and worse, at
  one request per few seconds of video. Both plain URI lines and `URI="…"`
  attributes are rewritten, because a player follows both, and the segment
  route refuses any address that is not on the playlist's own origin — and a
  redirect from there to another origin (`CurlService::openStream()` with
  `sameOrigin`). A variant playlist the master names (`/media/playlist/{nid}/file?u=` ending in `.m3u8`) is
  read and rewritten against its own address in the same way, as its segments
  are relative to it. Every playlist, proxied or a local ladder's, is served
  `Cache-Control: private, no-cache`: a live stream's playlist gains a segment
  every few seconds. Segments and files keep the year-long cache.

A pasted **watch page** resolves too. `SearchService::resolveStatus()` accepted
`Note` and `Question` only, so a PeerTube address found nothing at all —
although the very same object would have been stored had it arrived by
following the channel, which is the inbox and the search disagreeing about what
a post is. It now accepts every `AP::NOTE_LIKE_TYPES`. A PeerTube watch page is
`/w/{shortUUID}`, which is the address a person copies out of their browser and
*not* the object's id, so the "a document is only evidence about itself" rule
is satisfied one level in: the document is trusted when it names the address it
was fetched from among its own `url` links **and** its id is on the server that
served it (`host[:port]` alike) — a watch page and its video are on the same
server, and without the second half any server could serve somebody else's post
under its own link. Even then the page's document is only a pointer: the claimed
id is fetched in turn, has to be served as ActivityPub and carry that same id,
and what it serves is what is stored — otherwise anybody able to put an
`activity+json` file at some address on a server could forge a post by anybody
else there. A fetched document whose id is on this instance is refused
outright: this instance's own posts are in its database, never fetched. For the
same reason an outbox page and a post fetched by its id only serve rows written
here (`local`), never a row that merely carries a local id.

**Where somebody stopped watching** is `social_watch` — PeerTube's
`WatchAction`, and the thing that makes a long video usable at all: a two-hour
talk watched in three sittings is three sittings of finding the place again. A
fact about a **reader**: never federated, never shown to anybody else, never
counted into anything, one row per (post, viewer) moved rather than appended. A
video watched past 95% is **forgotten** rather than bookmarked at the credits,
and one under ten seconds in was never really started — a "continue watching"
row that offers back either is a row nobody presses twice. A video read on its
own (`GET /api/v1/statuses/{id}`) carries the reader's `watch_progress` as well
(`WatchService::attachProgress()`: one indexed read, only for a video and a
signed-in reader), which is where the player starts it again.

**How many times a video posted here was watched** is `VideoViewService` — the
public number under a video on a video site, and a different thing from
`social_stream_view`, which counts the accounts that opened a post and is told
to its author alone. The player reports a view (`POST
/api/v1/statuses/{id}/view`) once somebody has played `MIN_SECONDS` (5) of it,
and the count moves at most once per viewer, video and day: the viewer is the
account, or the Nextcloud session of somebody who is not signed in, and the
author watching their own video is not counted. Only a keyed hash of (day,
video, viewer) is kept, in `social_video_seen`, for the day it was counted on —
the key is the instance's `secret`, so a row cannot be worked back to a person
without it, and the day and the video are inside the hash, so two rows of one
person cannot be matched — and `Cron\Cache` deletes the rows of earlier days.
The number is a counter in `social_video_views`, put on every local video a
client is handed by `PostDecorationService` in one query per page: as
`video_card.views` and, where the post has a `video` block, `video.views`. It
also goes out as the `views` of the `Video` this app publishes, which is the
number PeerTube shows under it. A reader who hides the numbers
(`/api/v1/social/counts`) is sent no view count at all. A video from another
server is never counted here: its own server counts it and the number arrives
with it.

**Subtitle tracks** come through this server like the video does. A `<track>`
may not be loaded from another host (`media-src 'self'`), and a reader turning
subtitles on should not be announced to the video's server for it, so
`video.captions[].url` is this server's `/media/captions/{nid}/{index}.vtt`
(`DocumentService::caption()`): keyed on the post and the track's place in the
list it stored, never on a url from the caller, read as the viewer may see the
post, fetched whole up to 1 MB, refused unless it is WebVTT, and stored
nowhere.

## Reading a timeline at scale

Three things decide whether this app works on an instance with a million
accounts and ten million posts, and all three were measured rather than
reasoned about — `occ social:debug:benchmark` seeds a realistic instance and times the
queries against it, and `EXPLAIN` was read for each of the plans below.

**The home timeline pages over the recipient rows' own sort key.** It used to
drive from the viewer's follows, fetch every recipient row every followed
account had ever produced, join each to `social_stream` to find out when its
post was published, and sort the lot in a temporary table to keep twenty —
`EXPLAIN` said `Using temporary; Using filesort` in as many words. One page load
therefore cost Σ(all posts of everyone you follow), and a client asks for one
every thirty seconds. Measured on a seeded instance of 402,725 posts and 805,212
recipient rows, with both paths run against the same machine in the same pass:
the old query takes **1,661 ms** and the public timeline over the same rows
**4.2 ms**. That figure is not a bounded read either: `EXPLAIN` on MariaDB shows
the public, notification and direct pages driving from their recipient rows —
one collection and one type, a constant — joining each to its post and sorting
all of them in a temporary table (`Using temporary; Using filesort`), so the
cost grew with every public post ever written and with every notification an
account ever received. They now page on the recipient row's `nid`
(`SocialLimitsQueryBuilder::paginate()` with the `sd` alias,
`StreamTimelines::paginateOnRecipient()`), and `social_sd_atn` answers the
filter and the order as one descending range that stops at the limit — once the
backfill flag below says every row carries its nid; until then they page on the
post's.

`social_stream_dest.nid` is the post's own nid, copied onto the recipient row
when it is written. It is safe to denormalise because a nid never changes after
the row exists — there is no update path to keep in step, only an insert — and
it is the only way to have the sort key and the filter on the same table, which
no index can span. With `(actor_id, type, nid)` the page is answered from the
index alone, without a row lookup: **50 ms** against the same 1,661. It is not a
merge that stops at the limit — `EXPLAIN` says `range social_sd_atn … Using
index; Using filesort`: across several collections the database reads every
entry the predicate admits and sorts them, so those 50 ms were the cost of
reading and sorting every index entry of the reader's followed collections, and
they grow with everything those accounts ever posted. What bounds the read is therefore
the predicate, twice over:

- **The collections** come from `FollowsRequest::limitToHomeCollections()`:
  up to 500 (`HOME_COLLECTIONS_IN_A_QUERY`) are named in an `IN (…)`; past that
  the set is an `EXISTS` over `social_follow` correlated on the row, so a
  statement never carries one parameter per followed account — SQLite refuses
  one past 32,766. MariaDB turns that `EXISTS` into a semi-join driven from
  the follow rows, provided nothing is `OR`ed beside it, so the reader's own
  follower collection — how their own posts reach them — is read by a second
  query of one collection and merged, rather than named in the list.
- **The time.** A nid is the publication time times 10⁹ plus a random suffix,
  so "published in the last day before the cursor" is a range on the same
  column (`StreamTimelines::homeRecipientNids()`). The page is read within one
  day first and only a page that comes back short is read again, over a week,
  a month, a year and finally without a bound. A page read forwards (`min_id`,
  or the `since` of the streaming daemon) is measured from that cursor, and a
  window that reaches the present is the last. It is exact, not a sample: every
  row outside a window is further from the cursor than every row inside it, so
  a window that fills the page holds the same rows the unbounded query would
  have returned, and the merge with the followed-hashtag half below keeps its
  guarantee. The home `ETag` (`newestHomeNid()`), which a client asks for every
  thirty seconds, is the same query with a limit of one.

The rows it reads over are the ones the join matched, which is **every accepted
follow row of the viewer's, whatever its type** — not only the ones of type
`Follow`. The row that makes the difference is the **Loopback**, the self-follow
every local actor is given, whose target is the account's own id: it is how a
post addressed to the reader *by name* — a mention, a reply from somebody they
do not follow — reaches their home timeline at all. Narrowing the set to
`type = 'Follow'` dropped every one of them; the notification still arrived and
the post was still readable at its own address, so what it looked like from
outside was a timeline that paged straight past it.

The guard on it is a **flag written by the migration**, not a question asked of
the table. The obvious check — "is any nid still zero?" — has no index that can
answer it and is a full scan of the largest table this app has, 427 ms on
800,000 rows on every request; a guard that costs more than the query it guards
is worse than no guard. That one was found by measuring, which is what the
seeding harness is for.

The per-viewer filters — blocks, mutes, hidden boosts — are what forced the
join, so they no longer ride in the page query. They are applied to the ids
it chose (`homeNidsOf()`), where each is a lookup against a few dozen ids, and
only the page itself is hydrated; the first window is three times wider than
asked so that one which loses rows to a block still fills. When
that is not enough — a muted account that has just posted sixty times in a row,
a blocked instance that dominates the window, a feed that is mostly replies —
the page **reads on** from below
the oldest id it has already considered, up to four more windows, each four
times the one before and none above 1,000 ids (`refilledPage()`). Clients read
an empty page as "there is nothing more" (the web app sets `allLoaded` on a
page of zero), so without it the timeline
ended in the middle while older posts the reader can see sat further down. The
bound — about 3,300 ids for a page of twenty — is what keeps a reader who has
muted everything they follow from turning
one request into a walk of the table. Where it is reached, the page may be short
or empty, and its `Link: rel="next"` names the id the read got to rather than
the last post shown (`StreamRequest::$timelineReach`), so following it goes on
without a gap.

What a reader's feed leaves out by their own settings is part of the same
filters: `FeedDisplayService::rulesFor()` answers a `FeedRules` — no replies, no
members of an exclusive list, the Bluesky preferences — which travels on the
`ProbeOptions`, and `StreamTimelines::filterFeed()` puts the first two into every
query that decides a page. The predicates are residual on purpose
(`in_reply_to` has no index): they are asked of ids read by key, never used to
find them. The Bluesky preferences need the post itself and are asked of hydrated
posts, a hundred at a time. `ReaderFeedService::read()` is the one way to such a
page; the REST routes, the first page in the HTML and the live streams all use
it. `FeedRulesPagingTest` pages a feed that is four fifths replies in both
directions and compares it with the full list.

A **media or news narrowing is the exception**, and the reason is worth keeping:
it is a question about the *post*, and the page query reads only the recipient
rows, which carry no such column. Moving it to the rows was right for blocks, which
drop a few posts, and wrong for this, which drops nearly all of them — on the
seeded instance 143 of 402,725 posts carry media, so the Photos and Videos
timelines read the newest sixty ids, discarded all sixty and came back **empty**
while the pictures sat further down. Those timelines take the join path, which
has the predicate in the query; they are read far less often than the home
timeline, and with `media_kind` indexed they are now faster than the fast path
was anyway. News is the same shape of question over `news_kind` and takes the
same path, for the same reason and with more of it: an article is rarer than a
photograph. A short (`only_short`, over `short_kind`) is rarer again, and
takes it too. The old query is kept as the fallback for an instance whose
backfill has not finished, and is slower and always correct.

**The public page is read the same way, and so are the narrowed pages.** The
joined public query had no selective predicate: on a public instance the
public collection's recipient rows are nearly every post, and the type,
archived and silenced filters each keep nearly every row. What made it cheap
was one plan — walk `social_sd_atn` newest first, look each post up by key,
stop at twenty — and nothing obliged the optimizer to choose it. On MySQL with
a hundred thousand seeded posts it chose the other one, a read of the whole of
`social_stream` with a temporary table and a sort: **1,208 ms** against
**10.8 ms** for the same twenty rows (`occ social:debug:benchmark`, `public@20`, the
nightly run's failure). So `StreamTimelines::publicTimelineNidsFromRecipients()`
reads the page from `social_stream_dest` alone — the public collection, type
`recipient`, subtype `to`, newest nid first, three times the page — and
`publicNidsOf()` applies the type, cached-author, hidden-actor and silenced
filters to those few dozen ids by key, reading on (`refilledPage()`, the home
timeline's rounds) when they empty the window. `local=` and `remote=` keep the
join, and ask the reader's feed rules of the ids it chose, in the same rounds: the recipient row carries no origin, and a column on the largest table
for the two narrowings a client asks for least was not worth its backfill.

A Photos, Videos, Shorts or News page, public or home, is a question about the
post, which the recipient rows cannot answer and the join answered by reading
the table (`photos@20` on MySQL, **218 ms → 14 ms**). `narrowedNidsByKind()`
reads the newest posts of the kind off its own `(kind, nid)` index —
`kindWindowNids()`, one range per kind, merged — and asks the timeline's own
query whether each of those few dozen belongs to it (`s.nid IN (…)`), with the
same rounds. Where the rounds run out before the page fills while there are
still posts of that kind further down — photographs on the home page of
somebody who follows two accounts — it hands the request to the join, which
is correct, rather than answer with a short page a client takes for the end.

Two `OR`s the planners estimated badly went with it, each behind a flag
written once the column it guards has no NULL left, as `dest_nid_filled` is:
`archived = 0 OR archived IS NULL` on every list but the hashtag page
(`stream_archived_filled`, `StreamRequestBuilder::hideArchived()`; with the
bare equality MySQL walked `social_stream` in nid order looking for the tag
rather than starting from the tag's index, so that page keeps the `OR`) and the media filters' fallback over
the attachments of a row with no `media_kind` (`stream_media_kind_filled`,
`SocialLimitsQueryBuilder::limitToMedia()` and its siblings).
`Version1000Date20261013100500` gives the old rows their `archived = 0`,
5,000 to a statement, and sets both flags when it finds nothing left to fill.
`QueryPlanTest` pins both page shapes on a few hundred rows;
`PublicPagePlanAtScaleTest` (with `SOCIAL_BENCHMARK=1`) seeds fifty thousand
and asks MySQL and PostgreSQL for the plan again, because a plan at three
hundred rows says nothing about the one at fifty thousand.

**Counters are added to, not counted.** The three on an account lived only in
the `details` JSON, so moving one meant recomputing all of them — four aggregate
queries, on every post written and every follow accepted. For an account with a
million followers that is a million index entries counted so a number on a
profile can go up by one. They are columns now, because a column can be
incremented atomically; the JSON is still what is read, with the columns
overlaid on it where the row is parsed, and the counting still happens in the
cron's walk, which is where drift is reconciled. `-1` means "never counted"
rather than "none".

The overlay is applied in **`Person::importFromDatabase()`**, where a row
becomes an actor, rather than in either of the two query builders that parse one
— one of them did it and did not select the columns, so the overlay had nothing
to lay on and every profile showed whatever the last cron walk had written.

**Each move has to obey the recount's own rule**, or the two disagree and the
number visibly wobbles between cron passes. The recount counts *public*
statuses, so `count_posts` moves only for a post that names the public
collection (`Item::addressesPublic()`) — and moves **down** when one is deleted,
which nothing did at all. `count_followers` is moved up by the Accept and down
by the unfollow, whichever side it came from: a local `Undo` sent from here, or
one that arrived in the inbox, in each case only when the follow it undoes had
been accepted. The cron's walk is the safety net for what races through, not
the thing that makes the number right.
When an inbox `Undo` carries a composite Follow URI, the stored relationship is
resolved by the exact actor and followed account pair; an unrelated Follow ID
does not authorize deleting another relationship. Pixelfed's `Undo` names the
follow `<actor>#follows/<n>` where its `Follow` said `<actor>#follow/<n>`, so
that id is looked up too, and the stored row still has to be between the same
two accounts.

**The cron walks rather than reads.** `Cron\Cache` refreshed *every* local
account on every pass — the whole table in one PHP array, twelve minutes apart,
with a dozen queries and an avatar read behind each row. At a million accounts
that array does not fit in memory, and the failure is silent: the cron simply
falls behind. It pages, stops at the pass deadline, and remembers in app config
where it got to.

Three smaller things in the same shape. `social_stream.media_kind` is what the
Photos and Videos timelines ask instead of searching the attachment JSON with
`LIKE`, which no index can serve and which was applied after the join.
`social_stream.news_kind` is the same idea one step further: the News timeline's
question — is this an `Article`, or does its text link to one — is not one a
database can be asked of stored markup **at all**, so there is no slow-but-correct
query to fall back to. It is decided once on the write by `Stream::newsKindOf()`
and read through `(news_kind, nid)`; a row the backfill (`Cron\BackfillNewsKinds`,
queued by the upgrade) has not reached is simply
not news yet, which is the one place this differs from `media_kind` and is a
deliberate trade — every new post is classified from the moment the column
exists, so the top of the page, which is the end a reader looks at, is right
immediately. `social_stream.short_kind` is the third column of the kind: whether
a post is a short video — its only attachment a `video` of at most
`Stream::SHORT_MAX_SECONDS` (180), no wider than `SHORT_MAX_ASPECT` (1, upright
or square), both from the attachment's meta — decided by `Stream::shortKindOf()`
wherever the attachment copies are written (the post stored, edited, its copies
rebuilt, a remote video cached and measured) and read through
`(short_kind, nid)` by `only_short`. NULL is left on a post stored before the
column existed that is not a video: `Version1000Date20261012500100` reads only
the `media_kind = 'video'` rows. The same two thresholds are what `/api/v2/config`
announces, and the short composer's longest recording is pinned to the first by
a test, so a short made here is never too long to be one. And a content search reads a word index, `social_search_term`:
one row per (word, post), written with the post, rewritten with an edit
(`SearchTermsRequest::reindex()` writes only the words that changed) and
deleted with it. A word is an equality on (term, nid), read newest-first and
cut at the page; every word of the query must be in the post and the last may
be a beginning (`SearchTerms::ofQuery()`). The candidates are then put through
the viewer's visibility exactly as before, in rounds while the visibility
empties them. A query that is only a word beginning is read through the word's
first three characters, `head`, indexed with the nid — PostgreSQL cannot answer
`LIKE 'zeb%'` from an ordinary index outside the C collation, and an equality
it can, in nid order — and stays bounded by `search_window_days`, because a head
as common as `the` holds nearly every post. Until `Cron\SearchIndex`
has walked every post stored before the table existed, the search is the old
`ILIKE` over that window.

The English and German function words (`SearchTerms::STOP_WORDS`, 188 of
them: `the`, `and`, `of`, `der`, `und`, `nicht` …) are not written: each is
in nearly every post, so each was a row per post that no search narrows on, and
with nothing bounding the posts by default the word table was the one growing
fastest. Beside other words a function word asks nothing of the index — `the
zebra` is a lookup of `zebra` — and a query made of nothing else (`to be or not
to be`) is answered by the same bounded `ILIKE` scan, so it still finds what it
did. An edit takes the function words out of a post indexed before the list.

## External operational metrics

`occ social:metrics` calls `OperationalMetricsService` for a read-only
Prometheus text snapshot. `RequestQueueRequest::operationalSnapshot()` reads
only aggregate counts and creation timestamps, not the capped, per-peer
diagnostics, and uses the public Nextcloud job-list interface for a fixed set
of scheduler timestamps. No HTTP route or per-account data is introduced.
The command assembles the whole snapshot before writing stdout, returning a
nonzero exit code when any read fails. See [external monitoring](Admin.md#external-monitoring)
for collection independently of Nextcloud cron.

## Delivering at scale

`Cron\Queue` used to read 200 rows every twelve minutes and deliver them one
after another with a 30-second timeout each inside a 300-second budget: about a
thousand deliveries an hour at best and **ten** at worst, since ten unresponsive
peers filled the whole pass. It now delivers **several servers at a time**:
`ActivityService::manageRequests()` sends a batch in waves of up to `PARALLEL`
(20) rows, one per host — the hosts with the most rows left first, so a batch
that holds each host's rows together does not end in waves of a few hosts'
leftovers — through `CurlService::sendMany()` (the HTTP client's
async calls, on a client `CurlService::parallelClient()` builds with Guzzle's
`CurlMultiHandler` — the server's client defaults to `CurlHandler`, which
performs an "async" request the moment it is made, so the waves used to go out
one request after another and a dead peer's timeout was paid by every request
behind it in its wave; Nextcloud 34's `IClientService::newClient()` takes no
handler, so on 34 they still do), and settles every row
exactly as a single delivery is settled. `retrieveJsonMany()` uses the same
client. A settled promise answers Guzzle's
PSR-7 response rather than the `IResponse` a synchronous call returns, and
`CurlService::settledResponse()` reads it as one; taking only an `IResponse` made
every parallel delivery a "no response", so each was sent again and every
peer was put behind the breaker. A wave costs about as long as its
slowest peer, so a dead peer costs its timeout once, beside nineteen
deliveries, instead of in front of all of them — and then the breaker below
holds its other rows back without a timeout at all. When a batch is done and
time is left, the run takes the next one (up to `MAX_BATCHES`, 30). The
deliveries have `REQUEST_DURATION` (240 seconds) and the inbound stream queue
then gets `STREAM_DURATION` (120) of its own, taken the same way, batch after
batch of 200 with what this run already handed out skipped: under one shared
deadline a delivery backlog spent all of it and the parents of replies and the
posts a delivery only named waited behind it run after run.

What that comes to: with peers answering within a second, a wave of twenty
takes about a second and a run delivers up to its ceiling of 6,000 rows (30
batches of 200) — some 30,000 an hour against a thousand before. When every
wave holds a peer that runs into the 30-second timeout it is eight waves, 160
deliveries a run, against ten. The async drain a new post starts
(`QueueController`, rounds of 40 rows within 20 seconds each at a 10-second
timeout, up to ten rounds, each a request of its own) goes out the same way,
twenty servers at a time, and leaves what fails, and anything past 400 inboxes,
to the cron. Nextcloud runs one `cron.php` at a time, so past that
the way to scale is `social:worker`.

**Diagnosing a silent peer.** `FederationHealthService` reports the open delivery and fetch circuit breakers beside the failing and abandoned queues, and `occ social:queue:status --host HOST` prints one peer's breaker state (strikes, whether it is open and until when), its failing deliveries and the deliveries already given up on. `social:queue:status` also lists hosts currently held back by an open breaker so operators see why deliveries pause before they are abandoned.

`occ social:worker` is the same delivery in a loop that does not stop: each
batch goes out through `manageRequests()` in the same waves, a row that fails
outside its error handling is handed back to standby as the cron hands it back,
and every five minutes it reaps stale rows and calls `forgetRecoveredHosts()`.
Claiming a row was already atomic — `setAsRunning()` is an `UPDATE … WHERE
status = standby` that throws when it loses the race — so several workers may
run at once and will not collide, which is what makes this scale by adding
processes rather than by rewriting anything. On `SIGTERM` it finishes the wave
in hand and starts no other (`manageRequests()` asks its `$stop` callback before
each wave), because a delivery abandoned halfway is one the peer may already
have taken; the rest of the batch is still on standby. Each pass first sends the Mastodon Web
Push notifications that are due. A stop request or the overall deadline is
checked before claiming a notification and again after reservation; an unused
claim is released, as for interactive and native-chat jobs. Between two batches it
resolves inbound items (`cacheBatch()`) for `CACHE_SLICE` (five seconds), at
least one a pass unless stopping or `--max-seconds` has elapsed while reading
standby rows: an item may be a media
download with a two-minute timeout, and 200 of them stood between a post and
its delivery.

After these queues, each pass claims at most one due interactive remote fetch
(`SyncRemoteTimeline`, `ResolveActor`, `FillThread`, `FillPosts` or
`FillInteractions`) through Nextcloud's atomic, class-filtered job list.
A profile opened on a worker-backed instance no longer has to wait until the
next cron run for its queued outbox read. Other background jobs are not run
by the worker; normal cron remains the fallback for all of them. One fetch may
outlast the deadline while waiting on remote servers: the worker admits no
more than one between delivery passes, checks the stop/deadline before and
after claiming it, and unlocks an unused reservation for cron or another worker
rather than interrupting a fetch already in progress.

The circuit breaker used to be per-pass: `manageInit()` emptied it at the start
of every run, so a dead peer was rediscovered every twelve minutes, one
30-second timeout at a time, for every row addressed to it. It then moved to the
distributed cache — which on an instance without a memcache is a `NullCache`
that holds nothing, so there it was per-pass still. It is in the database now
(`social_host_breaker`, `HostBreakerRequest`), shared between the cron, the
async worker and every `social:worker` process, with the wait doubling per
consecutive failure up to an hour and clearing the moment the host answers. A
strike counts for four hours (`HostBreaker::STRIKE_WINDOW`), longer than the
longest hold: a host held for the hour is asked again only once it is over,
and a strike that lapsed at the hour sent a dead host back to a one-minute
hold every hour. A peer that answers a delivery 429 or 503 with `Retry-After` — seconds, or an
HTTP date (`CurlService::retryAfter()`, carried on the
`RequestContentException`) — is left alone at least as long as it asked, and
never longer than that same hour (`HostBreaker::MAX`), so an answer asking for a
week does not take a peer out of federation for one; the strike counts as any
other. Hosts are keyed case-insensitively in the breaker, in the drain's wave
selection and in the media prefetcher, and inbox addresses that differ only in
host case or an explicit default port fold into one queued delivery. A host
that answers clears both its stored hold and the drain's in-memory failing copy,
and an elapsed hold is no longer returned as open. A
drain reads the failing hosts once, when it starts (`manageInit()` forgets the
copy), and looks every row's host up in that before it spends a timeout on it;
a healthy host costs no write at all, and one that fails costs one.

A row held back by the breaker is postponed without spending a try, so the try
count alone never ends the rows of an instance that has gone away. Every row
records when it was queued (`creation`), and one still on standby
`RequestQueueService::MAX_AGE` (three days: the 49.6-hour schedule plus a cron
interval per attempt) after that is abandoned like one that spent its tries
(`RequestQueueRequest::abandonExhausted()`). The drain sorts by priority, then
never-attempted rows, then whatever has waited longest since its last attempt
or hold (`getStandby()`): sorted by the try count, the held rows of dead
instances, which keep `tries = 0`, came ahead of every retry to a healthy
host. That order is read straight off the index `(status, priority, last, id)`:
one priority at a time, and within it the rows without a `last` by id, then the
others up to now by `last` and id, each read stopping once the batch of 200 is
full. A single ORDER BY over all of it mixed directions (priority descending,
`last` ascending) and needed a CASE because NULL sorts first on MySQL and SQLite
but last on PostgreSQL, so no index could serve it and every pass read and
sorted all the due rows, up to 30 times a cron run and once per worker batch. A deleted local account keeps its row, and the key its `Delete` is
signed with, while it has deliveries queued (`AccountService::
manageDeletedActors()`); purged after the hour it used to be kept, every
`Delete` still waiting for a server that was down had nothing to be signed
with and was dropped.

A delivery worker that dies after claiming a row leaves it `running`; the
reaper counts that as a failed attempt and resets `last` to the recovery time.
The retry backoff therefore starts when the interrupted attempt is found, not
when it began. The attempt count also fences completion, failure and deletion:
each operation matches the status and `tries` value loaded by that worker, so a
slow worker cannot mutate a row after the reaper has returned it to the queue
and another worker has claimed it. The inbound stream queue follows the same
rule.

The inline delivery and the async drain read only what they act on: the two
most urgent rows of a token (`getPriorityRequest()`), whether anything of it
is still on standby (`RequestQueueRequest::hasToken()`), and one round's
40 due rows (`getDueFromToken()`). A post followed from ten thousand servers
used to load every row of its fan-out, each with the signed activity, twice
in the request that made the post and twice more per async round. The logic
is `HostBreaker`, which keys a server by its authority (host, and port when it
is not the scheme's default, `ConfigService::authorityOf()`), and only a
delivery that failed opens it.

The **inbound stream queue has a breaker of its own in the same table**
(`FetchHostBreaker`, its keys prefixed `fetch:`), which the remote media
prefetch and the hashtag timelines of For You discovery use too: a fetch of a
post or of a reply's parent from a server behind it is not made — a `Fetch`
item is postponed until the breaker closes without spending a try
(`StreamQueueRequest::postpone()`), a cache item is left for the next attempt
without counting an error against it — a fetch that cannot reach the server
(a timeout, a refused connection) puts it behind the breaker, and an answer
takes it off. An answer that is no use (a 5xx, a redirect elsewhere) is an
answer about that address, not the server being down, and opens nothing. The
two are apart because the address of a fetch is often one another server
named — the parent of a reply, the object of a boost, an attachment — so any
server could otherwise name `https://mastodon.social:9/x`, let the fetch time
out, and hold back every delivery to `mastodon.social` for as long as it kept
doing so. Each stream-queue batch reads the table afresh.

And the **inbox no longer walks a whole thread inline**. That walk runs after the
response is flushed but while the FPM worker is still held, and each item can be
a fetch from a server that is slow or gone; at a million users' worth of inbound
traffic it is the pool. It does five items or three seconds, whichever comes
first, and leaves the rest to the stream queue that exists for it.

## What a poll costs

A client asks for the home timeline and the unread count every thirty seconds,
and the answer is almost always the one it already holds. Both carry an `ETag`
built from the newest id the viewer can see (`NotificationInboxService::unreadTag()`
for both unread counts, v1 and v2) — which changes exactly when the
answer does and costs an index-only read of the recipient rows: for the unread
count one descending range of the viewer's own, for the home timeline the same
windowed read the page makes, with a limit of one — so a poll that has not
changed is answered `304`. The sidebar's other two counts are tagged the same
way: the held requests (the policy's `summary`, `pendingTag()`: the newest
notification, the revision, the policy, the muted threads, the silenced accounts
and the day, since an account stops being new on its own) and the unread
conversations (`ConversationService::unreadTag()`: the newest direct message, the
revision, a per-account number moved whenever a conversation is marked read
or dismissed, and the notification policy's `stateOf()`, since a conversation the
policy holds is not counted). A newest id alone misses a row: a nid orders by its second first
and by chance within it, so a second notification or message in the same second
can sort below the first. So every row the three counts count moves a number of
its account's as it is written, in the same transaction (`StreamDestRequest`,
`TimelineRevisionService::NOTIFICATIONS` and `CONVERSATIONS`), and their tags
carry it. The home timeline's tag does not: its rows are a write per follower,
which is the fan-out it exists to avoid. What the held count reads when it does change is not the
notifications but who sent each (`StreamRequest::getNotificationSenders()`), over
the same lookback and judged by the same rules (`NotificationPolicyService::heldOf()`)
as the requests inbox, which lists what it counts. The web app's own polls — the timeline every thirty
seconds, the sidebar's three badge counts (unread activities, unread
conversations, held requests) every minute — only
run while the tab is visible: a hidden tab asks once when it is returned to,
and a server that keeps failing is asked less and less often, down to once in
five minutes, until it answers. The sidebar asks for its three counts in one
request, `GET /api/v1/social/badges` (`BadgeController`), whose `ETag` is the
hash of the three tags above — `NotificationInboxService::badgeTag()`, which
reads the parts of `unreadTag()` and `pendingTag()` once, and
`ConversationService::unreadTag()` — so an unchanged poll or push is a single
`304`; a change to any of the three recomputes all three. The notifications store
tracks independent request generations for each count and the policy notice.
A delayed poll cannot overwrite a newer per-field response or an optimistic
read/dismissal; responses started during the corresponding write are ignored
for that field, leaving the other counts usable, and that count is read once
more when the last write is through. An older answer still counts while the
newer request has not answered, so a failed one leaves no badge out of date. The three routes
stay for Mastodon clients and pages built before it. Without notify_push a
visible tab therefore asks about four times a minute: the timeline twice, the
badges once, and at most once each every two minutes the counts of the posts
on screen (only when there are some) and the For you reading signals (only
when there are some; whatever is waiting goes at once when the tab is hidden
or left, `interestTracker.js`'s `FLUSH_EVERY`). Media carries the stored
file's own tag, which matters because a timeline is forty to sixty pictures a
screen and each was a full Nextcloud boot.

The tag carries a second number: the reader's **timeline revision**
(`TimelineRevisionService`), one integer per account in its user config. The
newest id answers "has anything arrived"; everything else that decides what the
page holds is a decision the reader made — following or unfollowing an account,
blocking or muting one, adding a keyword filter, following a hashtag — and none
of those moves an id. Without it, a reader who unfollows a noisy account is
answered `304` on every poll and goes on seeing it until somebody else happens
to post: the page they are looking at is the one they just asked to change. The
number is incremented where those rows are written, so it moves whether the
change came from the web app, a Mastodon client or the inbox. What it
deliberately does not cover is somebody else deleting a post further down a page
the reader already holds — making that reach every follower's tag is a write per
follower, which is the fan-out this design exists to avoid, and the page is
revalidated when anything else changes.

The two json routes hand back a **`JSONResponse` rather than a `DataResponse`**,
and that is what makes any of it work. A returned `DataResponse` is rebuilt by
Nextcloud's default json responder, which merges the *fresh* response's headers
over the controller's — and every response's defaults include `Cache-Control:
no-cache, no-store, must-revalidate`. The header the route set was therefore
replaced on the way out, and `no-store` forbids the browser to keep the body at
all: it never sends `If-None-Match`, so the `304` was never asked for and the
whole thing was decoration, as the wire showed — our `ETag` and Nextcloud's
`no-store` side by side. The dispatcher rebuilds only a `DataResponse`, so a
route that builds the `JSONResponse` itself reaches the wire as it is.
`tests/Controller/PollCacheHeaderTest` pins both halves against the real
framework class. The media routes were never affected: a `FileDisplayResponse`
does not go through the responder.

The routes the sidebar reads on every page load — `/api/v1/custom_emojis`,
`/api/v1/trends/tags`, `/api/v1/instance`, `/api/v2/instance`, `/api/v1/lists`
and `/api/v1/followed_tags` — have no cheap version number to tag, and are
cheap to build, so they are tagged by what they say (`Revalidation::byContent()`,
a hash of the body and the paging `Link`) and go out the same way, as a
`JSONResponse` with `private, no-cache`. The server still builds the answer; the
body is not sent again and the browser keeps the copy it has.

With `notify_push` installed the client is told instead of asking, and the poll
interval drops from thirty seconds to five minutes; that is the single largest
reduction available to an administrator and it is one app install.

The page also carries **the first screenful of the home timeline** in its
initial state. Without it the first screen is a staircase: fetch the bundle,
mount, and only then ask the server — a second round trip and a full boot before
anything a person came to read is on screen. It is consumed once, and only by
the list it was rendered for. It is read by `ReaderFeedService`, as
the API route's page is, with the reader's feed rules and filters, which is both what keeps a muted word — and, for
a reader who asked, a post made with AI (`AiContentService`) — out of the one
screenful nobody asked the server for and what makes the seeded page byte for
byte what `/api/v1/timelines/home` would have answered.

**A ladder of sizes** is `social_video_rendition`. A stored video used to be one
file at whatever height it was uploaded at, so a reader on a phone on a train
downloaded the 1080p of it or nothing; a ladder is the same video written two or
three more times, smaller, plus a playlist that lets the player move between
them as the connection changes. It is also the shape PeerTube publishes, so a
laddered video reaches a PeerTube reader the way a native one does.

A rung is **one row and one file**. HLS normally means a directory of a few
hundred segments, which would be a few hundred rows and a few hundred objects in
the store; `-hls_flags single_file` writes each rung as a single fragmented MP4
and the playlist addresses each segment as a byte range into it, so a
forty-minute video is three files rather than a thousand — which is, not by
coincidence, exactly the shape PeerTube's own fMP4 output has. The playlist, a
couple of kilobytes of text, is kept in the row beside it with the media
filename replaced by a placeholder: the URI it has to carry is a route on this
server, which is not known when ffmpeg writes the file and changes if the
instance is moved.

Three things it is careful about. **Keyframes are forced onto the segment
boundary at every rung, with the same period** — without that ffmpeg cuts at the
next keyframe it happens to find, the rungs end up with different boundaries,
and a player switching between them stalls or skips. **It never upscales**: a
rung at or above the source's height is dropped rather than encoded, because a
480p video written out at 1080p is a bigger file of the same picture. **A
half-built ladder is torn down rather than published**, since a master playlist
advertising a rung whose file is missing is a player that stalls rather than one
that picks another; nothing is ever *replaced*, so the failure mode of every
step is "no ladder yet" and never "a video that 404s".

Off unless an administrator turns it on (`video_ladder`, with
`video_ladder_heights` for which sizes), because it is several ffmpeg encodes
per video on somebody's server. `Cron\Ladder` does one video every half-hour —
its own job rather than a step of `Cron\Transcode`, because a transcode is one
encode and a ladder is three, and a job that did both would have an
unpredictable cost per run with the transcoder waiting behind it. Ladders are
built from `video/mp4` only: a `.mov` goes through the transcoder first, and on
an instance with the transcoder off it gets no ladder, which is the honest
answer — there is no ladder to build from a file this server has decided not to
touch. A transcode voids whatever ladder was built from the old bytes, so
`replaceVideo()` resets the flag and the job rebuilds it.

It is served by uuid, never by row id: a ladder is the same video as the file,
so it must be no easier to reach than the file, and a route keyed on a small
integer would make a followers-only post's video findable by counting. Clients
see it as `hls_url` on the attachment — not one of Mastodon's keys, so a client
that does not know it plays `url`, which is the same video at one size — and
PeerTube sees it as a streaming-playlist `Link` with a `Link` tag per rung,
because PeerTube takes the resolutions from the tags rather than by fetching the
playlist and a link with no tags is one it accepts and then has no files for.

**How much video one account may keep** is `video_quota`, off by default. There
was a ceiling on how big one *file* could be and none at all on how many of
them one account could upload, so the only real limit was the disk — and the
administrator found out about it from the disk. It is checked once, in
`CacheDocumentService::saveFromTempToCache()`, which is the one place both an
upload and a fetched remote attachment pass through; a **fetched** one is
exempt, because charging somebody's quota for a video this instance chose to
cache on their behalf would be a limit nobody could explain. The **ladders are
exempt too**: they are made because an administrator asked for them, are
several times the size of the upload, and would turn a quota somebody was told
about into one several times smaller than the number they were given — but they
*are* counted in what an administrator is shown, because they are real disk.

Counted from the stored `size` rather than by walking the files, since this is
asked on every video upload. Rows written before that column existed carry `0`,
so `MediaUsageService` — already doing a `stat` per stored file on the daily
cron — writes the answer down as it passes, and the quota becomes accurate
after one pass rather than never. Who is holding what is a single grouped query
on the Storage card. **Where the files are is not a setting**: Nextcloud has no
per-app object store, and an app that offered one would be offering something
it cannot deliver; the card says whether the instance-wide `objectstore` in
`config.php` is in force, which is the supported way to put this elsewhere and
covers Aloha Social's appdata along with everything else's.

**What happens to a post somebody marked sensitive** is `SensitiveMediaService`.
PeerTube gives an instance three NSFW policies and lets a person override the
one their instance chose; this app had one, hard-coded. The three are the same
three, under **Mastodon's** names rather than PeerTube's — `show_all`,
`default`, `hide_all` — because Mastodon already has a field for exactly this
(`reading:expand:media`), every client that speaks this API reads it, and a
fourth vocabulary for the same three states would be one no client could act
on. `show_all` is PeerTube's *display*, `default` its *blur* (covered, the
blurhash showing, one press away — what this app has always done, and the
default so an upgrade changes nothing), `hide_all` its *hide* (not drawn, and
no button to draw it: opening the post is what it takes).

A **content warning is not subject to it**: the policy is about media somebody
marked sensitive, and a warning is an author saying something about the whole
post in their own words — a reader who asked to see sensitive media has not
asked to be shown past every warning anybody writes. An account's choice is
stored against its Nextcloud user rather than its actor, because it is a fact
about a person reading and not an identity other servers see, and **"follow the
instance" stays a state of its own**: it looks the same as choosing what the
instance currently does until an administrator changes the default, at which
point a settings page that could not tell them apart would have silently pinned
everybody to the old one. The effective policy travels in the page's own
initial state rather than behind a request, because it decides what the first
screenful looks like and a timeline that uncovered itself a moment after it
drew would be worse than either policy.

**Videos can be held for a moderator** with `review_videos`, the third rule of
the review queue beside a new account's first post and the spam rules. Unlike
the other two it is **not about the account**: a trusted account with a
thousand posts behind it is held by it too, every time, because what it is
about is the video — so it is asked before the "a moderator has already decided
about this account" gate that stops the others. A moderator's own video is not
held, for the same reason their first post is not.

**A forwarded report names the posts by the address the receiving server knows
them by.** A client reports a post by the id *this* API gave it — a snowflake
nid — and those were going into the `Flag` as they arrived. No other server has
ever seen them, so every forwarded report named one account the receiving
moderators could find and a list of numbers they could not: a report about an
account read as a complaint with no evidence, and a report about a **video**,
where the video is the entire complaint, carried nothing at all — PeerTube
resolves an abuse by the video's own address and would have found nothing every
time. `ReportForwardService` resolves each one through `social_stream` now, and
leaves out anything local: the statuses in a report about a remote account are
that account's posts, and one of ours in the list is a reply somebody picked up
by mistake.

**Bringing a channel over** is `PostImportService`, which already read four
networks' archives and now reads PeerTube's. Their export carries two halves of
the same data: `activity-pub/outbox.json`, whose `Video` objects name each
file by its address on the **old server**, and `peertube/videos.json`, whose
`archiveFiles` name the copy **inside the archive**. The second is the one read,
because an import that needs the server somebody is leaving to still be running
is one that stops working exactly when it is needed — and it states the privacy
as a number rather than leaving it to be read out of an audience, and carries
the title, the tags, the category and the licence, which is most of what a video
is.

Three kinds are refused rather than translated. A **private, internal or
password-protected** video is one its author decided not to publish, and there
is no audience here that means "the people who had the password". A **live** has
no recording to bring over; a saved replay is a video of its own and is exported
as one. A video with **no file in the archive** would be a page with nothing to
play — and an export taken without its video files is refused by name, because
the JSON alone is a catalogue and the run would otherwise report "nothing
imported" about a perfectly valid archive that was simply not the one to ask
for. The old instance's **view, like and dislike counts are not carried over**:
they are numbers about its readers, and a post here claiming four thousand
people had watched it on this server would be false.

**One video by its address** is the other half, as PeerTube has it: an export is
a heavy tool for a single video, and somebody who has lost their account on the
old server cannot take one at all while the video is still there to be fetched.
The fetched document has to be a `Video` that **names the address it was fetched
from**, which is the same evidence `SearchService::resolveStatus()` requires and
is what stops a redirect substituting one video for another; the tallest
playable file link is stored, and an HLS playlist is passed over, since storing a
list of segments on somebody else's server and calling it a video is not an
import. A video **already on this server** is refused — bringing a neighbour's
post over as your own is not an import, and it is the one case the server can
actually tell. What it cannot check is whether the video is *yours*: neither can
PeerTube's own importer, nor the archive import, which reads a file somebody
uploaded. What stands in for it is the same thing in both places — one
deliberate act, rate-limited, producing an ordinary post of the account that
asked for it, which moderation and reporting reach like any other.

**PeerTube's own client API** is `PeerTubeApiController` and
`PeerTubeApiService` — the same move the Pixelfed routes are, and for the same
reason: the official PeerTube app, Tubelab and Fedilab all exist and are good,
and a client somebody already has is worth more than one nobody has written.
PeerTube's API is not Mastodon's, so this is a **translation and not an alias**;
the shapes live in the service so that what one client is promised can be read
in one place.

Two things decide how to judge it. It is **read-only**: PeerTube's upload is a
resumable protocol with a transcoding state machine behind it, and a half-built
one that took somebody's file and lost it would be worse than none — comments
are read and not posted for the same reason the Pixelfed routes do not post,
that a client posting through them would go round the review queue the composer
goes through. And it is **gated on the domain root**: no PeerTube client will
ask under `/apps/social/`, because they all build `https://<host>/api/v1/…`
from the address a person types. Every route is correct and none is reachable
by a real client until this instance answers at its own root — item 1 of the
Mastodon compatibility list, a decision for whoever runs the server rather than
something this app can do to a Nextcloud.

Three translations are worth stating because each could have been faked. A
video's **uuid is the one this app already publishes on the wire**, so a video
seen through this API and the same video seen over ActivityPub carry one uuid
rather than two nothing can tell apart — and because that uuid is a one-way hash
of the post's address, a video is addressable here by its numeric id only, which
a client that lists before it fetches already has. A category or licence is
`{id, label}` with PeerTube's own id where the label names one of PeerTube's
fixed categories or licences (`PeerTubeService::CATEGORIES`, `LICENCES`), and
`{id: 0, label}` otherwise, as is a language: a guessed id is a client showing
the wrong category with confidence. And `total` on every list is the
size of **that page**, because these timelines are keyed on a cursor and have no
count to give — a number invented for the shape's sake is one a client would
draw a pager from.

`/oauth-clients/local` is the one place the two designs genuinely disagree.
PeerTube hands out one pair per instance, the same to everybody for ever; this
app mints a pair per client and hashes the secret, deliberately, so there is no
stored plaintext to hand back twice. A fresh registration is answered instead,
which is what the route is actually for — a client fetches a pair immediately
before logging in and uses it at once — and is exactly what a Mastodon client
does through `/api/v1/apps`.

**Playlists** are collections. PeerTube's `Playlist` is an ordered set of a
channel's videos with a title, a description and a visibility, which is what
this app already calls a collection — so it is stored as one rather than given
a table of its own, and appears as a tab on the channel's profile. **Read-only
and rebuilt**: it is somebody else's document and the document is the whole
truth about it, so what arrives replaces what was there — which is the only way
a video *removed* from a playlist can leave this copy. Only videos this
instance already holds go in one: a playlist naming forty videos nobody here
has seen is not a reason to fetch forty videos, and it fills in as the rest
arrives by following the channel. A playlist of nothing we hold is not stored
at all, because an empty page with a title on it is worse than nothing.
The playlist's owner (`attributedTo`) decides whose collection it is rebuilt
into, so it is held to the actor that sent it: the owner has to be that actor,
or a channel on the actor's server that names the actor in its own
`attributedTo` — which is how PeerTube publishes one, from the account and
attributed to the channel. An owner that is a local account, or is not known
here, is refused (`PlaylistService::checkOwner()`).

A document arriving a **second** time — a redelivery, an `Update` of the post it
hangs off — describes a file on somebody else's server and knows nothing about
the copy this instance made of it. Written as it arrived it *cleared*
`local_copy` and `resized_copy`, orphaning the cached file and breaking every
post that showed the picture until the background prefetch happened to fetch it again;
`DocumentInterface::keepWhatOnlyTheRowKnows()` moves the stored copies and the
row's key onto the incoming document first. That is a bug older than video —
every re-delivered Mastodon picture hit it — but a streamed row depends on it
twice over, since the key is what the media proxy is addressed by.

A remote picture is stored with an empty `local_copy` until it is fetched, and
the post's own copy of its attachments (the `attachments` column, the client
format keyed by the document's nid) says so, and the post is queued for its
media (`StreamQueue::TYPE_MEDIA`). When `RemoteMediaPrefetcher` or
`occ social:media:retry` fetches it later, `StreamRequest::updateAttachments()`
rebuilds that one entry from the document and leaves the post's other entries
as they were stored. The inbox fetches a delivered post's files before it
stores the post, so a client never reads it with an attachment that has no
`url`, but all of them together within one budget,
`Stream::INLINE_DOWNLOAD_SECONDS` (ten seconds): each request of a download,
redirect hops included, is held to what was left of it when the download
started (`DocumentInterface::save()`),
and an attachment whose turn comes after it is stored without its file for the
media queue. A sender would otherwise hold a PHP worker for as long as its
attachments take, each up to the ten-second federation timeout per redirect
hop, ten attachments a post, and with enough concurrent deliveries take every
worker of the pool. `StreamQueueService` defers the downloads of the posts it
fetches altogether: its inline pass runs inside the inbox request as well. The prefetch and the retry command allow the download `DocumentService::BACKGROUND_FETCH_TIMEOUT` (120
seconds, less when the run's deadline is nearer), which stays below the five
minutes after which another run would start the same download again; reaching
the origin keeps the ten-second limit. A remote timeline sync stores its posts
without downloading their attachments, and those posts are queued the same way.
The document routes (`/document/get`, `/document/public` and their `resized`
forms) still fetch a file nobody has fetched yet while the reader waits; with
the queue and the sweep ahead of them, that is the exception rather than the
way a picture first arrives.

When many posts arrive at once, as after moving an account here, the
background fetch needs a while, and a reader can reach a post before its
pictures. `MediaAttachment::asLocal()` therefore gives such a picture an
address of its own (`ArrivingPictureLink`, `/media/arriving/…`, signed like a
capability because rows are numbered), and opening it fetches the picture
there and then (`ArrivingPictureService`, through
`RemoteMediaPrefetcher::fetchNow()`). Browsers load pictures as they come near
the screen, so what somebody is looking at is fetched first. Such a request
holds a PHP worker while the origin answers, so it gets ten seconds and only
eight run at once on one web server (counted in the local memcache; without
one they are not counted). A fetch that did not work out keeps its claim on
the row for five minutes, so a server that is down is not asked again for
every reader. The address is stored in the post's `attachments` with the rest of the
entity, and `MediaAttachment::import()` drops it again: inside the app a
picture without a copy has no url. `MediaAttachment.vue` shows that the
picture is on its way and asks again by itself, four times within seven
minutes. Two pictures of one post can arrive at the same moment, so
`updateAttachments()` writes the list only over the one it was made from.
The sweep takes what posts carry before the profile pictures, for which it
keeps its last twenty seconds.

When a remote image is refused permanently, or its server no longer has it,
the post still arrives with an image placeholder. The local attachment response now carries `cache_error`:
`1` is over the size limit, `2` is an unsupported type, `3` could not be read
from the origin, and `4` could not be decoded. The placeholder exposes that
reason to assistive technology and on hover. Aloha Social does not load the origin
directly in a reader's browser, because that would bypass the instance's media
type and size checks. Permanent failures are intentionally skipped by the
background prefetch; `occ social:media:retry <remote_url>` clears the marker for
one uncached remote row and tries it again through the same checks. The
administrator can use that after changing a limit or when the origin recovers,
without causing every rejected attachment to be fetched on every cron run.

**The video is referenced, not mirrored.** Every other attachment is copied into
this instance's storage on the way in; a two-hour talk is not, and the row that
represents it carries `Document::COPY_STREAMED` in `local_copy` instead of a
uuid. That sentinel does two jobs: `DocumentInterface::save()` skips the fetch,
and the background prefetch never picks the row up, because
`getNotCachedDocuments()` only looks at rows whose `local_copy_prim` is empty. The
**thumbnail** is a second, ordinary document row — it is a few dozen kilobytes
and it is mirrored, which is what lets a video timeline be scrolled without
touching another server. Two rows rather than one: hanging the still off the
video row's `resized_copy` would have put one uuid on two rows, and
`getByCopy()` would answer with whichever the database felt like.

The attachment's url is rebuilt for the instance a reader is actually on, the
way the uuid links are (`MediaAttachment::onThisInstance()`): it names a cache
row rather than a copy, but it was written under whichever `overwrite.cli.url`
the inbox request ran under, which on many instances is not the address anybody
browses.

Playing it goes through **`GET /media/stream/{nid}`** (`MediaApiController::mediaStream()`),
which opens the origin and copies it to the reader a chunk at a time, storing
nothing. It exists because the page cannot point a `<video>` at the origin
directly — Nextcloud's content security policy says `media-src 'self'` — and
because widening that policy would also mean every reader who pressed play
announcing themselves to a server they never chose to talk to. The cost is that
this instance carries the bandwidth. What keeps the route from being an open
proxy is that it takes a **row id, not a url**: only a `social_cache_doc` row
this app itself wrote as streamed answers. Row ids are sequential, so
`DocumentService::streamedDocument()` also reads the row's post as the caller
(public posts only for an anonymous one) and answers a post they may not read
as an unknown row; the playlist routes go through the same check. The request still goes out
through `CurlService`, so the domain access list and the local-address refusal
apply as they do to every other outbound request. The reader's `Range` header is
forwarded and the origin's `206` comes back untouched, which is what makes
seeking in a long video cost nothing. The server's HTTP client is curl, which
receives a whole answer before the request returns, so a range is forwarded at
most `CacheDocumentService::STREAM_CHUNK` (8 MiB) long: a player's open-ended
`bytes=0-` gets the first chunk and a `Content-Range` naming the total, and asks
for the rest as it plays (`CacheDocumentService::boundedRange()`). A request
without a range is held to the download ceiling.

**Publishing one.** The other direction is the same shape written rather than
read, and it lives in the same class so the two halves cannot drift:
`PeerTubeService::asVideo()`. A **local** post whose attachments are exactly one
video is serialised as a `Video` — `name` (a title, derived; see below),
`duration` in the xsd form, `icon` for the poster, and `url` as the link list
with the web page and the file. Only the serialisation changes; the row stays a
`Note`, exactly as an incoming `Video` is stored as one.

Three things about it worth knowing:

- **`attachment` is published as well.** A `Video` carries its file in `url` and
  has no need of it, but every Mastodon-family server reads `attachment` and
  nothing else, and these posts rendered there with an inline player before any
  of this existed. Publishing both costs a few hundred bytes and is the
  difference between gaining PeerTube and trading Mastodon for it.
- **The title is derived**, because a `Note` has none and this app does not ask
  for one: the first line of the post, then the video's alt text, then the word
  `Video`. (`name` on a Note means the option a poll vote chose — see
  `PollService::handleIncomingVote` — so nothing reads *that*.) An explicit
  title field is the obvious next step and is not here yet.
- **Category and licence go out as PeerTube's own ids.** The composer takes
  them as free text; `PeerTubeService::categoryId()` and `licenceId()` find
  PeerTube's fixed id for what was typed (the English name, a common other
  word, a Creative Commons short form such as `CC BY-SA 4.0`, or the number)
  and the `Video` carries `{"identifier": "15", "name": "Science &
  Technology"}`, the shape PeerTube's validator requires. Text that names
  none of them is left off the `Video`, as PeerTube refuses a whole video over
  a malformed category.
- **There is one file rendition**: the stored file — the upload itself, or
  where the server has ffmpeg the H.264 MP4 the transcoder replaced it with —
  rather than one file per resolution. A shorter list than PeerTube publishes,
  the same shape, and a reader takes the best playable link it finds.

Which shape goes where is `publish_video_objects` (`ConfigService::videoObjectMode()`):
**`auto`**, the default, sends `Video` to PeerTube and `Note` to everybody
else; `on` sends `Video` to every server not known to be Pixelfed; `off` sends
`Note` everywhere and makes no channel. At queue time, `ActivityService::request()`
gives a host whose software the NodeInfo cache knows its own signed variant
(`FediverseDirectoryService::knownSoftware()`, `videoRepresentationOf()`); it
makes no network lookup in the post request. A row for a host nobody has
asked about is queued as the `Note`, and under `auto` the delivery job decides
just before it sends it (`ActivityService::settleVideoRepresentation()`, in
`manageRequest()` and the batched `deliverWave()`, after the breaker check):
`FediverseDirectoryService::lookupSoftware()` asks the host's NodeInfo through
`softwareName()`, which follows only the NodeInfo schema links of
`/.well-known/nodeinfo` (PeerTube lists its instance actor there too, FEP-2677,
which names no software), at most `LOOKUPS_PER_DELIVERY` hosts a process, and keeps the
answer in the shared `DurableCache` table for a week (no answer for a day),
since the delivery queue meets more hosts than the directory's own list holds.
A server is known by its authority (`InstancePath::getAuthority()`, the host
with its port when that is not the scheme's default), so a PeerTube on
`http://host:9000` is asked at `http://host:9000/.well-known/nodeinfo` and
remembered apart from the host's default port; the access list and the
own-host check go by the bare host.
A PeerTube host gets the post built again from the stored post and signed as a
`Video`, as `releaseHeld()` builds one, and the body is written back onto the
row (`RequestQueueService::releaseRequest()`) so a retry sends the same. The
inline delivery in the web request never asks: it leaves the row on standby
for the worker the token is handed to. A process with no lookup left
postpones the row by `SOFTWARE_LOOKUP_WAIT` rather than guess. Every variant
keeps the same post and activity IDs. The object endpoint
(`ActivityPubController::displayPost()`) answers PeerTube's fetch of the post
with the `Video` as well, chosen by the authority (host and port) of the
actor that signed the fetch, from the cache alone. The round trip — a published `Video` returning
through the reader in the same class — is covered by `PeerTubePublishTest`.

What is **not** done: `Audio` (Funkwhale), `Article`, `Page` and `Event` are
still read by `fillNoteLikeContent()` alone — title and link, no media. The
link includes a `Link` attachment's `href`, which is where a Lemmy link post
keeps the one thing it is about (it has no `url`); it is appended to the content
unless the content already links it, and the link preview is made from it. Nor are
there channels: a `Video` is attributed to the author's `Person`, where PeerTube
sends the `[Person, Group]` pair. Both are valid ActivityPub; only the second is
what PeerTube itself would send.

### Quote posts

A quote is a post that embeds another post rather than linking to it, and the
part that needs agreeing on is not the embedding — it is consent. FEP-044f, and
Mastodon 4.5 with it, treats a quote as something the quoted author grants, and
a quote without that grant renders as a bare link no matter what the quoting
server says about it. So the feature is a handshake, and this app is on both
ends of it.

**Quoting.** `Status::import()` reads a client's `quoted_status_id` (or `quote_id`), `PostService`
stores it on the post as `quote`, and the post is published straight away — the
author should not wait on somebody else's server. In the same step
`requestQuoteApproval()` sends a `QuoteRequest` to the quoted author's inbox
naming the quoting post as its `instrument`. Until an answer comes back the
quote's state is `pending`; a failure to even send the request is logged and
nothing more, because the post is already out. The answer is written onto the
post (`QuoteRequestInterface::approve()`), and then `QuoteApprovalUpdate`
sends the post again as an `Update` to the audience an edit reaches (the
stored instance paths, the followers where the post reaches them, a video's
channel followers): the servers that got the `Create` before the approval
otherwise hold it without `quoteAuthorization` and show the quote as pending
for ever. FEP-044f asks for it and Mastodon 4.5 does the same. It is not an
edit — `updated` stays as it was, which Mastodon reads as a refresh of the
quote — so the activity gets an id of its own (`#updates/quote-<ms>`,
`ActivityService::updateActivity()`'s `$serial`) rather than the last edit's,
which a peer would drop as a repeat. An `Accept` delivered twice changes
nothing and sends nothing. A withdrawal sends the same `Update` without the
stamp: a `Reject` after an approval, and the author taking back a local quote
of their post (`QuoteService::withdrawLocally()`), whose quoting post went out
with this instance's own stamp.

**Being quoted.** `QuoteRequestInterface::processIncomingRequest()` answers for
local posts. The request's `instrument` is read as an id whether it arrives as
one or as the quoting post inlined, which is how Mastodon sends it. The policy is `Stream::isQuotable()` — public and unlisted, yes;
anything narrower, no — which is the same rule `PinService::pin()` and
`BoostService::create()` apply, and for the same reason: a quote carries the
audience of the quoter, so a narrower post would reach readers its author never
addressed. It is also exactly what `interactionPolicy.canQuote` advertises on
our posts, and the two have to agree, because Mastodon offers its users a quote
button on the strength of the advertisement and shows them an error if the
request is then refused. A `Yes` is an `Accept` whose `result` is the URI of the
approval.

**Quoting a post of our own.** Then this server is the authority the request
would be addressed to, and there is nobody to ask: a `QuoteRequest` would be the
instance delivering to its own inbox and waiting for its own answer.
`PostService::applyQuote()` decides on the spot instead, by the rule a peer's
request is answered with (`Stream::mayBeQuotedBy()`, the quoter's accepted follow
counting for `followers`): a quote the author's policy does not allow is refused
with `InvalidActionException` (a **422** on the client API) before anything is
stored, and an allowed one gets its approval stamped onto the note before the
wire object is snapshotted, so the first delivery already carries it. An edit
that adds a quote goes through the same step.

**What a client is told.** The `quote` entity's state is read from the approval,
not from whether the quoted post happens to be in the database: `accepted` means
the author said yes, `pending` means no answer yet. Holding the quoted post
answers a different question — whether we *could* show it — and deriving the
state from that reported every quote as accepted the moment it was written,
including ones the author went on to refuse. An accepted quote whose post is
missing here, or closed to this particular reader, is still `accepted`, with a
null `quoted_status`; calling that `pending` would report the author as not
having answered when they have.

**A quote from another server.** Its `quoteAuthorization` is not believed:
any server can name an approval nobody gave. `QuoteAuthorizationService`
judges it in `NoteInterface` before it is stored (and again when an `Update`
changes the quote or the stamp; otherwise the state stays), as Mastodon 4.5's
`VerifyQuoteService` does:

- A quote of one of our posts is decided here, whether it came with a
  `QuoteRequest` or not: `accepted` when a `social_quote_grant` row says our
  author granted it — so narrowing the policy later takes nothing back —
  else by `Stream::mayBeQuotedBy()` as the policy stands, `rejected`
  otherwise. Mastodon decides a quote of its own posts the same way, which is
  also what makes a Pleroma, Akkoma or Misskey quote (`quoteUri`, `quoteUrl`,
  `_misskey_quote`, no request) of a post that allows it show, and one of a
  post whose author said `nobody` not.
- A quote of a post elsewhere that carries a stamp is stored `pending`, and
  `StreamQueue::TYPE_QUOTE_AUTHORIZATION` has the stream queue dereference
  the stamp after the inbox has answered (`verify()`, signed, served as
  ActivityPub). It approves the quote when the document is a
  `QuoteAuthorization` at the id it was fetched from, `attributedTo` the
  quoted post's author on the stamp's own host, with `interactingObject` the
  quoting post and `interactionTarget` the quoted post; a stamp not on the
  quoted post's host is never fetched. The answer is kept as the quote's
  state: `accepted`; `rejected` when the stamp is gone (404, 410); unchanged,
  so still `pending`, when it names something else, as Mastodon leaves it.
  The check waits for the quoted post (fetched by the same queue entry's
  token) and is retried while the stamp's server does not answer; behind the
  fetch breaker (`FetchHostBreaker`, opened only when the server could not be
  reached) it is postponed without spending a try, like a `Fetch`.
- A quote without a stamp stays without a state: `pending`, except that a
  quote of the quoting author's own post is `accepted` (FEP-044f, and
  Mastodon's fast track), read off the quoted post at export time. A legacy
  quote of somebody else's post on another server asked nobody and is not
  shown, which FEP-044f asks of a server implementing it and Mastodon does.

Rows stored before stamps were checked have a stamp and no state, and are
still read as `accepted`. A `Delete` of a `QuoteAuthorization`, FEP-044f's
revocation, is not handled yet.

**The approval.** That URI is `<quoted post>/quote_authorizations/<stamp>`,
where the stamp is the quoting post's id in base64url. Carrying the id rather
than a digest of it is what lets the endpoint be stateless: a peer that
dereferences the URI — Mastodon does, before it will render the quote inline —
gets a `QuoteAuthorization` document built from the stamp and the post's current
policy, with nothing stored in between. Deriving the stamp from the id also
means a request redelivered twice is answered with the same URI both times
instead of two approvals that disagree.

Answering from the *current* policy is deliberate, and it is the only way a
grant is taken back on this side. An author who narrows a post has withdrawn the
permission, and a peer that re-checks the approval finds the endpoint no longer
answering. Nothing pushes that news: statelessness has a price, and this is it —
approvals granted are not recorded, so there is no list of who to tell. A peer
that never re-checks goes on showing the quote. Withdrawal in the other
direction does arrive promptly: a `Reject` for a quote that was previously
accepted is applied as a revocation, the stamp comes off both the
`quote_authorization` column and the stored wire object so later deliveries stop
claiming an approval, and the client sees the quote's state as `revoked` rather
than `rejected`.

**On the wire.** `quote` is FEP-044f's name and what Mastodon 4.5 reads first;
`quoteUrl` and `_misskey_quote` are emitted beside it for the servers that
predate the FEP. `quoteAuthorization` carries the approval once there is one.

### Whole conversations

A reader opening a post sees its whole conversation, wherever the replies
were written: not only the ones this server received because somebody here
follows their author. For a signed-in reader (an anonymous caller gets what
is stored, so it cannot make this server fetch from others),
`StreamService::getContextByNid()` asks
`RemoteFetchQueue::fillThread()` for the conversation's first post and for
the one opened, at most every ten minutes per post, for a post from another
server or a public one of this server's (which other networks read too), and
`Cron\FillThread` hands it to `ThreadService`. Opening the thread also reads
the first page of replies inline from its network under a shared three-second
network budget; the background fill continues paging and following replies
deeper into the conversation, with one budget of 150 replies:

- `ActivityPubThreadSource` reads the conversation's `context` collection
  when the post names one (FEP-7888; Mastodon 4.5 serves it at
  `/contexts/{account}-{status}`): its first four pages, at most 150 posts
  looked at, each one this server does not hold fetched as below and counted
  against the same budget. It is flat, so it reaches replies deeper than the
  climb below. A `context` that is not an `http(s)` address (a tag URI), or
  that does not answer with a collection — Pleroma and Akkoma name
  conversations nothing serves as one — is not a failed read: the `replies`
  path is taken instead. Otherwise it reads the post's `replies` collection as its
  server described it, a few pages, fetches each reply this server does not
  hold from its own server (`StreamQueueService::fetchNow()`, held to the
  same fetch breaker as the queue), and the replies of those in turn, three
  levels deep. The inline read is limited to 20 direct replies and passes its
  remaining timeout to both collection and post fetches; additional pages and
  replies stay on the existing background path. A failed collection or reply
  fetch keeps any replies already stored, marks the visible read incomplete,
  and lets the next context poll retry after five seconds instead of caching
  the partial result as a successful read;
- `Atproto\Reader\BlueskyThreadSource` asks the AppView for the thread
  (`getPostThread`) of a post that is on Bluesky — read from there, or
  written here and published — and stores each post as any Bluesky post is
  stored, parents first.

Opening a conversation also asks this source inline with a three-second
timeout, guarded by a per-post lock. Each returned root and continuation is
checked against the requested AT-URI before it can be stored. A missing,
unrecognized, or mismatched `thread` view is a failed read, so the queued fill
remains available; an explicit `notFoundPost` or `blockedPost` is a valid
empty result only when it names the requested URI. Bluesky caps the
standard `getPostThread` reply depth at ten. On both inline and background
reads, every returned post is checked against its `replyCount`; if a node has
fewer visible direct replies than that count, the AppView's V2 thread view is
tried with that node as the anchor, with the specced cursor-paged post search
as fallback. This applies to nested comments as well as the opened post, and
all inline fallback reads share the same three-second budget. Unfilled
branches remain pending for the background fill. A successful read also
queues a background fill when it reached the ten-level limit and a deeper
branch remains; that fill follows such branches, each with its own bounded
request, up to twenty continuation reads and the shared 150-new-reply budget.
A timeout or missing branch does not discard replies already stored. Local
posts still queue the background fill as well, since their Fediverse replies
may not yet be known here.

The page is never held up by another server: the answer says so with
`X-Social-Thread-Filling`, and the web app asks once more a few seconds
later. Nothing in what a reader sees says which network a reply came from.

### Who liked, boosted or quoted

The same idea as whole conversations, for the reactions to a post: the
lists of who liked it, who boosted it and which posts quote it are the
ones from here and the ones from wherever the post lives, merged, with
nothing to tell them apart. `InteractionService` asks each network the post
is on (`InteractionSource`) in the background (`Cron\FillInteractions`,
queued by `RemoteFetchQueue::fillInteractions()` at most every ten minutes
per post and kind). Opening a reaction or quote list first asks supported
sources inline with a three-second timeout and a per-post-and-kind lock, then
returns fresh actor ids or stored quote posts and queues profile resolution
for avatars not cached yet.
The five-second shared freshness marker bounds duplicate work from concurrent
or rapidly repeated requests; failures fall back to the background queue:

- `ActivityPubInteractionSource` reads the post's `likes` and `shares`
  collections as its server describes them — Mastodon lists only the
  number, other servers name the accounts — and has the accounts not
  cached here fetched (`RemoteFetchQueue::resolveActors()`);
- `Atproto\Reader\BlueskyInteractionSource` asks the AppView
  (`getLikes`, `getRepostedBy`, `getQuotes`) for a post that is on Bluesky,
  checks that the returned subject URI matches the post it asked about,
  caches each account as it is found and stores each quoting post. A
  mismatched or malformed answer is a failed read, so it cannot replace the
  last complete reaction list and is retried through the background queue.

Who reacted is kept an hour in the durable cache's table (`DurableCache::setShared()`, which the cron and the web server share even where APCu is the only memcache), not as actions: the
counts on a post, and the notifications, stay what they were. Quoting
posts are stored as posts, so the quotes list reads them like any other.
The answers say `X-Social-Filling` while the read was just asked for.

### Who follows an account, and whom it follows

The same idea for the followers and following lists of an account on
another server: the follows this server knows come first, as always, and
after them the ones the network the account lives on lists, with nothing
to tell them apart and nobody twice. `FollowListService` asks each network
the account is on (`FollowListSource`) in the background
(`Cron\FillFollowLists`, queued by `RemoteFetchQueue::fillFollowList()` at
most every ten minutes per account and direction, for a signed-in reader):

- `ActivityPubFollowListSource` reads the actor's `followers` or
  `following` collection as its server describes it, at most four
  documents (the collection and its first pages), and has the accounts not
  cached here fetched (`RemoteFetchQueue::resolveActors()`). A server can
  keep the lists to itself: Mastodon's "hide your social graph" answers the
  collection and refuses its pages (401/403), others give only
  `totalItems`; either is a hidden list, and a hidden list is empty here
  too, the follows this server knows included — what Mastodon itself does;
- `Atproto\Reader\BlueskyFollowListSource` asks the AppView
  (`app.bsky.graph.getFollowers`, `getFollows`, up to three pages and 100
  accounts) for an account on Bluesky, caches each account as it is found
  (`BlueskyActorService::store()`), and names one of this server's own
  accounts by its local id (`LocalRecordResolver`). Bluesky has no hidden
  lists.

What a network listed is kept an hour in the durable cache's table
(`DurableCache::setShared()`, `social.followlists`). The routes
(`AccountApiController::accountFollowers()`/`accountFollowing()`) page the
follows known here by their ids as before; the last of those pages is
filled up with the listed accounts, and a page that reaches into them is
continued by the `max_id` of its last account, which the service finds
among the listed ones. A page asked for with `min_id` or `since` is the
follows known here alone. The answers say `X-Social-Filling` while the read
is queued and its shared result cache has not been written yet; the web app
polls the first page every two seconds for up to thirty seconds. Accounts
named by an ActivityPub collection that are not cached or do not yet have a
local account id are queued for resolution, and the page remains in the
filling state until they can be shown. An account of this server's own is
unchanged.

### Counts where a post lives

A post from elsewhere arrives with the likes, boosts and replies it had at
that moment, and nothing tells this server when they change: a `Like` of a
remote post travels to that post's server, and a Bluesky post read off a
feed is stored once and never re-read. So the counts of the remote posts
people look at are asked for again, one concept with a source per network
(`Service\Counts\CountSource`):

- `ActivityPubCountSource` reads the post's document at its `id` and takes
  the `totalItems` of its `likes`, `shares` and `replies` collections
  (`Stream::statedCount()`), twenty documents a round. If an origin gives a
  collection URL without an inline total, those collection URLs are fetched
  together in a second round. Mastodon's `quoteCount` extension is retained as
  the quote total. Requests to origins have a five-second timeout; an answer
  naming some other document, or none — a post deleted at its source among
  them — leaves what is stored. An answer with no usable counter is not
  treated as fresh during an interactive read, so the background path can retry;
- `Atproto\Reader\BlueskyCountSource` asks the AppView's `getPosts`, 25
  posts a call (`PostStore::postViews()`), for `likeCount`, `repostCount`,
  `replyCount` and `quoteCount`; a post is deleted as `DeletionSweep` deletes
  it only when the AppView explicitly returns `notFound`. Every requested URI
  must occur exactly once in the response; a missing, duplicate or malformed
  entry leaves the whole batch untouched and keeps the deletion cursor in
  place for another attempt. A blocked placeholder is kept;
- `Atproto\Reader\BlueskyPublishedCountSource` does the same for a post of
  this server's own that is also a record on Bluesky (see **A local post's
  counts on Bluesky** below).

`CountService::seen()` is called with what a page serves — a status
(`StatusApiController::statusGet()`), a conversation
(`StreamService::getContextByNid()`) and every timeline page a client reads
(`StreamService::getTimeline()` in the local format, `visiblePosts()`, the
list timeline) — and queues background reads. `seen()` keeps reporting a page as filling while any count remains due, even when the durable queue has already deduplicated that request. Timeline, profile and list responses carry `X-Social-Filling` during that period; the web app re-requests the page with a fresh URL so an ETag cannot turn the count refresh into a `304`, and stops polling when the worker stamps the new counts. Opening a post also attempts a
per-post locked refresh with a three-second network budget; concurrent viewers
reuse that attempt, and an unavailable or incomplete answer falls back to the
background queue without marking unknown numbers fresh. A status response that
reports `X-Social-Filling` is read again with bounded exponential backoff, at
most ten times, so a background result that lands after the initial request is
merged into the open post. Timeline pages use the same filling signal with bounded backoff and
a cache-busting query value, so unchanged ETags cannot hide newly stored counts.
A boost stands for the post it boosts, direct messages are skipped,
and so is a local post unless a source
supports it (one that goes to Bluesky, `Publisher::goesToBluesky()`), and a
post is due when its `counts_at` is older than a quarter of an hour while the post
is less than a day old, six hours after that. The due ones are handed to
`RemoteFetchQueue::refreshCounts()`, which stamps each post in the durable
cache for its interval (so a post is queued at most once per interval
however many pages show it), takes at most twenty a call and queues
`Cron\RefreshCounts` jobs with the ids. The job re-reads each post, skips
the ones no longer due and hands the rest to the network each lives on
(`CountService::refreshPosts()`); a post no source answers for is stamped
all the same. The cron's pass over the posts nobody looked at
(`RemoteCountService`, every two hours, fifty a pass) goes through the same
`refreshPosts()`, so a Bluesky post there is asked of the AppView rather
than fetched as an ActivityPub document from bsky.app. It takes the remote
posts of the last seven days (`PUBLISHED_WINDOW`, which MySQL and PostgreSQL
find through the `published_time` index) that are due, never asked first and then the one asked longest ago
(`StreamRequest::getRemoteStreamsDueForCounts()`); a boost is left out, as it
has no counts of its own. An older post is asked about when somebody looks at
it, and `occ social:counts:refresh --force` asks about every remote post. A post
whose server answers 404 or 410 is stamped thirty days ahead
(`CountWriter::stampGone()`, `GONE_FOR`), so neither the pass nor a reader
opening it asks again before then; `CurlService::retrieveObjectsMany()` reports
each answer's status beside the documents for that. The same pass takes
up to fifty more of this server's own posts of the last seven days that have
a Bluesky record (`StreamRequest::getPublishedStreamsDueForCounts()`, a join
on `social_atproto_record`); an older one is asked about when somebody looks
at it.

Posts on a reader's screen have a faster path, and it reads counts only.
`TimelineList` watches its entries with an `IntersectionObserver`; once
scrolling has rested for a second and a half it asks for the counts of the
non-direct posts that came into view, and every two minutes after that for the ones
still on screen, never the same post twice within 110 seconds
(`COUNT_REFRESH_MS`, `COUNT_REASK_MS`). There is no scroll handler and no layout read per scroll
event. The request is one `GET /api/v1/social/status_counts` with up to twenty
ids (`StatusApiController::statusCounts()`, the store's `refreshCounts()`):
each id is resolved through the same `getStreamByNid()` visibility check as a
status, and the answer is the five numbers of each, written onto the statuses
the store already holds. It records **no view**: a post scrolled past has not
been read, so it writes no `social_stream_view` row and sends no `View` to a
PeerTube origin. `TimelineSinglePost` opens its post with
`GET /api/v1/statuses/{nid}?force_counts=true` — the one read that counts as
opening it — and then polls the same counts route for that post every thirty
seconds while the page is open.

`CountService::refreshVisibleMany()` asks a post's network when its counts are
older than its **on-screen window**, which grows with the post's age
(`CountService::VISIBLE_WINDOWS`, `visibleInterval()`):

| Post age | Window |
|---|---|
| under 15 minutes | 10 s (`VISIBLE_INTERVAL`) |
| under 1 hour | 30 s |
| under 6 hours | 1 minute |
| under 1 day | 5 minutes |
| under 1 week | 15 minutes |
| older | 1 hour (`VISIBLE_OLD_INTERVAL`) |

A new post's numbers move by the second and an old one's hardly at all, so a
three-day-old post on a hundred screens costs its origin four reads an hour,
not one per reader per poll. Each window is shorter than the background interval
for the same age, so a post on screen is never fresher in the background than
in view. The due posts of one request are claimed with a per-post lock
(`social-visible-count-…`; a post another request holds is left to it and
reported pending), read again, and handed to their networks together — one
call per source, within the three-second interactive timeout — so twenty posts
on screen are at most one ActivityPub round and one AppView `getPosts`. A post
just read is marked in the durable cache for its window, so other readers'
requests within it are answered from the row. A post the network did not answer
for (`CountSource::refresh()` says how many, and the row's `counts_at` says
which) gets the forced background retry at `VISIBLE_INTERVAL` and the response
carries `X-Social-Filling`.
`StatusApiController::statusGet()` uses the same window for a single status
(`refreshVisibleIfDue()`), and `force_counts=true` bypasses it for a detail-page
open. Both inline reads are for a signed-in reader only: an anonymous caller of
`statusGet()` gets the background queue (`seen()`) and `force_counts` is
ignored, and an anonymous caller of `statusCounts()` gets the stored counts, so
nobody can make this server fetch from another on demand. A failed or timed-out read leaves stored counts untouched and queues the
normal background retry; the follow-up status read is read-only, so it cannot
start another slow request. This keeps reader-facing counts independent of
Nextcloud's cron cadence; posts outside the viewport still use the queued
background path above. The visible reaction lists (`InteractionService`) stand
for the same window after a read. Bluesky thread reads use the same
three-second timeout and per-post lock, and failed reads remain eligible for
the background thread queue. When a response says counts or a conversation are
still being filled, the client checks again after three seconds while the
reader stays on the page.

`CountWriter` stores an answer: the origin's total less what is counted here
into `remote_likes`, `remote_boosts` and `remote_replies` — only those keys,
by the compare-and-swap `StreamRequest::changeDetails()`, so an edit's
mentions or a refused quote stored meanwhile stay — `counts_at` set, then
`StreamRequest::recount()` for the columns (see **The counters are
columns** below), so every reader — the client and Mastodon APIs alike —
sees the new numbers. No notification is made and no action is touched.
The last-asked time is the `counts_at` column the cron's pass already kept,
not a new table; `Stream::getCountsAt()` carries it to `seen()` with the row.

#### A local post's counts on Bluesky

A post of this server's own that went to Bluesky is a record in its
author's repository, and a like, repost, reply or quote of it there is a
record in somebody else's. A PDS is never told of those; this server hears
of them only through the author's notifications (`NotificationPoller`), and
one that poll misses — downtime, a gap longer than its page, the request
ceiling — is never counted. So `BlueskyPublishedCountSource` reads the
record's `likeCount`, `repostCount`, `replyCount` and `quoteCount` from
`getPosts`, 25 records a call, and keeps only what the AppView counts that
this server does not hold.

The AppView's totals overlap what is held here, and only part of it.
`AtprotoRepoRequest::countHeldOnBluesky()` counts that part in one query:
the likes and boosts in `social_action` whose actor is a bsky.app account
(what `NotificationPoller` took in), the replies and quotes in
`social_stream` whose id is a bsky.app post, and the likes, boosts, replies
and quotes of local accounts that have a record in their repository here
(`local_id_prim` = the action's or post's `id_prim`, the collection matching
— `InteractionPublisher` writes a like or boost there, `Publisher` a reply
or quote). A like from the Fediverse, or by a local account not on Bluesky,
is in neither. `CountWriter::writeBeyond()` stores `max(stated − that part,
0)` as `remote_likes`, `remote_boosts`, `remote_replies` and
`remote_quotes`, and `recount()` adds everything held here, as for any
post. A post whose notifications all arrived therefore has nothing beyond,
and shows exactly what it showed before; one the poll missed a like of shows
it one higher, in the columns, in the `details` copy the Mastodon and
client APIs read and on the statistics page, which sums those. The floor at
zero takes care of a like the AppView has not indexed yet, and of a like
undone on Bluesky that is still held here. A count the AppView does not
state keeps the half already stored. No `atproto` block is written on a
local post, and nothing is notified: the people behind those likes are
unknown here.

An author whose presence on Bluesky is switched off
(`IdentityService::activeForActor()` is null), or whose identity is not the
repository the record is in, is not asked about; the post is stamped and
keeps what it has. So is a post without a record, or one the AppView does
not return.

Quotes are a fifth counter beside the four: `count_quotes`, recounted
(`StreamRequest::recountQuotes()`) where a reply's parent is — a quoting post
saved, synced or deleted — from the posts held here that quote it, found by
`quote_prim`, the indexed hash of what a post quotes (`quote` is TEXT, which
no index covers); `remote_quotes` is the origin's half, which Bluesky's
`quoteCount` fills. For the posts stored before, the upgrade queues
`Cron\BackfillQuotePrims`, which hashes every stored quote and then queues
`Cron\BackfillQuoteCounts` to recount each post held here that is quoted. The status entity carries it as Mastodon 4.5's
`quotes_count`, hidden with the other numbers for a reader who hides them.

A page that queued a refresh says so: `GET /api/v1/statuses/{nid}` with
`X-Social-Filling`, a conversation with the `X-Social-Thread-Filling` its
background read already uses. The web app reads the post, or the
conversation, once more six seconds later (`fetchStatus()`,
`refetchThreadLater()`), so the new numbers appear without a reload; a
timeline page is not read again, and shows them when it is next loaded.

### Hashtags and searches beyond this server

A hashtag's timeline and a search of posts are answered, as before, from
what this server holds — and the first page of either also has the posts
beyond it read in the background (`RemoteFetchQueue::fillPosts()`,
`Cron\FillPosts`, `PostDiscoveryService`, at most every ten minutes per
hashtag, and per search and reader). Each network is a `PostSource`:

- `FediversePostSource` asks the public hashtag timelines
  (`/api/v1/timelines/tag/{tag}`) of up to five Mastodon-speaking servers
  this one talks to (`FediverseDirectoryService::sources()`), and fetches
  each post from its own server (`StreamQueueService::fetchNow()`), so what
  is stored is what its author's server says, never a peer's copy. The
  fediverse has no public search of posts, so a search is not asked of it;
- `Atproto\Reader\BlueskyPostSource` asks the AppView's `searchPosts`,
  newest first, as the reader where they are on Bluesky.

What is found is stored like any arriving post, indexed for the search as
it is stored, so the timeline and the search simply have it the next time.
The answers say `X-Social-Filling` while the read is new.

**Followed hashtags** are read the same way without anybody looking:
`Cron\FillFollowedTags`, every quarter of an hour, runs
`Service\Discovery\FollowedTagsFill`, which takes the hashtags somebody here
follows, each once, ten a run, never read first and then the one read
longest ago (`FollowedTagsRequest::dueForFill()`, from
`social_followed_tag.filled`), and asks every `PostSource` for each
(`PostDiscoveryService::fillTag()`, as nobody in particular). Bounded so a
popular tag cannot flood a timeline: at most 20 posts a tag from each
network a run, only those written since the tag was last read (less ten
minutes, for a post a network shows late) and never any older than two
days, which is also all a first read goes back; a Fediverse status is dated
by its `created_at`, a Bluesky post by the earlier of its record's
`createdAt` and the AppView's `indexedAt`. A tag a page has just had read
shares the ten-minute throttle (`RemoteFetchQueue::claimPostsFill()`) and
waits for the next run. What an administrator has turned off holds: with
Bluesky off for the instance, `BlueskyPostSource` asks nothing, and the
servers asked are the directory's.

Nothing is written for the home timeline. Its followed-tags half
(`StreamRequest::followedTagNids()`) is a join at read time of the post's
stored tags (`social_stream_tag`) with the reader's followed tags, limited
to posts addressed to the public collection — and a post read from Bluesky
is stored addressed to it, its hashtags as tags (those in the text and the
record's `tags` beside it, which Bluesky's search finds a post by too). So a
stored post is in the home timeline of everybody following one of its tags,
and blocks, mutes, silenced accounts and keyword filters apply to it as to
any post there.

### Hidden replies

The author of a thread's first post may hide any reply in it, wherever it
was written (`HiddenReplyService`, the `hide_reply` status action). The ids
are kept on that first post (`Stream::getHiddenReplies()`, the newest 300,
as many as a Bluesky threadgate holds); a conversation read here leaves
them out and counts them (`X-Social-Hidden-Replies`), or marks them
`hidden_by_author` when the reader asks for them, and the web app shows
them behind a button. A thread that is on Bluesky lists them in its
threadgate (`hiddenReplies`, rewritten by `Publisher::updateGates()`), so
every AppView hides them too; a Bluesky author's `hiddenReplies` are kept
the same way when their thread is read (`PostStore::rememberHiddenReplies()`).
The fediverse has no such list, so a fediverse server shows the replies
it holds.

### Who may reply

The author of a post written here says who may reply to it: everybody (the
default), nobody, or any combination of their followers, the accounts they
follow, the accounts the post mentions and the members of up to five of
their lists (`Stream::normalizeReplyRule()`, kept in the post's details as
`reply_rule`, e.g. `followers,list:12`, so no column is needed). A reply is
let through when any part lets it through; a list's members are checked as
they are now, and snapshotted for what other servers are told
(`ReplyRuleService::snapshotListMembers()`). `ReplyRuleService::refusal()` is the
one rule, applied wherever a reply comes from: `PostService` refuses one
written here with the reason before anything is sent, and `NoteInterface`
does not keep one that arrives from another server or from Bluesky. The
author always may. A follow counts once it is accepted.

The rule goes out with the post: to peers as
`interactionPolicy.canReply.automaticApproval` (GoToSocial's field, which it
holds its own users to; stated for "everyone" too, as the public collection,
beside `canLike` and `canAnnounce`, because GoToSocial reads a clause a server
leaves out as one it does not enforce — `Stream::exportInteractionPolicy()`), to Bluesky as an `app.bsky.feed.threadgate` under the
post's key (`RecordMapper::threadgate()`, a rule for each part). Any rule but
everybody also goes out as Pixelfed's `commentsEnabled: false`, defined in the
document's context (`Stream::wireContextTerms()`), since Pixelfed reads nothing
narrower; an incoming `commentsEnabled: false` reads as a `canReply` that names
nobody, mentioned accounts included (`Details::COMMENTS_DISABLED`). A list a rule
names is published as a Bluesky curate list (`Atproto\Publisher\BlueskyLists`,
`app.bsky.graph.list` and a `listitem` for each member with a Bluesky identity),
kept in step as members are added or removed and withdrawn with the list, so
the threadgate's `listRule` can name it; it stays published while a
threadgate names it, even when the list is private. A change later
(`PUT /api/v1/statuses/{nid}/interaction_policy` with `reply_policy`) is
forward-only, like the quote policy: replies already made stay. It
re-snapshots the stored source, as the quote policy does, and rewrites the
threadgate in one commit (`Publisher::updateGates()`), which a quote-policy
change now uses for the postgate too.

### Bluesky custom feeds and lists

`Atproto\Reader\BlueskyFeeds` reads `getFeed` and `getListFeed` as the
viewer and filters posts they cannot see. An AppView page may contain only
hidden posts and still include a continuation cursor, so an empty visible
page does not itself end the timeline. The reader follows up to ten empty
pages, keeping a separate short-lived retry cursor if that bound is reached;
the next request resumes from that cursor and a repeated remote cursor is an
error. Visible-page cursors remain keyed by viewer, feed and last visible
post in `DurableCache`, with its database fallback when no memcache is
configured.

### Bookmarks, here and on Bluesky

`Atproto\Publisher\BlueskyBookmarks` keeps a person's bookmarks in step with
Bluesky apps signed in here. `getBookmarks` reads the local bookmark timeline
and includes the posts that have a Bluesky record. Their AppView previews are
fetched in groups of at most 25, including authenticated reads, while the
response keeps the local bookmark order and pagination cursor. A failed group
leaves its entries as `notFoundPost` placeholders and does not prevent the
remaining groups from being read.

`Atproto\Publisher\BlueskyThreadMutes` keeps local conversation state and
Bluesky's private thread-notification preference in step. An accepted mute or
unmute from a signed-in Bluesky app resolves its AT URI with
`LocalRecordResolver::postId()`, mapping this instance's mirrored record back
to the Social post id before updating the local conversation root.
`ActionService` sends the same operation to Bluesky when a person changes the
mute in Social; `PostRefs::strongRef()` finds the root's AT URI even when the
stored post id is a local Social id. Posts remain visible while notifications
are suppressed. An uncached root has no local thread state to update.

### Web direct-message recipients

A post's New direct message menu action and a signed-in non-self profile's New direct message action open Messages with the account's exact local Account ID; no post ID, audience or mentions are carried across. The inbox reuses only a one-to-one chat with that account, never a group containing it. The web Messages composer passes `direct_recipients` to status creation as account IDs, resolved against cached canonical actors. Text mentions outside that list are not addressed. An explicit reply must be direct and match the direct parent's participants exactly; ordinary Mastodon mention-based posts and replies are unchanged. Direct conversation walks stop at public (or other non-direct) ancestors, including when a legacy stored root mistakenly points at a public post. Only direct descendants can join a conversation; viewer recipient filtering still applies. General public thread walks are unchanged.

### Direct messages with Bluesky

An explicit native chat request (`bluesky_chat: true`, `direct_recipients`) supplies raw text and canonical native recipient IDs. The server verifies identity, configured chat availability, local account and administrator blocks, length, and membership of any mapped parent before storing it. It refuses mixed networks and new native groups, rather than silently splitting audiences. A stored native message bypasses ActivityPub delivery and queues the native job; a mapped reply addresses the original chat ID, not a new conversation. Explicit native chat sends and retries use their own message-only `AtprotoChatPublish` queued job. The companion interactive-worker change can claim these jobs continuously when the worker is active; otherwise the ordinary Nextcloud cron runs them. The chat sender verifies the exact current upstream member set before accepting/sending, requires a returned remote message ID and preserves intentional text mentions. Failed or exhausted delivery is remembered; status decoration uses one batch query for acknowledged native messages, and only exposes state to their sender. A historical incoming group stored only with its locally addressed recipient may lack the authoritative participants; the reply is refused safely rather than addressed to the wrong one-to-one chat. Generic native message edits and deletes are refused, not pretended to have changed the remote message; conversation dismissal remains unchanged. Legacy Mastodon clients keep mention-based semantics.

A native chat send records a fingerprint of the accepted sender DID on the stored stream. The queue checks it again before any upstream conversation call; a changed or unrecorded identity is a permanent failed send, never silently redirected to the newly linked account. Native messages queued before this field existed fail safely; the sender can start a new message. A locally authored native parent with a different or unrecorded sender fingerprint cannot be reused for a reply. The original source text is kept before HTML formatting, and an existing conversation ID verified during acceptance is retained separately from its send acknowledgement, so a group reply to a queued message does not create another group. Membership is verified again at delivery. Native retries keep the remote last-message boundary observed before the first send; a missing last-message field requires a single-message history read first. Recovery reads at most three pages of 100, never adopts an older identical message, and refuses to resend when the boundary is missing or matches are ambiguous. Older native attempts that lack a boundary fail without automatic resending. The upstream API has no idempotency key, so an identical message sent independently by the same account after this boundary may still be indistinguishable from an accepted attempt. Explicitly addressed ActivityPub messages keep their selected audience and transport paths on edit; changing the reply target or adding a quote is refused. The local status field `direct_reply_participants` reflects the author and visible addressing targets rather than textual mentions; it does not expose blind recipient identities.

A conversation with somebody on Bluesky is a conversation in Messages like
any other. Bluesky keeps direct messages on its chat service, not in
repositories, so `Atproto\Chat\ChatPoller` (a step of `Cron\AtprotoSync`)
reads each account's chat log as the account (`AppViewClient::chatAs()`,
cursor in `social_atproto_chat_cursor`), and `ChatStore` stores each message
somebody else sent as a direct `Note` from them to the account, naming it,
through `PostStore::storeMessage()` — the import path every post takes, so
the dest rows, the notification, push and the unread count follow as for
a Fediverse message. A message is stored once, under its sender's id, so
when a second account here is in the same Bluesky conversation its read
finds the message stored and adds the account to its recipients
(`StreamDestRequest::addDirectRecipient()`); it gets no notification of
its own. Each message answers the newest one of its Bluesky
conversation, received or sent from here (kept with
`DurableCache::setShared()`), so `ConversationService`, which groups direct
messages by the thread they are in, shows one conversation. A direct
message written here is queued by `AtprotoPostListener` as an
`AtprotoPublish` `message`, and `ChatSender` sends it to its recipients on
Bluesky in their conversation (`getConvoForMembers`, `sendMessage`), while
the Fediverse recipients get it over ActivityPub as before. The attempt is
recorded before it is sent, and a retry of the job looks for the message
among the conversation's 100 newest (`getMessages`) before sending it
again, as its first attempt may have sent it without recording it. Opening
Messages wakes the account's next read (`ConversationService::getPage()`).

On the first sync, the poller follows the cursors from `listConvos` and
`getMessages` until it has found the conversation's reported `unreadCount`
of incoming messages, or the history ends, in which case what was found is
imported and the conversation is complete. Messages sent by the account in
that range are retained too; deleted-message views count toward the unread
boundary but are not recreated as content. An incomplete page or a failed
local write leaves the initial cursor uncommitted so the idempotent backfill
can retry; a message whose sender Bluesky no longer knows is passed over.
Incremental `getLog` is a revision-based batch, not a paged API: each
returned event is handled before its revision counts. An event that can
never be handled — an unknown or incomplete record, a sender Bluesky no
longer knows — is logged and passed over. Any other failure saves the
revision of the last event handled (`AtprotoWatchRequest::checkpoint()`), so
the events before it are not replayed, and retries the failing event with
the ordinary backoff, at most `ChatPoller::EVENT_ATTEMPTS` (5) times before
it is passed over too. A message the account wrote in a group goes to the
members that can be resolved; one Bluesky no longer knows is left out.
Every active identity gets a cursor row; the identities are walked for that
only when their count or newest id changes, and at least hourly. The Chat lexicon does not
expose a read cursor per conversation, so the initial boundary is derived from
sender identities and the reported unread count.

What the account writes in a Bluesky app arrives in the same log and is
stored as its own direct message to the conversation's other members, saved
with `StreamRequest::save()` alone — the stream row and its recipient rows,
no `PostService`, no `PostPublishedEvent`, not `local` — so nothing
delivers it again. `ChatSender` remembers the Bluesky id `sendMessage`
answered with (`ChatStore::sent()`, in `social_atp_chat_message`), so the
log's copy of a message sent from here is recognised, and which Bluesky
conversation a message here is in (`ChatStore::convoOf()`: in the id of one
from Bluesky, from that table for one sent from here). With that, `ConversationService::markRead()`,
`markAllRead()` and `remove()` tell `Chat\ChatState` (resolved from the
container), which queues an `AtprotoPublish` `chat` job: `updateRead`,
`updateAllRead`, or `leaveConvo` for a conversation that is still a
request. The other way, a `logReadConvo` in the log marks the conversation
read here up to that message (`ConversationService::markReadUpTo()`). A
conversation that is a request on Bluesky is accepted when it is answered
from here (`ChatSender`) or its sender is accepted from the requests, and
left when the sender is dismissed there (`NotificationPolicyService`
`accept()`, `dismiss()`).

Who may send the person direct messages is one setting for both networks,
kept by `NotificationPolicyService` (`directMessagesFrom()`): it is the
policy's `for_private_mentions` read the other way round (accepted:
everybody; held: people followed), plus the user value
`direct_messages_nobody` for nobody, which holds direct messages from people
followed as well. A change, from the settings page
(`DirectMessagesSettings.vue`, `PATCH /api/v1/social/direct_messages`) or
from the policy, is written to the person's repository as
`chat.bsky.actor.declaration` (`Chat\ChatDeclaration`,
`Publisher::writeSelfRecord()`), which Bluesky's chat service goes by; one
a Bluesky app writes through `WriteService` becomes the setting here.

### Lists, here and on Bluesky

A person's lists are one set with their Bluesky lists. A list is private
unless its owner makes it public (`social_list.visibility`; `public` on
`PUT /api/v1/lists/{id}`, a switch in **Manage lists** in the sidebar's Explore menu). Outward,
`ListController` hands every change to `Atproto\Publisher\BlueskyLists`:
`sync()` publishes a public list as a curate list with its members that
have a Bluesky identity, renames the record when the list is renamed, and
withdraws it when the list is made private — unless one of the owner's
threadgates names it (see **Who may reply**); members added or taken out
are listed or withdrawn as before. Inward, `Atproto\Reader\BlueskyListImport`
reads the curate lists in the person's own repository: what a Bluesky app
signed in here writes (`WriteService` hands it each `list` and `listitem`
it creates, replaces or deletes, after the record is written) and, at the
last step of a move here, what the account brought (`MoveInService::
importPosts()`). A list record becomes a public list, an item a member
(a local DID the local account, any other the Bluesky account, cached
first), and each record is tied to what it stands for by its local id —
`list:<id>`, an item `list:<id>#<md5 of the member>` — which is how
`BlueskyLists` finds it again. Records this server writes never pass
through `WriteService`, and a record that already stands for a list is not
imported again, so nothing goes round in a circle. A group list stays
private: who is in a group is not its member's to show. Withdrawing a list
also takes the items in the repository that name it and stand for no
member here; a public list not on Bluesky yet is published by the
maintenance pass (`BlueskyLists::publishMissing()`, a page of lists at a
time, the place kept with `DurableCache::setShared()`).

When `WriteService::apply()` receives only repository-native records, it
validates and commits the batch through `RepositoryService::write()` once;
list synchronization runs after that repository commit. Its optional
`swapCommit` is checked against the locked head before the repository changes,
and the response carries the commit produced by the batch. Batches that include
Social actions still follow the action-specific paths, while `RepositoryService`
stages their Bluesky records and exposes them to later actions in the same
batch. One database transaction commits the database-backed Social changes,
repository records, and firehose event; ActivityPub deliveries begin after
commit. On failure, the database transaction and deferred delivery starts are
rolled back. A post the review rules hold is the exception: the writes before
it are committed with its review-queue entry, the held post and the writes after
it are not applied, and the app gets the moderator error naming how many writes
were left out (`WriteService::keepHeld()`). Profile and media files use
Nextcloud storage and are outside that database rollback. A mixed batch checks `swapCommit` against the locked
repository head before committing. Record-list cursors compare keys
lexicographically in either direction, including numeric-looking keys such as
`10` and `2`; the staged batch view uses the same ordering as stored records.

### Switching off Bluesky

A person may switch their own presence on Bluesky off (D23 of the Bluesky
specification, §4.6; **Settings → Bluesky → Your Bluesky account**, `POST
/api/v1/social/bluesky/state`). `Atproto\Identity\PresenceService` does it
with what a move away already uses: `IdentityService::deactivate()` sets the
identity `deactivated` and puts `#account active: false` on the firehose, so
the relay and the AppView stop showing the account, and the sync and repository
reads answer `RepoDeactivated`. Everything that writes for the person checks
`Identity::isActive()` — the `Publisher` (posts, edits, gates, records,
profile), `ChatSender` — and so do the sign-ins of Bluesky apps
(`SessionService`, `AuthorizationServer`), whose sessions are ended at once,
and the notification and chat pollers, which drop the account's cursor. What
asks the AppView in the person's name takes `IdentityService::activeForActor()`
and reads anonymously without it, so reading Bluesky goes on. A delete still
goes to the repository. `IdentityService::forActor()` returns the row as it
is, so nothing makes the identity again. Switching back on
(`IdentityService::activate()`) puts `#account active: true`, `#identity` and a
`#sync` of the head commit on the firehose, and keeps the time in the user value
`atproto_on_since`; `PresenceService::writtenWhileOff()` keeps the publisher's
reconcile pass from publishing what was written before it.

A Bluesky app switches it the same way (`deactivateAccount`,
`activateAccount`). Switched off from an app, the user value
`atproto_off_in_app` is set, and as the reference PDS lets a deactivated
account do, an app may still sign in: `SessionService` opens and refreshes
the session, `getSession` says `active: false, status: deactivated`, and the
session reaches `activateAccount` and nothing else, so the app can offer to
switch it back on. Switched off in the settings, no app signs in until it is
switched on there; switching either way in the settings clears the value.

### Shared lists to mute or block

A person subscribes to somebody else's list of accounts, to mute or block
everybody on it (`ModerationListService`, **Blocking → Shared lists**,
`/api/v1/social/moderation_lists`). Each network that publishes such lists
is an `AccountListSource`; today that is Bluesky's
(`Atproto\Reader\BlueskyModerationLists`, read with `getList`, each
account cached as it is found). Every account on a list gets an ordinary
mute or block in `social_actor_relation`, so the timelines hide them as
any other. The subscription keeps which relations it made (user value
`moderation_lists`), and only those are taken back when it ends or an
account leaves the list. `Cron\ModerationLists` reads each list again
every six hours. Where the list lives is told too, as D16 of the Bluesky
specification allows: a mute list is muted at the AppView, and a block
list is published as a `listblock` record only for somebody who publishes
their blocks. A Bluesky app subscribing to a block list (an
`app.bsky.graph.listblock` record through `WriteService`) subscribes here
the same way, and its record is kept whatever that setting says
(`BlueskyModerationLists::published()`), as on Bluesky a list block is
public; deleting the record ends the subscription, and ending it here
withdraws the record. A list the AppView cannot read, or a 21st, is refused
with `InvalidRequest`.

A block a Bluesky app makes (`app.bsky.graph.block`) is likewise a block
here and a record kept in the repository whether or not the person
publishes the blocks they make here (`BlueskyBlocks::published()`), a block
of a local account under its DID too. The setting itself is not changed:
it still decides for the blocks made here, and switching it off withdraws
every published block, the ones made in an app included. An unblock,
here or by deleting the record in an app, takes the block and its record
away together (`RelationshipService::unblock()`).

### Accounts this instance verified

Moderators verify accounts in the instance's name (`VerificationService`,
`VerificationController`; **Administration → Moderation → Verified
accounts** and the profile menu, which `serverData.canVerify` turns on).
Any account can be verified; each is a row in `social_verification`. The
account entity's `verification` (`Person::exportAsLocal()`) is read from
that table once per request (`exportOf()`, a whole-table index), never
stored on the cached actor, which is rewritten whole on every refresh. The
web app draws one check, `VerifiedBadge`, for this and for Bluesky's own
verification (`bluesky.verified`), naming who verified; `BlueskyBadge` is
the butterfly alone. The Fediverse's `rel="me"` link verification
(`ProfileLinkVerifier`, `VerifiedCheck`) is a different thing — a page
proving a profile row — and stays apart. A deleted account's verification goes with it (`ActorCascadeService`, not on a suspension).

Bluesky is where the instance's verifications are published: the
administrator's verifying account (`verification_account`) issues an
`app.bsky.graph.verification` record per verified DID from its repository
(`Atproto\Publisher\BlueskyVerifications`, local id
`verification:<did>`). The record names the account's handle and display
name, so it is withdrawn and written again when either changes —
`Publisher::publishProfile()` for a local account, `BlueskyActorService::store()`
for a Bluesky one, both resolving the service lazily — and moved by
`AtprotoPublish` (`verifications`) when the administrator chooses another
verifying account. Bluesky apps show it once Bluesky trusts the verifying
account as a verifier; see the Bluesky specification, §12.6.

### Discovery

`WellKnown/WebfingerHandler` is registered as a Nextcloud well-known handler and serves three services at the server root:

- **WebFinger:** `/.well-known/webfinger?resource=acct:user@domain` — returns the `self` link to the actor. The href is the actor's **stored id**, not a URL built from the host the request arrived under: on an instance reachable under two names, the request-derived form handed a remote server an actor id that disagreed with the document it then fetched. The `subject` is always the account's own handle, `acct:<preferredUsername>@<social address>`, whichever form found it (`acct:@user@host`, another letter case, no `acct:` scheme, the actor id, an advertised Nextcloud profile alias such as `<cloud>/u/<username>`, or any Social profile alias an actor advertises — `<social>/users/<username>` and `<social>/@<username>` — each with or without `index.php` and all resolving to the same canonical local account), and the host part of a handle is compared case-insensitively. The JRD `aliases` list names the actor id, the Social users URL and the Nextcloud profile URL. Answers use `Content-Type: application/jrd+json; charset=utf-8`, send `Access-Control-Allow-Origin: *` and `Cache-Control: public, max-age=300`, match the `acct:` scheme case-insensitively, normalise an internationalised host to punycode before lookup, and apply `rel` filters (including repeated `rel` query parameters) per RFC 7033 §4.3
- **NodeInfo:** `/.well-known/nodeinfo` — returns the discovery document pointing at the app's own `/apps/social/.well-known/nodeinfo/2.0` route (`OAuthController::nodeinfo2()`), which carries the actual server metadata
- **host-meta:** `/.well-known/host-meta`

All three return the previous handler's response untouched when `FediverseService::jailed()` says the instance is in allow-list mode with an empty list.

---

### Reading a timeline

A timeline is read in two queries rather than one.

The first decides *which* posts belong in the page: it carries all the joins
and filters (recipients, follows, hidden actors, duplicate suppression) but
projects a single column, `s.nid`. The second fetches the rows for exactly
those ids, joining only what is needed to render them.

The reason is `SELECT DISTINCT`. Joining the recipients and follows tables can
return a stream more than once, so the query has always been `DISTINCT` — over
eighty columns, several of them TEXT. A database cannot deduplicate that
without building and sorting the entire matching set first, which is why a
timeline used to cost the same whether twenty rows were asked for or a hundred.
Deduplicating one integer is cheap; the wide read is then a primary-key lookup
of twenty rows.

Measured with `occ social:debug:benchmark` on 20 000 notes: the home timeline went
from 219 ms to 89 ms and the public timeline from 121 ms to 29 ms, returning
the same rows in the same order.

The second query has no `DISTINCT` at all, and neither has any other read of
whole posts (`StreamRequestBuilder::getStreamSelectSql()`): over TEXT columns it
makes the database build a temporary table of every matching row (on disk on
MySQL and MariaDB) even for a read by primary key. The author and the boosted
post are joined on unique keys and cannot repeat a post; the joins that can
repeat it with identical columns — the recipient rows of `limitToViewer()`, the
expiry rows of `filterHiddenActors()` — are deduplicated by nid in
`getStreamsFromRequest()`, and a read that pages over them (the quotes of a
post, a level of a thread, the replies read as a viewer) chooses its page with
`getStreamNidsSelectSql()` first and reads the rows with `streamsInPageOrder()`.
What is left — two raced document rows of one avatar, an action row on a boost
and on the post it boosts — differs in a selected column, which a `DISTINCT`
never collapsed either.

The row reads of the client-format timelines (home, tags, public, lists,
notifications, favourites and bookmarks, trending statuses) are also
**narrow** (`SocialCrossQueryBuilder::setNarrowStreamRead()`): a post's
`source` is selected only for a row without a `source_digest` and for the types
whose model reads the wire object itself (`Stream::TYPES_READING_SOURCE`:
`Question` for its poll, `Playlist` for its list), for the post and for the
boosted post alike, and the authors' `public_key` is not selected, since only
their ActivityPub export carries it. The authors' `source` still is: the
account entity's header, fields, emoji and flags are read out of it. A post
read narrow is marked (`Stream::isSourceOmitted()`) and `StreamRequest::update()`
refuses it, so a copy without its wire object can never be written back over
the stored one. An ActivityPub-format read is never narrow, as its export
carries `source` and the author's key.

The status a row *points at* — the post a boost repeats, the post a notification
is about — is joined by `SocialCrossQueryBuilder::leftJoinObjectStatus()`, and
that join carries the viewer bound of its own: addressed to the public
collection, written by the viewer, addressed to the viewer, or written by
somebody the viewer follows, as correlated `EXISTS` clauses rather than as
further joins (a second FROM entry for the dest or follow table is a cartesian
product). A boost carries the audience of the *booster*, not of the post, so
without this a remote `Announce` of a followers-only status handed that status,
in full, to everyone the booster reaches. When the viewer is not entitled to the
object the joined columns come back empty, which reads downstream as "no
object": the row stays, its content does not.

## Frontend Architecture

The user interface is a **Vue 3** front end using Vue Router, Pinia, `@nextcloud/vue` components, `@nextcloud/axios`, DOMPurify (via `src/utils/sanitizeHtml.js`), and the Twemoji pictures of `@discordapp/twemoji`, which the build copies into `img/twemoji/`.

Standalone pages use `src/components/PageHeader.vue` for their title, optional description and actions. The header reserves space for Nextcloud's collapsed navigation toggle where it starts the page. Timeline headings share its typography, while profile and full-screen media layouts retain their dedicated headers.

### Entry bundles

`webpack.common.js` defines these entries; the Nextcloud webpack preset prefixes the output with the app id, so they land in `js/` as:

| Bundle | Source | Loaded by |
|--------|--------|-----------|
| `social-social.js` | `src/main.js` | `templates/main.php` — the main SPA |
| `social-dashboard.js` | `src/dashboard.js` | `SocialWidget::load()` — **alone**, see below; fetches `social-dashboard-widget.js` (`src/dashboardWidget.js`) |
| `social-oauth.js` | `src/oauth.js` | `templates/oauth2.php` |
| `social-profilePage.js` | `src/profile.js` | `ProfileSectionListener` — **alone**, see below; fetches `social-profile-section.js` (`src/profileSection.js`) |
| `social-ostatus.js` | `src/ostatus.js` | nothing — no `addScript()` call references it |
| `social-filesAction.js` | `src/filesAction.js` | `FilesScriptsListener`, on the Files app's `LoadAdditionalScriptsEvent` — **alone**, see below |
| `social-adminSettings.js` | `src/adminSettings.js` | `AdminSettings::getForm()` — Administration → Aloha Social |

The OStatus bundle and `src/views/OStatus.vue` are therefore dead code today: `OStatusController::subscribe()` and `followRemote()` both render the `main` template, so remote-follow lands in the main SPA on its `/ostatus/follow` route.

The entries of the app's own pages are not self-contained. Vue, `@nextcloud/vue` and pinia used to be compiled into each of them, so opening one page and then another downloaded the framework twice, most of it the same bytes. The `framework` cache group in `webpack.common.js` puts what more than one entry needs into `social-framework.js`, which they share; `minChunks: 2` leaves a library only one entry uses inside that entry, so the single-page reader pays a few KB rather than the union.

**Every `Util::addScript()` for this app therefore loads `social-framework` before the entry** — with deliberate exceptions, the entries in `SELF_CONTAINED` in `webpack.common.js`, which the `framework` cache group leaves alone and which are loaded with nothing before them. The Dashboard widget and the section on Nextcloud's profile pages (`/u/<user>`) are loaded for everybody who opens those pages, most of whom may never open Social, and the framework is the whole of Vue, pinia and every `@nextcloud/vue` component any page of the app uses. So their entries are loaders of a few KB: `social-dashboard.js` registers the widget and fetches `social-dashboard-widget.js` when the Dashboard asks for it to be drawn, which is where the reader has it on their Dashboard; `social-profilePage.js` defines the custom element, registers the section at once (the Profile app reads its registry as it starts) and fetches `social-profile-section.js` when the reader gets within 600px of it. Those two chunks (`DRAWN_OUTSIDE_THE_APP` in `webpack.common.js`) carry the part of the framework they draw with, each in one file. Raw and gzipped, the Dashboard's Social script went from 544 KB / 149 KB to 6 KB / 3 KB, plus 404 KB / 128 KB where the widget is drawn; a profile page's from 763 KB / 206 KB to 8 KB / 4 KB, plus 551 KB / 168 KB for the section. `services/lazyMount.js` shows Nextcloud's spinner in the chunk's place, and a sentence where it cannot be fetched. The cost falls on a reader who opens both the Dashboard and the app: Vue and the `@nextcloud/vue` components the widget uses are downloaded twice, once each, and cached. The widget installs no pinia: nothing it draws reads a store. The third exception: `social-filesAction.js` registers "Share to Aloha Social" in the Files app and is loaded on every Files page, most of which will never post anything, so it is excluded from the `framework` cache group (`SELF_CONTAINED` in `webpack.common.js`), carries its few KB of `@nextcloud/files` and l10n itself, and is loaded by `FilesScriptsListener` with `addInitScript()` and nothing before it. It hands the picked paths to the app as `?attach=` query parameters; `Navigation.vue` opens the New post dialog with them and takes them off the address, and the composer attaches them through the same `attachPaths()` its own picker uses. The `overrides` entry for `@nextcloud/vue` in `package.json` exists for this dependency: `@nextcloud/vue` 9.12 optionally peers on a `@nextcloud/files` pre-release, and without the override `npm ci` refuses the 4.0.0 the server itself ships. Getting that wrong fails silently rather than loudly: webpack's runtime queues the startup module waiting for a chunk that never arrives, so the script runs to completion, nothing is thrown, nothing reaches the console, and the page simply stays empty. `tests/js/bundles.test.js` boots the built bundles in a jsdom window to pin it — an entry served alone injects no stylesheets and does nothing, served after the framework it starts, and the Dashboard widget and the profile section register themselves served alone and draw once their chunk arrives — and checks each `addScript()` site for the order, or for the framework's absence. The same file pins the size budget `webpack.common.js` sets under `performance`: a warning (never a failed build) when a chunk passes 1 MiB or an entry with the framework chunk does — sized just above the bundle as committed, and the test keeps it within a third of it, so growth is what warns rather than nothing.

`social-profile-section.js` is fetched for every user, whether or not they have posted, so it carries the section, the timeline switcher and `ProfileStatusCard` but not the post renderer: the card loads `TimelineEntry` with `defineAsyncComponent`, which fetches the same chunk the app uses for it once there is a post to draw.

**Library translations.** `@nextcloud/vue` and `@nextcloud/dialogs` carry the strings of their own components in every language, inside their code. `tools/webpack/LibraryTranslationsPlugin.js` takes the tables out during the build and writes them as one classic script per language, `social-l10n-<language>.js`, spelled as Nextcloud spells languages (`de`, `de_DE`, `pt_BR`). `LibraryTranslations::load()` adds the reader's before the first bundle at every `addScript()` site, because the libraries read their strings as they start; the match is exact, as it is in the libraries, and without a file they show English. The build fails when a library module registers translations in a shape the plugin does not know, or when either package had no table at all, so an update cannot lose them or bring every language back unnoticed.

**Preloading the first view.** The entry asks for the chunks of a view only once it runs. The build writes them per view of `src/router.js` to `js/social-views.json` (`tools/webpack/ViewChunksPlugin.js`), with the `?v=<hash>` addresses webpack uses, and `templates/main.php` puts a `<link rel="preload">` with the page's CSP nonce for each file of the view the address opens on. `ViewPreloadService` holds the map from path to view: a new page worth it gets a line there.

**Styles.** The stylesheets travel in the scripts as strings: minified by Sass (`tools/webpack/minifyCssLoader.js` for what is not SCSS) and, in a production build, without css-loader's source maps, which would hold each of them once more.

`optimization.concatenateModules` stays `false`. Scope hoisting is worth about a kilobyte and makes the build irreproducible: two runs over identical source emit alternating Terser manglings, and CI compares the committed bundle against a fresh build.

### Store

`src/store/` holds six Pinia stores — `timeline`, `account`, `settings`, `errors`, `notifications` and `instance` — and `index.js` creates the Pinia every entry point installs. Components reach them through `mapStores`, or through a composable where the same few values are wanted together: `useServerData`, `useCurrentUser` and `useAccount` in `src/composables/` replaced the three mixins the app used to carry.

Server-side state is not a store: it is passed through Nextcloud's initial state as `serverData` and read by `useServerData`.

**What the first screen need not ask for.** `serverData.startup` (`StartupHintsService`, signed-in readers with an account only) answers four questions the home timeline used to send a request each for, and nearly always got nothing back: `has_announcements` (an announcement applies now), `has_stories` (a 24-hour short is live anywhere on the instance), `has_memories` (the reader has a post, not a reply, more than a year less two days old, so On this day can find something) and `has_teams` (one of the reader's groups has a team account). Each is a single cheap query, and `false` only where the answer is certainly empty; a check that fails says `true`. `services/startupHints.js` reads them: `Announcements`, `ShortsBar`, `OnThisDay` and the composer's team picker skip their request on `false` and ask where the page said nothing. The announcements and stories hints spare the first read only, because either can change while the page is open. The page also no longer carries `DirectMessages.vue` or `FirstRun.vue` in the home chunk (both `defineAsyncComponent`), nor `DeliveryDialog.vue` in the post card (fetched with the other rarely opened dialogs), and every toast goes through `services/toast.js`, which loads `@nextcloud/dialogs/toast` on the first toast — a static import of the package anywhere puts its toast chunk on the path to the first screen (`tests/js/services/toast.test.js` guards it) — and falls back to the server's own toasts (`OCP.Toast`) where the chunk cannot be fetched, so that being offline can be said while offline.

Reader preferences that shape the first feed are in that same initial state. `hideCounts` keeps counts consistent between the server response and optimistic actions. Replies are never cards of their own in the Home, public and hashtag feeds (`FeedDisplayService::hidesReplies()`, true for every signed-in reader); they are read in their conversations.

The reader's own account travels the same way. `NavigationController::provideViewerAccount()` puts the cached actor — the one `GET /api/v1/global/account/info` answers with, in the same export format — into the initial state as `currentAccount`, and `App.vue` seeds the account store from it. The app used to ask for it in `beforeMount()`, which cost every load a second authenticated round trip before anything could render, for something the page request was already holding. A page rendered before the account exists provides nothing, and the app asks the old way.

The account's name comes with it, in `serverData.viewer`: the `username` chosen on the setup screen and the `address` (`username@` the social address). The username need not be the Nextcloud user id, so `useCurrentUser()` keeps the two apart: `currentUser` is the Nextcloud user, for what Nextcloud answers to (avatars, its profile page); `username`, `cloudId` and `socialId` are the account's, and `isOwnHandle()` is how a page tells the reader's own profile, messages and shorts from anybody else's. The store makes the seeded account current under the handle it files it by (`setOwnAccount()`), not under one built from the user id. Other accounts carry their Nextcloud user as `nextcloud_user` (see API.md); avatars and explicit Nextcloud profile shortcuts use `nextcloudUserOf()` in `src/utils/accountLocality.js`, never the username. Social author links use the Social handle instead, so a disabled Nextcloud profile never prevents navigation. `serverData.socialAddress` is the host addresses end in, for the setup screen's preview.

The Mastodon and ActivityPub entities the app exchanges are described as JSDoc
typedefs in `src/types/`, and `npm run typecheck` holds the stores, services and
utilities to them (`jsconfig.json`). The same script runs `vue-tsc` over the
whole of `src/`, single-file components included (`jsconfig.vue.json`), and
fails on any error. The first half runs on TypeScript 7. `vue-tsc` and
`typescript-eslint` need the JavaScript interface it no longer has, so they keep
TypeScript 5: `tools/vue-tsc.mjs` hands `vue-tsc` the `typescript-5` package,
and an override in `package.json` does the same for the lint configuration.
TypeScript 7 takes `{object}` in JSDoc as an object without known properties;
`AnyObject` (`src/types/globals.d.ts`) says that a shape is not written down.

Each store is installed per Pinia instance rather than per module registration, which is the difference that matters for tests — two Pinias give two sets of state, where the Vuex modules shared one object literal between them.

### Routes and views

`src/router.js` declares:

| Path | Route name | View |
|------|-----------|------|
| `/` | — (redirects to `timeline`) | — |
| `/timeline/favourites`, `/timeline/bookmarks` | — | redirect to `profile.saved` of the reader's own profile (`?list=bookmarks` for bookmarks) |
| `/timeline/:type?` | `timeline` | Timeline |
| `/timeline/:type?/tags/:tag` | `tags` | Timeline |
| `/timeline/:type?/list/:id` | `list` | Timeline |
| `/@:account` | `profile` | Profile + ProfileTimeline |
| `/@:account/followers` | `profile.followers` | Profile + ProfileFollowers |
| `/@:account/following` | `profile.following` | Profile + ProfileFollowers |
| `/@:account/tagged` | `profile.tagged` | Profile + ProfileTagged |
| `/@:account/collections` | `profile.collections` | Profile + ProfileCollections |
| `/collections/:id` | `collection` | CollectionPage |
| `/places/:id` | `place` | PlacePage |
| `/discover` | `discover` | Discover |
| `/follow_requests` | — | redirects to Activities, where `FollowRequests` lists the people waiting at the top of the All and Follows filters and draws nothing when nobody is |
| `/blocked`, `/filtered`, `/migration` | — | redirect to the matching section of Settings |
| `/settings` | `settings` | Settings |
| `/shorts` | `shorts` | VideoShorts |
| `/reels` | — (redirects to `shorts`, keeping the query) | — |
| `/switch` | `switch` | SwitchWizard |
| `/statistics` | — | redirects to `profile.statistics` of the reader's own profile |
| `/search/:term?` | `search` | Search |
| `/@:account/:id` | `single-post` | TimelineSinglePost |
| `/ostatus/follow` | — | Profile + ProfileTimeline |

`profile.followers` and `profile.following` render the same `ProfileFollowers` component; it decides what to load from the route. On the reader's own profile `profileKinds()` adds three tabs nobody else sees (`isOwnProfile()`): `profile.saved` (`ProfileSaved`: Favorites and Bookmarks), `profile.drafts` (`ProfileDrafts`: drafts, scheduled posts, posts waiting for review and archived posts) and `profile.statistics` (`ProfileStatistics`: `Statistics` with `embedded`, without its own header and account card). Each sends anybody else back to the profile.

Views outside the router: `AccountSetup.vue` (rendered by `App.vue` while the reader has no local account: a branded welcome and a collapsible fediverse explanation precede the choice between creating an account here and publishing an existing external handle on the Nextcloud profile. Creating is selected by default, and only the selected form is shown; the creation form is `src/components/AccountSetupForm.vue`, which the sign-in page an app opens uses as well. The suggested username, live address preview, permanence warning and optional Bluesky address appear before explicit submission; the Bluesky address is computed by `src/utils/blueskyHandle.js`, a port of `HandleMapper::label()` that `tests/Atproto/Identity/fixtures/handle-labels.json` pins to the PHP from both sides, and the number the server adds to a taken label is only announced, since the page cannot know it. Linking creates no local account and does not enable posting through the external one: the screen ends on a done view with a link back to Nextcloud and a way to the creation form, and a later visit notes the `linkedHandle` above the two answers), `Dashboard.vue` (mounted by the dashboard entry), `OAuth2Authorize.vue` (mounted by the OAuth entry on `#social-oauth2`; for somebody without an account it asks for the username first, without the linking answer, which gives an app nothing to sign in to, and reloads into the consent once the account exists), `ProfilePageIntegration.vue` (registered by the profile entry as the `social-profile-section` custom element), and `OStatus.vue` (unreachable, per the table above).

The Nextcloud Profile page's classic script queue runs Aloha Social's `profile.js`
before the Profile app's module entry. The latter creates
`OCA.Profile.ProfileSections` and immediately reads the registry while mounting
the page. Registering from Aloha Social with optional chaining silently skipped the
section because the registry did not exist yet; deferring to a timer or
`DOMContentLoaded` runs too late, after the Profile page has already taken its
initial section snapshot. `services/profileSections.js` intercepts the
registry's first assignment and registers synchronously during that assignment,
then restores the ordinary data property. The profile custom element also owns
a separate Vue app, so it installs Aloha Social's normal Nextcloud globals (`t`, `n`,
`OC` and `OCA`) before rendering; without them, the section mounted but its
first translated label threw during render. It renders in the light DOM so the
Profile page's theme and Aloha Social's shared timeline component styles apply; a
shadow root isolated those styles and left posts as unformatted list items.
Profile posts use the same `account` entry type as Aloha Social's own profile view,
and account counts use compact theme-aware metric chips. Tests cover delayed
and immediate registry creation, the custom element's app setup, and profile
timeline data passed to Aloha Social's shared entry component.

### Components

**A post in a list is a row, not a card.** `TimelineEntry` flattens the post it holds (`:not(.timeline-entry--direct)`, so on Activities too): no frame, no shadow, padding taken back to the row, a hairline drawn by the row's `::after` in the middle of the gap below it, clear of the hover tint (none above a reply, whose elbow line joins it to its parent) and a hover tint across the whole row, which opens the thread. The avatar stays in the entry's own column beside the post, which without a frame reads as part of it. The post component keeps its card wherever it is drawn outside a list. A notification is a row of the same kind: its summary line (faces, what happened, `shortAgo()` age) stands where a post's face would, the post or account it is about hangs under the summary's words (`margin-inline-start: 36px`, past the 24 px face and its gap), the account of a follow loses `UserEntry`'s card, and the unread mark is a straight bar drawn by `::before` on the row's start edge beside the **New** tag (a notification is never a reply, so the elbow line's pseudo-element is free). The phone rule that makes room for a post's face in the header corner skips notifications, and `border: none` undoes the Nextcloud notifications app's global `.notification` bottom border. The reading timelines narrow the column by overriding `--social-column` to `--social-reading-column` (616 px, defined once in `App.vue`) on `.social__wrapper--reading` (lists and the Photos feed; the photo and video grids keep 900). The notices above a feed, the timeline state cards and the heading row take that reading column less its gutters, which is where a post's own box ends, so everything above the posts lines up with them on every feed. Consecutive posts by one author within 30 minutes (not boosts, not across the caught-up line, not on Activities, a thread or a profile) are drawn as a run (`TimelineList`'s `grouped`, `TimelineEntry`'s `grouped`): the face and name only at the head, a thin line down the face's column, no hairline between them; the name stays in the header as `hidden-visually` text, out of the tab order, and the post keeps its *Post by …* label. In `TimelinePost` the reply, boost and like buttons are always rendered and disabled with a reason (`refusedBecause`) when the post or its author does not allow them, so the row never shifts; their glyphs are transparent at rest on pointer devices and appear on hover or focus, except a pressed like or boost; touch screens (`hover: none`) keep them. With a pointer the row takes no room of its own: unless the post shows reactions, `TimelineEntry` gives the footer no height and floats the pill over the top end of the row, across the timestamp. A like or boost the reader gave then shows as the header's `.post-given` mark beside the timestamp (hidden everywhere else, `aria-hidden` because the pressed buttons carry the state), and the pressed glyph waits in the pill with the others. The reaction bar draws no add button of its own under a post (`offerAdd: false`): reactions are reached by holding the heart or through **Add a reaction** in `PostMenu`. Bookmark and Share (the system share sheet on touch screens, otherwise copying `url`) sit in the row before boost, so reply stays at the outer edge. `PostMenu` is grouped: actions on the post, then **Your post** (edit, who can reply, quotes, tag people, pin, collection, archive, **Details ▸** with delivery status and embed code, delete) or **About {account}** (mute, block, report); For you feedback is one **Tune For you ▸** submenu. A submenu is a second level of the same `NcActions` (`submenu`), reset when the menu closes. Ages are `shortAgo()` (`src/utils/relativeTime.js`): the locale's narrow units through `Intl.NumberFormat` up to five weeks, then the date. The `Intl` formatters are built once per locale and kind and kept — an age is re-read on every tick of the clock for every post on screen — in the locale `src/utils/locale.js` resolves: the reader's Nextcloud locale, else their language, else the browser's, passing over a tag `Intl` rejects.


**A post's menu is wired once.** What each `PostMenu` entry does is `TimelinePost`'s `menuListeners` (and what the menu is told, `menuProps`); the dialogs those entries open are `PostDialogs`, which the post tells which one is up by name (`dialog`, `''` for none). A layout that draws a post differently binds the same three rather than repeating them, so an entry added to the menu works in every layout at once.

`src/components/` holds the timeline and profile UI: `TimelineList`, `TimelineEntry`, `TimelinePost`, `TimelineAvatar`, `ActorAvatar`, `ProfileInfo`, `FollowButton`, `UserEntry`, `Navigation`, `Search`, `FirstRun` (the four-step introduction a new account sees once, in place of the beta banner: the address, the people on the same Nextcloud and starter packs from the same routes Discover reads, the follows import Settings offers, and a hand-off to the composer), `FirstPostCelebration`, `MediaAttachment`, `PostAttachment`, `Emoji`, `EmptyContent`, `QuotedPost`, `HashtagFollowButton`, `HashtagFollowedList`, the `Gallery` group (`GalleryCarousel`, `GalleryMedia`, `GalleryRatio.js`), the `Composer/` group (`Composer`, `PreviewGrid`, `PreviewGridItem`, `SubmitStatusButton`, `LanguageSelect`), `ScheduledPosts` (the posts waiting to go out, in Settings), the `Visibility/` group (`VisibilitySelect`, `VisibilityIcon`), and `MessageContent.js`, a render-function component that parses a post body and rebuilds it as Vue nodes (turning mentions and hashtags into `router-link`s and emoji into `Emoji` components; a body of nothing but one to three emoji gets `message-content--jumbo`, which a post draws large). AltBadge`, `Emoji`, `EmptyContent`, `QuotedPost`, `HashtagFollowButton`, `HashtagFollowedList`, the `Gallery` group (`GalleryCarousel`, `GalleryMedia`, `GalleryRatio.js`), the `Composer/` group (`Composer`, `PreviewGrid`, `PreviewGridItem`, `SubmitStatusButton`), the `Visibility/` group (`VisibilitySelect`, `VisibilityIcon`), and `MessageContent.js`, a render-function component that parses a post body and rebuilds it as Vue nodes (turning mentions and hashtags into `router-link`s and emoji into `Emoji` components; a body of nothing but one to three emoji gets `message-content--jumbo`, which a post draws large).
`src/components/` holds the timeline and profile UI: `TimelineList`, `TimelineEntry`, `TimelinePost`, `TimelineAvatar`, `ActorAvatar`, `ProfileInfo`, `FollowButton`, `UserEntry`, `Navigation`, `Search`, `FirstRun` (the four-step introduction a new account sees once, in place of the beta banner, and that `?welcome=1` on the home timeline shows again: the address, the people on the same Nextcloud and starter packs from the same routes Discover reads, the follows import Settings offers, and a hand-off to the composer under `UseInAppCard`), `UseInAppCard` (*Use it in an app*: the addresses from `/about/info`'s `apps`, each with a copy button, and links to the Aloha, Mastodon and Bluesky apps that take them; also in the empty *Authorized apps* section and on the About page; no QR code, since no QR renderer is bundled), `StarterPackDetail` (one open starter pack, whatever it was read from — Discover's packs and a Bluesky pack's own page both draw it, handing it how to follow everybody and how to follow one member: a Follow per member, progress, a confirmation above ten people, failures and "nobody followed" reported as errors), `FirstPostCelebration`, `MediaAttachment`, `PostAttachment`, `Emoji`, `EmptyContent`, `QuotedPost`, `HashtagFollowButton`, `HashtagFollowedList`, the `Gallery` group (`GalleryCarousel`, `GalleryMedia`, `GalleryRatio.js`), the `Composer/` group (`Composer`, `PreviewGrid`, `PreviewGridItem`, `SubmitStatusButton`), the `Visibility/` group (`VisibilitySelect`, `VisibilityIcon`), the settings sections (`AccountSettings`, `ContactSettings`, `ForYouSettings`, `ListsSettings`, `MigrationSettings`, `ShortcutsSettings` — the on/off switch for the keyboard shortcuts (`keyboard_shortcuts` user value, `serverData.keyboardShortcuts`) above `ShortcutList`, shown in the `?` dialog) the two account dialogs (`MuteDialog`, `ListMembershipDialog`), `ShortComposerDialog` (**New short**, behind the **+** on the Shorts stack and on the viewer's own tile in the Home Shorts bar; it asks for the lifetime first — *Keep it on my profile* makes a post with a video, *Only for 24 hours, for my followers* sends the video to `POST /api/v1/stories` instead of becoming a post, and a picture or a text card for 24 hours goes on to `StoryComposerDialog`'s editor: upload, drop or record a video, trim it, pick a cover and post it — the cutting, recording and frame-grabbing are in `src/utils/shortVideo.js`, done in the browser with `MediaRecorder` and a canvas so the server stores an ordinary video attachment and knows nothing about trimming; the chosen cover goes up as `thumbnail` and `CacheDocumentService::applyCustomPoster()` puts it where the generated poster would have been), and `MessageContent.js`, a render-function component that parses a post body and rebuilds it as Vue nodes (turning mentions and hashtags into `router-link`s and emoji into `Emoji` components; a body of nothing but one to three emoji gets `message-content--jumbo`, which a post draws large).

The sidebar and post action labels are source literals passed to `t('social', …)`;
the German catalog ships each entry in both `l10n/de_DE.json` and
`l10n/de_DE.js`, which are the two catalog forms this app includes. The
`TranslatableStringsTest` checks every singular label in `Navigation.vue`,
`TimelinePost.vue` and `DirectMessages.vue` against both files, so adding a
menu item without its translation is caught before the interface silently
falls back to English.

### Direct messages

`DirectMessages.vue` presents the direct timeline as a conversation list beside
the selected thread. It loads, polls and sends; the panes in
`components/DirectMessages/` draw what it hands them: `ConversationList`,
`MessageThread`, `RecipientPicker` (its search is `useRecipientSearch()`) and
`MessageForm`, the one field an open chat and a new one share. Their common
styles are the mixins of `styles/_direct-messages.scss`. The list calls the Mastodon-compatible
`GET /api/v1/conversations` route (40 newest conversations per request), shows
the latest status as a plain-text preview, and marks unread conversations.
The server answers one conversation per thread, as Mastodon's own
`AccountConversation` does (unique per conversation *and* participant set), so
a direct message that is not a reply starts a new conversation there and in
every other client. The pane folds the rows between one set of participants
into one chat (`chats`, keyed by the sorted handles of everybody but the
reader): the chat carries the newest thread's id and message, is unread while
any of its threads is, and its row action dismisses every thread. The server
and the client API are left as they are — the Bluesky chat bridge and
third-party clients rely on a conversation being a thread.
The selected conversation is stored in the `conversation` query parameter on
the direct timeline route, so opening or refreshing a link restores the chat;
the route keeps the thread id it was opened with and the chat is found by any
of its threads (`chatOf()`), so it stays open when a new thread with the same
person arrives. Opening a chat loads the context of each of its threads'
newest messages (up to eight, newest first) from
`GET /api/v1/statuses/{nid}/context`; ancestors, the threads' newest messages
and descendants are combined, de-duplicated by status id and ordered by
`created_at` before rendering through `TimelineEntry`. A successful load
attempts `POST /api/v1/conversations/{id}/read` for each unread thread;
failure to persist a read marker is logged without hiding the already loaded
messages.

Starting a conversation searches `GET /api/v1/global/accounts/search` and selects exactly one account. If that person already has a conversation in the loaded inbox, that thread is opened; duplicate API rows for the same account are collapsed to the newest row. Otherwise the right pane becomes a normal chat: it shows the selected person and a compact message field, with no audience selector, post toolbar or multi-recipient composer. `sendMessage()` always posts with `visibility: direct` to `POST /api/v1/statuses`, prepending the selected account's `@acct` mention internally because Aloha Social's ActivityPub delivery derives direct recipients from mentions. The person using the chat does not need to type that mention. Replies include the last status id as `in_reply_to_id`; successful sends clear the field, refresh the inbox and open the conversation returned for that peer. The field stays writable while a message is on its way, so the caret stays in it, and what is typed meanwhile is kept as the next message. A failed send keeps the text and shows the server's reason with **Try again**; a message held for review counts as sent. The remaining length, with the mentions the message is sent with, is shown from 50 characters down. What is typed is kept per conversation through `services/draft.js` under `dm.<conversation id>`, and a new chat under `dm.new` (`messageDraftContext`): saved on input, loaded whenever the open conversation changes or the pane mounts, and cleared after a successful send. These contexts are not listed by `listDrafts()`. The pane keeps itself current the way `TimelineList` does: it subscribes to `onTimelinePush()` and, with notify_push, re-reads every five minutes as a safety net, without it every 30 seconds; a hidden tab asks for nothing and catches up when it is looked at again (at once if a push arrived meanwhile, otherwise once it has been away a poll interval). A refresh (`refreshConversations()`) lays the first page over the rows on screen — the page's rows first, every older row the reader paged to after them, and the cursor kept once they have paged — and re-reads the open chat quietly (`loadThread(id, true)`), so nothing on screen is replaced by "Loading…" and the thread is scrolled to its end only when a message came or went. A reply that arrives in the open chat is marked read like one the reader opened; after a read marker is written the pane re-reads `GET /api/v1/conversations/unread_count`, which is the sidebar badge. The direct route removes the reading-column padding and announcement strip. The panes share one flat app-content surface with only a divider. The page reuses the feed's parts rather than stock list and form components: conversations and recipient results are feed-style rows (40px face, bold name, preview line, `shortAgo()` age, hover tint, hairline between rows) with **Remove conversation** in an `NcActions` menu shown on hover or focus (always on touch); **All / Unread** is `TimelineSwitcher`; the search field appears from nine conversations; empty states are `EmptyContent` with the `no-messages` illustration, whose action without a route is emitted as `action`. Incoming and outgoing messages retain `TimelineEntry` for content and attachments, with `type="direct"`, which adds `timeline-entry--direct` so the feed's list-row rules in `TimelineEntry.vue` leave the bubble alone; their post headers are hidden and the chat layout supplies date breaks and message times. A time is drawn under the last message of a run (same author, same day) and beside the others on hover. Outgoing bubbles mix the author's `--account-hue` (set on the post, so the reader's own colour) into the page background; incoming ones use the hover grey. The thread, the recipient picker and the message field keep to the feed's 616px column. The message field is the composer's pill with the reader's face, an auto-growing textarea, a send button that appears once something is written, and Ctrl/Cmd+Enter to send. The peer appears in the thread header with their handle, so each bubble does not repeat the author. The mention a message opens with only to be delivered is hidden: the peer's in every chat, the reader's own in what the other person writes in a chat of two (`messageForDisplay()`); in a group it says who is meant and stays. At narrow widths the list and chat become separate views with a back arrow. Older conversations are appended a page at a time from the `Link` header's cursor.

`ProfileInfo.vue` keeps every control for the profile in one dialog: the banner
(a file, or the address of one), the bio and the metadata fields. The banner
buttons used to float over the picture on the owner's own profile, which put
editing chrome on a page whose job is to show somebody. Applying a banner from a
URL leaves the dialog open, because the bio and the fields may still be being
edited.

The header has three sizes. In full it opens Posts, Photos, Videos and the
follower lists. With `compact`, which `Profile.vue` sets for Tagged,
Collections, Saved, Drafts and Statistics, it is one row (avatar, name,
handle, and Follow with its menu for somebody else), so those pages start near
the top; the name leads back to the posts. On a phone the full header has a
lower banner and a smaller avatar and leaves out `ProfileHighlights`, which is
then not fetched either, and the one row leaves out the buttons.

Each field row in that dialog carries its verdict, because the one thing that
makes a field worth filling in is invisible otherwise: a value naming a web page
is verified by `ProfileLinkVerifier` fetching the page and looking for a link
back with `rel="me"`, and nobody finds that out by accident. The row says
verified and when, or not verified, or — for a bare `example.org` — that nothing
written that way can ever be verified; and as soon as any row is an address the
dialog shows the exact anchor to paste on the far end, with a copy button, and
what the check will and will not do. The verdicts come from the entity's own
`fields` on `verify_credentials`, never from `source.fields`, which is the
editable copy and carries no `verified_at`, and they are keyed by the value they
were made about, which is why editing a value drops its tick there and then.
`fieldLink()` in `src/utils/profileFields.js` is the client's copy of the
plain-text half of `ProfileLinkVerifier::linkOf()`, so the dialog offers a tick
for exactly the values the server would try to verify.

The verdicts themselves live on the **cached** actor's details, which is what
made them fragile: a local actor is rebuilt from the `actors` row, which has no
details column, so `ActorService::cacheLocalActor()` writing `details` whole
erased `fields_verified` on every write to a profile — a new bio, one flag, one
edited field — and the ticks came back only when the next `Cron\Cache` pass
re-fetched every linked page. It now carries the verdicts across, and only those:
`fields_checked` is still dropped, which is what makes that next pass look at an
edited value at once rather than waiting out `RECHECK_SECONDS`, and a verdict
whose value is no longer among the fields is dropped with it.

`Composer.vue` grows a second attach control beside the paperclip: the
`@nextcloud/dialogs` file picker, so a picture already in the user's Nextcloud
goes straight to `POST /api/v1/media/from-file` instead of being downloaded and
uploaded back. Both sources fill the same attachment map and share one ceiling,
the server's (see "What the server's limits are" below). The preview grid sits
under the text box, as Mastodon and Bluesky have it — above it, four pictures
and their descriptions pushed the box off a phone's screen — and it is under it
in the DOM too, so the tab order goes from the words to the descriptions. With
anything attached the box becomes a caption field. A picture with no alt text is marked as such on its own thumbnail, and a
description is saved on leaving the field rather than only when the post goes
out, so it survives a post that is never sent.

The **New post** dialog keeps the text and all publishing controls in one
popup. Attachment, content-warning, emoji, visibility and send controls stay
in the main row; **More options** opens the less common post tools and
publishing settings in labelled groups. The secondary controls have text
labels as well as icons; scheduling and location share a group, followed by
publishing settings, where language and reply policy sit beside each other.
The **More options** toggle leads the toolbar in every composer, including
inline composers on feeds, profiles, search, video pages and replies. The
dialog title carries the author's avatar and a **New short** action beside
the title when stories are available; the story action opens the 24-hour short
composer. The composer's inline author row is hidden in the dialog. A restored
draft opens the options when it contains a non-default secondary setting.

**What a post says about itself.** Three controls in the same toolbar row as
the visibility menu in the inline composer, each of them a field the client API
has always taken and the composer never sent. The New post dialog places these
under **Publishing settings** in its expanded options.

`LanguageSelect.vue` is an icon-sized `NcActions` wearing the current code,
defaulting to the reader's Nextcloud language without its region
(`src/utils/postLanguage.js`: `getLanguage()` says how the interface is
spelled, `de-DE`, while Mastodon's per-language filters are keyed by the plain
`de`) and remembering the last choice in `localStorage` the way the visibility
menu does. It is sent as `language` on every post: the server would fill in the
same default (`PostService::languageFor()`), but a guess the poster can see is
one they can correct, and a post that federates with `language: null` is seen
neither by the readers who filter for a language nor by the ones who filter one
out. The languages on offer are the ones Nextcloud itself is translated into,
named at run time by `Intl.DisplayNames` so the list carries no names to
translate.

**Scheduling** is the clock beside the poll button. `NcDateTimePicker` is a
date library and its locales, so it is a `defineAsyncComponent` fetched when
the clock is pressed rather than with every composer — the same treatment the
emoji picker gets. Pressing it proposes an hour from now rounded to five
minutes; the minimum is five minutes out, which is `ScheduledStatusService`'s
`MIN_LEAD_TIME`, checked here as well so the refusal arrives while the time can
still be moved. With a time set the Post button reads **Schedule**, the payload
carries `scheduled_at` as ISO 8601 in UTC, and the answer is a `ScheduledStatus`
rather than a `Status`: nothing is on a timeline yet, so the composer refreshes
nothing, celebrates nothing, and says when the post will go out instead.
`ScheduledPosts.vue` lists what is waiting, in a section of Settings rather
than a page of its own — the list is short (an account may hold 300), what is
done with an entry is one thing, and a `post-scheduled` event on the bus keeps
it in step with the dialog that opens over it. Pages use the API's 40-entry
ceiling and a publication-order cursor. A new scheduling event or a successful
mutation during a list request discards that stale response and requests a fresh
first page. An entry the server gave up on
(`failed`) says so in a muted line with a **Try again** beside it
(`POST /api/v1/scheduled_statuses/{id}/retry`).

**The focal point** is the crosshair on a thumbnail in `PreviewGridItem.vue`,
beside the alt text and saved by the same `PUT /api/v1/media/{id}`. The whole
picture becomes the control while the point is being set — pressed, dragged or
moved by the arrow keys, which is the only way to set one without a pointer —
and a badge on the thumbnail says a point is set once the editor is closed.
`src/utils/focalPoint.js` holds the three conversions in one place: the browser
measures a pointer from the top left with y pointing down, Mastodon reads a
point from the centre with y pointing *up*, and CSS wants two percentages from
the top left again. `ProfileMediaGrid.vue` crops its tiles through the same
function, so the editor and the grid cannot disagree about which way is up.

**A reply reaches the conversation.** `prefillMessageWithMentions()` starts a
reply with a pill per participant — the author of the post being answered, then
everyone that post mentioned, deduped by full handle and never the reader
themselves. It used to insert the author alone, so an answer in a conversation
of three reached one of three: the server turns the handles in the text into
recipients, `Mention` tags and inboxes (`PostService::fixRecipientAndHashtags()`
into `StreamService::addRecipient()`), and it can only address the people the
text names.
**The notifications page.** `/timeline/notifications` is the ordinary
`TimelineList` with three things of its own, all of them in the client so that
the API stays the shape every Mastodon client expects.

*The filter row* is `TimelineSwitcher` again, with no `to` on any option, so the
choice is the page's own state: `src/services/notifications.js` holds the seven
filters and `excludeTypesFor()` turns one into the `exclude_types` the server
takes (`TimelineApiController::notifications()`). The choice is part of the store's
`params`, so it is part of `getTimelineIdentity` — changing it refetches rather
than hiding rows already on screen — and `rememberedFilter()`/`rememberFilter()`
keep it in `localStorage` under `social.notificationsFilter`, inside a
`try`/`catch` because reading it throws in a private window. The seven labels do
not fit the reading column, so the row scrolls at its natural widths rather
than shrinking them or hiding them at a viewport breakpoint.

*Grouping* is `groupNotifications()` in the same service: the favourites or
boosts of one status, and the follows, on the loaded pages become one card
carrying `accounts` (everyone in it) and `ids` (every row it stands for). The
card keeps the place of its newest member, so what is folded into it is only
ever older. The web app groups on the client from `/api/v1/notifications`
rather than reading `/api/v2/notifications`: the list is a timeline of the
timeline store, paged, pushed and marked read by notification id, and the v2
groups would need a second store shape for one page. `TimelineEntry` draws up to `GROUP_FACES` overlapping
avatars and `notificationSummary()` writes "Anna, Bob and 3 others favorited your
post"; `newestIdOf()` is what keeps the read marker covering every folded row.

*A row* is two columns. The first holds the actor's face at the list's avatar
size (40 px, 36 px on a phone) with the notification type as a small coloured
disc on its bottom end corner, ringed in the row's background: red for favorites,
green for boosts, amber for moderation warnings, the theme colour for the rest
(`TYPE_TONES` in `TimelineEntry`). A grouped card shows the disc alone in that
column and its faces at `GROUP_FACE` (28 px) in the summary line, overlapping
by 4 px, each ringed so one set of initials does not run into the next. The
summary names people by display name in single and grouped rows alike
(`nameOf()`), and falls back to the handle only when there is none. When the
post is the reader's own (a favorite, a boost, a poll that ended), its author line
is left out and the text is a dimmed excerpt of at most three lines.

*Unread* has one rule: **the page is read once it has been in front of the
reader for `SEEN_AFTER` (two seconds) with the tab visible**, and it is read up
to the newest card on it at that moment. It used to be read by an
`immediate: true` watcher, i.e. by rendering — and the marker is the
server-side Mastodon one every client shares, so a tab opened in the background
cleared the reader's phone for notifications no human had seen. The "New"
heading over the unread run is drawn against `notificationsStore.fetchLastRead()`
(`GET /api/v1/markers`), read once when the page opens and then frozen in the
component: a boundary that followed the marker would rub itself out as the page
was read. Below it the cards are headed by the local day they arrived —
*Today*, *This week* (the six days before), *Earlier* — by `dayHeadings()` in
the same service, one heading where each run starts.

**The home feed's line is the server's marker too.** The *You're all caught
up* line on My Feed (`caughtUpAt`, `.timeline-caughtup`: a small still
`AlohaScene` between two hairlines, and *Your last visit was …* in `fromNow()`
words when the time is known) used to be drawn
from a place this browser kept in `localStorage` — a convenience no other
device inherited, so the phone and the web each had their own idea of what was
new. It is now drawn from the `home` marker of `GET /api/v1/markers`, the
position every Mastodon client reads and writes
(`timelineStore.fetchHomeMarker()`, asked when the list opens), and advanced by
the same rule as notifications: after `SEEN_AFTER` in front of the reader with
the tab visible, up to the newest post on the page
(`timelineStore.markHomeRead()`, which says each position once; the server
never moves a marker backwards). The browser's own copy stays — as the line
until the server has answered, and as the fallback for an account whose server
marker is empty; whichever of the two is further along wins. The other
timelines keep the per-browser line, because Mastodon's marker vocabulary has
`home` and `notifications` only, and a marker no app would sync is not worth a
request. The browser's copy is written when the reader leaves a list — on a
switch, under the key of the list being *left* and with the newest post it
showed, since by then the store already holds the next list, which may be one
fetched ahead that nobody has looked at yet.

**What the server's limits are, and who asks.** `MAX_LENGTH` and
`MAX_ATTACHMENTS` were hard-coded in `Composer.vue`, `TimelinePost.vue` and
`src/filesAction.js` — the server's numbers on the day they were typed, and
nothing kept them so. `src/services/instanceLimits.js` reads them from
`GET /api/v1/instance` (`configuration.statuses.max_characters`,
`max_media_attachments`), once per page, with the old constants as the fallback
a failure leaves standing. It reads the upload ceiling too
(`media_attachments.image_size_limit`, the `max_size` app value, 10 MB until
known), which the composer shrinks pictures to before they are sent. It is framework-free — no Vue, no Pinia, no axios —
because the Files action is loaded on every Files page without any of them;
`src/store/instance.js` is the reactive face of it for the components.

**The break reminder.** How long somebody may use the app without a break
before it suggests one is their own choice: `BreakReminderService`, the
`break_reminder_minutes` user value (30 while unset, held to 0–1440, 0 off),
served at `GET`/`PATCH /api/v1/social/break_reminder` and as
`wellbeing:break_reminder_minutes` in `/api/v1/preferences`, which the Apple,
Android and desktop apps read. The web app gets it in the page as
`serverData.breakReminderMinutes` (the settings store's `breakReminderMinutes`
getter) and changes it in Settings → Reading (`BreakReminderSettings.vue`),
which writes it to the store at once and puts it back if the server refuses.
The timing is `src/services/breakReminder.js`,
pure functions of `{activeMs, at, counting}` and the time: only time while
`document.visibilityState` is `visible` counts, a gap of ten minutes or more
starts again from zero, and the count is kept in `localStorage` under
`userKey('social.breakReminder')`, so a reload within those ten minutes carries
on and two tabs share one count (the more recent one wins). `BreakReminder.vue`,
mounted by `App.vue` for a signed-in reader only, ticks it every 15 seconds and
on every visibility change; when it is due it shows `BreakReminderScreen.vue`
(its own `break-reminder` chunk, so the entry does not carry it), a
full-screen `NcModal` with **Keep scrolling** as its one button. Escape
dismisses it too, and either starts a fresh count. A new choice applies at
once: the count is kept, so a limit already passed shows the reminder, and 0
takes it away. It waits while `FirstRun` holds it (`breakReminderHold.js`), while
another dialog is open (the composer's among them) and while a text field with
something typed in it has the focus, so it never covers a draft.

**What waits for the timeline.** Every page used to fire four requests as it
mounted — the timeline, `trends/tags`, `lists` and `notifications/unread_count`
— and on a small server they contended for PHP workers: 2.3 to 3.4 seconds each
in parallel where the timeline alone takes 0.4. `src/services/boot.js` is the
one place that knows about it: the timeline store calls `noteTimelineRequest()`
with every request it sends and the first one on the page is the one everything
else yields to, while `afterFirstTimeline()` runs its callback once that has
settled — or, on a page that sends no timeline request at all, in the first idle
slot after the first paint. The decision is taken in that idle slot rather than
at mount, because the sidebar mounts before the timeline below it and at mount
time there is nothing yet to yield to. `Navigation.vue` and the instance store
are the callers.

**The ALT badge.** `AltBadge.vue`: a badge in the corner of a thumbnail that
carries a description, and the description under it when it is pressed. It
renders two roots (the button and the text) so that both position themselves
against whatever frame holds them, which therefore has to be
`position: relative` — `.photo` in `GalleryMedia.vue`, `.attachment-frame` in
`PostAttachment.vue`. It was `GalleryMedia`'s own markup and so appeared on the
media-first mosaic only; the same picture in an ordinary two-up card had its
description in an `alt` attribute and nowhere else.

**The foot of a card** is one row: the reactions somebody left at the near end, the counts and their controls at the far one, wrapping to a second line only when a post has collected enough reactions to need it. It was two rows while the second was revealed by the pointer and had to live in the card's bottom padding, which cost every card in the timeline the height of both.

**The action row.** How many replies, boosts and favorites a post has is a fact *about the post*, so it is always drawn — as type: no button, no border, no surface, the glyphs dimmed to a hairline and the whole row out of the tab order's way until it is wanted. What arrives on hover (and on `:focus-within`, which is the entire keyboard path) is the **controls**: a pill fades in *behind* the row at the size the row already occupies, the glyphs come up to full, and the overflow menu appears. **Nothing moves** — no track widens, no digit shifts, so a pointer is never chasing a button that is still travelling, and a reader scanning a timeline can see which posts landed without pointing at each one in turn. The surface is a `::before` rather than the row's own background, border and shadow, so the whole thing arrives as one `opacity` — one compositor property on a page that can be showing a hundred of these — and it leaves in 100ms flat, because a pointer crossing four cards on its way somewhere else must not leave four pills fading behind it. The one thing lit at rest is a favorite or a boost this reader has already given (`[aria-pressed="true"]`), which is state rather than chrome; in a timeline list on a pointer device that state moves to the header's `.post-given` mark instead, so the row keeps no footer of its own. Touch gets none of it: the `@media (hover: none)` block turns the row back into a row with everything visible, since no pointer will ever arrive to reveal anything.

**Sound and touch.** `src/services/senses.js` is the one place that makes a
sound or vibrates: `play(moment)`, `buzz(moment)`, and `feel(moment)` for both,
over a fixed list of moments (`like`, `boost`, `react`, `post`, `follow`, `dm`,
`heart`, `roll`). The sounds are synthesised with the Web Audio API — a few
oscillators and an envelope each, a band-passed noise sweep for `post` — so
nothing is downloaded or decoded, and one `AudioContext` is made on the first
press, which is the only moment a browser lets one start. There is no
switch: sound plays and the device vibrates, except that `buzz()` answers
`prefers-reduced-motion`. The DM chime rides on
`fetchUnreadDirectMessages()`: it sounds when the count rises, never for the
first count a page reads.

**Shorts, kept and 24-hour.** Home carries the **Shorts bar** above the feed:
the viewer's own tile (*Your shorts*, with a **+**), then the people they follow
who have a 24-hour short up, unseen first, then an *All shorts* tile that opens
`/shorts`. The bar and the 24-hour part of the stack are drawn from `/api/v1/stories/carousel`. The Shorts
stack (`VideoShorts.vue`) puts the viewer's followees' active 24-hour shorts
first — grouped per person, unseen first, each marked *24h* with the hours it
has left — and then the kept shorts: the timeline of the chosen scope asked
with `only_short` (store type `shorts`), and For you asked with
`only_short=true`, which `InterestFeedService` keeps as a ranking of its own
(`shorts`, on `limitToShort()`, topped up with trending shorts). So the stack
holds exactly what the server counts as a short — a single video of at most
three minutes, upright or square (`Stream::shortKindOf()`) — and the Videos
grid keeps every video; an empty stack says *No shorts here yet* and what a
short is. One viewer plays both kinds: pictures and text cards advance by
themselves after their hold time, seeing a 24-hour short calls the story seen
endpoint, anybody who can see one can react or reply, and its owner sees *Who
has seen it*, the reactions and replies, and can delete it. The stack, the
short composer and the day panel draw over video, black ground and white
words whatever the theme: their colours are the `--social-on-dark-*` custom
properties `App.vue` defines once on the root (the switch wizard's network
marks read the same set), and each of the three carries a
`@media (forced-colors: active)` rule that gives the controls and captions
the system's button, canvas and highlight colours with a border, since a
forced-colours mode takes the scrims away and would leave the words on bare
video. `tests/js/onDarkPalette.test.js` pins both.

The Shorts page uses the app's regular page header for its title, scope picker
and primary **New short** action. The player frame reads a video's decoded
dimensions after `loadedmetadata` and fits the largest frame with that aspect
ratio into the space below the header. A 24-hour story picture supplies its
natural dimensions. Resizing the page or changing a video's aspect ratio keeps
the current slide aligned in the feed. Playback controls and post details
remain over the video itself. Playback recovery uses the same active slide
position (`--at`) as the shared video element, even after scrolling.

**Videos with sound.** `src/composables/useSoundAutoplay.js` is shared by every
player of Shorts, kept or 24-hour. It plays a video
with sound; when `play()` is rejected with `NotAllowedError` it plays it muted
once more and sets `soundHeld`, which draws the "Tap for sound" hint. `muted`
is the reader's choice and `soundHeld` only the browser's refusal for the video
playing now, so the next video is asked with sound again. The choice is kept in
`sessionStorage` (`userKey('social.videoMuted')`); without one, videos start
with sound. WebKit allows sound per element, only once
a gesture has allowed that element, and a scroll is not a gesture. So Shorts
has **one** `<video>` that sits absolutely over the slide on screen
(`--at: playing`) and swaps its `src`, while the other slides show their
`preview_url` as an `<img>`. A run of one person's 24-hour shorts likewise
keeps one `<video>`, behind `v-show`, for every video in it instead of one
keyed per short, and starts it itself instead of through `autoplay`.

**Video recommendations signals.** `src/services/videoPlayback.js` measures
the union of the player's `played` ranges, so overlapping ranges and seeks do
not inflate watch time. Shorts and video timelines share this helper and send
only the aggregate watched fraction through the consented recommendation
signal; they do not send a playback history. A bounded forward-time fallback
covers players that have not exposed played ranges yet.

**Words and stickers drawn to a picture.** `src/utils/textCard.js` draws a text
card (a 24-hour short at 1080×1920, a post at 1080×1080) and bakes stickers into a
picture, on a canvas, and hands back a `File` that goes up through the ordinary
`/api/v1/media` like any attachment. So nothing new federates: a Mastodon or
Pixelfed reader gets a picture. The words travel as the picture's description
(and, for a card post, in the post itself). `wrapLines()` and `fitText()` are
the layout, kept pure for the tests; the drawing returns `null`, or the original
file for stickers, where a browser cannot draw, and the caller says so rather
than posting something other than what was on screen.

**Picture filters, and pictures too large to send.** `src/utils/imageFilters.js`
holds each filter as a list of `[function, amount]` steps (`grayscale`, `sepia`,
`saturate`, `hue-rotate`, `brightness`, `contrast`). The preview is the CSS built
from those steps on an `<img>`; `prepareImage()` bakes the same steps in on a
canvas. Where the 2D canvas really applies `filter` it is handed the same CSS.
That is found out by drawing a red pixel through `grayscale(1)` and reading it
back, once per page, because WebKit has the property and ignores it. Elsewhere
the steps are worked out per pixel: the Filter Effects spec's own matrices and
linear transfer functions, in sRGB 0..1, clamped after each step, alpha left
alone, a band of rows at a time. Before any of that the picture is decoded with
`imageOrientation: 'from-image'` (a canvas copy carries no EXIF) and drawn at a
longest edge of at most 4096 px, because iOS will not make a canvas over 16.7 M
pixels. With no filter, a picture within 4096 px and the instance's
`image_size_limit` is uploaded exactly as it was chosen. A larger one is drawn
at 4096 px, then smaller a step at a time while the encoded copy is still over
the limit. PNG stays PNG, and GIF and WebP are never drawn, since a canvas would
keep one frame of an animation. `useComposerAttachments` refuses a file that is
not a video and is still over the limit before uploading it, which is the same
check the server would make after the whole upload. The server's own
`image_max_edge` resize still applies afterwards. Choosing a filter uploads
nothing. `bakeFilters()` runs as Post is pressed, before the media ids are read:
each filtered picture is uploaded once, its description and focal point are
written to the new upload, and that upload takes the first one's place in the
post. The first upload is kept, so taking the filter off again after a post that
failed posts it again. A copy that will not upload holds the post back rather
than sending the picture unfiltered. The first upload of a filtered picture is
left on the server unattached until the daily sweep of unattached uploads
(`MediaPurgeService::sweepUnattached()`) takes it.

**Image metadata.** `ImageMetadataService` strips camera EXIF, GPS coordinates,
XMP, IPTC, comments and timestamps from stored JPEG, PNG and WebP copies. A
JPEG is cut after the end of its primary image, which drops the secondary
images an `MPF` segment points at and a Motion Photo's appended video, and one
whose segment structure cannot be followed is re-encoded rather than kept as it
is. An AVIF that declares Exif or XMP is re-encoded, and refused where neither
Imagick nor GD can encode AVIF, as a HEIC is where nothing can read it. Video
and sound keep their container metadata only where ffmpeg is missing, which the
*video conversion* setup check says. It reads the declared IPTC `DigitalSourceType` first and stores only whether the
image was marked as AI-generated or AI-composite; the client receives that as
`ai_generated`. The viewer shows the supplied description, original dimensions
and this retained AI label. It does not expose discarded camera metadata.

**The games.** `src/utils/composerCommands.js` resolves `/dice [n]`, `/roll`,
`/flip` and `/pick a, b` in `sendPost()` (`useComposerSending`) before anything is sent, so
the result is plain text in the post and cannot be re-rolled. A command is one
only at the start of a line or after a space (a URL containing `/dice` is left
alone), and only `/pick` runs to the end of its line. The tumble the writer sees
is `tumble()` on a timer; the result was decided before it started.

**Arrivals.** `timelineStore.markArrived(id)` names the post this reader has just
published for 2.4 seconds; `TimelinePost` plays `post-arrive` and a ring in the
author's hue while it matches, so a reload afterwards does not replay it.

**The constellation.** `src/utils/constellation.js` is a small force layout in a
unit square — repulsion softened so two nodes on one spot part gently, springs
along the ties, a pull to the middle, a speed cap, and a node that meets an edge
stops there so the whole thing comes to rest. `FollowConstellation.vue` draws it
(an async chunk, `constellation`, so the Discover page does not carry it until
**Constellation** is pressed) with a star per suggestion as a real button whose
label says who and why; `prefers-reduced-motion` gets `settle()` at once instead
of the animation.

**Phone layout.** One breakpoint, 600px, stated twice on purpose: as `PHONE_WIDTH` in `src/services/phone.js` (a shared `matchMedia` query with `isPhone()` and `onPhoneChange()`) and as the `@media (max-width: 600px)` rule in the stylesheets that lay themselves out differently on a phone — `TimelineEntry.vue` (the avatar column goes; the face, 36px, sits inside the card over the corner `.post-header` leaves for it, which is why `TimelineAvatar` takes a `size`), `TimelinePost.vue` (less padding), `TimelineSinglePost.vue` (the 64px the fine print and the spine kept for the avatar column), and `Composer.vue` (the toolbar wraps, the visibility menu is icon-only, Post keeps the end of its row). Nextcloud's own mobile breakpoint, 1024px, is where the sidebar collapses; the rules at that width are `Timeline.vue`'s, which starts the page's first element below the sidebar toggle, and `TimelineSwitcher.vue`'s, which instead keeps a switcher that opens a page with no visible title on the toggle's row, narrowed by the toggle's width on both sides: a feed's scope switcher when it is the wrapper's first child, and Discover's through the `besideToggle` prop (its `PageHeader` holds only a screen-reader title, so it takes no room). A tablet in portrait is between the two and keeps the avatar column. Below the same 600px `PhoneBar.vue`, mounted once beside `Navigation.vue` in `App.vue` and drawn only while `isPhone()` holds and the page is not a visitor's, is a fixed bottom bar: My Feed, Discover, Activities and Messages with the counts the sidebar shows (read from the notifications store, which `Navigation.vue` keeps fresh), and a centred compose button that emits `composer-open` for the sidebar's dialog; a moved account gets no compose button. The current page is matched with `isEntryActive()` (`src/utils/navigationActive.js`), the same function the sidebar uses. Pressing the entry of the page already open, here or in the sidebar, scrolls `#app-content-vue` back to its top instead of navigating (`isCurrentLocation()` in `navigationActive.js`, `scrollToTop()` in `src/utils/scroller.js`; instant with reduced motion). The bar hides after 24px of downward scrolling of `#app-content-vue` and comes back on the way up, near the top, on a page change and when focus enters it. While it is drawn it puts `social-phone-bar` on the root, which sets `--social-phone-bar-space` (56px plus `env(safe-area-inset-bottom)`) and `--toast-offset-block-end` from `@nextcloud/dialogs`; `.social__pages`, `MiniPlayer.vue`, the `DirectMessages.vue` height and the Shorts page take that space off, so nothing fixed sits under it. `VideoShorts.vue` reads the same `isPhone()` and lays itself out as a full-height player there (`shorts--phone`: scopes over the video, like, sound and next on a rail, a two-line caption whose Show more opens a bottom sheet); see [Frontend-UX.md](Frontend-UX.md).

**Command palette.** ⌘K or Ctrl+K opens `CommandPalette.vue`, a chunk of its own (`command-palette`) that `App.vue` mounts only while it is open and never for a visitor. The chord is the first entry of `SHORTCUTS` (`chord: true`, matched by `isPaletteKey()`, never inside a field, where it may be an editor's link key) and publishes `shortcut:palette` through the same listener as the one-key shortcuts, so both off switches — the reader's and Nextcloud's accessibility setting — and an open dialog silence it. It lists New post, every place in the sidebar and the account menu and a few settings sections, ranked by `rankCommands()` (`src/utils/commandPalette.js`: prefix, word start, substring, then letters in order), and from two typed characters up to five accounts from `/api/v1/global/accounts/search`, the composer's mention search. It is a combobox in an `NcModal`: the focus stays in the field, the arrows move `aria-activedescendant`, Enter runs the option, Escape or the chord closes it; New post waits for it to unmount before emitting `composer-open`.

`Composer.vue` holds the box, its focus and the edit form; the rest of its state is in composables, one for each concern: `useComposerFields` (audience, language, warning, place, poll, event, video), `useComposerAttachments`, `useComposerSchedule`, `useComposerCard`, `useComposerDraft` and `useComposerSending`. The last two read the others through one object, `ComposerPost` in `src/types/Composer.js`.

`Composer.vue` carries a full `tributeOptions` config for `@` account and `#` hashtag completion. `tributejs` is a plain DOM library rather than a component: it is attached to the contenteditable in `mounted()` and detached in `unmounted()`, and it appends its menu to the body, which the unscoped `.tribute-container` rule at the end of the file styles. The account collection searches `/api/v1/global/accounts/search` and the hashtag collection `/api/v1/global/tags/search`, both debounced. The composer's HTML-to-text conversion inserts one newline at each block boundary, including before a block that follows an unwrapped text node; browser contenteditables commonly encode the first Enter in that mixed form, so missing the leading separator concatenates the first two lines in a new post. The shared `htmlToPlainText()` applies the same rule when editing/redrafting. A picked emoji goes where the caret was before the picker took the focus (`useComposerCaret`), replacing what was selected, or to the end of the last line when nothing had the caret. The emoji picker is a separate `NcEmojiPicker`; it is loaded on first use and portals to `#content`, outside the composer toolbar and reaction modal's clipping/stacking containers while retaining Nextcloud theme variables inherited from the app root. The reaction picker shares that portal so the popover does not participate in its centered flex panel's sizing or sit beneath its backdrop.

The inline composer's close control remains available when its secondary
controls are grouped under More options. Its avatar stays hidden in that
layout; a dialog uses its own header and close control. A composer opened in a
dialog (`startExpanded`) puts the caret at the end of its text; until its chunk
has loaded the dialog itself holds the focus, and `Navigation.vue`, not the
dialog's focus trap, gives it back to the opener.

**The Settings page, and what is on it.** `src/views/Settings.vue` describes
every section once (`{ id, group, icon, component, props, title, lede }`, `props`
bound onto the section's component where it takes any) and sorts them
into up to five groups: **Account and privacy** (`#account`; `#contact` —
`ContactSettings.vue`: *Approve who follows you*, then `DirectMessagesSettings`
at `#direct-messages` and `NotificationPolicySettings` at `#notification-policy`;
`#blocked` — `BlockedAccounts` with `embedded`; `#migration` —
`MigrationSettings`; `#delete`, last because it cannot be undone), **Reading**
(`#interests` — `ForYouSettings.vue`, one On / Paused / Off choice that sets both
the hashtag interests and, where the administrator has recommendations on, the
activity profile, plus the languages and one *Clear what was learned* —,
`#sensitive`, `#counts`), **Activities**
(`#notifications`: right away or once a day, and quiet hours), **Apps** (`#apps`,
`#files-comments`, `#draft-sync`, `#storage`) and **Bluesky** where the server gives every account
a Bluesky identity (`#bluesky` — `BlueskySettings.vue`, the handle, the DID, your
own domain as the handle, the pause switch, the recovery phrase and the app
passwords —, `#bluesky-feeds` — `BlueskyFeedsSettings.vue`, the Bluesky custom feeds
and lists kept, read as timelines at `/timeline/bluesky/<DID>/<feed|list>/<key>`).
Everything else is edited where it is used: lists in `SettingsDialog` from the
sidebar's Explore menu, featured hashtags from the reader's profile, invitations
from Discover's People tab, the keyboard-shortcut switch in the `?` dialog, and the
introduction from the command palette. Drafts, scheduled, held and archived posts
are the Drafts tab of the reader's profile. One group is drawn at a time. The rail lists the
groups and, under the open one, its sections; on a narrow screen the groups are a
row of tabs. A group's link is `#` plus its first section's id, so every address
is a section address and the links other pages hold keep working: a hash opens
the group its section is in, then scrolls to it (retried in `updated()`, because
the sections arrive in an async `settings` chunk). **Find a setting** matches
every typed word, folded to lower case without accents, against each section's
title, lede and group, and draws the matches from all groups at once with their
group named above each. The rail marks the last section whose heading has passed
the top (`services/sectionRail.js`), and the first one before any has: keeping
the previous mark left a section far down the page marked at the very top.
`/blocked`, `/filtered` and `/migration` redirect here; `INNER_ANCHORS` sends an anchor inside a section (`#bring`, `#filters`, `#notification-policy` …) to the group of the section that holds it. `MigrationSettings` opens with three choices — Bring an account here, Keep a copy, Leave this server — each showing only its own cards (`v-show`, so the file inputs and polls stay mounted); `#bring`, `#copy` and `#leave` open one and the choice is written back to the hash, and without a hash it opens on the work under way (a running archive restore → copy; another running import or a move still to finish → bring; a moved account → leave). The shared import history filters archive jobs into Keep a copy and other imports into Bring an account here, without starting another poll. The Bluesky cards render only when `serverData.bluesky.enabled` is set. Brand-specific shortcuts in the bring section open `/switch?network=instagram` (or `twitter`, `tiktok`, `youtube`); the wizard accepts only a known network identifier. The locally embedded Simple Icons marks are decorative, and the platform names remain textual accessible labels.

`AccountSettings.vue` is `PATCH /api/v1/accounts/update_credentials` for
`locked`, `discoverable`, `indexable`, `bot` and `source[privacy]`, saved as each
one changes, like every other setting on the page. A change made while a save is
on its way goes once that save answers, and the store's answer is not copied into
the form while a save is pending, since it predates the later change. A refused
save puts the form back to what the server holds. The display name is shown, not
edited: it belongs to the Nextcloud account. How sensitive media is shown is a
reading preference, so it is `SensitiveMediaSettings.vue` under Reading. The form
sends **only the fields that changed**, which is not an optimisation: the route writes only what it is given, and a form that posted the
whole of itself back would re-save a display name into a backend that owns it
(LDAP, SAML) and be refused for a switch it never meant to touch. The bio, the
banner and the metadata fields stay in the profile's own editor, because they are
what a visitor reads and are edited where they are seen.

**The default audience.** `source.privacy` lives on `verify_credentials` and
nowhere else — the account the initial state seeds the store with is the plain
Account entity and has no `source` — so the account store keeps the
CredentialAccount separately as `credentials` and exposes
`defaultPostVisibility`, which translates the wire's `private` into the
composer's `followers` and answers `''` for anything it does not know. The
composer's chain is: what the caller passed, the post being replied to, the
account's default, the last visibility the reader used, and failing all of those
`followers`. Because `verify_credentials` can land after a composer is already on
screen — the timeline draws one as the page opens — a watcher takes the default
when it arrives, unless the audience has been settled by a caller, a reply or the
reader.

`ListsSettings.vue` is the whole of `ListController` in one section: create,
rename, delete with a confirmation, and members added through the same
`/api/v1/global/accounts/search` the composer's mention autocomplete uses.
Lists carrying `nextcloud_group` are shown — a reader looks here when they wonder
who is in "Design" — with their members and without any of the three controls,
because the group decides all of it and the server answers 422 to anybody who
tries. The sidebar draws the lists from a fetch of its own, once per page, so
every change here is announced on the event bus as `LISTS_CHANGED` (exported by
`src/services/eventBus.js`, because two unrelated components have to agree on the
name) and `Navigation.vue` asks again.

**Muting asks two questions.** `MuteDialog.vue` — whether the notifications go
quiet too, and for how long: indefinitely, an hour, a day, seven days or thirty —
is opened from a profile and from the overflow menu of any post its author did
not write, in an `account-dialogs` chunk shared with `ListMembershipDialog`. It
mutes itself rather than handing the answers back, because both callers would do
exactly the same with them. Blocking is a plain confirmation in the same two
places. A relationship reports `mute_expires_at` while a timed mute is running,
which is what the profile writes out under the name.

**The Statistics page.** `src/views/Statistics.vue` behind the account menu, and
`StatisticsService` behind that. Everything is counted from this instance's own
rows when the page is opened — nothing stored, nothing precomputed by a cron —
which is what keeps it from showing a total a deletion has already made false,
and the walk is bounded at `MAX_POSTS` with the answer saying how far it got.
The engagement figures come from each post's `details`, which is a JSON blob:
that is why the sum is a walk in PHP rather than a `SUM()`, because the three
databases this app supports do not agree on how to reach inside one. A boost the
account made is counted as something it did and then left out of everything
else, because the likes on a boosted post belong to whoever wrote it. The bar
charts are CSS — a chart library would cost more than the page it draws — and
every bar carries its own figure in a `title`, because a bar whose only value is
its height says nothing to a reader who cannot see it.

What the page reports beyond the totals is what somebody running an account
professionally asks of it: engagement per post and per follower (the second is
the industry's "engagement rate", against followers because this app has no
impressions to divide by and says so rather than inventing a denominator), the
median beside the mean because one viral post makes a mean meaningless, the
share of posts that got no answer at all, which kind of post averages best
(media, hashtags, originals against replies, each visibility), which weekday and
hour do, which hashtags are worth using as opposed to merely used, and where the
audience is — the servers the followers are on, which is what a Fediverse account
has instead of a geography — and where the engagement comes from, by the same
servers. A server is the host of an account's id unless the account's network
knows better: `Service\Statistics\StatisticsSource` is what a network adds to
the page, and `Atproto\Reader\BlueskyStatistics` names a Bluesky account's PDS
(Bluesky's own hosts as one) and counts the posts that also went out on Bluesky
from the author's repository, which no instance path records. Two sample-size rules keep those from being noise:
an hour is not named until three posts fall in it, and a hashtag's average is
not reported until it has been used twice.

**And the way back out.** A post opened from a timeline is somewhere the reader
went *into*, so `TimelineSinglePost` carries a Back button above the thread. It
uses `history.state.back` — which the router writes whenever it navigates inside
the app — to tell a post opened from a timeline from one opened from a link
somebody sent: the first goes back, the second goes to the home timeline, because
a button inside the app should not be the thing that leaves it.

**Which is only a way back if the timeline is still there.** The store holds one
list at a time, and `changeTimelineType()` used to clear it on every call — which
includes the call `Timeline.vue` makes in `beforeMount()` when the view is
mounted again on the way back out of a post. A reader four pages into a timeline
came back to fifteen posts. `switchTimeline()` compares the list being asked for
with the one being held (`getTimelineIdentity`: type, account and params, the
same value that tells a page in flight it is no longer wanted) and clears only
when they genuinely differ, and it keeps the last **four** lists aside —
`remembered` — so that coming back to one of them finds it whole. Four and not a
cache of all of them: keeping every timeline ever opened is the leak
`resetTimeline()` was written to stop. What is held aside is the **ids** only.
The statuses themselves live in the one `statuses` map every list reads, so a
like, an edit or a delete done in one list is what every other list shows on
return — a copy of the index per list showed the reader the post as it was when
they left it. Coming back reads the ids against that map and drops the ones
that have gone, and each switch prunes the map to what the kept lists still
name, the boosted post and the notification's post included; a status taken
off one list without being deleted — unliked out of the likes, unbookmarked out
of the bookmarks, hidden from For you — stays in it for the lists that still
show it. A restored list also sets `restored`, which is how `TimelineList`
knows not to ask for another page on top of the ones it already has. It asks
once for what is newer instead, and whatever comes back waits behind the "N new
posts" pill, so the restored offset stays where it was.

**Where a list ends.** Filters are applied to a page after it was cut, so a page
can be short or empty with more behind it; what says so is the `Link` header.
The store keeps the `rel="next"` cursor of each list (`nextCursors`, by
identity; For you has its envelope's `next_cursor`) and `TimelineList` pages
from it, falling back to the oldest id on the list where a route sends none.
Favourites and bookmarks page right only this way, since their cursor is the
mark's id and not the post's. A page with nothing new on it ends the list when
no next page is named; otherwise the next one is asked for at once, and after
five such pages in a row (`MAX_EMPTY_PAGES`) a **Load more** button takes over
from the sentinel.

Putting the reader back where they were then needs the page to exist first. Vue
Router applies the offset Back remembers as soon as the route has changed, and at
that moment the timeline is one screen tall, so the browser clamped a four-page
offset to the bottom of what was there. `scrollBehavior` returns a promise
instead: `TimelineList` emits `timeline:rendered` on the event bus once its
entries are on the page, and the router waits for that, or for two seconds,
whichever comes first — a view that never says anything still scrolls. The offset restored is the content column's, not the window's: a Nextcloud app is given a fixed viewport and the column scrolls inside it, so the position Vue Router remembers is always zero and applying it moved nothing. A `beforeEach` guard records `#app-content-vue`'s `scrollTop` for the view being left, at most ten views deep.

A long column is laid out a screen at a time: `.timeline-entry` has
`content-visibility: auto` with `contain-intrinsic-size: auto 320px`, so a card
off screen keeps a placeholder of about its height until it scrolls near, and
its real size once it has been drawn. The sentinel below the list and the
restored offset above are unaffected — the placeholders have boxes — and the
restored offset lands where it was recorded.

The "N new posts" pill that polling puts up is sticky, and so is the box the
reader writes in: same stacking context, and the composer both taller and above.
The pill only appears once the reader is a screen or so down, which is exactly
when the composer is stuck to the top — so it was painted behind it every time.
`TimelineList` measures the composer, which is a sibling above it rather than a
parent, and sets the pill's `top` below it; measured and not assumed, because a
content warning, a row of attachments or a poll all make the composer taller.
The watching lasts only as long as the pill is on screen. Without a composer the
pill sits `--social-sticky-top` (the sticky scope band, see *The timeline
switcher*) plus 8px from the top. What the poll brings while the reader is
scrolled down is **held back** rather than inserted (`withheld`, ids the store
already holds, filtered out of `entries` and out of the place remembered for
the caught-up line): nothing moves above what is being read. The pill reveals
them and scrolls to the top; a poll that finds the reader back at the top shows
them without being asked, and switching lists lets them go. The next poll asks
from the newest post held, so nothing is counted twice.

On a touch screen a chronological list can be pulled down from the very top of
the column (`PullToRefresh.vue`, listening passively on `#app-content-vue` so
scrolling is never held up): past 64px of travel, letting go runs
`fetchNewStatuses()` (or the retry, when the list failed) while a small
plumeria turns; with reduced motion it stays still.

**One card, and a line only when there is a conversation.** The post a page is
about used to be drawn inside two boxes: `TimelinePost`'s own card, and around
it a second card in `TimelineSinglePost` — white ground, padding, rounded
corners, a shadow, and a border in the accent colour on top of that. What marks
the post the page is about is that it is the one at the top with the thread
hanging off it, so `.main-post` is spacing and stacking now and the card inside
does the drawing. The 24px it is indented by is the 16 of margin plus the 8 of
padding the lists above and below take, which is what puts every avatar in the
conversation on one line — the line the spine runs down. And the spine itself
is drawn only when `hasThread` holds, meaning there is a parent or a reply:
beside a post with neither, it was a line from nothing to nothing.

Under it, "No replies yet" is a small drawing over a line of muted text rather
than a heading. `EmptyContent` takes either a `scene` or an `illustration` name,
never both. Both are drawn in markup, not fetched as files. A `scene` is one of
the eight full-size drawings in `illustrations/AlohaScene.vue`: `tide`,
`islands`, `hammock`, `plumeria`, `bottle`, `board`, `wave` and `tracks`. Each
sits in the same round window, painted in a sunset palette (coral, plumeria
gold, lagoon teal, hibiscus). Every fill is that palette mixed in CSS with
`--color-main-background`, so a dark theme gets a dimmed sunset without a
filter. The sky is the exception: coral mixed into a dark page turns brown, so
under a dark theme the sky is dusk blue instead. The direct-messages page has
its own empty pane rather than a timeline, and shows the `bottle` scene there. An `illustration` is one of the small `currentColor` drawings
(`NoReplies` a shell, `QuietTimeline` a drop on still water, `NobodyYet` an
empty outrigger canoe, `NoMessages` a message in a bottle). A state with a small drawing keeps the compact layout;
the 60vh of height is room for the scenes only. NcEmptyContent pins any SVG in
its icon slot to 64px with `!important`, so `EmptyContent` overrides that for the
scene. The stock undraw pictures these replaced were licensed to this app by
permission and are gone; anything new has to be ours.

Every empty list goes through `EmptyContent`, so they all read the same way: a
drawing, at most a title and one sentence, and at most one action. Beside the
timelines that is follow requests and the held notification requests, a
profile's followers, following, collections and tagged photos, and the Lists
and Filters settings. The follow-request section in Activities is hidden only
when there are no loaded requests, no continuation cursor and no load error.
A continuation can remain after every displayed request has been answered or
when a page contains no resolvable accounts. The sections of Settings that list the reader's own
posts (drafts, scheduled, waiting for review, archived) keep a line of text:
a group of them is usually empty all at once, and four drawings stacked on one
page would be louder than what they say. So do the four cards of the Blocking
page, for the same reason.

**The Aloha look.** The same palette, used sparingly, in four more places:

- **A like blooms.** `TimelinePost` opens five plumeria petals (`PETALS`, a
  fifth of a turn apart) from the heart. They are gold at the base and the
  author's `--account-hue` at the tip, and they drift and fall away within
  0.9s. The `celebrate` flag is held for 1s so they finish before they unmount.
  Pressing the card opens the post unless the press was meant for a control;
  `pressedControl()` reads that from `event.composedPath()`, because the heart's
  icon is swapped for the filled one while the click is still bubbling, and the
  detached icon's `closest('button')` finds nothing.
- **Loading rolls in.** At the foot of a timeline, the next page's wait is
  `WaveLoading`: one wavelength-wide line slid by exactly one wavelength, so it
  loops without a jump. The first page keeps `TimelineSkeleton`, in the shape
  of what it stands in for: `rows` copies the flat timeline row (its padding,
  hairline and 40 px face, 36 px in the corner on a phone), `grid` draws the
  photo grid's squares (`ProfileMediaGrid`, on its first page) or the Videos
  page's 16:9 cards (`shape="video"`, `VideoBrowse`), and `page` is a heading
  and a few neutral blocks. While a lazily loaded page's code is on its way,
  `App.vue` draws it `standalone` (in the column that kind of page takes, with
  a heading) and picks the variant with `skeletonFor()` (`utils/skeleton.js`)
  from the route being opened: its `meta.skeleton` is a variant, a variant and
  shape, or a function of the route. The timeline route asks
  `timelineSkeleton()` (video cards for Videos, squares for Photos when the
  reader chose the grid, the neutral page for Direct messages, rows for the
  rest); a single post asks for rows, a collection and a place for squares,
  and every other route, Discover among them, gets `page`.
- **The composer says Aloha.** A post of its own is asked for as "Aloha, {name}.
  What’s new?", with the first word of the display name (or the user id). A
  reply, a quote, a caption, or a user with no name keep their plain prompts.
- **Federation is islands.** Discover's People tab ends with
  `FederationIslands`, below the search and the people to follow. It reads the reader's following list (pages of 50, at
  most six). `services/islands.js` groups it by server, keeps the eight
  busiest, and places them around the home island, sized by the square root of
  each count. A dashed route runs from each island home, its dashes moving
  towards home. The summary sentence is the map's `aria-label` too. The
  `islands` scene and one sentence carry the same picture into the first
  step of `FirstRun` and onto the empty Global timeline.

**A link to a post, opened cold.** `/@{username}` and `/@{username}/{token}` are
ActivityPub addresses first, so `ActivityPubController` owns them; a request
whose `Accept` header asks for HTML is handed to `SocialPubController`, which is
the browser half of those two routes and nothing else — it has no routes of its
own. Who is asking decides what they get. A reader with a session gets the app,
the very page `NavigationController::navigate()` serves at `/`, because the
client-side router has a view for each of these paths. This used to serve the
public page to everybody, so a link to a post or a profile landed a logged-in
reader on a page with a blue header, a "Get your own free account" banner and a
Follow button that started the remote-follow flow for an account they could have
followed with one click. An ActivityPub request is untouched by any of it.

For an anonymous reader, both the profile shell and the resolved single-post
shell are `PublicTemplateResponse`s. A profile whose well-formed `user@host`
handle is not cached here still receives that shell; the browser resolves the
account through `GET /api/v1/global/account/info`, whose anonymous rate limit
bounds remote lookups. The HTML request itself remains cache-only and never
WebFingers an arbitrary name. The profile view uses the local account endpoint
for a bare local username and the global resolver for a federated handle. Both
account-info routes are read-only public GETs and carry `NoCSRFRequired`, so a
signed-out browser can load the profile without a session token; the remote
resolver remains protected by its anonymous rate limit. This
detail matters after the post has been resolved: an ordinary `TemplateResponse`
is private by default, so Nextcloud redirects the visitor to `/login` during
the document request and throws away the already-rendered public status. The
public single-post shell also receives the safe `serverData` state and
serialized status before Vue starts; the guest timeline does not need a session
to fetch the surrounding public context. Authenticated readers still get the
normal `navigate()` shell.

The app writes its own links to a post as `/@acct/<nid>` — the numeric id its
client API uses — while the address a post is published under ends in a
different token, and the post used to be looked up by that address alone. So a
link opened in a new tab, a reload, or a link somebody sent found nothing,
provided no `item`, and the page said the post did not exist.
`SocialPubController::resolvePost()` falls back to `getStreamByNidUnder()` for
a numeric token, which also requires the name in the address to be the author's
(the username of a local author, `user@host` of a remote one), or any post could
be shown under any name; `PostReferenceProvider` resolves a link by nid the same
way. That is on the browser branch only: an ActivityPub request asks for a
post by its address, and answering a second identifier there would invent a
second canonical id for every post. The fallback goes through the same viewer
filter every other read does, so it shows what the reader may see and nothing
more. The other end of that is in `TimelineSinglePost`: the post the server
rendered into the page carries its *client* id, and the view goes on that rather
than on what is in the address, so `/context` and the store are asked in the one
identifier they speak. The initial-state post is only used when the address
names it — by that id, or by the last segment of its `uri` — since the page is
rendered once and the reader goes on reading, and a second post used to be
answered with the first.

An address that names nothing is a **404** rather than a 500. Looking an account
up used to try to *fetch* it, and a bare username is not an account anybody can
resolve, so the exception saying so came out as a server error; the lookup is of
what this instance already has now (`getFromAccount($username, false)`) — an
anonymous page request is no reason to webfinger whatever is in the address. A
visitor gets `templates/notfound.php`, a small guest page shaped like the
server's own; a reader with a session gets the app with a 404 status, and its
views say "User not found" and "This post is not available" once they have
asked.

The post route `/@{username}/{token}` also matches any one-segment token
under `/@{username}/…`, including `collections`. It is declared in
`appinfo/routes.php`, which is offered to the matcher after every attribute
route, so `/@{username}/collections` reaches `SocialPubController` regardless
of the order controllers contribute their attribute routes in.

On the client, `TimelineSinglePost` asks for the post itself when nothing has
loaded it — `timelineStore.fetchStatus()`, which is `GET /api/v1/statuses/{id}`.
`/context` answers with what is *around* a post and never with the post, so a
page reached from anywhere outside a timeline had nothing to draw. A tile on
Discover is exactly that: those posts belong to the Discover view and never
reach the timeline store.

The route parameter for `/context` is a string even when its contents are a
numeric status id. `StreamService::getContextByNid()` normalizes that decimal
string with `Nid::fromStorage()` before it reaches the query builder, whose
integer predicate rejects numeric strings under strict typing. Without that
boundary conversion, the public post shell could render its initial status, but
the follow-up context request returned 500 and the page displayed a timeline
load error.

**The pictures on Discover** were not drawn at all, and had not been since the
tab was added. `ProfileMediaGrid` builds each tile's route with the grid's
`account` prop, which Discover leaves empty because the grid is everybody's —
and `account` is a required route param, so `router-link` threw while resolving
and took every tile with it. A tile links at the account that wrote the post it
draws, falling back to the grid's own account where a post carries none.

**Hashtag trend buckets.** A trend window counts the public statuses published
at or after its start that carry the tag, to the second. That used to be one
grouped join of every tag row of the last ten days on every trends pass, five
an hour. It is now counted off `social_tag_hour`, one row per hashtag and hour
(`StreamTrendBuckets`): a window is the sum of the buckets from the first hour
that starts inside it on, plus the part of it before that hour, which is less
than an hour of posts and counted exactly from them — so the windows keep their
edges. Hourly rather than daily for that reason: the narrowest window is an hour,
and daily buckets would leave up to a day of posts to count exactly on every
pass. A bucket is never incremented; it is recounted from the posts whenever its
hour may have changed, so it is always what the join would have said for its
hour. Each pass (`settleTrendBuckets()`) recounts the hours of the public
statuses stored since the previous pass, found on the indexed `creation` with
five minutes of overlap for writes in flight — by the hour a post says it was
published in, so a late arrival counts where the windows count it — and the
hours in `social_tag_dirty`, which a deletion or an edit marks, once per hour
its public posts were published in rather than once per post; buckets older
than the widest window are dropped when the oldest kept hour moves, so once an
hour. A recount compares the hour with its stored buckets and writes only the
ones whose count moved (`trendBucketChanges()`), `TREND_INSERT_ROWS` (250) to an
`INSERT`: the hour the last pass ended in is recounted on every pass, and a pass
in which nothing moved writes no bucket at all. The first pass after the upgrade, which finds
no `trend_buckets_mark` in the app config, builds every bucket of the window in
one read of its tag rows. A window reaching further back than the buckets are
kept is counted from the posts as before. Review, hidden tags and the scoring
are untouched: what changed is where the five numbers per hashtag come from.

**The hashtags on Discover.** `TrendingHashtags` is a ranking rather than a
list of names: a row carries its position, the tag, how often it was used in the
window asked for, and a bar showing its share of the busiest tag on the list —
which is the only comparison these numbers support, since `history` from this
server is a single bucket for the chosen window rather than a series (the
`accounts` field is always `0`, so "how many people" is not something the page
may claim). The window itself is the useful part: `/api/v1/trends/tags` takes a
`period` of `1h`, `12h`, `1d`, `3d` or `10d` and **orders by that window's own
column**, so choosing one re-ranks rather than relabels, and an answer that
arrives after the reader has moved to another window is dropped rather than
drawn. The empty state says which of the two emptinesses it is: nothing tagged
in this stretch of time, or — over ten days — an instance where hashtags are not
used.

**Beside it, what other servers say.** The same tab carries a search box and, under
the ranking, a *Busy elsewhere in the fediverse* section; both draw `PeerTagRows`,
because a tag found by searching and a tag that is busy somewhere else are the same
row and differ only in what put it on screen. A row names the servers — "busy on
mastodon.social, misskey.io" — rather than counting them, since a named server is
checkable and "1 server" is not, and it counts only once there is no room left to
name. Typing **replaces** the ranking rather than filtering it: what is on screen
otherwise is one window on one server, and narrowing that to a word answers a
question nobody asked, so the box asks `/api/v1/directories/hashtags` and shows what
the servers said. A tag already in the ranking above is not repeated below it — the
same tag twice reads as a second opinion rather than as the answer to a different
question. A failure out there is quiet: the ranking is this instance's own and is
already drawn, and an error card about strangers' servers on a working page would be
this app apologising for somebody else.

Following is answered once for the page. `HashtagFollowButton` looks a tag up
for itself when nobody has told it, which is right for the one button on a
hashtag timeline and wrong for twenty on a ranking: it takes an optional
`known` list and reads its state from that instead, so the page costs one
`/api/v1/followed_tags` call rather than twenty lookups before anything can be
drawn. `null` means nobody has said, which is not the same as "not followed" —
hence a list rather than a boolean, since a `Boolean` prop cannot carry the
third state.

**What else a post's own page says.** Four things that belong to a post being
read rather than to a post being scrolled past.

`PostReactedBy` puts the faces behind favorites, boosts and quotes under the post,
through `GET /api/v1/statuses/{nid}/reblogged_by`, `/favourited_by` and
`/quotes`. ActivityPub collections and Bluesky's AppView supply actor ids or
quoted posts; cached profiles become avatar-bearing account objects, and
unresolved ActivityPub actors are queued for profile resolution.
`X-Social-Filling` stays set while either the network list or those profile
pictures are still being filled, so the visible row can reload after the
background work. Retries stop after eight attempts if a remote profile never
resolves. Nothing is requested when a count is zero, unless the reader hides
counts, in which case the number cannot establish that the list is empty. A
dozen faces at most, with the count saying how many there are in all, and each
row reloads on its own when its own count changes.

`PostDetails` is the fine print: the full date, the audience in the words the
composer uses, the language named rather than coded (`Intl.DisplayNames`, the
code itself when nothing can name it), when it was last edited, and — for a post
from another server — a link to where it actually lives. A local post gets no
such link, its own address being the page the reader is on. Mastodon's
`application` is not among these: the entity this app builds does not carry one,
and inventing a value would be worse than the absence.

The composer sits under the post, pointed at it, rather than at the top of the
page waiting to be summoned by a reply button. `Composer` takes `inReplyTo` for
this: it seeds `replyTo`, and it is a *default* rather than a fixed target — pressing reply on
another post in the thread retargets the box as it always did, and sending or
dismissing that reply comes back to the anchor rather than leaving the box
pointed at nothing. The header naming who is being replied to is hidden while
the target is the post directly above the box, where it would be the page
repeating itself. There is no box at all on the public page, where there is no
account to send from.

The anchor is the one thing that does not open the box. Everywhere else a
`replyTo` means a reply in progress, which is why it counts as expanded; a box
that is under every post would then be eight controls and a text area under
every post. So `expanded` ignores the anchored target, the box is a line of
placeholder until somebody clicks into it, and it closes again once the reply
has been sent. Pressing reply on the post it sits under sets `openedByHand`
directly — the target does not change there, so opening is the whole of what
that button can do.

**And it closes by hand, without losing anything.** A click elsewhere collapses
an idle composer and may do no more than that — a stray click must not take a
half-written post with it — so a box with a single word in it stayed open, and
the only way back to a line of placeholder was to delete the word. The close
button in the composer's header is the way out, and it **throws nothing away**:
`closedByHand` wins over everything `expanded` would otherwise stay open for,
the text stays in the box, and the draft stays on disk. Opening it again — a
click, a reply, the compose shortcut, or the next visit to the page — puts the
reader back where they were. A half-written post is not something to ask
somebody about at the moment they are trying to get it out of their way; it is
something to still be there when they come back. The button is not offered where
there is nothing to close *to*, which is the New post dialog, whose own way out
is the dialog's. Posting still empties the box, through one `clearComposer()`, so
a field added to the composer cannot survive a post by being missed off one of
two lists.

**Every panel the toolbar opens closes from itself.** The poll, the content
warning, the preview and the place picker were opened by a button in the toolbar
and could be shut only by finding that same button and pressing it again — a row
further down, and a thing to work out rather than see. Each carries its own close
now, beside the schedule editor's, which has had one all along; the button in the
toolbar keeps working and still says which state it is in. Closing takes what
belongs to the panel with it, as pressing the toolbar button always did: the
poll's options, the warning's text, the place. The place picker keeps its
narrower `Remove the place` as well — that one clears the choice and leaves the
search open, where the close puts the panel away and leaves the post without a
place, which is what an unpressed pin means.

The draft on disk (`src/services/draft.js`) is the same promise across a reload
or a navigation, and it holds everything in the box: the text, the content
warning, the audience, the language, the reply policy, the poll, the scheduled
time, the place, a video's title, the card, and **the team account it was being
written as** — which is checked against the teams once `loadTeams()` has them,
since a draft can outlive leaving one. The composer builds it as one computed
`draft` and writes it whenever that changes. Attachments are kept by the id of
their upload (the upload made on attaching, not a filtered copy), with the alt
text as typed, the focal point and the filter. They come back at once, marked
`checking`, and Post waits while `restoreDraftMedia()` asks
`GET /api/v1/media/{id}` about each: an upload the server no longer has (a 404)
is taken off with one toast for all of them, and one it could not be asked about
stays as the draft had it. A filtered picture has its bytes fetched back into a
`File`, because the filter is baked in from the file as the post is sent; when
that fails the filter is dropped, so the preview shows what would be posted.
Choosing a filter for any picture with no file in the browser — added from
Files, written again from a deleted post — fetches it the same way
(`fetchMediaFile`, kept under `objectUrl` for the swatches), and Post waits for
it; one that cannot be fetched stays unfiltered, with an error toast.

The one thing a draft cannot hold is an upload that has not come back, which
has no id yet. That alone is what the leave guard asks about: a `beforeunload`
listener and a `router.beforeEach` guard the composer registers on mount and
removes on unmount, both silent unless `hasPendingUploads`. The router's
question is `admin/ConfirmDialog.vue`, and the navigation waits on its answer.

**Drafts are the same on every device.** Each draft of a post is also a file in the person's Files,
`Aloha Social/Drafts/<ID IN CAPITALS>.json`, which the Apple, Android and desktop
apps read and write by the same rules. All of it happens in the browser, over
WebDAV with the person's session (`remote.php/dav/files/<uid>/…`); this app has no
route for it, and the server knows nothing of drafts.

| Module | What it does |
|---|---|
| `services/draftSync.js` | When: 5 s after the page settled, when a list of drafts opens, 3 s after a draft was kept, deleted or let go of (`DRAFTS_CHANGED`), and on `focus` or `online` at most once a minute. In the main bundle; it fetches the rest, the `draft-sync` chunk, with the first sync |
| `services/draftSyncState.js` | The switch, the ledger, and how the last sync went, for the list and the settings |
| `services/draftSync/format.js` | The file: `format` 1, `id`, `updatedAt`, and either a draft object or an explicit deletion time on a tombstone. Incomplete or contradictory envelopes, newer formats and unreadable files are left alone |
| `services/draftSync/content.js` | A composer draft as the file's `draft`, and back |
| `services/draftSync/merge.js` | `plan()`, pure: the drafts here, the files there and the ledger in, the steps out |
| `services/draftSync/synchroniser.js` | Carries the steps out, records each in the ledger, and starts over on a 412 |
| `services/draftSync/folder.js` | PROPFIND, GET, PUT with exact `If-Match` or `If-None-Match: *`, DELETE, and MKCOL once there is something to upload; existing files without strong ETags are deferred |
| `services/draftSync/tabs.js` | Web Locks, or leases in `localStorage` where there are none: which drafts are open in a composer of any tab, and one sync at a time |

The ledger (`social.drafts.ledger`, per user and browser) holds, for each draft, the
time both sides last agreed on, whether that was a deletion, and the file's etag, so
an unchanged file is not downloaded. Both sides changed: the newer version keeps the
draft, the older becomes a copy marked `isConflictCopy`. An edit outweighs a
deletion. A tombstone is cleared from the folder after 60 days.

**Losing a draft here is not deleting it.** Only `clearDraft()`, which publishing,
deleting and emptying the box call, notes a deletion (`social.drafts.removed`). A
draft the ledger knows but this browser has neither the draft nor such a note of is
a file it has not seen: it is downloaded again. So neither the seven-day expiry
nor a cleared storage can delete a draft on the phone. Drafts that are synced, or
have a file, do not expire at all; a `''` draft older than a week moves to a slot of
its own, so that New post opens empty.

A draft has its id for life, whatever slot it is in. Account-scoped drafts from before sync are migrated in place when their identity can be saved; until then their words remain readable but are not synced. Unscoped drafts are never adopted. Turning sync off cancels the active run, and an unreadable switch disables sync. One that arrives gets the slot
`draft.<ID>` and never takes the place of what is being written; such a slot stores
`inReplyToId` and `quoteId`, as `redraft.*` does. The file as it arrived is kept with
the draft (`carried`): `contentOf()` changes only the fields the composer changed, so
a thread's other posts, the quote policy or fields of a newer app travel on. What only
this composer has (an event, focal points, picture filters, alt text not saved yet) goes
under `web` in the file; when an app that drops unknown fields returns the draft, the
copy here still has them. A draft with `threadSegments` is not opened in the composer
(`threadOf()`).

`useComposerDraft` holds the draft in the box (`held`, told to the other tabs with
`holdDraft()`), and writes nothing until something in the box changes: a draft that was
only opened is no new version. `idempotencyKey` belongs to one version of the words.
It changes with them, and the post is sent with it, so that a draft posted on two devices
is one post; `idempotencyKeeper` never uses it for a second body. In an open composer, the exact prepared request survives a failed or lost response: games keep their first resolved text, generated cards keep their uploaded attachment, and the same request keeps the key. A change to the draft version, audience, reply target or author discards that preparation; the next post after a successful send prepares its own body.

And when the thread is shorter than the post says it is, the page says so.
`replies_count` is what the post's own instance reported plus what has arrived
here, so the two differ honestly: a reply from a muted or blocked account is
filtered out of the thread but still counted, and a remote thread is only ever
as complete as what has reached this server. The note counts against the
*direct* replies on screen, since that is what the number on the post counts,
and it waits for `TimelineList` to emit `settled` — before that, every reply is
one this page has not drawn, and saying so would be counting the loading.

Saying it out loud found a counter that was wrong. Deleting a reply removed its
row and left its parent's `replies` detail alone, so a post whose reply had been
deleted claimed one that no page could ever show — invisible until something
compared the number with the thread. Both deletes now recount:
`NoteInterface::delete()` for a `Delete` that arrives from another server, and
`StreamService::deleteLocalItem()` for your own post, which never passes through
that interface at all. The arithmetic itself is `StreamRequest::recountReplies()`
— `remote_replies` (what the post's own instance reported, which nothing here can
see) plus the replies stored here, counted in the same statement — which is a recount rather than a bump, because the
two things that move the number cannot both be expressed as one, and a recount
repairs a count that has already drifted instead of tracking one. It runs after
the row is gone, or it counts the reply it has just removed.

**The counters are columns** (`Version1000Date20261008000600`). Replies, likes,
boosts and dislikes used to be keys of the `details` JSON, and every writer of
that blob — a like, a boost, a reply, a dislike, the remote-count refresh, but
also a quote approval or a reply approval — read the whole of it and wrote the
whole of it back, so two landing on one post together kept whichever wrote last.
Each counter is now a column of `social_stream`, and `StreamRequest::recount()`
is its one writer: `SET count_x = <origin's half> + (SELECT COUNT(*) …)` in a
single statement, so no writer carries a number it counted earlier and the last
statement to run includes everything committed before it. Replies are counted
from the table being updated, through a derived table (`SELECT c FROM (SELECT
COUNT(*) AS c …)`), which is what MySQL needs to allow that. The origin's halves
(`remote_likes`, `remote_boosts`, `remote_replies`) are absolute numbers written
by `Counts\CountWriter` and stay in `details`. `Stream::importFromDatabase()` lays
the columns over the `details` keys, so every reader — the client and Mastodon
APIs, the ActivityPub collections, statistics, the annual report — is unchanged;
a column at zero adds no key the blob did not have. The JSON keys are no longer
written by the counter writers and go stale; nothing reads them past the overlay.
For the posts stored before the columns, `Cron\BackfillCounters`, queued by the
upgrade, copies the JSON into the columns in pages of `nid`; until it reaches a
post, the post shows zeros. It writes only a column still at zero, so a counter
recounted in the meantime keeps the newer number and the post's others are
still copied.

Everything else in the blob — an edit's `mentions`, the origin's halves of the
counts, a quote's or a reply's state, the hidden replies of a thread, the
detached quotes — is written by compare-and-swap rather than as a column:
`StreamRequest::changeDetails()` reads `details`, changes only its own keys, and
writes the result with `UPDATE … WHERE details = <what was read>` (`IS NULL`
for none), the one form every supported database answers atomically without a
JSON function of its own. A write that finds the blob changed in between reads
it again and changes its keys on that, once; a second loss is logged, the
mentions wait for the next edit and the counts for the next ask.
`updateMentions()`, `CountWriter` and `updateDetails($post, ...$keys)` — which
writes the named keys as a post read earlier holds them — all write through it;
nothing puts a whole blob it read back over what is stored.

**A post is a link to itself.** Pressing anywhere on a post in a timeline opens
the post with its replies — the card, its picture, its video. `TimelinePost`
works out `postRoute`, which is `null` for exactly one post: the one whose page
the reader is already on (`$route.params.id`). A reply on that page is another
post and links to its own page like any other. `onPostClick` is what keeps the
card from swallowing everything else: a link, a button, a control, a modified
click asking for a tab, or a press that ended a text selection all keep their
meaning. Below the card, `PostAttachment` takes the same route as a `to` prop —
where it is set, a press on the media routes; where it is `null`, it opens the
viewer — and `MediaAttachment` takes an `interactive` flag that decides whether
a video gets `controls` at all. A player in a timeline would put a play button
in the way of the post and swallow the press meant to open it; the poster is
what the reader is choosing from. On the post's own page the media is the
subject again: the picture opens full size, the video plays.

**An avatar is a link.** `ActorAvatar` and `TimelineAvatar` wrap the face in a
link to the account, so the most obvious thing on screen to click does the
obvious thing wherever either is used. Three cases, because a link has to go
somewhere that exists: the router where there is one; the account's own address
where there is not, which is the profile section this app adds to a Nextcloud
user page — a custom element running an app of its own, where a `router-link`
resolves to nothing and takes the avatar with it; and nothing at all for an
actor with neither a handle nor an address. Each link is named ("Open the
profile of @alice"), because its only content is an avatar with empty alt text.
`link: false` turns it off where the avatar already sits inside a link — two
nested anchors is invalid and the browser resolves it by dropping content — and
on the composer's reply and quote lines, where following one would abandon a
draft.

Local profile links on author names and avatars use `localProfileUrl()` to open the canonical Aloha Social page with the account handle. They remain valid when Nextcloud profiles are disabled, the Nextcloud login is not disclosed, or the actor belongs to a team. The native profile integration and its explicit sidebar shortcut are independent. The browser profile route checks a dotted local username before treating it as a Bluesky handle, without changing protocol-specific lookup semantics or performing anonymous remote retrieval.

**The sidebar's “My profile” shortcut leaves the Aloha Social router.** The Aloha Social
posts section is registered on Nextcloud's user profile page by
`ProfileSectionListener`; its custom element fetches the selected user's Aloha Social
account summary and statuses and renders them in that page. The page knows its user by the user id, which the account's username need not be, so the listener puts the username into the initial state (`profileAccount`, `''` for a user without an account) and the section asks the API by it. Nextcloud renders the page, and fires the event, for visitors who are not signed in too, and the page's address is the login: for such a visitor the listener does nothing where the username is not the user id, so the section is left off rather than mapping the login to the account (the rule `Person::nextcloudUser()` follows). Above the posts, the
section shows localized post, following, and follower totals from the same
account response used by Aloha Social's profile header. The **My profile** shortcut therefore uses Nextcloud's generated `/u/{uid}` URL. The adjacent **Aloha Social profile** shortcut remains inside Aloha Social's router at `@{acct}`, preserving the app's own profile editor for ActivityPub fields, links, biography and banner. `generateUrl()` preserves the installation web root and
`encodeURIComponent()` keeps unusual user IDs inside one path segment. Because
this destination belongs to another Nextcloud page, its navigation row is a
normal browser link: it works with modified clicks and is not marked active by
Aloha Social's router. The Navigation test covers the generated destination and
external navigation behavior; the profile integration test checks the three
counts and fetched posts.

**Account previews.** `AccountHoverCard.vue` is the card that opens when the
pointer rests on an avatar or a mention, fetched once per handle and cached in
the account store. Keyboard focus on the link opens it too, and the link carries
the popover's `aria-expanded` and `aria-haspopup`: the default slot hands them
over as `triggerAttrs`, because the span that wraps the link may not have them.
It answers "who is this?" without opening the profile, so it
carries what the profile header does: display name and handle, when the account
joined, the bio, up to four of its metadata fields (`src/utils/profileFields.js`
parses those out of the HTML Mastodon sends them as, and the profile page uses
the same function so the two cannot disagree about what a link is), and the
three counts. Badges say what is true *of* the account rather than about it —
that it follows you, that it approves its followers, that it is automated — each
of which is something somebody deciding whether to follow wants before they
click. Everything is conditional: a card built from what a status carried knows
less than one built from a lookup, and a gap is better than an invented value. Two rules keep it consistent. Every avatar that *stands for
somebody* goes through `ActorAvatar` (or `TimelineAvatar`, which adds the
instance ring) rather than a bare `<img>`, so the small ones preview too — the
face on a "X boosted" line, the one on a notification, the ones in Discover.
And **every** `NcAvatar` in the app passes `disableMenu`, without exception,
because for a *local* account it otherwise hangs Nextcloud's own profile card
off the same hover and opens it over the top of this one: the reader would get
a different card depending on which instance the account was on. There is one
account preview in this app and it is this app's. The avatars that are not a
reference to somebody else — the reader's own face in the composer, the profile
header of the profile you are already reading, the two on the remote-follow
page — simply have no card rather than Nextcloud's.

That rule is the kind a new avatar added next year cannot be expected to
remember, so `tests/js/hoverCard.test.js` reads the templates and fails with the
file and line of any `<NcAvatar>` that is missing it.

`QuotedPost.vue` renders a status's `quote`. Only an `accepted` quote whose
`quoted_status` came back becomes a card; `pending`, `rejected`, `revoked` and
an accepted quote the reader may not see each get a line saying which, because
a quote that silently renders as nothing is indistinguishable from a bug. A
quoted post that itself quotes something is not nested a second time — the
component prints one line and stops, so no chain and no cycle can recurse.

**The Photos view.** The sidebar's `Photos`, directly under Home, is a timeline
with `media_type=image` — what people showed rather than what they said. It is
the same query and the same filters, one predicate narrower, so nothing about
visibility, blocks, mutes or silencing is decided twice.

It asked `only_media` alone until 0.26.70, which is Mastodon's question — *does
this post carry an attachment* — and is not the one a page called Photos is
asking: measured against a live instance, forty posts of that timeline carried
twenty-five video attachments. `media_type` is the app's own narrowing and the
profile's Photos tab and Explore's Photos tab were both already sending it;
this one page was not. `only_media` still goes out beside it, so a server that
has not been upgraded yet answers with media rather than with everything. A post
carrying both a picture and a video is `mixed` and is in both pages, which is
what `limitToMediaType()` already said.

Which people is the same switcher: Photos carries it too, so the photos of the
people you follow, of this instance and of everywhere are one control apart.
The scope rides in the **query** (`/timeline/photos?scope=timeline`) rather than
in a `type` of its own, for two reasons: the sidebar's Photos entry stays lit
whichever scope is being read, and the page is one page with a filter on it
rather than three pages that happen to look alike. It is the route's own three
words there as well (`timeline`, `federated`, and nothing at all for My Feed),
so no part of this translates between two vocabularies. The scope arrives from
the address bar, so `Timeline.vue` reads it rather than trusting it: anything
that is not one of the two named scopes is the default. It is also part of what
`Timeline.vue` reports as the timeline's params, which is what makes changing it
refetch instead of leaving the previous photos on screen.

**The Photos page is a photo feed.** `Timeline.vue`'s `display()` answers
`photos` for Photos, unless the reader chose tiles (`services/photoLayout.js`),
which is `grid`. A profile's tabs and Explore's Photos tab keep `ProfileMediaGrid`,
where the reader is choosing what to open. `TimelineList` takes `display: 'photos'`
through the same list as `list` (`readsDown`): paging, the new-posts pill, read
markers, the live updates, j/k focus on `.timeline-entry` and the For you tracker
(time in view, and a press on `.photo-post__media`) are unchanged. It hands each
`TimelineEntry` the `photoPost` to draw instead of the face and `TimelinePost`:
`PhotoPost`, an async chunk (`photo-post`) named by the list and not by the entry,
which the profile page's small script knows every chunk of.

`PhotoPost` is `TimelinePost` with another template (`extends`): liking, boosting,
the refusals and their reasons, the l/b/o shortcuts, the covers for warnings,
filters and sensitive media, translation and the menu are the same code. The age,
place and visibility are `TimelinePostHeader`'s computeds. `setup()` is not
inherited through `extends`, so it repeats the two composables. It overrides
`reply()`, so `r` opens the comments.

- **The picture.** `feedRatioOf()` (`GalleryRatio.js`) holds the frame between 4:5
  and 1.91:1 (`FEED_TALLEST`, `FEED_WIDEST`), and `GalleryMedia` with `fit: 'cover'`
  crops it at the stored focal point (`--focal-position` from `positionOfFocus()`).
  `unscaledWidth()` caps the frame's width where `cover` would scale the picture past
  its pixels: `min(width, height × ratio)` of `meta.original`, falling back to
  `meta.small`. The original rather than the preview: the server's preview is at most
  800 pixels on its long side, and holding an upright picture to it would draw every
  one narrower than the column. Several pictures are a `GalleryCarousel` in the first
  one's clamped shape; it pages on a touch swipe (40 px, mostly sideways, mirrored in
  RTL; a mouse keeps the arrows). `openable: false` draws no button over the picture:
  a press on it is half of a double tap.
- **Double tap.** Two presses on `.photo-post__media` within 350 ms that were not on
  a control (`pressedControl()`) draw a heart for 900 ms and call `like()` only when
  the post is not liked, so a double tap never un-likes. The heart's animation is off
  under `prefers-reduced-motion`; it is still drawn.
- **Comments.** `PhotoComments` (an async chunk, `photo-comments`) reads
  `GET /api/v1/statuses/{id}/context` itself, as `ProfileStatusCard` does, rather than
  through the store, whose timeline is the feed beneath it. It is teleported into
  Nextcloud's app shell as a sibling of the scrolling feed, out of the row's
  containing block and paint containment.
  The panel shares the available inline space with the feed and never crosses the
  shell's edge; at 1100 px and narrower it becomes a bounded bottom sheet over a
  scrim. The comments and reply composer have independent overflow boundaries.
  The `commentThread()` helper groups the visible descendants by exact parent
  ID, preserves sibling order and walks branches parent-first. Missing or hidden
  parents begin a detached branch rather than being presented as the photo's
  own direct replies. The full single-post thread and read-only embedded profile
  preview use the same ordering. Photos caps indentation at three levels, but
  keeps the full depth and a direct link to each visible parent. Selecting a
  reply opens a keyed `Composer` anchored to that exact comment and its own
  interaction policy; the caption's composer remains available on cancellation.
  The scoped composer does not listen for other posts' global reply intents.
  Once it posts, the thread is read again and the actual new row is scrolled
  into view; late context responses cannot replace a newer request. One panel is open at a time: which post's is a
  module-level `ref` in `PhotoPost.vue`.
- **The comment field** under the caption posts through the store's `post()` with
  `statusPayload()`, addressed the way the composer addresses a reply
  (`participantsOf()`, `fullHandle()`), in the post's visibility.
- **Fetching ahead.** An `IntersectionObserver` with a 200% bottom margin fetches each
  post's `preview_url`s, every slide of a carousel included, once it is about two
  screens away: not behind a cover, and not when `savesData()`
  (`src/utils/saveData.js`: `navigator.connection.saveData`, or
  `prefers-reduced-data: reduce`) says the reader asked to save data.

**Posts, Photos and Videos on a profile.** The same switcher, above the account's posts, asking the server a different question rather than filtering the page on screen — a page filtered in the client is a page that can come back empty while there are still videos to find. (The Videos page's chips are the one place that filters in the client, and they ask for further pages themselves to keep from coming back empty; see **The Videos view**.) The tab rides in the query (`/@alice?media=video`) so a profile stays one route and every link to it still names the same one, and the word is the API's own.

Behind it: `only_media` is Mastodon's own parameter on `/api/v1/accounts/{id}/statuses` and had never been passed on; `media_type` is a **Aloha Social extension** that narrows it to one kind, because Mastodon has nothing finer and two tabs need the difference. `ProbeOptions::setMediaType()` takes only the three kinds an attachment can be — `image`, `video`, `audio`, which are the first half of its MIME type and so the only values the column can hold — and reads anything else as no preference, since the value arrives from a query string. `media_type` implies `only_media`: a post with no attachments cannot be one carrying a video. The predicate is `SocialLimitsQueryBuilder::limitToMediaType()`, a `LIKE` on `"type":"video"` in the stored attachments — the column holds them as the client sees them, there is no column to compare and no JSON support to rely on across the three databases this app supports, and a description containing the same text is stored with its quotes escaped so it cannot collide. Unindexed, like the silenced-instance filter and for the same reason: it runs on a list something else has already narrowed to one account. Pinned posts are left out of a filtered tab, being about the account rather than about a kind of attachment.

**The profile page is for reading.** The Aloha Social section embedded in Nextcloud's `/u/{uid}` profile never mounts a post composer; new posts are written from the Aloha Social app. It shows the account's posts for any visitor, and adds **My Feed** only when the signed-in account owns the profile. **Local** and **Global** show the viewer's public Aloha Social timelines. The account banner is fetched from Aloha Social's account endpoint and shown only when it is a custom header rather than the avatar fallback. When Nextcloud's native profile header exists, the component teleports the decorative banner into that header, behind its avatar and name; the image stays at the top of the Aloha Social section as a fallback when the header is absent. The native header has a `top: -40px` offset; the teleport makes it positioned and activates that offset, so the Aloha Social banner explicitly resets `top` and `bottom` to align with the content and avoid a 40px coloured strip beneath it. Public local post links use the canonical Aloha Social post route; remote and non-public posts keep their existing Aloha Social or ActivityPub destination. The native Profile app remains responsible for its follower and post totals.

**External post embeds.** Public local post pages advertise `/api/oembed` through a `Link` header. That endpoint returns a rich oEmbed document whose iframe targets `/@{username}/{token}/embed`; it answers only for local posts with `visibility=public`. The embed endpoint repeats that check independently and serves a small HTML document instead of the application shell; missing, remote, unlisted, followers-only and direct posts all return the same 404. It sanitizes the body, preserves content warnings in a collapsed disclosure, and shows author/avatar/date plus same-instance image, video and audio media, so embedding does not silently contact a third-party media host. Cross-origin framing is enabled on the embed response only, through its CSP `frame-ancestors`; the app shell and ordinary public post page retain Nextcloud's framing policy.

**Federated media recovery.** A remote `Note` can have `source.attachment` while its stored `attachments` column is `[]`, for example when an earlier import could not persist a CDN image. The normal renderer only reads the latter, so the post text remains visible while every image disappears. `social:media:recover` walks remote rows with an empty attachment list by `nid` in pages of 50, decodes the original ActivityPub object, and feeds its attachments through the same `Stream::importAttachments()` and `DocumentInterface` path used by an incoming post. It reads `attachment` in either shape ActivityPub writes it, a list or a single object on its own. It writes only the recovered attachment list and its derived `media_kind`; a conditional update leaves a concurrent import intact, and the summary counts those separately (`already filled`) so a run that changed nothing can be told from one that failed. Documents without an ActivityPub id receive a generated id on each import, so `DocumentInterface::save()` first looks for the same URL under the same parent post and reuses that row's id, nid and stored copy. This avoids both duplicate downloads and a newly generated `/media/{uuid}` URL that has no cache row behind it. The command has a read-only `--dry-run` and an examination `--limit`. Existing posts with media, local posts, and originals without an attachment list are never changed. A media failure does not rewrite the post's text, recipients, or publication metadata, and another run can retry a post that remained empty.

**Direct messages are one private chat per person.** `DirectMessages.vue` uses Nextcloud Vue controls and the full Aloha Social app-content width for a two-pane layout: the left column owns conversation search, compact all/unread filters and one conversation row per person; the right column owns the selected conversation, its scrollable message lane and a private-message field. The new-chat pane starts with deduplicated people from existing conversations and the signed-in account's following list, then searches cached and resolvable accounts by name or handle through `/api/v1/accounts/search`. This endpoint returns a plain array of Mastodon-compatible account objects; the older `/api/v1/global/accounts/search` returns the same entities wrapped in `result`. The search delay and request counters keep stale responses from overwriting a later query; an explicit error state distinguishes failed searches from no matches. Selecting somebody reuses that person's existing conversation where possible; the new-chat header and composer then use the same visual structure as a thread rather than a separate contact card. The composer has no audience selector. Each send sets direct visibility and adds the protocol-required recipient mention internally; the chat removes the leading recipient routing mention from message bubbles and inbox previews whether the server returns it as an h-card, a mention link, or plain text, and a preview also drops the reader's own leading handle — what a message from the other side opens with — as does the bubble in a chat of two; later mentions remain in the message. Context-loaded messages receive saved link-preview cards through the same batched attachment service used by timelines, so previews render inside the chat without fetching arbitrary URLs in the browser. The native conversation action dismisses the thread from this viewer's inbox; it preserves the statuses and a later message makes the conversation reappear. Duplicate API threads for the same peer are collapsed in the inbox. Incoming and outgoing posts render as separate bubbles aligned to opposite sides, while consecutive messages from the same account are grouped without repeating the sender label. Opening a thread fetches its context and marks it read; sending a reply targets the latest message and stays private. At mobile width the view becomes a single pane whose Back button returns to the list.

The Aloha Social section embedded in Nextcloud's `/u/{uid}` profile deliberately
leaves post/follower/following totals to the native Profile app, which already
renders those numbers. Each status card adds its Favorites and Comments controls
inside the native card footer: Favorites loads the existing `favourited_by` and
`reblogged_by` data only when opened; comments load the status context on demand
and display direct replies only. The Open post link uses the status's public
URL, so it works in the custom element without relying on Aloha Social's main Vue
Router instance. The profile owner also sees a separate **My Feed** section,
loaded from the authenticated home-timeline endpoint with cursor pagination;
it is never requested on another person's profile, so followed/private posts
cannot leak into a public page.

**The tab also decides how it is drawn**, and there is nothing beside it to say otherwise: Posts is what somebody wrote, so it is a list of posts; Photos and Videos are what they showed, so they are grids. There used to be a grid/list switch here, remembered across profiles, and it could disagree with the tab — `ProfileMediaGrid` kept only the posts carrying a picture, so Posts showed sixteen of them as a list and three as a grid, with nothing to say where the other thirteen had gone. One question, one answer. The empty state comes from `TimelineList` in both views for the same reason: the grid carried one of its own that said "No photos yet" whatever the tab was, so an account with no videos was told it had no photos.

**The pictures above the posts.** On the Posts tab of an account whose profile shows Photos, `ProfileMosaic.vue` draws up to three rows of three of its newest pictures above the pinned posts, headed by a link to the Photos tab. It reads them as that tab's first page, fetched ahead with `prefetchTimeline({ type: 'account', account, params: { media: 'image' } })` and read back with `getHeldTimeline()`, so opening Photos afterwards puts the same page on screen without a request, and coming back to Posts finds it held. Fewer pictures than fill a row draw nothing: one square over a list of posts is not a preview of anything.

**The Videos view.** The sidebar's `Videos`, directly under Photos, is the same
page again with `only_video` — this app's own narrowing of `only_media`, because
a video timeline that asked Mastodon's question would answer with every holiday
photo on the instance. It carries the same switcher, in the same query
(`/timeline/videos?scope=federated`), through the same `isScopedPage` branch in
`Timeline.vue`: Photos and Videos differ in one predicate and in nothing else,
which is why `TimelineSwitcher` takes the page it is scoping as a prop rather
than a `photos` flag.

Two things make a post a video, and the query asks both (`limitToVideo()`): an
attachment whose Mastodon `type` is `video`, or a post that arrived as a PeerTube
`Video`. The second counts whether or not this instance found a playable file in
it — the post is a video either way, and a timeline that hid the ones it could
not play would be hiding exactly the videos worth reporting.

**It is drawn as a video site's front page.** `Timeline.vue` gives the Videos
page `display: 'videos'` (Photos keeps `grid`), a wider column
(`social__wrapper--videos`) and no composer; `TimelineList` keeps the paging,
the new-post pill, the push and poll catch-up, the errors and the empty state,
and hands the timeline to `VideoBrowse.vue`, which draws it and emits `more`
when it wants another page. Each card is `VideoCard.vue`, and everything it
says comes from the status's `video_card` (`Stream::exportVideoCard()`, the
contract in API.md): the title, running time, thumbnail, views, live flag,
category and publication date of every video post, whatever it arrived as,
with null for what its origin did not say. The channel is the status's
`account`.

- **Rows.** The number of columns comes from the component's measured width
  (`columnsFor()`: one below 560 px, two below 880, three below 1180, four
  above) and is the one number the CSS grid and the keyboard both use. The grid
  is cut into runs of whole rows with a shelf after each run rather than one
  grid with the shelves inside, so no row has a hole and the DOM order is the
  reading order. The arrow keys move a card or a row (left and right swap in a
  right-to-left language), Home and End to the ends.
- **Chips filter in the client.** All, Live (only when a loaded video is
  live), the categories of the loaded videos and Recently uploaded (posted in
  the last seven days, by `created_at`) choose among what the timeline holds
  (`utils/videoCard.js`). Category and live sit in the `details` JSON, with no
  column and no index, and a chip is offered only for what is loaded, so the
  server is not asked; instead a chip that leaves fewer than `FILL_TARGET` (12)
  cards asks for further pages, at most `MAX_FILL_PAGES` (5) before it offers
  **Look further**, so a filter cannot page through a whole timeline by itself.
  A boost and the post it boosts are one card.
- **Shelves** are each fetched once per scope the page is read at, beside the
  timeline (`timelineStore.fetchSideList()`, which asks the way that list
  would and holds nothing): **Shorts** (`only_short` in the same scope; a card
  opens `/shorts?scope=…&start={id}`, and `VideoShorts` jumps to that post
  once it has arrived), **From channels you follow** (the home scope with
  `only_video`, not on My Feed, which is the grid itself, and not without a
  session), and **Continue watching** (`GET /api/v1/videos/continue`, read
  once per page view and only with a session). Continue watching says that it
  is loading, that nothing is waiting yet, or that the list could not be read
  and offers to ask again; only a shelf with videos draws a row of cards and
  cuts the grid short. Under a chip there are no shelves. It is read on mount:
  the Videos page and a single post are different route components, so coming
  back through the router mounts the page again and asks again; a scope change
  within the page keeps the list, which is the same list in every scope.
- **Watch progress** is the server's (`WatchService`, one `social_watch` row
  per video and reader). `/api/v1/videos/continue` hands each status back
  with `watch_progress` (`WatchRequest::unfinishedProgress()`, the same query
  as before with the row's position, duration and time); every other list
  carries it as null. `services/videoProgress.js` keeps what that answer said
  by post, and `progressOf(status)` — `{position, duration, fraction,
  updatedAt}` or null — is the one place a card asks for its accent bar, so a
  player that reports positions with `POST /api/v1/statuses/{id}/watched`
  needs nothing more on this page.
- **Hover preview.** After 600 ms of the pointer on a card, a muted, looping
  `<video>` of the first video attachment plays over the picture and is
  removed when the pointer leaves. Only for `(hover: hover) and (pointer:
  fine)`, never with `prefers-reduced-motion`, `prefers-reduced-data` or
  Save-Data (`mayPreview()`), and never for a live, sensitive or filtered post.
- **Upload a video** (`VideoUploadButton.vue`) opens a `video/*` file picker
  from the press itself — a picker opened after the composer had loaded would
  no longer be in answer to the press, and browsers refuse it — then opens the
  composer in a dialog with the file handed over as `initialFiles`, which it
  attaches through the same code as a drop.

**The player.** A video's own page (`VideoHeader.vue`) plays it in
`VideoPlayer.vue` rather than in a post's attachment. Where the bytes come from
is decided in one place for every player in the app,
`services/videoSource.js`, which `MediaAttachment` uses too: the file; a remote
HLS playlist, proxied, through hls.js (fetched lazily) everywhere but Safari;
or a local video's ladder beside its file, which falls back to the file on a
fatal error.

- **The controls are the player's own, not the element's.** The `<video>` has
  no `controls` attribute. That is a decision (#2703), not an omission. A
  native `<video controls>` was checked in Chromium, Firefox and WebKit (a
  Playwright page playing the same local clip); it has the same handful of
  controls in all three, and nothing else:

  | | Native controls | `VideoPlayer.vue` |
  |---|---|---|
  | Play, seek, volume, full screen | yes | yes |
  | Picture in picture | yes in Chromium and Firefox; WebKit has `webkitEnterFullscreen` instead | where the API exists, with the iPhone fallback |
  | HLS | Safari's own; Chromium and Firefox need hls.js and have no menu for its levels | hls.js, or Safari's native playback |
  | Quality levels | no API and no UI | hls.js levels, Auto first |
  | Chapters | not representable | a list of moments to press |
  | Subtitles | an engine menu over the element's `<track>`s only | `<track>`s plus the tracks hls.js finds in a playlist |
  | Playback speed | engine-specific, not extensible | 0.5–2×, kept across videos |
  | Resume and the mini-player | the app can seek the element; there is no place for the notice or the hand-off | yes |
  | The app's keyboard shortcuts | the engine's own keys only | one documented set, with the player tests covering them |
  | Accessible names and states | UA shadow DOM: empty to Playwright's accessibility snapshot in all three engines | labelled buttons and sliders, `aria-pressed` on what latches, a live region |

  A hybrid — native controls where they are richer, this bar otherwise —
  would give the same video a different set of controls in every engine and
  two accessibility models to keep working, for the one part of the page that
  has to behave the same everywhere. The app's bar is one focusable `region`
  with labelled buttons and sliders, `aria-pressed` on what latches, a live
  region for what a key or menu changed, a focus ring, and
  `prefers-reduced-motion` respected; the player tests cover the keys and the
  focus rules. In the headless WebKit build available here the element took
  focus but did not start on Space, so that engine's native keyboard
  behaviour is the platform's and not something this suite can pin. If
  browsers ever give native controls a standard quality menu and a track list
  that includes hls.js's, this decision is worth revisiting.

Around that:

- **Resume and progress.** It starts at `progressOf(status)` — the single
  status's `watch_progress`, or what the page already knew — unless that is
  within ten seconds of the end or past 95%, and reports with `POST
  /api/v1/statuses/{id}/watched` at most every `REPORT_EVERY` (10 s) of playing,
  on pause, at the end (the whole duration, which the server forgets) and on
  `pagehide` by `navigator.sendBeacon` (the route takes no CSRF token, which a
  beacon cannot carry). Only for somebody signed in, never for a live video.
  A report goes into `videoProgress.js` (`rememberProgress()`) only once the
  server answered that it stored it (`{"stored": bool}`); a failed write is
  logged, the player says the place was not saved, and the next report tries
  again. `progressOf()` takes the newer of that and what the server said, so
  every card of the video on the page moves with it and a finished one loses
  its bar. A beacon cannot answer, so it keeps the page's best effort.
- **Views.** After `VIEW_AFTER` (5) seconds actually played — the deltas of
  `timeupdate`, a seek not counting — it sends `POST /api/v1/statuses/{id}/view`
  once per video it plays.
- **Menus inside the player**, so that they work in full screen: speed
  (0.5–2×, kept in `localStorage` under `social.video.speed` and set as the
  element's default rate so a new source keeps it), quality (hls.js's levels,
  largest first, each height once, Auto first; offered only where there are
  two or more — PeerTube publishes one MP4 per resolution, but the app keeps
  the largest as the attachment, so a choice exists for HLS playlists and local
  ladders) and subtitles (the `<track>`s of `video.captions`, which point at
  this server, plus any subtitle tracks hls.js finds in a playlist). Each is a
  `role="menu"` of `menuitemradio`s that the arrows walk and Escape closes,
  giving the focus back to its button.
- **Keys** (`PLAYER_SHORTCUTS` in `services/shortcuts.js`, also listed by
  `ShortcutList`). One `keydown` listener on the window in the capture phase,
  so it runs before the app's own shortcuts, and a key it takes is not passed
  on (`stopImmediatePropagation`) — on the watch page `j`, `k`, `l` and `f`
  are the player's. The watch page's player answers wherever the focus is on
  the page; the small player only while it has the focus, and the watch page's
  player leaves alone a key pressed inside another player. Nothing while the
  reader types (a field, a contenteditable, a modifier held — the player's own
  sliders excepted, which keep their arrows), behind an open dialog, with
  shortcuts off in Settings (`shortcutsEnabled`) or in Nextcloud's
  Accessibility settings (`offInNextcloud()`), and Space and Enter stay with a
  focused button (`belongsToElement()`). The up and down arrows change the
  volume only while the player has the focus.
- **Picture in picture** where `document.pictureInPictureEnabled`, and full
  screen on the player itself (so the controls stay), with Safari's prefixed
  API and an iPhone's `webkitEnterFullscreen()` on the video as fallbacks.
- **Accessibility.** The player is a focusable `region`; every control is a
  labelled button or slider with a visible focus ring; a polite live region
  says what a key or a menu changed (speed, quality, subtitles, sound,
  volume, where it went on from). The controls fade while it plays untouched,
  never while it has the focus or a menu is open, and without the fade under
  `prefers-reduced-motion`.

**A video's page reacts like a post.** Like and boost beside the channel use
the timeline's own store actions (`postLike`/`postUnlike`,
`postBoost`/`postUnBoost`), so an active state and a count are the same object
the grid reads, including after a reload. The author's `interaction_policy` is
checked before either is offered, and an action already taken can always be
undone. **Dislike** is PeerTube's other counter and is offered only here, only
on a video; the same control takes it back. A visitor with no session is
offered none of the three. The counts beside the buttons are
`favourites_count` and `reblogs_count`, left out for a reader who hides the
numbers; the facts line keeps PeerTube's own like and dislike numbers. The
undo reads `status.disliked`, which is `social_stream_act.disliked` — every
stream query has to select that column, because a missing alias reads as
`false` and makes an undo impossible.

**The small player.** Leaving a video's page while it plays hands the video
(`handOff()` in `services/miniPlayer.js`, the post and the position) to
`MiniPlayer.vue`, which `App.vue` draws in the bottom corner — loaded with the
`watch` chunk, keyed by the post — for as long as the state holds a video, so
it survives every navigation inside the app. It plays on from there with a
`VideoPlayer` in `mini` mode and reports where it is as the page's did.
**Back to the video** opens the post's route; the watch page's player takes
the video back (`takeBack()`) and goes on from the same moment, playing or
paused as it was. **Close the player** clears the state, which unmounts it and
stops the video. Nothing starts a video in it: it only ever holds one that was
playing, and a watch page that starts another video closes it.

**News, on the server only.** The web interface used to have a News timeline
in the sidebar, a News tab in Discover and a switch for it in the Features section of the administration page.
All three are gone, and `/timeline/news` redirects to My Feed. What stays is
what a client can still ask for: the `only_news` parameter on the home and
public timelines, `/api/v1/trends/links`, and `/api/v1/timelines/link` — the
last is also still how the web interface opens everything said here about one
article. `section_news` is no longer read or written.

What counts as news is two things, and the app takes both rather than choosing:
a post that **is** an article — an `Article` or a `Page`, which is what Plume,
WriteFreely, Ghost and the WordPress plugin publish, and which arrives here as a
`Note` carrying that word in `subtype` (`AP::NOTE_LIKE_TYPES`) — and a post that
**points at** one, meaning an ordinary note whose text carries a link to
somewhere else. The second is where the volume is: most news on the fediverse
travels as somebody's sentence with a URL after it.

The question "does this text link anywhere" is asked by `Stream::firstLinkIn()`,
which is the same code `LinkPreviewService` asks before it fetches a preview.
That is deliberate rather than tidy: if the two disagreed, a post could be in the
News timeline with no card to draw, or carry a card and not be there. A mention
and a hashtag are anchors too, and both are dropped whole before anything is
looked for — counting them would have made News a copy of the home timeline.

What is deliberately **not** asked is whether the preview was actually fetched.
Cards are read from the linked page after the post is stored and may never
arrive; a post that dropped out of the News timeline hours later because
somebody else's web server was down would be worse than one that sits there
without a picture.

Boosts are not in it. A boost is a row of its own with no content of its own, so
`news_kind` is `''` for it — which on this page is the right answer rather than a
gap: a news page whose top five entries are the same article five times is a
worse page.

**Where the links themselves are.** `/api/v1/trends/links` counts the URLs this
instance shares, and `/api/v1/timelines/link?url=…` is everything said *here*
about one of them. Both are API only now.

In the player, a video attachment with a **preview that is not the video itself**
gets that preview as its `poster` and `preload="none"`. Only a federated video
has one, and it is what lets a page of twenty of them be scrolled without opening
twenty connections to other servers: `preload="metadata"` on a proxied video is
not free the way it is on a local one. A video uploaded here has `preview_url`
pointing at the file, which is no use as a poster — a browser handed a video for
one downloads it to find a frame — so those keep `metadata` and no poster.

**One column, one owner.** `--social-column` in `App.vue` is the width of the
timeline — 900px — and every view that shows the same column reads it from
there: the profile, the followers and follow-request lists, the blocked
accounts, search, the welcome banner and the composer. They each used to carry
their own `600px`, so widening the timeline alone would have made every other
page snap back on navigation. (The OAuth consent card keeps its own narrow
width; it is a dialog, not the column.) The list keeps `--social-column-gutter` inside that, so a
post is narrower than the column by a gutter on each side; the composer takes the
column whole and therefore stands that much proud of the posts beneath it, which
is deliberate — the box you write in should read as the thing that makes them
rather than as one of them. Both used to carry the same max-width independently
while only one of them had a gutter, which is how they came to disagree.

**One motion scale.** `src/styles/motion.css`, imported by every entry point
but the Files action and the recovery page, defines three durations
(`--social-motion-fast` 150ms for a colour or a hover, `--social-motion-base`
200ms for something that appears or slides, `--social-motion-slow` 400ms for
something that travels or settles), one curve (`--social-ease`) and one spring
that overshoots and settles (`--social-ease-spring`, the switcher's glider and
other things that snap to a choice). Short UI transitions use them; long
decorative loops (skeleton sheen, illustrations) keep their own timing, and
each component still answers `prefers-reduced-motion` itself. The post card,
feed list, navigation, profile and settings styles have not been moved onto
the scale yet.

**Carried across a change.** Where the browser has view transitions and the
reader has not asked for less motion, the element a change starts from is
morphed into the element it ends on: a post card pressed in a feed into the
post at the head of its thread, a face into the top of the profile, a
thumbnail into the media viewer. `utils/viewTransition.js` (`morph()`) does
the viewer; for page changes `services/sharedElements.js` remembers what was
pressed (a capture-phase click listener App.vue installs), names it before
`startPageTransition()` takes the old picture, and moves the name to its
counterpart on the new page once it is drawn. A name is never on two elements
at once — a browser that finds a duplicate abandons the whole transition — and
is made up per morph (`social-morph-N`), so the shared styling in App.vue finds
them by `view-transition-class: social-morph`. Where the counterpart is not on
the new page yet (a thread still loading), the old element fades with the page.

**A face for an account without one.** An Account entity whose
`avatar_default` is true gets a flower drawn by `utils/patternAvatar.js` in
place of Nextcloud's initials or the app icon: an SVG data URL, pastel so it
sits on either theme, tinted with `tagHue()` of the handle and with five to
seven petals, so the same account gets the same flower everywhere. It is
decoration; the name beside it says who it is. `ActorAvatar`, `TimelineAvatar`,
`AccountHoverCard` and the profile header use it; avatars drawn by
`NcAvatar` directly elsewhere (the navigation, the composer, direct messages)
still show Nextcloud's initials.

**The flower that blooms.** `BloomingFlower.vue` is the logo's five petals,
opening once when drawn (`onceKey` limits that to once per page load for a
named moment) and simply open under reduced motion. The first post's
celebration and a finished sign-up use it.

**The weekly recap.** `WeeklyRecap` sits at the top of the reader's own
Statistics tab: this week's post count and last week's. Its **Share as image** draws the
week on a 1080px square canvas in the theme accent (`utils/recapImage.js`:
the app's flower, the count, the recap's own translated sentences, the host)
and opens the composer with the PNG attached through `composer-open`. The
description goes with the file through `services/fileDescriptions.js`, a
`WeakMap` the composer's `attachFiles()` reads, so the alt text is filled in
and the author can still change it. A quiet week offers no picture.

`TimelineList` owns its own layout and the views that render it do not touch
it. That is not style: `.social__timeline` is a child component's **root**, and
a scoped rule still reaches a child's root — so a view styling it lands beside
the list's own rule at the same specificity and wins or loses on whatever order
the bundle puts them in. `Timeline.vue` set `margin: 0` there, which beat the
list's `margin: 0 auto` and left the timeline flush to one side while the
composer beside it stayed centred. Where a view genuinely needs to shift the
list — the reply spine in `TimelineSinglePost` — it says so through its own
element (`.thread .social__timeline`), which wins on specificity rather than on
luck.

Every entry in the list has the same edges for the same reason. A notification
is a card, because it is a thing that happened and the post inside it is quoted
evidence; a boost is not, because it is somebody else's post with a line saying
who passed it on. Giving a boost a card put a box inside a box and inset the
post by the outer padding, so boosted posts were narrower than their neighbours.

**Posts that are pictures.** A post carrying attachments and no content
warning is laid out around them: `TimelinePost.vue`'s `mediaLeads` puts
`PostAttachment` above the text, which then reads as a caption. A warning wins
over that — its cover has to come before anything it covers — and so does edit
mode, where the text is the thing being worked on. One or two pictures are a
mosaic; from three (`CAROUSEL_FROM`) they become a `GalleryCarousel` paged with
the arrow keys, Home and End, because eight thumbnails side by side are eight
pictures in which nothing can be made out. The older thumbnail grid stays for
every place the text still leads.

`GalleryRatio.js` reserves each picture's box from `meta.original` before it
loads, clamped between 3:4 and 16:9, so a photo timeline does not jump under the
reader's thumb as images arrive; `MediaAttachment.vue` paints the `blurhash`
into that box meanwhile — decoded into a 32-pixel bitmap in the preview's
ratio that the box scales up, since a hash holds a few colour components and
not a picture. `GalleryMedia.vue` carries the ALT badge — the
description is what the picture *is*, and a reader who cannot see it is not the
only one who wants it — and sets the `alt` attribute from the same value.

`HashtagFollowButton.vue` reads `/api/v1/tags/{tag}` on mount and whenever the
route's tag changes, and takes its state from what the server answers rather
than from what was asked, so a refused follow does not leave the button lying.
It renders nothing on the public page, where there is no viewer to follow
anything. `HashtagFollowedList.vue` is the disclosure beneath it.

`MessageContent.js` turns both Unicode and custom emoji into inline image
elements while walking sanitized post text. `TimelinePost.vue` gives actual
content images a block layout; its image rule excludes `.emoji` and
`.custom-emoji`, which stay inline with the surrounding text. `QuotedPost.vue`
applies the same inline sizing so a quoted remote status preserves the same
word flow. Direct-message bubbles clone a direct status for display and strip
only its leading ActivityPub recipient h-card; the stored status remains
unchanged, and mentions later in the message still render normally.

---

## Integration Points

| Integration | Class | Registered in | Description |
|-------------|-------|---------------|-------------|
| Dashboard | `SocialWidget` | `Application::register()` | Recent Aloha Social notifications, rendered client-side; loads `social-dashboard` |
| Dashboard | `SocialTimelineWidget` | `Application::register()` | Home timeline, 300-second reload interval |
| Dashboard | `SocialMentionsWidget` | `Application::register()` | The notifications probe filtered to `mention` |
| Dashboard | `SocialDirectWidget` | `Application::register()` | Direct messages |
| Dashboard | `SocialBookmarksWidget` | `Application::register()` | Saved posts |
| Dashboard | `SocialFollowRequestsWidget` | `Application::register()` | Follow requests awaiting an answer; conditional — offered to a locked account, or one that still has requests waiting |
| Dashboard | `SocialTrendingWidget` | `Application::register()` | Trending hashtags over one day, 900-second reload interval; needs no viewer |
| Dashboard | `SocialReportsWidget` | `Application::register()` | Open moderation reports; conditional — admins only |
| Dashboard | `SocialFederationHealthWidget` | `Application::register()` | Instances the outbound queue is failing to reach; conditional — admins only |
| Unified Search | `UnifiedSearchProvider` | `Application::register()` | Searches URIs and accounts from the cache only, queueing nothing for `Cron\ResolveActor` (Nextcloud asks the provider about every search in every app, so what is typed there — an e-mail address, a pasted link — is never sent to another server), plus hashtags and **status content** (case-insensitive substring over the statuses the viewer may see: own posts, public/unlisted, and what is addressed to them — the timeline viewer bound). Local hits link to the post page, remote hits to their origin; a post behind a content warning shows the warning instead of its text, as its link preview does (`PostReferenceProvider::warningOf()`). Honours the query's cursor and limit — each source is asked for one entry past the end of the page, and a further page is offered only when one of them supplied it. It used to advertise a next cursor unconditionally while reading neither, so "load more" served the first page for ever |
| Notifications | `Notifier` | `Application::register()` | Prepares Aloha Social notifications for the NC notification system: every subject in `NotificationService::SUBJECTS` is worded, linked into this app's own pages, and so is the `digest` subject `NotificationDeliveryService::digestFor()` raises — "%n new notifications in Aloha Social" with the counts per kind read out in `SUBJECTS` order, plural-aware, and a last line "%n people are waiting to reach you" when the digest carries `waiting`, linking to the notifications timeline (`NotificationService::emit()` builds the link from the post's nid or the account's handle), and a `follow_request` carries Accept/Decline actions that POST to `/api/v1/follow_requests/{id}/authorize` and `/reject`; the answer dismisses the stored row and withdraws the bell entry (`onFollowRequestAnswered()`). The icon is the acting account's avatar as this server serves it — a local account's Nextcloud avatar route, a remote account's cached copy through `/media/{uuid}` (`NotificationService::avatarOf()`), never the picture on its own server, which the web interface's content policy will not load — and otherwise a monochrome picture of what happened (`img/favourite.svg`, `boost.svg`, `reply.svg`, `follow.svg`, `follow_request.svg`, `poll.svg`, `notifications.svg`, `edit.svg`, `report.svg`, `moderation.svg`); only the digest keeps the app icon. `setup_required` (`SetupNotificationService`) tells every administrator, once, that somebody opened the app before its address was confirmed; it links to the app and is taken down when the setup endpoint stores the address. The notifier's name and the digest's `{app}` are `Application::APP_NAME_DISPLAY`, never put through a catalogue: the brand had been translated into the local word for "social" in 22 languages |
| References | `Reference\PostReferenceProvider` | `Application::register()` | Unfurls links to this app's posts and profiles (`/@acct/{nid}`, `/@acct/{id tail}`, `/@acct`) into a card wherever Nextcloud renders references — Talk, Text, Deck — and on public shares too (`IPublicReferenceProvider`). Renders only public and unlisted posts and profiles, because the card is cached per link for everyone (`getCacheKey()` is `null`, the prefix is the link); anything narrower resolves to nothing and stays a link. Never fetches from another server: a remote account not cached here is not looked up, and the card's picture is one this instance serves (`Person::servedAvatar()`), never a remote account's picture on its own server. `Service\PostReferenceCache` drops a local post's cached cards under each address the provider reads it by (id tail and nid, with and without `index.php` and a trailing slash) when it is edited or deleted (`PostReferenceListener`, on `PostEditedEvent` and `PostDeletedEvent`) or taken down, and a suspended local account's profile card with those of all its public and unlisted posts (`ModerationService::decide()`); otherwise a card would be served for the hour Nextcloud caches it |
| Activity | `Activity\Publisher`, `Activity\Provider`, `Activity\Setting`, `Activity\Filter` | `appinfo/info.xml` (`Publisher` is called from `NotificationService::emit()`) | Every bell entry is also an Activity entry with the same subject (`NotificationService::SUBJECTS`), worded by `Provider` with the actor as a rich `user` (local) or `highlight` (remote) and the post as the message, a parsed message only, since a rich message would read any `{word}` in the post as a placeholder without a parameter — behind a content warning only the warning, which `Publisher` marks (`warned`) and `Provider` words in the reader's language as the link preview does (`PostReferenceProvider::warning()`). `Setting` puts it in the stream by default, the digest mail off by default, and Activity's own notifications off for good — this app has a bell. `Filter` is the "Aloha Social" entry in Activity's sidebar; it and `Setting`'s group name are the brand, not translated. Where Activity asks for a bitmap (the digest mail) the icon is `img/social-dark.png`, the app icon |
| User migration | `UserMigration\SocialMigrator` | `Application::register()` | Puts the user's Aloha Social data in a Nextcloud account export, and reads it back on import. See "Account export and import" below |
| Profile Page | `ProfileSectionListener` | `Application::register()` (on `BeforeTemplateRenderedEvent`) | Adds the `social-profilePage` script to the user profile page, and the username of the page user's account as `profileAccount` — to a signed-in reader, or where the username is the user id; nothing for a visitor otherwise |
| Files | `FilesScriptsListener` | `Application::register()` (on `OCA\Files\Event\LoadAdditionalScriptsEvent`) | Adds the self-contained `social-filesAction` init script, which registers "Share to Aloha Social" on pictures and videos |
| Files comments | `FileCommentsListener` | `Application::register()` (on `PostPublishedEvent`, `PostEditedEvent`, `PostDeletedEvent`, `CommentAddedEvent`, `CommentUpdatedEvent`, `CommentDeletedEvent`) and `NoteInterface` (incoming replies, edits and deletes) | Replies to a post made from Files as comments on the file, and the author's comments there as replies. See "Replies as comments in Files" below |
| User Events | `UserAccountListener` | `Application::register()` (on `UserUpdatedEvent` and `UserChangedEvent`) | Re-caches the local actor when the NC account changes; a new or removed avatar (`UserChangedEvent` feature `avatar`, made here or in Nextcloud's settings) also goes to the followers and Bluesky (`AccountService::avatarChanged()`), and is a new icon document at this app's avatar route of the username with its version in the address (`DocumentService::cacheLocalAvatarByUsername()`, served by `AvatarController`, which rounds the requested size up to the smallest standard variant (64, 128, 256 or 512) so a 128px request gets a 128px picture rather than the 512px one, and hands a visitor the generated initials where the avatar's scope keeps the picture off the actor), so peers fetch it again and never see the login |

### Replies as comments in Files

A picture posted from Files keeps a link to the file it was copied from, and
the conversation about it can be read in the file's Comments tab
(`FileCommentsService`, tables `social_file_post` and `social_file_comment`).

1. `POST /api/v1/media/from-file` records the file id against the new
   attachment's nid (`rememberAttachment()`).
2. `PostPublishedEvent` gives the post its files: the attachments it carries
   that are still waiting are linked to it, if the post is public or unlisted.
3. A reply to a linked post — written here (`PostPublishedEvent`) or arriving
   in the inbox (`NoteInterface::save()`) — is copied onto each linked file as
   a comment, if it is public or unlisted and the author has not blocked or
   muted the replier or their server. Somebody else's reply is a comment of
   actor type `social_fediverse`, credited in its first line, because the
   Files sidebar only names Nextcloud users; the author's own reply is their
   own comment. Every `@` that would start a Nextcloud mention gets a word
   joiner after it, so a remote reply cannot notify a user here. An `Update`
   or a local edit (`PostEditedEvent`) rewrites the comment, a `Delete` or
   `PostDeletedEvent` removes it.
4. A comment the **post's author** writes on the file (`CommentAddedEvent`)
   is sent as their reply through `PostService::createPost()`, with the post's
   visibility and `Post::REVIEW_REFUSE`: a comment the review would hold is
   refused rather than queued, and stays a comment. A mention of a user here becomes a mention
   of their account, or their name when they have none.
   Editing or deleting that comment edits or deletes the reply. Everybody
   else's comments stay on this server.

The class marks its own comment writes and the reply it is sending, so the
events those cause are not answered a second time. It reads the post services
from the container when it needs them, because `NoteInterface` depends on it
and they reach `NoteInterface`. Every entry point from the inbox or an upload
logs a failure instead of throwing. The per-user switch is `files_comments`
(`GET`/`PATCH /api/v1/social/files_comments`), on unless turned off; nothing
happens while the Comments app is disabled.

### Events this app publishes

The app listens to Nextcloud's events and, until now, published none of its own
— so nothing else on the server could know that somebody had posted. An
Activity entry, a Talk message, a Flow rule or an integration of somebody's own
had nothing to subscribe to, and would have had to poll this app's client API
from inside the same server to find out.

| Event | Dispatched from | Carries | When |
|-------|-----------------|---------|------|
| `OCA\Social\Events\PostPublishedEvent` | `PostService::createPost()` | the `Stream` as stored, and `getAuthorId()` | after the post is stored and addressed, **before** it is delivered |
| `OCA\Social\Events\PostEditedEvent` | `PostService::editPost()` | the `Stream` as edited, and `getAuthorId()` | after the edit and its revision are stored, **before** the `Update` is delivered |
| `OCA\Social\Events\PostDeletedEvent` | `StreamService::deleteLocalItem()` | the post as it last was | after the row is gone and the `Delete` is queued |

All three are **local posts only**. Everything that arrives from elsewhere arrives
through the inbox, in volume, and an event per federated post would be a
firehose nobody asked for — that is a separate event with a separate name if
anybody ever wants one.

A listener must not wait for *delivery*: delivery is a queue and other people's
servers, and a listener that waited on it would be waiting on the internet. The
publish event says the post exists and has been addressed, which is the thing a
listener can act on.

Subscribe as usual:

```php
$context->registerEventListener(PostPublishedEvent::class, MyListener::class);
```
| User Events | `UserDeletedListener` | `Application::register()` (on `UserDeletedEvent`) | Deletes the Aloha Social account of a deleted Nextcloud user through `DeletedUserService::cleanUp()` and `AccountService::deleteActor()`: the actor is tombstoned, app authorizations and approved device codes are revoked, what belongs to it is dropped and a `Delete` is federated. A user who never opened Aloha Social has nothing here and is skipped; a failure is logged rather than thrown, since the Nextcloud user is already gone |
| Group Events | `GroupListListener` | `Application::register()` (on `UserAddedEvent`, `UserRemovedEvent`, `GroupDeletedEvent`, `GroupChangedEvent`) | Keeps the group lists in step with the groups; never fails the group operation, a failure is logged and the cron's reconcile settles it |
| WebFinger / NodeInfo / host-meta | `WebfingerHandler` | `Application::register()` | ActivityPub discovery at the server root |
| Contacts Menu | `ContactsMenuProvider` | `appinfo/info.xml` | "Follow %s on Aloha Social" for local system users; "Open %s on Aloha Social" for valid Fediverse handles in the visible contact's `X-SOCIALPROFILE` vCard values, linked to the authenticated OStatus profile page. The global Nextcloud Contacts menu provides these properties through `IEntry`; the Contacts app detail view has no such integration hook. Up to eight distinct references are offered; explicit handles are kept as acct URIs and recognized profile URLs retain their original HTTPS host and path. A web host is not necessarily the WebFinger domain, so a URL is never converted to an inferred handle or treated as identical to one. No contact or external server is read or changed by the provider. A profile URL with an already verified actor alias opens from the cache without another lookup; unknown profiles are only fetched by the reader pressing Look up on that page. |
| Background Jobs | `Cron\Cache` | `appinfo/info.xml` | 12-minute interval, `MAX_DURATION` of 300 seconds: reaps deleted actors, refreshes local and remote actor caches, caches documents, recomputes hashtag trends off the hourly buckets (recounting only the hours that changed), closes polls, prunes remote statuses past retention (bounded to 5000 per run), sweeps cached remote actors nobody refers to (bounded to 500), syncs the timelines of the remote actors a local account follows (`getRemoteActorsToSync()` — accepted follows only, because a synced outbox feeds its followers' home timelines and nothing else reads it; its own batch — the refresh now stamps what it touched, so a shared selection would leave the sync nothing to do on a small instance), verifies profile links, reconciles group lists, finds out which servers the Discover page may ask (`FediverseDirectoryService::refresh()`) deletes the expired rows of `social_durable_cache`, forgets who was counted watching a video on the days before today (`VideoViewService::forgetEarlierDays()`), sweeps the OAuth tables (`ClientService::sweep()`: authorizations idle past the token TTL, and app registrations nobody authorized within seven days — `social_client.last_update` moving off `creation` at the first authorization is what marks one as used), and gives the actor icons cached before icons had a thumbnail theirs (`AvatarThumbnailBackfill`: 100 icons a pass in nid order from `avatar_thumb_cursor`, which reads `done` once a page comes back short). The budget is threaded through the steps and into the three loops that make a request per remote actor — the actor refresh and the details refresh each get at most `REMOTE_ACTOR_SECONDS` (90) of it and take batch after batch of `SYNC_BATCH` until then (`CacheActorService::walkDue()`), where one batch of fifty a pass could not keep the ten-day lifetime past about 60,000 cached actors; a step that has no time left is skipped and named in the log, and the next run **starts with the first step it skipped** (`cache_cron_start`), so the tail of the list is not the part that never runs |
| Background Jobs | `Cron\Queue` | `appinfo/info.xml` | 12-minute interval: drains the outbound request queue and the inbound stream queue, each on a budget of its own (240 and 120 seconds) |
| Background Jobs | `Cron\AlohaDirectory` | `appinfo/info.xml` | Every five minutes: the signed lists of the Aloha Directory once a day (an hour after a failed attempt), and, for a server that is to be listed, the enrolment, the outcome of a verification, the hourly heartbeat (with backoff after a failure), profile changes and the status every six hours (`DirectoryLists::refresh()`, `DirectoryParticipation::sync()`); a few app-setting reads and nothing else on a server that uses neither |
| Background Jobs | `Cron\BlocklistSync` | `appinfo/info.xml` | Daily: re-reads the block lists an administrator follows (`BlocklistSubscriptionService::fetchEnabled()`); one app-setting read and nothing else while no source is on |
| Background Jobs | `Cron\StarterPackSources` | `appinfo/info.xml` | Daily: reads the starter packs the `starter_pack_sources` app value names (`CollectionPackService::refresh()`) — the fediverse's collections, checking every member's `featureAuthorization`, and Bluesky's suggested starter packs while Bluesky is on — and stores them; a source that cannot be reached keeps what was read from it last time. One run at a time (`setAllowParallelRuns(false)`), reading for at most `MAX_DURATION` (300 seconds); what it did not get to keeps what was read last time |
| Background Jobs | `Cron\ActorCleanup` | queued by `PersonInterface::delete()` | Finishes detaching a deleted account from the posts that addressed it, when there are more of them than one inbox request should rewrite. Not in `appinfo/info.xml`, for the same reason `Cron\DomainPurge` is not: it is meaningless without an argument. Re-queues itself while rows remain |
| Background Jobs | `Cron\RefreshNetworkFigures` | queued by `NetworkFigures::last()` | Asks FediDB and Fediverse Observer for the network figures of the Statistics page (`NetworkStatsService`, `NetworkGrowthService`) that are due: six hours after an answer for the totals and platforms, a day for the growth series, half an hour or an hour after no answer. Queued by a read that found figures past their time, so the page shows the last ones at once and an instance where nobody opens it asks nobody; `network_stats` `0` queues and asks nothing |
| Background Jobs | `Cron\SyncRemoteTimeline` | queued by `RemoteFetchQueue::syncTimeline()` or `fillTimeline()` | Reads one bounded page of a remote account's outbox after its profile was opened. The first page is refreshed at most every 15 minutes; later pages resume from the durable outbox cursor only when scrolling reaches the end of locally stored posts. A failed page leaves the cursor in place for retry. Not in `appinfo/info.xml`, for the same reason as `Cron\DomainPurge`. The followed accounts are synced by `Cron\Cache` regardless |
| Background Jobs | `Cron\PollCounts` | queued by `PollService` when a vote on a local poll is counted | Sends the poll's present counts to the author's followers as `Update{Question}`, with the poll's nid as its argument. At most one per poll waits, due `PollService::COUNTS_DELAY` (180 seconds) after the first vote it covers or a second after the poll's end, whichever is sooner, so any number of votes is one delivery per follower server in that time; not in `appinfo/info.xml`, for the same reason as `Cron\DomainPurge` |
| Background Jobs | `Cron\ResolveActor` | queued by `RemoteFetchQueue::resolveActors()` and `resolveAccounts()` | Fetches and caches one remote actor a page named and did not have, with the actor id (or, from `resolveAccounts()`, a `user@host` handle) as its argument; not in `appinfo/info.xml`, for the same reason as `Cron\DomainPurge`. A failure is logged and dropped: the next page that names the actor queues it again |
| Background Jobs | `Cron\HiddenServerFollows` | queued by `DomainBlockService::block()` when the account has follows there | Ends the follows between one account and a server it has hidden, in both directions, with an `Undo` or a `Reject` for each (`RelationshipService::endFollows()`), or by deleting the follow record when the server is `bsky.app`; the account's actor id and the domain are its argument, so it is not in `appinfo/info.xml`. 100 accounts a run, re-queues itself while there may be more, and stops when the server is shown again. A killed run is resumed an hour later |
| Background Jobs | `Cron\DomainPurge` | queued by `FediverseService::addAddress()` | Queued with a domain when one is added to the deny list, never registered in `appinfo/info.xml` — a job listed there is added once at install time with no argument, and this one is meaningless without a domain. Runs 10 batches of `DomainPurgeService` per pass and re-queues itself while anything of the domain is left |
| Background Jobs | `Cron\SearchIndex` | queued by `Version1000Date20261008000401` | Adds the posts stored before `social_search_term` existed to it, 500 at a time in nid order for up to a minute per run, from the cursor in the `search_index_cursor` app setting; re-queues itself until a chunk comes back short, then sets `search_index_ready` and the search stops scanning. A queued job leaves the list before it runs, so it puts its row back first, due an hour later (`RowBackfill::RESUME_AFTER`), and brings it forward or removes it at the end: a killed run is resumed. A chunk that fails twice at the same cursor (`search_index_failing`) is indexed one post at a time, and the post a chunk of one fails on is logged by nid, counted in `search_index_skipped` (shown by the "index repairs" setup check) and passed over, so no post holds the index back for good. Not in `appinfo/info.xml`: it is a one-off |
| Background Jobs | `Cron\ThreadRoots` | queued by `Version1000Date20261016100400` | Gives direct messages their missing roots and repairs historical missing or non-direct roots and roots crossing a known non-direct parent, reading `social_stream` 2000 posts at a time in nid order for up to a minute per run from the cursor in the `thread_roots_direct_cursor` app setting; a message with an unchanged valid direct root is passed over and one that fails is logged and passed over, so a repeated run changes nothing it already did; re-queues itself until a chunk comes back short, then sets `thread_roots_direct_filled`; a killed run is resumed as `Cron\SearchIndex`'s is. Not in `appinfo/info.xml`: it is a one-off |
| Background Jobs | `Cron\BackfillWatch` | `appinfo/info.xml` | Daily, time-insensitive: queues `Cron\SearchIndex`, `StreamAuthorHosts`, `ThreadRoots` and `BackfillCardUrls` again where the flag each raises at its end is missing and no row of it waits in the job list. A run in progress keeps a row there, so none is started twice; once the flags are up it reads four settings. The "index repairs" setup check mentions a missing flag |
| Background Jobs | `Cron\BackfillNewsKinds`, `BackfillHashtags`, `BackfillCounters`, `BackfillQuotePrims` (then `BackfillQuoteCounts`), `BackfillMarkNids`, `BackfillPollVotes`, `BackfillCardUrls` | queued by `Version1000Date20260917000005`, `…20260925000001`, `…20261008000600`, `…20261009004200`, `…20261013100200`, `…20261008000500`, `…20261223020001` | Fill in, for the rows stored before a column existed, what the upgrade used to fill in maintenance mode: `news_kind`, the normalised `social_stream_tag.hashtag`, the counter columns, `quote_prim` and `count_quotes`, `liked_nid` and `bookmarked_nid`, `poll_prim`, `social_stream_card.url_prim`. Each is a `Cron\RowBackfill`: a keyset walk of its table from the cursor in its argument, a page at a time for up to a minute per run, re-queued with the cursor it reached until a page comes back short; each run first queues a row that repeats it, due an hour later, and removes it at the end, so a killed run is resumed from its cursor; a failed run is logged and queued again from the last page it finished, with the count of failures at that cursor in the argument. After two failures at one cursor the next run reads one row a page, and a row that fails on its own is logged and passed over (`RowBackfill::keyAfter()`), so a row that can never be written does not hold the pass, or what it does when it ends, back for ever. `Cron\CompactStoredCopies` and `Cron\StreamAuthorHosts` (which sets `stream_author_hosts_filled` at the end, as `BackfillCardUrls` sets `stream_card_urls_filled`) are `RowBackfill`s too. Each skips what is already filled in, so a page read twice is written the same way. Until a job reaches a row the app reads it degraded, never wrongly: a post is not news yet, misses a tag timeline, shows zero counts, a mark sorts last, a voter is not told a poll closed. Not in `appinfo/info.xml`: one-offs |
| Background Jobs | `Cron\CompactStoredCopies` | queued by `Version1000Date20261012000100` | Takes out of the rows stored before it the copies nothing reads back: the decoded `object` beside each `cache` item's `content`, and the whole post or actor in a notification's `details`. One walk of `social_stream` by nid as a `Cron\RowBackfill`, 500 rows a page. Not in `appinfo/info.xml`: it is a one-off |
| Background Jobs | `Cron\InterestHides` | `appinfo/info.xml` | Daily: forgets the "less like this" hides older than twice the For you window (the reach of a photo or video ranking), which can no longer keep anything out of the feed |
| Background Jobs | `Cron\MediaSweep` | `appinfo/info.xml` | Daily: removes the cached documents (rows and files) whose post, cached actor or story is gone, once they are 30 days old, page after page of 500 in nid order — each page read after the last row of the one before, so a row that would not go is not read again — for up to `SECONDS` (120) per run; one page a day fell behind any prune or purge that orphaned more. Then, the same way, the uploads no post, Bluesky record or scheduled post names, once they are `UNATTACHED_DAYS` (8) old. Then records the type of up to 500 documents stored before the type was. Last, the media cache purge (`MediaPurgeService::purgeCacheAsConfigured()`, up to `PURGE_SECONDS`, 900, a run): the cached copies of other servers' media older than `media_cache_days` (default 30) and, oldest first, over `media_cache_mb` (default 5120) go, files only — the rows stay to be fetched again on demand. Each of the three steps runs whatever the one before it did |
| Background Jobs | `Cron\ExpiredStories` | `appinfo/info.xml` | Hourly: deletes the stories (24-hour shorts) whose day is up, at most 500 per run. The read filter on `expires_at` is the other half of the guarantee; this is what stops the rows and pictures outliving it |
| Background Jobs | `Cron\ScheduledPosts` | `appinfo/info.xml` | 5-minute interval: publishes the scheduled posts whose time has come, at most 50 per run. Shorter than the other two jobs on purpose — a post may be published up to one cron period late, and a period longer than the five minutes' notice the API demands would promise a precision the app cannot keep |
| Background Jobs | `Cron\NotificationDigests` | `appinfo/info.xml` | 5-minute interval, for the same reason as `ScheduledPosts`: visits the users flagged by `NotificationDeliveryService` (at most 1000 per run, 240 seconds, in user id order from the one after `notification_digests_cursor`, the user the last run visited last, wrapping round, so every flagged user gets a turn however many there are), and for each raises the digests that have fallen due since their last one — the digest times in digest mode, the end of the quiet window in either mode — with the due time as the cut rather than the moment the job ran, so a late job reports the window the user asked for and the next window starts where it ended. At most four per user per run; a user with no clock yet gets one started rather than a digest of everything since 1970 |
| Background Jobs | `Cron\Backups` | `appinfo/info.xml` | 15-minute interval: visits the users with backups on (`BackupService::enabledUserIds()`) and queues a `Cron\RunBackup` for each whose backup is due and not already running, at most 200 per run, in user id order from the one after `backups_cursor`, the user the last run visited last, wrapping round, so the users at the start of the list cannot take every run's share. `Cron\RunBackup` is queued with the user, by this job and by `POST /api/v1/social/backup/run`, and writes one backup through `BackupService::run()` |
| Background Jobs | `Cron\AtprotoMaintenance` | `appinfo/info.xml` | 5-minute interval, only while Bluesky is on: reconciles the last day's public posts with their Bluesky records (publishes what the listener missed, replaces an edit within the grace period, removes the record of a deleted post; the newest 100 posts and post records written here, and the next 100 of the rest of the day from where the last run stopped, the position in `social_durable_cache`), resends directory operations the PLC refused, announces accounts the first relay does not know again (`RelayAnnouncer`: `getRepoStatus` for up to 10 active identities a run out of the next 200, only while somebody is subscribed to the firehose; known ones are left for a week, the others for an hour), prunes the firehose past its replay window, drops retired instance keys, checks stored Bluesky posts against the AppView and the author's PDS (`DeletionSweep`: up to eight pages of the posts published in the last seven days within a 20-second budget, cursor in `atproto_delete_recent_cursor`, plus one page of the whole history, whose cycle snapshots its highest NID, retries inconclusive per-post checks in the next cycle, and persists its cursor in `atproto_delete_cursor`; an instance with no Bluesky post is not asked again for an hour, and once `author_host` is filled the posts are found through its index), checks custom handles once a day (`CustomHandleService::recheck()`, dropping one that failed seven checks in a row), picks up account moves whose job stopped (`StaleMoves`: a running move not written to for an hour, with no job queued and none holding its lock, is queued again once, then failed with `move-interrupted` — or, moving here at the follows or the posts, done), and removes up to 500 uploaded blobs no record named within `BlobLifecycle::GRACE` (a day; see *Blob lifecycle*) |
| Background Jobs | `Cron\AtprotoServices` | `appinfo/info.xml` | 1-minute interval, only while `atproto_service_managed` is set, also while Bluesky is off since the switch asks for a running firehose: `ServiceRunner::ensure()` starts `occ social:atproto:serve --managed`, and `occ social:atproto:listen --managed` when a Jetstream is set, detached from the job with `proc_open`, unless each reports as running, whoever started it. A managed process asks `ServiceRunner::mayGoOn()` and ends when the setting is cleared or `installed_version` changed, and after a day |
| Background Jobs | `Cron\BackgroundServiceWatch` | `appinfo/info.xml` | 1-minute interval: `BackgroundServices::ensure()` starts `occ social:worker --managed` while `worker_managed` is set and `occ social:mastodon:stream --managed` while `stream_managed` is, through `ProcessLauncher` like the Bluesky processes, unless each reports as running (`WorkerStatus`, `MastodonStreamingStatus`), whoever started it |
| Background Jobs | `Cron\HealthAlerts` | `appinfo/info.xml` | 10-minute interval: `HealthAlertService::checkFromCron()` looks at overdue deliveries, free disk space and managed services, and notifies (and mails) the administrators once per problem that lasts; whom that does not reach is tried again for a day, and a notification that cannot be taken back is tried again until it is gone. That it runs clears the alert about cron, which `Listeners\CronHealthListener` raises from page loads, looking at most every 15 minutes |
| Background Jobs | `Cron\AtprotoHealthCheck` | `appinfo/info.xml` | 15-minute interval, only while Bluesky is on: refreshes cached checks of public OAuth protected-resource and authorization-server discovery (JSON origin, one authorization server, PAR, DPoP/ES256, grants, S256, scopes and client-auth methods), public PLC DID resolution, AppView profile and newest-post visibility, relay host status and one active local repo per relay, and the firehose reverse-proxy WebSocket handshake; reports missing external indexing as a warning because relays and AppViews converge asynchronously |
| Background Jobs | `Cron\AtprotoSync` | `appinfo/info.xml` | 2-minute interval, only while Bluesky is on: reads the newest page of each due watch (`social_atproto_watch`) from the public AppView and stores what is new, then asks the AppView's notifications for each due local account (`social_atproto_notify_cursor`); both within the request ceiling, both backed off after empty reads |
| Background Jobs | `Cron\AtprotoVideo` | `appinfo/info.xml` | 1-minute interval, only while Bluesky is on and a video service is set: sends up to three queued videos to Bluesky's video service in their accounts' names, asks after the jobs being made, and publishes each post whose video has ended — with the video, or as a link (`social_atproto_video`) |
| Background Jobs | `Cron\Resanitize` | `appinfo/info.xml` | 5-minute interval: up to 10,000 stored posts and as many cached bios brought up to the current `HtmlSanitizer::version()` (`SanitizerUpgrade`), walking each table once per version by `nid` from a cursor in the app config, so their reads skip the sanitizer; idle once both walks reached the end — see **HTML sanitisation** under Security |
| Background Jobs | `Cron\SourceDigests` | `appinfo/info.xml` | 5-minute interval: up to 10,000 stored posts given the `source_digest` their reads use (`SourceDigestBackfill`), walking `social_stream` once by `nid` from `source_digest_walk` in the app config; it waits for `BackfillStreamPostFields`, because a row with a digest is read without the fallback that fills the five post columns out of `source`, and is idle once the walk reached the end |
| Background Jobs | `Cron\ResumeImports` | `appinfo/info.xml` | Every five minutes: puts imports whose process was killed back in the queue, to go on from where they were, and gives a queued import that lost its job a new one (`ImportQueueService::resumeInterrupted()`) |
| Background Jobs | `Cron\OrphanedAccounts` | `appinfo/info.xml` | Daily, time-insensitive: `DeletedUserService::reconcile()` finds the accounts whose Nextcloud user was deleted while the app was disabled, so `UserDeletedListener` never ran, and deletes them through the listener's own `cleanUp()`. An account is an orphan only when no user backend knows its user id, it is not an external user, and Nextcloud holds no settings for the id (core removes them all as the last step of `IUser::delete()`) or holds core's `deleted` flag; a user whose backend is off or unreachable keeps its settings and is only counted as unconfirmed, which core's own `CleanupDeletedUsers` also relies on. Team and channel accounts (a slash in `user_id`) are never looked at. Up to 5000 accounts a run in `id_prim` order from `orphaned_accounts_cursor`; an orphan is recorded in `orphaned_accounts_seen` and deleted on a run at least a day later if it is still one, at most 100 a run. `occ social:account:orphans` lists the same accounts and deletes them at once with `--delete` |
| Background Jobs | `Cron\FillFollowedTags` | `appinfo/info.xml` | 15-minute interval: reads the new posts with ten of the hashtags people here follow from every network (`FollowedTagsFill`), the ones read longest ago first — see **Hashtags and searches beyond this server** |
| Background Jobs | `Cron\Transcode` | `appinfo/info.xml` | 15-minute interval, one video per run: re-encodes a stored video that is not an H.264 MP4 into one (`video_transcode`), the sweep behind `Cron\TranscodeBeforeDelivery`, which converts the video a held post is waiting on; a no-op without ffmpeg |
| Background Jobs | `Cron\VideoPosters` | `appinfo/info.xml` | 15-minute interval: makes the poster frames of up to five stored videos that have none (`VideoPosterBackfill`), in nid order from the `poster_backfill_cursor` app setting, each video once, and rewrites the attachment copies of the posts carrying each; does nothing while the server has no ffmpeg, so the cursor waits for it |
| Background Jobs | `Cron\Ladder` | `appinfo/info.xml` | 30-minute interval, one video per run, only while `video_ladder` is on: writes a stored MP4 at the ladder of smaller sizes as HLS (`video_ladder_heights`) |
| Background Jobs | `Cron\GifPack` | `appinfo/info.xml` | 15-minute interval, a few pictures per run, only while `gif_pack` is on: fetches the first screenful of the animated emoji into appdata before anybody opens the picker, then does nothing but one appdata listing |
| Background Jobs | `Cron\MediaSweep` | `appinfo/info.xml` | Daily, 500 rows of each kind per run: deletes the stored files whose parent — the post, the cached actor or the story — is gone for more than `DAYS` (30), the uploads no post, Bluesky record or scheduled post names once they are `UNATTACHED_DAYS` (8) old, and fills in the media type of rows stored before it was recorded, without which a client hides the attachment. Last, the media cache purge (`MediaPurgeService::purgeCacheAsConfigured()`, up to `PURGE_SECONDS`, 900, a run): the cached copies of other servers' media older than `media_cache_days` (default 30) and, oldest first, over `media_cache_mb` (default 5120) go, files only — the rows stay to be fetched again on demand. Each of the three steps runs whatever the one before it did |
| Background Jobs | `Cron\Index` | `appinfo/info.xml` | 5-minute interval: repairs missing rows of the stream side indexes (recipients, tags) for posts stored before they existed, incrementally and without truncating anything |
| Background Jobs | `Cron\ExternalSignups` | `appinfo/info.xml` | Hourly: forgets registrations whose email was never confirmed and invitations that expired or were used up, since a pending registration reserves its handle and its email address |
| Background Jobs | `Cron\ModerationLists` | `appinfo/info.xml` | 6-hour interval: reads again the shared mute and block lists people here subscribe to (`ModerationListService::refresh()`), so a list that grew is applied here |
| Background Jobs | `Cron\AtprotoPublish` | queued by `AtprotoPostListener` and `AccountService` | One post or profile at a time: publish, edit, delete, profile — the work the listener queues on the post events, done off the request — and the likes, reposts, direct messages and conversation changes queued the same way. Not in `appinfo/info.xml`: meaningless without its argument. A failure that may pass (a service down, a lock that timed out) queues the job again with the attempt count in its argument, on `Backoff::bluesky()` (`tries^4 + 30` seconds, eight attempts, about 80 minutes in all), and the last attempt is logged as given up at error level; a failure no attempt would change (what the job is of is gone, a 4xx other than 408/425/429, a record that does not fit its lexicon, sealed keys) is logged and left. A like or repost undone before its job runs writes nothing. The maintenance job is the backstop for a post whose job failed or was never queued |
| Background Jobs | `Cron\AtprotoMove` | queued by `MoveAwayService`, `MoveInService` and `InboundMoveService` | One move of a Bluesky account, the steps left of it: away — the repository, the blobs, the preferences, the DID, the activation; here — the repository, the blobs, the preferences, the follows, then, once the person entered the e-mailed code, the DID and the posts into the timeline; moved here by the other side — the follows and the posts, once the account is active. The rotation keys a DID moving here gets (`RotationKeys::forMoveHere()`, in the operation `MoveInService` asks the old PDS to sign and in `InboundMoveService`'s `getRecommendedDidCredentials`): the person's recovery key here first; then the keys the DID lists that the old PDS does not name as its own in its `getRecommendedDidCredentials`, taken as the person's; then this server's key; when the old PDS's keys cannot be told (a migration tool moving the account, or an old PDS that does not answer), every listed key comes after this server's, so the old server cannot undo within the PLC's 72 hours what this server signs. Bridgy Fed's keys are dropped. Later operations keep that order (`RotationKeys::carry()`), and the Bluesky settings list a key this server does not know where it ranks (`DidControlService`). Not in `appinfo/info.xml`: meaningless without its argument. A step that fails stops it, and the person starts it again from there; a job that dies is noticed by `AtprotoMaintenance` (`StaleMoves`). The job holds the move's lock (`ILockingProvider`, `AtprotoMove::lockOf()`) while it runs, so a second job queued for the same move leaves it to the first; what it writes when a step fails is written only while the move is still `running` (`AtprotoMoveRequest::updateIfRunning()`), so a move called off meanwhile stays called off |
| Repair step | `Migration\PrepareUpgrade` | `appinfo/info.xml` (before the migrations) | Lets the pending migration steps change their tables together (`SchemaStep`), and estimates from one read of the posts, the accounts and the schema how long the upgrade takes. An estimate of two minutes or more is shown on the terminal or, without one, as a warning |
| Repair step | `Migration\FinishUpgrade` | `appinfo/info.xml` | Ends what `PrepareUpgrade` began. First of the steps after the migrations |
| Repair step | `Migration\EncryptPrivateKeys` | `appinfo/info.xml` | Seals legacy plaintext actor private keys with ICrypto, once. A row it cannot process is named and skipped rather than aborting `occ upgrade` with the instance in maintenance mode |
| Repair step | `Migration\BackfillRemoteVisibility` | `appinfo/info.xml` | Backfills the empty visibility of remote statuses stored before estimation landed (public/unlisted set-based, followers/direct per author), idempotent |
| Repair step | `Migration\CacheFeaturedCollections` | `appinfo/info.xml` | Rebuilds the cached copy of every local actor when something the cache carries has changed — the `featured` URL, the display name. Gated on a `VERSION` marker rather than re-running on every upgrade, and it counts the local actors before loading any |
| Repair step | `Migration\InstallBackfills` | `appinfo/info.xml` (install) | Runs, when the app is installed, the backfills Nextcloud skips there: it runs an app's migrations schema-only on install, so no `postSchemaChange()` does, and the flags those raise stayed down for good on an instance installed after them. It calls the `fill()` of `Version1000Date20260917000001` (`dest_nid_filled`, the home timeline's fast path) and `Version1000Date20261013100500` (`stream_archived_filled`, `stream_media_kind_filled`), which find the tables empty and raise their flags at once, and queues `Cron\SearchIndex` (`search_index_ready`), `Cron\StreamAuthorHosts` (`stream_author_hosts_filled`), `Cron\ThreadRoots` (`thread_roots_direct_filled`) and `Cron\BackfillCardUrls` (`stream_card_urls_filled`) as `Version1000Date20261008000401`, `Version1000Date20261008000503`, `Version1000Date20261016100400` and `Version1000Date20261223020001` do, which raise theirs on their first run |
| Repair step | `Migration\RaiseRecipientNidFlag` | `appinfo/info.xml` | Raises `dest_nid_filled` on an instance first installed with 0.24.1, where the migration that raises it was recorded without its `postSchemaChange()` and `InstallBackfills` did not exist yet. Looks once for a recipient row without a nid and runs the whole backfill only when there is one |
| Repair step | `Migration\BackfillStreamPostFields` | `appinfo/info.xml` | Fills in `social_stream.tags`, `language`, `updated`, `quote` and `quote_authorization` for the rows stored before those columns existed, by re-reading each row's wire object through `Stream::importFromDatabase()` — one parser, not a second copy of it. Pages on the primary key, writes only the rows that disagree, and is gated on a marker so it is not a full scan of the largest table on every later upgrade |
| Repair step | `Migration\ClearAvatarHeaders` | `appinfo/info.xml` | Removes the header the old avatar fallback stored in the source document of a cached local actor: an `image` that is the account's icon, or Nextcloud's avatar route of its handle at any size. A cache rebuild read it back from there, so it never went away by itself; until this has run `Person::getHeader()` reads such a header as none. Local rows only, paged on the primary key, gated on a marker |
| Repair step | `Migration\ClearForeignFollowCollections` | `appinfo/info.xml` | Empties `follow_id` and `follow_id_prim` of every follow whose followers collection is not on the followed actor's server (host and port): a follow of an actor whose document named another account's collection showed its followers that account's followers-only posts. `Person::import()` and `importFromDatabase()` ignore such a collection now, and every place a follow is written takes `Person::getOwnFollowers()`; this clears the follows stored before. A read-time guard would have to compare hosts in SQL in every query that joins `social_follow`, the fast home page's `EXISTS` past the collection cap included. Paged on the primary key, gated on a marker |
| Repair step | `Migration\RepublishBlueskyProfiles` | `appinfo/info.xml` | Queues one `AtprotoPublish` `profile` job per active Bluesky identity, once, while Bluesky is on: the profiles published before named the account by its username rather than by the name it federates (`RecordMapper::displayNameOf()`). Gated on a marker |
| Repair step | `Migration\RepublishAvatarAddresses` | `appinfo/info.xml` | Queues `Cron\RepublishAvatars` once (gated on a marker). The job walks the local accounts, 50 a run, each run queueing the next from where it got to, and for every account whose username is not its login — the only ones whose old icon address, Nextcloud's `/avatar/{uid}/…`, named something not public — re-caches it and sends its followers an actor `Update` (`AccountService::republishActor()`), so their servers read the icon at this app's avatar route of the username. Team accounts, channels and deleted accounts are skipped |

`StaleMoves` shares the same exclusive lock key as `Cron\AtprotoMove`: after
the stale scan it acquires that lock, checks the job list again, and reloads
the move before recovery. It persists the retry state while locked, releases
the lock, then adds the job; the worker reloads its move after claiming the
lock and exits if it is no longer `RUNNING`. This prevents a stale scan from
overwriting a live worker's progress or consuming the retry job under a lock
it does not own.

The four timeline tiles (home, mentions, direct, bookmarks) extend
`Dashboard\TimelineWidget`, which resolves the viewer, builds the `ProbeOptions`
and turns a stream row into a tile row; a subclass supplies the probe, the
`/timeline/{path}` it opens and its empty-state wording. The home tile reads
through `ReaderFeedService`, so it leaves out what the reader's home page leaves
out, and also the posts a filter only warns about. A row's `sinceId` is
the stream `nid`, which is what the widget feeds back to `ProbeOptions::setSince()`
on the next poll — `setMinId()` would return the oldest matching rows instead of
the newest. A boost renders as the post it repeats, subtitled with who boosted
it; a boost or notification whose subject did not resolve has no row.

**Pictures in the integrations.** The dashboard tiles (the timeline tiles, follow
requests, reports), unified search and reference cards show an account's picture
as this instance serves it, `Person::servedAvatar()`: a local account's avatar
route, a remote account's cached icon through `/media/{uuid}` (its thumbnail
where there is one), and no picture while the icon is not cached. Never the
icon's own address on another server: the web interface's content policy will
not load it, and Nextcloud's mobile, desktop and Talk clients would fetch it
from that server and hand it the reader's address. The bell does the same
(`NotificationService::avatarOf()`).

The occ commands are registered in `appinfo/info.xml`. `lib/Command/` also holds `SocialCommand.php`, the base class all of them extend — it declares `--output` and the writers that honour it, in place of the server's private `OC\Core\Command\Base` — and `ExtendedBase.php`, a shared base several of them extend. Neither calls `setName()`, so neither registers a command of its own. `lib/Command/Alias/` holds the former names of the debugging commands (`social:note:create`, `social:timeline`, `social:details`, `social:benchmark` …, now under `social:debug:`): each is a subclass of the command that sets the old name and `setHidden(true)`, so old scripts keep working while `occ list` shows only the new name. Symfony's `setAliases()` would print the old name beside the new one in `occ list`. See `docs/OCC-Commands.md`.

---

## Account export and import

`lib/UserMigration/SocialMigrator.php` implements the server's
`OCP\UserMigration\IMigrator` (and `ISizeEstimationMigrator`), registered in
`Application::register()`. It is what makes a user's Fediverse identity part of
`occ user:export` / `occ user:import` and of the account-transfer UI; before it
existed, an exported account carried nothing of this app at all.

The migrator id is `social` and the export format version is `1`. Everything it
writes lives under `social/` in the archive:

| File | What it holds |
|------|---------------|
| `social/actor.json` | The actor: id, handle, display name, bio, profile fields, `locked`, `discoverable`, `indexable`, `bot`, `sensitive`, default privacy, language, avatar and header URLs, `alsoKnownAs`, `movedTo`, the **public** key and the creation date |
| `social/following_accounts.csv` | Who the account follows, in Mastodon's `following_accounts.csv` shape (`Account address,Show boosts,Notify on new posts,Languages`) — written by `MigrationService::exportFollowsCsv()`, read by `MigrationService::parseFollowsCsv()`, and accepted by Mastodon's own "Import follows" |
| `social/followers.csv` | Who follows the account, same shape. A record for the user; nothing imports it, because a follower is somebody else's decision |
| `social/blocked_accounts.csv` | Blocked handles, one per line (the shape Mastodon exports) |
| `social/muted_accounts.csv` | Muted handles with the `Hide notifications` column |
| `social/bookmarks.csv` | The URLs of the bookmarked posts |
| `social/likes.csv` | The URLs of the favourited posts |
| `social/interests.json` | For you as `InterestService::export()` writes them: every row (tag, score, `scored_at`, manual, position) and the reader's learning switch, languages and reading pace. Imported rows keep their times, so decay carries on rather than restarting; out-of-range values are clamped and a row that is not a hashtag is left out. The posts hidden with "less like this" do not travel: they name posts on this server |
| `social/outbox.json` | The user's own posts as an ActivityPub `OrderedCollection`, written a page at a time through a temporary file so that an account with years of posts never has to fit in memory |
| `social/media_attachments/files/<id>/original.<ext>` | The file of one attachment of one of those posts, in the layout Mastodon's own export uses. `<id>` is the attachment id the post carries |
| `social/media_attachments/header.<ext>`, `avatar.<ext>` | The profile banner, and a profile picture where this app has one of its own. Named in `actor.json` as `headerFile` and `avatarFile` |
| `social/direct_messages.json` | The direct messages other accounts sent this one, as an `OrderedCollection` streamed through a temporary file like the outbox (`StreamRequest::getDirectMessagesReceived()`, paged on `nid`, archived ones included and none hidden by a mute or block). A message that came over Bluesky's chat carries `blueskyChat` (`convoId`, `messageId`, from `social_atp_chat_message`). The messages the account wrote, Bluesky chat ones included, are in `outbox.json` |
| `social/filters.json` | The filters in Mastodon's v2 shape (`title`, `context`, `filter_action`, `expires_at`, `keywords`), the posts a filter names as their URLs |
| `social/scheduled_statuses.json` | The posts waiting to be published, as `GET /api/v1/scheduled_statuses` answers them; one read, as `ScheduledStatusService::MAX_PENDING` caps them |
| `social/account_notes.json` | The private notes the account wrote about other accounts: `account` (the handle, where this server knows it), `id` (the actor id) and `note` |
| `social/followed_tags.csv`, `social/featured_tags.csv` | The hashtags followed, and the ones featured on the profile, one per line |
| `social/emoji_reactions.csv` | The emoji reactions the account made, `Post URL,Emoji,Created at` |
| `social/collections.json` | The albums the account made: title, description, visibility, creation and the URLs of its posts in order |
| `social/recommendations.json` | For You's recommendation consent and feedback, as `GET /api/v1/recommendations/export` answers them |

The files from `direct_messages.json` on are written by
`UserMigration\PersonalDataArchive`, which `SocialMigrator` calls for both
halves. Adding them did not change the format version: an older server reads
the files it knows and passes over the rest, and an archive without them
imports as before.

Reads are paged everywhere (`SocialMigrator::PAGE`, 50 rows); the block and mute
lists come from one capped query (`RELATIONS_LIMIT`, 5000), and reaching the cap
is reported on the console rather than silently truncating. A follow whose
account this server never cached is left out of the CSV instead of being written
as a bare actor URL, which no reader of the format accepts.

**The files travel with the posts.** As the outbox is walked, each attachment
that names a copy this instance stored is copied into the archive and its `url`
is rewritten to that path — relative, because an absolute one names the server
the archive is leaving. The address it had here is kept beside it as
`originalUrl`, so nothing the archive knew is lost and a reader that cannot use
the copy still knows where the picture was served from. The bytes go through
`IExportDestination::addFileAsStream()` from the stored copy's own stream: a
two-gigabyte video costs the export no more memory than a sentence does. An
attachment this instance has no bytes of — a streamed PeerTube video, a copy a
retention sweep removed — keeps the URL it had, which is all there ever was of
it. The size estimate (`ISizeEstimationMigrator`) counts the media too, per kind
(`SIZE_IMAGE`/`SIZE_AUDIO`/`SIZE_VIDEO`, from one grouped count in
`CacheDocumentsRequest::countLocalCopiesByType()`): the table stores no file
size, and an estimate that left the files out was wrong by orders of magnitude
for any account with a video on it.

### What deliberately does not travel

- **The actor's private key.** It is the only secret that lets anything speak as
  that account, ActivityPub has no revocation for it, and the app encrypts it at
  rest (`PrivateKeyCipher`, see Security above) precisely so that a copy of the
  database is not enough to impersonate a local actor. An export archive is an
  ordinary file the user downloads and keeps, so a plaintext key in it would
  undo that — and for nothing: an account imported elsewhere is a *new* actor
  with a new id, and `AccountService::createActor()` gives it a fresh pair.
  Identity continuity is carried by `alsoKnownAs` plus a `Move` from the old
  server (`MigrationService::move()`), which is why the import records the old
  actor id as an alias. The public key is exported, because it is public and
  says which actor this was.
- **Other people's posts.** The local copies of remote statuses are a cache of
  somebody else's content, re-fetched wherever they are needed.
- **Moderation decisions taken against the account**, and reports. A suspension
  deliberately outlives even the deletion of an actor (`PersonInterface::delete()`),
  so it must not be something a user can shed by exporting and re-importing.
- **Tokens, OAuth clients and client secrets**, device authorizations, Bluesky
  sessions and app passwords, and the outbound request queue.
  A credential that survived a move would be one nobody can revoke.
- **What only means something on this server**: conversation read markers,
  dismissed announcements, which posts and stories were seen or watched and
  how far, the posts hidden from For You, the quote approvals other accounts
  gave, the photo tags in other people's posts, delivery and import
  bookkeeping, and the Bluesky chat and notification cursors. Each names
  posts or state of this instance and carries nothing the person wrote.
- **The pictures of direct messages received and of scheduled posts.** The
  messages keep the address of each attachment; the files of a message
  belong to its sender, and a scheduled post's are copied once it is
  published, with the post.
- **Other people's media.** Only the files of the user's own posts are copied,
  and only where this instance stored them. A streamed video is deliberately
  never mirrored here (`Document::COPY_STREAMED`) and there is nothing to put in
  the archive; the Nextcloud account's avatar is the account's rather than this
  app's, and core's own migrator carries it.

### What an import does

An import is safe on a server where the account already exists: the actor is
taken as found and only created when there is none
(`AccountService::getActorFromUserId($uid, create: true)`), every write is
idempotent, and nothing is ever deleted. A missing file is not a failure — an
archive from an older version, or one assembled by hand, imports whatever it
does carry, and an archive with no version for this migrator is skipped
entirely (the migrator is not mandatory). An archive that carries a version but
none of the files above — the export of a user who never used this app — creates
no account either: a Fediverse identity is something a user asks for.

- the profile — `locked`, `discoverable`/`indexable`, the fields and the bio —
  goes back through `AccountService`, the same path the API uses. The **display
  name** does not: it belongs to the Nextcloud account, the core `account`
  migrator carries it, and `AccountService` re-derives the actor's name from it.
- the old actor id is recorded in `alsoKnownAs`, so a `Move` from the old
  account is accepted here. `movedTo` is **not** imported: it would point the
  new account's own followers somewhere else.
- the follows are re-created through the ordinary follow path
  (`MigrationService::importFollows()`), one handle at a time, and a handle whose
  server is unreachable is reported without stopping the rest.
- blocks and mutes are written straight to the relation table. Resolving a
  handle may fetch the remote actor (a signed GET), but no `Block` is federated:
  the account on the other end was already blocked, and was never told about the
  move.
- bookmarks and favourites are re-marked on the posts this server already has
  and the account may read (looked up as the account). A post nobody here has
  seen is skipped rather than fetched from its origin, and a favourite is not
  re-federated as a `Like`.
- the **filters** come back with their keywords, each one whose title the
  account has no filter by yet, so a second import adds nothing; the posts a
  filter names are not (they are addresses, and an import does not fetch
  posts). **Account notes** come back for accounts that resolve here and the
  account has no note about yet, and the **followed** and **featured
  hashtags** come back, the featured ones up to `MAX_FEATURED_TAGS`. At most
  `PersonalDataArchive::IMPORT_LIMIT` rows of each are read.
- the **direct messages received**, the **scheduled posts**, the **emoji
  reactions**, the **albums** and the **For You feedback** are a record and
  are not read back. A message somebody else sent is their post: a copy
  made here could not be verified by anyone, and the sender's server still
  has it. A scheduled post would be published here without the person being
  asked again, and its pictures were on the old server. Reactions and albums
  name posts by addresses this server may never have seen, and the feedback
  names posts and accounts by the old server's ids.
- the posts in `outbox.json` are **not** replayed into the timeline. Their ids
  belong to the server they were written on, the threads around them are not
  here, and minting new ids would either publish years of posts to the Fediverse
  again or fill the timeline with statuses no remote server can resolve.
  Mastodon's own import does not restore statuses either.
- their **files** are, onto the posts this server does have: an attachment whose
  URL names a `media_attachments/…` path in the archive is stored through
  `DocumentService::storeLocalAttachment()` — which is the path the composer's
  own upload takes, so the type is sniffed from the bytes, anything
  `filterMimeTypes()` refuses is refused here too, and the metadata is stripped —
  and the post's stored copy of its attachments is re-pointed at it. Nothing is
  transcoded: the file in the archive is the one that was stored here, already
  converted and resized when it was first uploaded. Where the post's picture is
  still here nothing happens; where the post itself is not here the file stays in
  the archive rather than becoming a row nothing can show; and where the archive
  names a file it does not hold, the attachment keeps the address it had, which
  is what `originalUrl` is for. This is the case of an archive read back after
  the files were lost and the rows were not.
- the **banner** goes back through `BannerService::setFromTempFile()`, the path
  that owns it, so the actor cache and the followers are told exactly as they are
  when it is set by hand. The **avatar** is the Nextcloud account's, so
  `AvatarService::restoreFromArchive()` decides: a picture the account already
  has is never written over, and only an account still showing its generated
  initials gets the one out of the archive — the order the migrators of an
  account import run in is not this app's to depend on.

So the only thing an import sends to other servers is a `Follow` per followed
account — which is the only way a follow can exist at all — plus the single
`Update{Person}` that any bio change sends to the account's followers, of which
a freshly imported account has none. No `Delete`, no `Move`, no `Like`, no
`Block`.

---

## External users

Internal Nextcloud users use Aloha Social as they always have. An administrator can
also open Aloha Social to a limited number of **external users**: people without a
Nextcloud account who register one themselves, log in through the normal
login form and reach nothing but Aloha Social. The settings are on the Aloha Social
settings page, in the External users cards, and are all off by default.

**They are real Nextcloud users.** `External\ExternalUserBackend` is a user
backend of this app, holding the logins in `social_ext_user`. Because they are
ordinary users on it, the login form, sessions, remember-me, password reset,
password confirmation, two-factor authentication, the Users page (disable,
delete, the backend column says "Aloha Social") and the Mastodon OAuth flow all work
unchanged. The backend does not implement `ICreateUserBackend`, so nobody
creates one from the Users page or `occ user:add`; they are made by
`ExternalUserService::createAccount()` only. The user id is the handle: lower
case letters, digits and underscore, with dot and dash inside, at most 64
characters, not reserved (a built-in list and the administrator's), not
anybody's user id on any backend, not held by an Aloha Social actor, deleted ones in
retention included, and not reserved by a pending registration.

`External\ExternalGroupBackend` exposes one read-only group, `social-external`,
whose members are exactly the external users. It is hidden from the share
dialog. Core's mandatory two-factor setting is group-based, and an
administrator who restricts Aloha Social to groups names the externals with it.

**Loaded before login.** `appinfo/info.xml` declares the app
`extended_authentication`, which every entry point loads before it
authenticates anybody — `index.php`, `ocs/`, `remote.php` and `public.php` —
and which, unlike `authentication`, still lets Aloha Social be restricted to groups.
`Application::boot()` registers both backends there. Where Aloha Social is
restricted to groups, switching external users on adds `social-external` to
them, and the settings card says when the restriction leaves them out.

**Registration** (`ExternalSignupService`, `SignupController`, the
`social-signup` entry). The login page shows a "Create an account" button,
through `SignupLoginProvider`, while there is room and registration is not by
invitation only. The mode decides who is admitted: `open` admits anybody,
`invite` only the holder of an invitation link, `approval` puts the
registration in a queue on the settings page. A valid invitation admits its
holder in every mode, approval included, and a use is counted when the form is
sent. Because of that, **an external user never invites**:
`ExternalSignupService::mayInvite()` is false for them, so `POST /invites` is
refused, `GET /invites` answers `allowed: false` and the page's
`externalInvites` is false, which hides the *Invite people* section; and an
invitation whose creator is an external user (one made before this rule) is not
valid, so it neither skips approval nor opens an invitation-only server.
Otherwise one approved external user could invite five people, each of them
five more, and nobody would ever be approved. A suspended account is held to
the same rule (`ModerationService::isSuspendedUser()`), and its invitations
stop being valid when it is suspended, so a suspension cannot be walked around
with a fresh account that skips approval. Approval is also decided again
when the address is confirmed: a registration without an invitation that is
confirmed while the mode is `approval` joins the queue
(`ExternalSignupsRequest::markVerified(…, true)`), even if it was sent before
approval was switched on. With email confirmation on, which is the default, the account is made
only when the link in the confirmation email is followed, within 24 hours.
`open` with confirmation off makes the account on the spot; the settings card
(`ExternalUsersSection`) warns while the form is set to that combination, and
nothing changes it on its own.
The form asks for the handle, the email, a password (8 characters at least,
and the instance's password policy), acceptance of the server rules and, when
a minimum age is set, confirmation of it. It carries a honeypot field and two
rate limits, 10 an hour per address on the route and 5 registrations an hour
per address in all (an IPv6 address counted by its /64, `ClientAddress`). In
approval mode it stops taking registrations that would wait for an
administrator while 1000 confirmed ones already do (`MAX_PENDING`).
Unconfirmed registrations close nothing: past `MAX_UNVERIFIED` (5000) the
oldest are forgotten to make room, so somebody with a few hundred addresses
who never confirms cannot keep the form shut. The mails it sends are limited per recipient as well
(`SignupMailLimiter`): one "already have an account" or "choose another
username" notice per address every `NOTICE_COOLDOWN` (6 hours), which a
confirmation link also starts, and `DAILY_CAP` (3) form mails of any kind per
address in 24 hours. The recipient is an HMAC, keyed with the instance
secret, of the address normalised to the inbox it reaches (lower case,
without a `+tag`, without Gmail's dots); the claims are `DurableCache` table
rows (`addShared()`), so neither a missing nor an evicting memcache resets
them. A held-back mail is answered as a sent one, and a held-back
confirmation link stores no registration, only the placeholder row the
per-address limit counts.

**Proof of work.** With `external_signup_pow` on, the default, a
registration without a valid invitation carries the answer to a hashcash
challenge (`SignupChallengeService`). `GET /signup/challenge` issues
`<expires>.<bits>.<id>.<mac>`: 20 minutes of validity, the administrator's
difficulty (`external_signup_pow_bits`, 12 to 24, default 20), a random id
and an HMAC over them and the form's name, keyed with the instance secret,
so nothing is stored when one is issued and neither the expiry nor the
difficulty can be lowered. The page fetches one when the form is shown and
solves it in a Web Worker (`src/workers/proofOfWork.worker.js`, chunk
`signup-pow`) while the person types: it looks for a base-36 nonce for which
SHA-256 of the challenge followed by the nonce starts with that many zero
bits. `src/utils/proofOfWork.js` computes SHA-256 itself, with the whole
blocks of the challenge hashed once, because SubtleCrypto exists only in a
secure context and costs a promise per hash; about a million hashes a second
on a computer. Where no worker starts, the same solver runs on the page in
batches. `ExternalSignupService::submit()` checks the answer after the
honeypot and before the per-address count: one HMAC, one hash, and a claim of
the id in the `DurableCache` table, so a challenge is accepted once. A
missing, wrong, expired or reused answer is a 422 on the field `challenge`,
and the page fetches a new challenge after every answer. The signup page's
CSP adds `worker-src 'self'`. Mastodon's `POST /api/v1/accounts` makes no
account here, so the form is the only way in that needs it. A pending registration reserves its handle and its email; the
unconfirmed ones are forgotten by `Cron\ExternalSignups` after a day. Email
domains on the access block list are refused, as they are for every account.

`ExternalUserService::createAccount()` takes a lock, then checks the room left
under the maximum, the handle and the email again, because the person may have
registered while there was room. It writes the login, dispatches
`BeforeUserCreatedEvent` and `UserCreatedEvent` itself, sets the email, sets
every account property to at most `v2-local` (display name, email and avatar)
or `v2-private` (everything else) and turns the core profile off, so nothing
about the person is published to trusted servers or the lookup server, makes
Aloha Social their default app, and creates the Aloha Social actor. When any of that
fails, the user is deleted again. `ExternalFirstLoginListener` stops the
first-login event for external users before other apps see it, so Files does
not copy the skeleton into their home and no default calendar is made.

**What clients are told.** The instance entities and NodeInfo report this
sign-up, never Nextcloud's own: `registrations` (v1) and
`registrations.enabled` (v2) and NodeInfo's `openRegistrations` are
`ExternalUserService::acceptsPublicRegistrations()` — on, with room, and not
by invitation only — the same answer whether or not the stored instance row
exists; `approval_required` is the approval mode; `invites_enabled` is true
only while an invitation can be used, which needs room as well as the
"people here may invite" switch; and v2's `registrations.url` is the absolute
address of the sign-up page while it is open, `null` otherwise. An app has no
API to create the account, so it opens that page.

**Registering from an app** (`External\SignupReturn`, `POST /signup/confirm`).
A phone app with no account to sign in to opens `/signup?return=<its OAuth
authorization request>` in the system's sign-in browser (an
`ASWebAuthenticationSession`, a Custom Tab) and expects to come back signed
in. `SignupReturn::normalize()` takes `return` only when it is this server's
own authorize route — at the domain root, through `index.php` or with pretty
URLs, on an origin this server is reached at (the generated URL, the cloud
URL, the social URL), with a `client_id`, and without `@`, a fragment,
credentials, a backslash, whitespace or a malformed escape — and gives back
that route as a path with the query untouched, which is the shape core's
login form follows as `redirect_url`. Anything else becomes ''. It is checked
again on every use: on the page, on the form, and when an email is written
from the stored registration (`social_ext_signup.return_to`).

Following the email link means leaving the sign-in browser, so the
confirmation email also carries a six-digit code that the page asks for.
Only an HMAC of it is stored (`code_hash`, keyed with the instance secret and
the registration's own token hash), it expires with the link, and a code is
only tried against the registration this browser session's form made
(`SignupController::SESSION_PENDING`): every "check your email" answer offers
the code field and records the registration behind it, or none, so the page
does not tell a real registration from one answered without storing anything.
Five wrong codes, counted per registration (`code_attempts`, which then
clears `code_hash`) and per session, leave only the link. A right code does
what the link does.

Once the account exists in the tab where the password was typed — open mode
without confirmation, or a right code — the page logs in by posting core's own
login form (`submitCoreLogin()`): a top-level POST from this origin with the
session's request token, `user`, `password` and `redirect_url`. Core's login
then does everything it does for a typed login: the origin and CSRF checks,
brute-force protection, two-factor authentication, the session token, and the
redirect to the authorization request, which returns the code to the app. No
login is made on the server's side of the registration and no private API is
used for it. The password is kept in the page's memory only until then. The
page opened from the email link never has it, so the link never logs anybody
in, wherever it is opened; its page and every welcome email (after the link,
the code or an administrator's approval) offer a Log in button whose
`loginUrl` carries the stored `return_to`. Where two-factor authentication is
enforced for external users the page does not log in either, and leaves it to
the login page with the same `redirect_url`.

**What they reach** (`ExternalScope`, `Middleware\ExternalScopeMiddleware`).
The middleware is registered as a **global** middleware, so it runs before the
controllers of every app and of core, and it refuses whatever `ExternalScope`
does not allow: a page is answered with a redirect to Aloha Social, anything else
with 403. Allowed are this app, theming, notifications and the two-factor
providers; logging in and out, two-factor challenges, password reset and
confirmation; avatars and the assets every page loads; the core capabilities;
their own user status; and the personal settings sections for their account
details, language, security, appearance and notifications, whose navigation is
cut down to those sections. Everything else is refused, including every app
installed later. Core's profile page, `/u/{userId}`, is sent to the Aloha Social
profile for everybody when it is an external user's, and for an external user
whoever's it is. The app menu, unified search, the contacts menu and the
account menu entries that lead elsewhere are taken off the page by
`css/external-scope.css` (`ExternalPageListener`); on a server that dispatches
`NavigationEntriesFilterEvent`, `ExternalNavigationListener` also removes the
navigation entries themselves.

WebDAV is not a controller. `External\ExternalDavGuard` runs in
`Application::boot()`, which `remote.php` calls right before it hands the
request to the DAV server, and ends a request with 403 when its session or its
HTTP basic credentials are an external user's: this covers the legacy
`/remote.php/caldav` and `/remote.php/carddav` endpoints, which have no hook
of their own and would list the system address book. `ExternalDavListener`
adds a `beforeMethod:*` handler to the DAV server of `/remote.php/dav` and
`/remote.php/webdav` at priority 15, after Sabre's authentication, which
refuses an external user whatever the credential was. Nextcloud's desktop and
mobile clients, Talk and every CalDAV and CardDAV client are therefore
refused; Mastodon apps work through the OAuth flow of this app.

**Who sees them.** Inside Aloha Social they are local accounts like any other.
Outside it they are invisible: `ExternalCollaboratorPlugin`, a collaborator
search plugin for user shares, removes them from every people search that
goes through core — the share dialog, mentions, Talk;
`ExternalUserStatusListener` removes them from the user lists
`UserEnumerationFilterEvent` filters; `ExternalAddressBookListener` deletes
their card from the system address book as soon as it is written (the card is
named `Social:<uid>.vcf`), which keeps them out of the contacts menu and of
every CardDAV client. Administrators still see them on the Users page.

**Quota.** `ExternalMediaQuota` holds two numbers, in MB: `external_media_quota`
for self-registered external users, and `local_media_quota` for every other
local account, whatever Nextcloud user backend it comes from. The second is off
until an administrator sets it. `CacheDocumentService::filterQuota()`, the one
place every local upload passes, checks the quota of the account against the
stored size of every local document it holds, profile banners included.
Generated previews, video renditions, custom posters, avatars and media that
federated in are not counted. The video quota every account has still applies on
top. People see what they use on their settings page (`serverData.mediaQuota`);
`serverData.externalMedia` tells who is an external user and has no Files. Aloha
Social stores media in app data, so the core per-user quota is not involved.

`ExternalMediaQuota::withAccountLock()` runs each media write of an account with
a quota alone, from the check to the database row, so that two uploads are not
measured against the same usage. A write waits for the one before it, up to ten
seconds, and then goes ahead without the lock: clients upload several pictures
at once and an import runs next to them, and a quota gone over by a few files
is a smaller loss than a picture missing from a post.

**Two-factor authentication.** `ExternalTwoFactorService` reads and writes
core's mandatory two-factor setting for `social-external` and keeps its
shape: enforcement for a list of groups gains or loses the group, enforcement
for everybody gains or loses it as an excluded group, and taking the last
group off a list turns enforcement off rather than leaving an empty list,
which core would read as everybody.

**Promotion.** `ExternalUserService::promote()` moves an external user to
Nextcloud's database backend with the same user id and password hash, in one
transaction, and removes the login here. Their two-factor setup, preferences
and Aloha Social account are keyed by the user id and stay. `Cron\ExternalPromoted`
writes their system address book card in a later request, which sees them on
their new backend.

**Removal.** Deleting an external user goes through `IUserManager`, so the
Aloha Social account goes the way it goes for any deleted user. `occ social:reset`
refuses to run while external users exist, because emptying `social_ext_user`
would leave Nextcloud users nobody can log in as.

---

## Aloha Directory

The Aloha Directory (directory.aloha.social) publishes two signed lists: the servers the Aloha apps suggest to people who sign up (`servers.json`), and the search providers servers ask when somebody looks for people (`search.json`). Its contract with this app is its `docs/server-integration.md` and `docs/lists.md`. Everything lives in `lib/AlohaDirectory/`.

**Reading the lists.** `DirectoryLists` fetches `keys.json`, `servers.json` and `search.json` once a day, from the directory or from the mirror in `directory_list_mirror`, and keeps a list only after `ListVerifier` accepted it: the key set signed by one of the pinned root keys (`DirectoryConfig::PINNED_ROOT_KEYS`, or `directory_root_keys` for a staging directory), each list signed by a list key of that set, every serial higher than the one kept before so that an old list cannot be replayed. Identical bytes are recognised by their hash and not checked again. Each kept copy records every key whose signature on it verified (`signers`, kid and public key), and counts only while one of them is still trusted under the same kid: the key set while it is one of the configured root keys, a list while it is a list key of the kept key set that was `active` when that set was accepted and whose `not_after`, if any, has not passed yet. That is checked whenever a list is used and before every refresh; a copy that no longer counts is not used, and the refresh drops it together with its serial and accepts the next correctly signed copy whatever its serial. So revoking a list key in `keys.json` (or rotating the root keys) also takes away a list that key signed with an inflated serial, which would otherwise refuse every later list as not higher; a list signed by both the old and the new key during a rotation keeps its serial. A key set in which no list key is active any more is accepted too, because that is how the directory revokes its only one: the lists are dropped, and the refresh is tried again every hour until a key set names a new key. When the configured root keys no longer vouch for the kept key set, the refresh is due at the next run of the job rather than the next day. A list that does not verify changes nothing; the last good copy stays, and one issued more than 90 days ago is not used at all. Nothing is fetched while no root key is configured, and `PINNED_ROOT_KEYS` stays empty until the directory publishes a production root key: until then the curated search, though on by default, has no list and asks nobody, and the administration section says so under its switch.

**Curated search providers.** While the administrator has configured no `directories` and `directory_aloha_list` is on (the default), `FediverseDirectoryService::sources()` asks up to four providers of `search.json` instead of the built-in sources: those sharing the server's default language first, then the rest, each group in a random order weighted by the provider's `weight`, so that searches spread over the servers the curators accepted. A provider is an Aloha server, which serves the Mastodon directory and lookup a `mastodon`-kind source is asked, so it is one, with the origin `curated`. Peers and the server directory are then off unless the administrator set `directory_peers` or `directory_discovery`.

**Taking part.** `DirectoryParticipation` keeps the enrolment in `directory_state`:

- Whether a server takes part is `DirectoryParticipation::takesPart()`: the stored choice (`directory_advertise`), or without one whether anybody can sign up (`ExternalUserService::acceptsPublicRegistrations()`) on an https address whose name is not a reserved one. In the phase `none`, `sync()` enrols such a server once `obstacles()` is empty; a failure is kept in the state and tried again after an hour, doubling up to a day, also when a challenge expired. While nobody has chosen, `Security\PublicHost` must first find a public address for the name in this server's own DNS, so an internal server is not made known. `SetupChecks\AlohaDirectoryListing` shows what is missing.
- `none` → `pending`: enrolling generates an Ed25519 key used for nothing else (`DirectoryKey`, sealed with `PrivateKeyCipher` as a sensitive app value) and receives a challenge, which `WellKnown\AlohaDirectoryHandler` serves at /.well-known/aloha-directory with the key id.
- `pending` → `verifying`: the directory checks the challenge and NodeInfo in the background; the job and the administration page ask for the outcome. A failure goes back to `pending`, and verification may be asked for again while the challenge is valid (an hour).
- `verifying` → `enrolled`: the pending key becomes the key, the profile and a first heartbeat are sent.

An automatic enrolment never writes the administrator's choice in `directory_advertise`; an explicit request to enrol or switch on sets it before contacting the directory. Once a default enrolment starts, it remains active until the administrator switches off. Every enrolment checks the current choice immediately before contacting the directory, and again before serving a challenge or requesting verification.

Switching the listing off (`setListed(false)`, `withdraw()`) persists that choice immediately, stops serving the challenge and sending the profile and heartbeats, and enters `withdrawing` if a remote verification may be queued or a listing exists. The original domain and signing key remain available to poll verification and withdraw a verified listing, even if the configured domain changes. Failed requests retry every five minutes, doubling up to an hour, with errors shown to the administrator. The key is erased only when the directory confirms withdrawal or a definitive failure or expiry of verification, or confirms it has nothing to withdraw (404, `401 unknown_key` or `409 not_active` for a verified listing). An explicit switch back on waits for outstanding withdrawal to complete before enrolling again.

*Replace the key* (`rotateKey()`) keeps the new key in `directory_next_key` until the outcome is known, because the directory may commit a rotation whose answer never arrives. On success it becomes the key. A refusal (a 4xx answer) drops it. When the directory could not be reached, timed out or answered 5xx, `GET …/status` signed with the new key decides: accepted, it becomes the key; `unknown_key` or no answer, the old key stays and the new one waits. Every signed request that the directory refuses with `401 unknown_key` asks the same question and, when the new key is accepted, repeats the request with it, so a lost answer does not leave the server unable to send heartbeats until it is paused. The next rotation settles a waiting key first; leaving the directory drops it.

Every request but the enrolment is signed by `MessageSigner` in the directory's RFC 9421 profile: one signature covering the method, the directory's host, the path, the query and the body digest, with `tag="aloha-directory"` and a random nonce, because the directory accepts every signature once and Ed25519 is deterministic. `DirectoryClient` speaks the API over `CurlService` without following redirects.

`ProfileBuilder` derives the listing profile from what the server says about itself (name, descriptions, rules, languages, contact, the signup mode, email check, minimum age and media quota of Social-only accounts, Bluesky) and takes what only the operator can say from the administration form (`directory_profile`). Enrolment needs every required field. The profile is sent whenever its `etag` changes and when the directory asks for it. `HeartbeatBuilder` reports the signup state that `/api/v2/instance` reports too, the free accounts (`ExternalUserService::freeAccounts()`, capped by `directory_advertised_accounts`), the approval backlog, the account count and whether federation deliveries are moving.

**Being a search provider.** The directory puts a server into `search.json` only while its profile offers a capability, its heartbeat confirms it, and a curator accepted it as a provider. Unless the administrator turns off *Answer account searches from other Aloha servers* (`search.offer` in `directory_profile`), `ProfileBuilder::searchOffer()` offers `accounts` once the form says how many days the logs are kept (0 to 7), which nothing but the administrator knows; the listing does not wait for it. The policy address is the About page, which then says what can be found and for how long searches are kept (`AboutService`), unless the form names another. The offer carries `AccountApiController::LOOKUP_ANONYMOUS_PER_MINUTE` as the rate limit, because that is the anonymous limit of `/api/v1/accounts/lookup`, the question other servers ask together with `/api/v1/directory`. `HeartbeatBuilder` then sends `search: {accounts: true}`. Turned off, the profile carries no `search` group, which the directory reads as offering nothing.

The administration section (`AlohaDirectoryController`, `AlohaDirectorySection.vue`) is for administrators only.

## Security

**What is enforced**

- **Authorized fetch (inbound)** — a signature on a **GET** is verified by `SignatureService::checkGetRequest()` and resolved to the account behind it by `AuthorizedFetchService::reader()`, so what this instance serves can depend on who asked: `displayPost()` reads the object as that remote account, which is what lets a followers-only post reach the people who follow it from another server. Before this, verification ran on inbox POSTs only, every GET served what an anonymous reader gets, and a follower elsewhere saw a profile with nothing on it — safe, and also wrong. A GET has no body, so the digest and content-length checks that bind one are not asked for; everything else is the POST path's, including the requirement that `(request-target)`, `host` and `date` be inside the signature and the replay window on the date. An **unsigned** GET is not an error — it is the ordinary case, and it gets what it always got. A signature that is present and *fails* leaves the reader anonymous rather than answering 401: a peer whose clock has drifted, or whose key cannot be fetched at that moment, should still see the public object the route exists to serve. A signer on an instance the access list excludes, and a *local* actor's key signing an inbound fetch (this instance talking to itself, or a replay of one of our own requests), are both refused as readers. **Secure mode** — `secure_mode`, off by default — turns the other half on: an unsigned ActivityPub GET is a 401. It is off by default because switching it on makes this instance invisible to every peer that does not sign, which is a decision about who to federate with rather than something to arrive at by upgrading
- **HTTP Signatures on outbound requests** — every queued delivery is signed with the sending actor's RSA private key over `(request-target)`, `content-length`, `date`, `host` and `digest`. Outbound ActivityPub **GET**s are signed too, by `HttpSignatureService::signFetch()`, over `(request-target) host date` — there is no body to digest. Without this, any peer running Mastodon's authorized-fetch or GoToSocial's secure mode answers 401 to every actor, object and collection fetch, which reads as "user not found" when following and as threads that stop at the first remote reply. The signing identity is one fixed local actor rather than whoever is reading, so a remote instance is not told which of our accounts read which of its posts; a peer that rejects a signed GET is retried once unsigned, so nobody becomes less reachable than before. WebFinger, host-meta and NodeInfo stay unsigned
- **HTTP Signature verification on inbound requests** — `SignatureService::checkRequest()` requires `(request-target)`, `host`, `date` and `digest` to all be within the signed header set, so the signature binds the body and cannot be replayed against another host; it rejects a missing `date`, one that is not an RFC 7231 IMF-fixdate (`SignatureService::parseHttpDate()`: a free-form parse took `now` or `+1 hour`, which never age out — `UTC` for `GMT` and a one-digit day are still read), one older than `DATE_PAST` (12 h) or more than `DATE_FUTURE` (1 h) ahead — Mastodon's bounds, so a peer with a drifting clock or a slow queue is not refused for good — and, since a window that wide would let a captured delivery be sent again, a request whose signature was already taken in, which `ActivityPubController` answers 200 without processing (`isReplayed()`, keyed on the bytes of the signature that verified and nothing else of the headers, so a parameter or an unused RFC 9421 label added to a captured request, or a rewritten `keyId`, does not make it new; `rememberRequest()` records it in `DurableCache` once it has been taken in, so identical bytes resent after a failure are still processed, and keeps it for the window's whole width and a minute (`REPLAY_MARGIN`): a request dated an hour ahead is accepted until thirteen hours after it arrived, and is still known on that last second; RFC 9421 `created` is held to the same window and remembered the same way); a `content-length` that disagrees with the body *when the header is sent* (a chunked sender omits it, and refusing those outright cost interoperability for nothing), and a `digest` that does not match. `Digest` and `Content-Digest` are parsed rather than byte-compared, so a lowercase algorithm token, a multi-value digest or an RFC 9530 header is accepted as long as one algorithm we can compute matches. A signature algorithm that is neither `hs2019` nor absent is refused by name instead of being assumed to be sha256, which used to fail an Ed25519 key with a misleading message. The `host` verified is the configured one as a peer addresses it, `ConfigService::getCloudAuthority()` — with the port when the cloud URL names a non-default one, since that is the `Host` a peer connects to and signs. When the signed `host` differs from it — which fails every inbound delivery on a multi-domain install or one reached on another port than it is configured with — the log names both. A `keyId` without a fragment that is not an actor's own id — GoToSocial publishes every key at `…/users/name/main-key` and answers it with a stub of the actor — is resolved by `CacheActorService::getFromKeyId()`: the stub's `publicKey.owner` (or a bare key document's `owner` or `controller`) names the actor, which has to be on the `keyId`'s host, has to be served at exactly that id, and has to list this exact `keyId` among its own keys (`publicKey`, one of several, or `assertionMethod`/`verificationMethod`, none of them naming another owner) — a stub with no owner, an owner elsewhere, or one whose document does not claim the key is refused, and nothing about it is remembered. The signature is verified with the key that actor's document publishes. The owner found is remembered (`DurableCache`, `KEY_HOLDER_NAMESPACE`, 30 days), so a known GoToSocial account's delivery is a database read, and it is the signer the activity has to speak for; until this, every delivery from GoToSocial was refused with a 401. A signature that does not verify, or whose key cannot be retrieved, is refused by `checkRequest()` itself (it throws), rather than returning an empty origin for a later check to catch
- **Inbound inbox deliveries are rate-limited** — `InboxLimiter` caps deliveries in two places (`inbox_throttle` app setting, default 300 per minute, 0 disables). Before any signature work, `assertAllowed()` spends a bucket keyed on the **source address**, which is the one thing about an unauthenticated request the sender cannot choose — an IPv6 address by its /64, since a client normally holds a whole /64 and could otherwise take a fresh bucket per address (`Security\ClientAddress`, which the registration form's per-address count and the API's anonymous budget in `RateLimitService` use as well). After the signature has been verified, `assertOriginAllowed()` spends a second, looser bucket (`HOST_LIMIT_FACTOR`, 4×) keyed on the **verified origin**, which bounds what one instance can send from however many addresses. The second bucket used to be spent up front on the host named in the sender's own unverified `keyId` — which meant four cheap addresses could fill a large instance's bucket every minute and have its genuine deliveries answered 429, cutting this server off from it. Only a peer that can sign for a host now spends that host's budget
- **A delivery is bounded in size** — `InboxLimiter::readBody()` refuses a body over `MAX_BODY` (1 MiB) with `413`, by the declared `Content-Length` where there is one and by a bounded read where there is not. Both inboxes are public and unauthenticated, and the `Digest` is hashed over the body *before* the signature is verified — a signature over a body nobody has hashed proves nothing about the body — so until this the only ceiling was PHP's `post_max_size`, which a Nextcloud sets to hundreds of megabytes so that file uploads work. Anyone at all could hand every worker in the pool that much to allocate and SHA-256; the rate limit bounds requests, not bytes, and one request was enough to hold a worker for seconds. An activity is a few kilobytes, and a sender with more to say has `Collection` pages to say it in
- **LD signatures are bounded in time and replay-checked** — `checkObject()` refuses a `created` that is not an RFC 3339 date-time (`parseObjectDate()`), and a signature whose `created` lies more than `LD_WINDOW` (24 h) from now, and remembers accepted signatures in `DurableCache` for twice the window and a minute (`REPLAY_MARGIN`) — a `created` a day ahead is inside the window until two days after it was accepted — so a captured activity cannot be re-POSTed indefinitely by an instance that once saw it. The cache is keyed on the decoded signature bytes, and only canonical padded base64 is accepted (`LinkedDataSignature::getSignatureBytes()`), so the same signature cannot pass again in another spelling
- **Linked Data Signatures** — outgoing public and unlisted activities (Create, Update, Delete, Announce, Undo) carry an RsaSignature2017 signature, and nothing addressed more narrowly does, since a relay or any recipient could otherwise pass a direct message on as the author's own; incoming ones are verified by `SignatureService::checkObject()`, which also retries against a refreshed public key. Follow and Accept are not LD-signed. The signature covers the triples a document expands to, while the handlers read its keys, so a context that redefines or aliases a term (`{"type": null, "xtype": "@type"}`) could make the keys say something the signed triples do not. `LinkedDataSignature::verify()` therefore refuses any document whose `@context`, at any depth, is anything but the ActivityStreams and security contexts (`DOCUMENT_CONTEXTS`; the shipped identity context remaps `name`, `url` and `image` and is for the signature header only) or inline objects made of known term definitions — `ACore::CONTEXT_EXTENSIONS` and the terms Mastodon emits, each of which only adds a term the named contexts leave undefined — and any other key that is a JSON-LD keyword. Such a document is not an error: it is simply not LD-verified, and the activity falls back to the HTTP-signature path of step 6. Even with known contexts, URDNA2015 leaves two things out of the triples, so a signature does not cover them: a key the contexts do not define (the ActivityStreams context's `"@vocab": "_:"` makes it a blank-node predicate) and a node or link whose IRI is relative. Whoever passes a signed activity on can add either. So when the LD signature is all that vouches for an activity, because a relay or a forwarder signed the request and not its actor (`SignatureService::signerSpeaksFor()`), `ImportService::readSignedPart()` reads it again from `LinkedDataSignature::signedPart()`, the document without those keys, nodes and links, before anything handles it; an activity its own actor delivered is read whole. This also leaves out keys the author did send but its context does not define, such as this app's own `local`, `aliases`, `account` and profile tabs on a relayed copy. A local actor's LD signature is never verified on the way in either: it travels with every public activity this instance sends
- **Instance access control** — `FediverseService::authorized()` is checked on both inbox routes and on every outgoing `CurlService` request. On an inbound request it is asked about the host of the `keyId` (and, for a Linked Data signature, of the actor) inside `SignatureService` **before** the signing key is looked up or fetched, so a refused instance never makes this one do outbound work on its behalf; the controllers ask again about the origin the activity is finally stored under. It reads one app config value, `access_type`, which is either `all_but` (the default: everything is allowed unless the host is in the list) or `none_but` (only listed hosts, plus the local host, are allowed), together with a single host list in `access_list`. Hosts are compared case-insensitively and without the trailing dot of the absolute form, and the two modes read the list differently on purpose: a deny-list entry covers the domain and everything under it (`isListed()`), because blocking `evil.test` while `www.evil.test` walks straight back in is not a block; an allow-list entry matches exactly (`isExactlyListed()`), because a subdomain of an allowed domain is a different instance and whoever runs the parent was never asked. `occ social:fediverse` manages both
- **Outbound requests cannot be steered at the local network.** A host that is, or resolves to, anything but a globally reachable unicast address — private, loopback, link-local, shared (100.64/10), benchmarking, documentation, multicast or otherwise special-purpose, or an IPv6 address wrapping one of those (IPv4-mapped, SIIT, NAT64, 6to4) — is refused before anything is sent, unless the instance has set `allow_local_remote_servers` (`lib/Security/RemoteAddress.php`; a name that resolves to nothing is refused too — failing closed). The host is resolved once, every address of the answer is checked, and the request is **pinned to exactly that set** (`CURLOPT_RESOLVE`, `CurlService::pinReachable()`), so the client cannot be answered differently by a second lookup; the answer is remembered for a minute per process. `CurlService` follows redirects itself and resolves, checks and pins **every hop** afresh, with the federation access list applied to each; the server's own client enforces its local-address rule on top. A hop to another origin (scheme, host or port) is sent without the `Authorization`, `Cookie` and `Proxy-Authorization` headers, and a `307`/`308` that would carry a request body to another origin is not followed. An ActivityPub document (`retrieveObject()`, `retrieveObjectsMany()`) is stored under the id it was asked for and attributed to that id's host, so a redirect to another host is refused for it (`same_host`): an open redirect on one instance cannot make another server's document pass as that instance's. Only `http`/`https` URLs are ever requested — the one asked for, a host-meta's WebFinger template and every redirect — so a `file://` or `gopher://` URL cannot be reached. The banner-by-URL endpoint applies the same rules and a size ceiling before fetching. A request may skip the local-address check only when it goes to this instance's own async route or to a plain-`http` address the administrator configured (the PLC directory, AppView, relays, chat service, `atproto_moderation_endpoint`); an address read from a remote document never does — `BlueskyReporter` sends a forwarded report to the `#atproto_labeler` endpoint of the moderation service's DID document only when that endpoint is `https`, and through the guard
- **A picture is measured before it is decoded.** GD and Imagick need about four bytes a pixel whatever the file weighs, so every path that decodes one reads the dimensions from the header first and refuses anything over `CacheDocumentService::MAX_PIXELS` (50 MP): attachments, banners and video posters (`CacheDocumentService`), a HEIC before it is transcoded (Imagick's ping, since `getimagesize()` cannot read its header), an avatar before it is cropped square or handed to core (`AvatarService::checkFile()`), and a picture before it is re-encoded for Bluesky (`PictureService::reencode()`)
- **JSON-LD contexts are served only from the copies shipped in `context/`.** Signature normalisation never resolves a document's `@context` over the network, so a remote activity cannot make the server open an arbitrary URL and cannot substitute the bytes a signature is computed over; an unrecognised context makes the LD signature unverifiable rather than triggering a fetch
- **HTML sanitisation** — remote HTML reaches local timelines, so `ACore` runs `lib/Security/HtmlSanitizer.php` over every `AS_CONTENT` field it imports or reads back from the database (a post's `content` on `Stream::import()` as well, so an object exported before it is stored is already clean), and strips tags from string, username and account fields. On PHP 8.4 and later the sanitiser parses and serialises with `Dom\HTMLDocument`, the HTML5 parser a browser uses; on 8.3 it falls back to libxml's HTML4 `DOMDocument` and reads its own output back until it stops changing, because a tree libxml builds differently from the browser is where mutation XSS starts. A relative `href` or `cite` is resolved against the object's own id — the browser would resolve it against this server, so `href="/logout"` in a remote post pointed here — a protocol-relative one gets `https:`, and one with no http(s) id to resolve against loses its `href`. An `http:` or `https:` link needs `//` and a host (`isAllowedUrl()` on both sides, and `ACore`'s `AS_URL` and `AS_ID` checks): a browser reads `https:/logout` or `https:logout` as relative to the page too, so it loses its `href` as well. The frontend sanitises again with DOMPurify in `src/utils/sanitizeHtml.js`, with the same element, scheme and `class` allowlists as the server — a bio rendered with `v-html` could otherwise borrow Nextcloud's own UI classes — and `sanitizeHtml.test.js` reads the PHP lists to keep the two in step. The walk recurses once per level of nesting and the HTML5 parser builds a tree of any depth, so content nested deeper than 256 levels (libxml's own limit) is first lifted up to that depth without recursing (`flattenBeyond()`); no stored text nests that deep, so this needed no `VERSION` bump. Before parsing, markup is cut to `MAX_INPUT_BYTES` (128 KiB) on a UTF-8 boundary, so a body of hundreds of thousands of tags cannot exhaust the parser's memory; that cutoff changes what an oversized body comes back as, so `VERSION` is 3 from it. The sanitiser is a full DOM parse, so it is not run again on reads of text it already cleaned: `StreamRequest` stores a post's `content` sanitized and `CacheActorsRequest` a cached bio as `description`, each stamped with `HtmlSanitizer::version()` (the `VERSION` revision of the allowlists, and which of the two parsers this PHP uses), and `Stream::importFromDatabase()` and `Person::importFromDatabase()` hand stamped text out as it is. Text under any other stamp — a row from before the stamp, from an older `VERSION`, or written under the other parser — is sanitized on every read as before until `Cron\Resanitize` has rewritten it. `VERSION` has to be bumped whenever the allowlists, the tree walk or the input cutoff change; `HtmlSanitizerVersionTest` pins a fingerprint of the allowlists and limits to it. A page of 20 posts spent about 3.3 ms (PHP 8.4+) to 7.3 ms (8.3) on these reads
- **Parsing an incoming post writes nothing.** `Stream::importAttachments()` only reads the attachment list: every entry counts against `MAX_ATTACHMENTS` whether it is kept or not, and an entry whose declared type is not `Document` or `Image` is left out before it is parsed, so an attachment that is itself a post never imports attachments of its own. The rows are written (`DocumentInterface::save()`) the first time the post's attachments are read, and the files fetched then, within one budget for the post (`Stream::INLINE_DOWNLOAD_SECONDS`), only on the paths that do not defer them (the stream queue and the timeline sync defer them to `StreamQueue::TYPE_MEDIA`), and a PeerTube video's attachment the same way (`Stream::preferAttachments()`). `ImportService::importFromJson()` holds them (`Stream::holdAttachments()`) and `parseIncomingRequest()` releases them once the signer, the origin and suspension have been checked, so a request that is refused costs no row and no download.
- **An attachment cannot write over a document it does not own.** A remote attachment keeps the id it arrives with, and `DocumentInterface::save()` updates the stored row of that id. So `mayRewrite()` lets a row be rewritten from federation input only by the post it hangs off (a redelivery, an `Update`) or by the server whose host its id names, re-using it on another of its own posts -- and, when the request has a checked origin, only when that origin is the server of the post the row hangs off. A row of this instance's own is never rewritten from outside: one a local account owns (`account` set), one hanging off a local post, or one whose id is on this host. An attachment that names such a row is stored as a new document under a fresh `/documents/g/` id instead, and the row it named stays as it was; the url-and-parent lookup for an attachment without an id is held to the same rule.
- **Actor private keys are encrypted at rest** — `social_actor.private_key` holds the PEM encrypted with the instance secret (`ICrypto`, via `PrivateKeyCipher`), so a database dump alone is not enough to impersonate a local actor — it also takes the `secret` from `config.php`. Rows written before encryption existed (recognisable by their `-----BEGIN` prefix) are still readable and are rewritten once by the `EncryptPrivateKeys` repair step on upgrade
- **Client secrets, authorization codes and access tokens are stored hashed** — `sha256:<hex>` digests (`SecretHasher`). A stored value without the prefix is not accepted at all — migration `Version1000Date20261008000100` hashed the last legacy plaintext rows, or deleted the ones it could not write — and a presented secret that already carries the prefix is refused, so the stored digest is not itself a working credential: offering it for lookup made a database dump, a backup or a read-only SQL flaw hand out usable tokens, which is the one thing hashing them is for
- **A changed or reset password signs every OAuth app out** — `PasswordUpdatedListener` handles Nextcloud's `PasswordUpdatedEvent`, which `IUser::setPassword()` dispatches from the personal settings, the lost-password form, the Users page, the provisioning API and `occ user:resetpassword`, for a Social-only account (`ExternalUserBackend`, an `ISetPasswordBackend`) as for any other. `ClientService::revokeAllOf()` deletes every `social_client_auth` row of the account — its access and refresh tokens, and codes not yet exchanged — the device codes it approved and nobody has collected (`DeviceAuthorizationRequest::deleteByUser()`), and its Mastodon Web Push subscriptions, each of which is bound to one of those tokens (`PushSubscriptionService::deleteAll()`); the Bluesky apps that signed in through this server's OAuth go too (`AtprotoOAuthRequest::deleteByUser()`). A streaming connection opened with a revoked token is closed at the daemon's next token check, at most a minute later (`MastodonStreamingDaemon::connectionMayContinue()`). App registrations and app tokens are the instance's and stay; Nextcloud's own sessions and app passwords are Nextcloud's to handle, and Bluesky app passwords are revoked where they were made. A failure is logged and does not undo the password change
- **Refresh tokens are rotated and a reused one revokes the authorization** — see *OAuth: one authorization per account* above. Refresh tokens are stored as `sha256:` digests like every other OAuth secret, and so are the spent ones kept for reuse detection
- **Admin scopes take the password** — `ClientService::needsPasswordConfirmation()` names the scopes whose consent goes through Nextcloud's password confirmation: `write:migration` and every `admin` scope (`admin`, `admin:read`, `admin:write` and their sub-scopes). `OAuthController::authorizing()` refuses them (HTTP 400 naming the password), and only `authorizingConfirmed()` (`POST /oauth/authorize/confirmed`, `#[PasswordConfirmationRequired]`) grants them; `OAuth2Authorize.vue` says why the password is asked, asks for it and posts there. The device flow refuses them outright (`invalid_scope`), since its consent has no password step. A scope never makes anybody an administrator — the admin API checks the Nextcloud group on every call (`AdminApiControllerBase::initAdmin()`) — but a session left open in a browser was enough to hand an application an administrator's moderation powers with one click
- **"Hide my followers and following"** — Mastodon's `hide_collections`, a per-user setting (`HiddenCollectionsService`, user value `hide_collections`) set through `update_credentials` and the web app's account settings and reported in `source`, and as `hide_collections` on a local account's entity. For anybody but the account itself, `/api/v1/accounts/{account}/followers` and `/following` answer an empty list, `familiar_followers` answers nothing for the account and never names somebody who hides whom they follow, and the ActivityPub collections carry `totalItems` and no `first` (`OrderedCollection::counted()`), with a page refused 403 — Mastodon's answers, so other servers and the follow-graph walk (`FollowGraphService`, which fetches the collections) honour it as they honour Mastodon's. The counts stay public, as in Mastodon; the reader's own count-hiding setting still applies on the profile page. Not covered: the local friends-of-friends suggestions (`DiscoveryRequest::friendsOfFriendsPrims()`) still count a hiding account's follows, without naming it; and on Bluesky the follow graph is public records by protocol
- **Self-signed certificates** — TLS peer verification is skipped only when the `allow_self_signed` app config value is `1`
- **For you learns only from what the reader may read, and shows it to nobody else.** A signal names a post by id and nothing else; the hashtags are read from the stored post through the same visibility, block and mute filter the timelines use (`StreamRequest::getVisibleByNids()`), because the interests it produces are shown back on the reader's settings page — a signal naming a stranger's followers-only post would otherwise put that post's hashtags there. No raw signal is kept, nothing is federated, and every route is the viewer's own. Learning is **off by default** for a reader who has not chosen (`interests_default` is `0`, and `Version1000Date20261108400000` removes a stored `1` that the For you card used to save with its other values), so it is opted into under Settings → Reading → For you; a reader who turns it on is shown a one-time notice in the web interface (on the first page of a browser session it applies to, not again above every other feed until the next session — `claimNoticeForPage()`), and turning it off keeps the learned rows, which the feed goes on ranking with. An administrator may make learning the default for readers who have not chosen

- **The registration form cannot be used to flood an inbox** — every mail the public form sends to the address typed into it is counted against that recipient, not only against the sender's IP address, which somebody with many addresses could rotate: one notice per address every 6 hours and 3 form mails per address a day (`SignupMailLimiter`, keyed by an HMAC of the normalised address and kept in the `DurableCache` table). The answer to the form is the same whether a mail went or not, so the limit tells nobody whether an address is registered. See [External users](#external-users).
- **Open registration costs a proof of work** — unless an administrator switches it off, a registration without an invitation carries the answer to a signed, single-use hashcash challenge that the browser solves in a Web Worker (`SignupChallengeService`, about a million SHA-256 hashes at the default 20 bits). No captcha service or other third party is involved, and checking an answer costs the server one HMAC and one hash. It raises the price of mass registration; it does not stop an attacker with enough computers. See [External users](#external-users).
- **External users reach Aloha Social only** — every controller of every app is checked against `ExternalScope`'s allowlist by a global middleware before it runs, and WebDAV by `ExternalDavGuard` and `ExternalDavListener`; hiding the menus is not what keeps them out. See [External users](#external-users).

**Known gaps — these are real and deliberate to record**

- **The federation endpoints are readable by anyone.** `ActivityPubController::actor()`, `actorAlias()`, `outbox()`, `followers()`, `following()` and `displayPost()` all carry `#[PublicPage]` with `#[NoCSRFRequired]`. This instance does not *require* a signed fetch of its own collections, so any anonymous caller can read a local actor's profile, outbox, follower and following collections and individual posts — except the lists of an account that hides them (`hide_collections`, below). (Outbound fetches this app makes *are* signed — see above; the two directions are independent.)
- **The older dual blacklist/whitelist implementation in `FediverseService` is commented out**. What remains is the single-list `access_type`/`access_list` mechanism described above
- **`FediverseService::getKnownAddresses()` returns an empty array** unconditionally
- **The base URL is set once.** `ConfigService::setCloudUrl()` will overwrite it, but stored actor and stream ids embed the old URL, so changing it in practice requires `occ social:reset`

---

## Supporting several Nextcloud versions

`appinfo/info.xml` claims 34 to 36, and all three are meant, so a change has to
hold on each.

- **Analysis runs against the newer one.** `nextcloud/ocp` is a dev dependency
  pinned to `dev-master`, which tracks the unreleased server — 36 until it
  branches off as `stable36`. Psalm therefore sees the API the app will meet
  next, not the one it met last.
- **The unit suite runs against whichever OCP is installed.** It is standalone:
  `tests/bootstrap.php` loads the interfaces from that package rather than
  booting a server. Where the versions differ in a way a test can see, the
  test asks rather than assumes — `ApiControllerTest::userFolderMock()` is the
  example, because 36 narrowed `IRootFolder::getUserFolder()` from `Folder` to
  `IUserFolder` and PHPUnit checks a stubbed return value against the declared
  type.
- **CI runs every supported server.** The version matrix is derived from `info.xml`, so
  the nightly PHPUnit run installs the app on each supported server and runs
  the integration suite there (a pull request runs the newest stable server
  and, for coverage, master), and the nightly browser tests run on each.
- **Deprecations are treated as breakage.** 36 logs
  `Calling IQueryBuilder::orX without parameters is deprecated and will throw
  soon`; the conditions that are assembled in a loop (`limitToQueueDue()`,
  `limitToSyncDue()`, the trend windows) build their parts into an array and
  pass them in one call. `tests/Db/FakeExpressions.php` refuses an empty
  composite outright, so the old shape fails the suite.

---

## Keeping this document in sync

This file, `docs/API.md` and `docs/OCC-Commands.md` describe the current implementation. They must be updated in the same change as the code they describe.

`tests/DocumentationTest.php` mechanically enforces the parts that can be checked, in both directions where that is possible:

- the registered occ commands, **and every option and argument each of them declares** — a documented flag that does not exist, and an existing flag nobody documented, both fail;
- the HTTP routes the app registers — the `#[FrontpageRoute]` attributes on the controllers, read by reflection the way the server reads them, plus what is left in `appinfo/routes.php` — against the route tables of `docs/API.md`;
- the repair steps of `appinfo/info.xml` against the integration table above;
- the tables declared in `CoreRequestBuilder` against the schema table above;
- the supported Nextcloud and PHP version ranges, and the app version stated at the top of this file, against `appinfo/info.xml`;
- two claims of *absence*, which is the direction the rest of it is blind in: a sentence saying there is no `/some/route` must be true, and a symbol the docs call "commented out" may not be called by live code. The false claim that key-pair rotation was unavailable, published six lines after the flag that performs it, is what these were written for.

Everything else is on the author of the change. In particular nothing can check a paragraph of prose against the behaviour it describes, so a feature described in words the "not implemented" guard does not recognise, or a mechanism described plausibly and wrongly, still gets through.

### Remote outbox reference imports and reply edits

`RemoteOutboxPageReader::resolveEntry()` resolves URI-only collection entries and
referenced `Create` / `Update` objects on the actor origin. The per-page budget is
six reference requests with a three-second request timeout. The caller advances
its cursor only past consumed entries; budget exhaustion leaves the pending entry
for the continuation. Failed requests are isolated, with the first page eligible
for a later fresh profile refresh. A remote object must return the exact requested
ID. Embedded foreign boost content is replaced with its object ID before parsing:
`AnnounceInterface` verifies the boosting activity and its normal cache queue
retrieves the original post. Existing visibility restrictions and duplicate-boost
handling remain in that handler.
For known posts, missing media is repaired from the stored source even when an
outbox entry or its `Create.object` is only a URI; a later partial copy cannot
replace the saved wire document.
Missing reply parents and quote targets use the same bounded cache queue as
inbox imports, including for an already stored post named by a reference entry.
`syncRemoteTimelinePage()` checks the ids exposed by one bounded outbox batch
with one `StreamRequest::getExistingIds()` query; it reads only non-archived
stream ids and does not require an author row in the actor cache. The full
single-post lookup remains for URI-only entries whose post id is learned after
resolution and for `Update` activities. When an imported note names both a
reply parent and a quote, `StreamQueueService::markUnknownReferences()` checks
those references together in one ID-only query rather than loading each full
post separately.

For native ATProto post replacements, `WriteService` maps changed reply references
into `PostService::editPost()`. The service checks readability, blocking and reply
gates, rejects audience widening and cycles, and resets the old conversation and
approval state. `StreamRequest::update()` writes local parent columns alongside
the source snapshot; both parent counts are refreshed before the repository
batch commits. This uses the same conditional-write lock as other post changes.

### Inbox updates that overtake creates

`NoteInterface` keeps a verified `Update` for six hours in the shared durable
cache when its post has not arrived yet. The cache is keyed by the object URI,
and the saved actor and author must match the later `Create`. The newest pending
`updated` timestamp is replayed through the ordinary update path after the post
has been stored, so author checks, stale-edit checks, revisions and edit
notifications stay consistent. A matching early Delete discards the pending
update; if no Create arrives, the cache entry expires without making a post.

### Public profile navigation preferences

`Model\ProfileLayout` validates a default and visible tabs read from a remote
actor's `profileDefaultTab` and `profileTabs`. A local actor always has
`ProfileLayout::DEFAULT` (Posts, every tab): `Person::importFromDatabase()`
ignores the layout in a local cached document, so a value stored by an earlier
version has no effect. The web profile does not apply a layout at all.
Public page state carries the configured cloud
address without running signed-in setup, and local public lookups use bare
usernames rather than generated remote handles. Guest views do not use private
read-marker endpoints.


### Compact composer and visual-feed consistency

The compact composer records the draft it hands to the full modal. A successful
publication emits `composer-published` with the draft context; the compact editor
clears only when it still holds that unchanged draft. Another reply context or
newly typed words remain intact. The post page hides its compact reply with
`v-show` while the modal is open, preserving the draft snapshot and event
listener; opening a reply directly from the post also records that snapshot.
Failed submissions and closing the modal do not acknowledge publication.
When the compact draft changed after handoff, its saved copy is restored after
the modal's reset watchers finish, so publishing an older modal draft cannot
remove newer words from browser storage. Automatically inserted mention avatars are
decorative beside the visible handle and carry an empty alternative text. Routing-only reply drafts are restored to mention pills with a trailing
separator before typing, so reopening the modal cannot join the first reply
word to its recipient's handle. Drafts with an existing answer remain intact.
When the modal closes without publishing, the compact box that handed it the
draft (`handedOffDraft`) reloads the saved draft (`reloadDraft()`), and while
the modal is open the hidden box writes nothing, so neither Expand nor typing
can put the older copy over the modal's words. When the browser could not
store the handed-off draft, the box keeps its words. The post page keys its compact reply on
the post id, so a post opened from the thread gets its own recipients,
audience and draft. The handles a reply is addressed to are `routingText`:
`saveDraft()` keeps no draft whose words are only those, and `listDrafts()`
leaves out a reply draft that is only handles. A restored reply draft keeps its
audience (`resumedAudienceFor`) instead of taking the parent's. A re-draft
stores `inReplyToId` and `quoteId` with its `redraft.*` draft and
`restoreTarget()` puts the reply target and quote back, fetching a post
not in the store; when one cannot be found, the re-draft goes out on its own. `DraftsButton` sits in the header of the full composer (`Navigation.vue`).
With `inline` it draws the same list on the page without the button and the
dialog: that is the `#drafts` section of the own profile's Drafts tab
(`ProfileDrafts.vue`), bound to `composerDisplayStatus` as `disabled` like the other
places, so it reads the drafts again when the composer closes. Resuming there
keeps the list on the page and hands the clicked row to the composer as its
opener. `listDrafts()` only lists new posts, replies, quotes, re-drafts and drafts with a slot of their own, so
the `dm.*` drafts of `DirectMessages.vue` are in neither list.

Feed notices keep their outer card margin, border and background; only nested
notice content has its inner box reset. Notices are centred, except that an administrator announcement centres only its header: its text, date line and reactions are start-aligned, because they are read as prose. Text in stacked notices keeps its
natural height instead of a row-layout flex basis. Profile synchronization and
feed failures share the same responsive state-card layout, with a heading,
explanatory text and the existing retry action. Cached profile posts remain
visible during synchronization, and failure is not presented as an empty feed.

The indexed visual-feed candidate window expands `visual` into the stored
`image`, `video`, `gifv` and `mixed` kinds. The ordinary viewer-aware query still
filters those candidates, so the optimized Home and public Photos paths match
the attachment-based path used before media-index backfill completes.

### Native Bluesky chat job admission

When the native chat feature is installed, the message-only
`AtprotoChatPublish` queued job can be claimed by the continuous Social
worker. It is processed at most once per pass after normal push,
delivery and inbound work, before the next interactive fetch. The
class filter names only the dedicated chat job, never the ordinary
Bluesky publication queue. If the companion native chat change has not
yet been installed there are no such jobs, and the worker continues
normally. Nextcloud cron remains the fallback. An already started
network request can exceed the soft worker deadline.
