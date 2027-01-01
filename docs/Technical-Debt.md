<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Technical debt and current maintenance status

**Reviewed against:** Aloha Social **1.0.1** (`appinfo/info.xml`) on **2026-12-13**; source
branch `main` at `0b2c7cc6`. Counts below were measured from
that checkout. They describe code size and maintenance boundaries; they are not
a quality score, a claim that every test is green, or a production audit.

## Current snapshot

| Area | Current observation | What it means |
|---|---:|---|
| PHP under `lib/` | 1,172 files; 234,816 lines | Large backend surface spanning Nextcloud, ActivityPub and AT Protocol. |
| Vue/JavaScript under `src/` | 367 files; 104,422 lines | The web client has become a substantial product in its own right. |
| HTTP route attributes | 656 declarations | API documentation and route tests must stay synchronized; this is a declaration count, not a count of unique URLs. |
| Migration classes | 82 | Upgrade paths are part of the supported product; schema edits need fresh-install and upgrade coverage. |
| `TABLE_*` constants | 105 | The central table registry is a broad map of the schema, not a direct SQL table count. |
| `@deprecated` markers in `lib/` | 11 | Some compatibility helpers remain. Remove a marker only after callers and supported integrations no longer need it. |
| Explicit `TODO:` / `FIXME` comments in `lib/` and `src/` | 0 | This search does not rule out undocumented work or risks. |

Reproduce the source counts from the repository root:

```sh
find lib -name '*.php' | wc -l
find lib -name '*.php' -exec cat {} + | wc -l
find src -type f \( -name '*.js' -o -name '*.vue' \) | wc -l
find src -type f \( -name '*.js' -o -name '*.vue' \) -exec cat {} + | wc -l
rg -n '#\[(FrontpageRoute|ApiRoute)' lib | wc -l
rg -l 'class Version1000Date' lib/Migration | wc -l
rg -c 'public const TABLE_' lib/Db/CoreRequestBuilder.php
rg -n '@deprecated' lib | wc -l
rg -n '\b(TODO:|TODO -|FIXME)' lib src
```

The declared support range is Nextcloud 34–36 and PHP 8.3–8.5. `package.json`
requires Node 24 and npm 11. Local CLI versions are not a substitute for the
CI compatibility matrix.

## Maintenance items with ongoing cost

### Immediate post creation and idempotency (2026-12-31)

The scheduled-post replay record is committed atomically with its waiting row.
The immediate `POST /api/v1/statuses` path still looks up a remembered status,
creates the post, and then records its id in `DurableCache`. That is not an
atomic operation across workers or a process ending after publication. A wider
change needs an operation intent and recovery semantics spanning post storage,
moderation and asynchronous delivery, including a key reused between immediate
and scheduled requests. The scheduled record does not change that separate
protocol or the existing held-request handling.

### Consent wording while translations catch up (2026-12-31)

The web client and ATProto permission describer prefer current translations
for renamed consent/privacy messages, then an equivalent legacy translation
when the current key is still untranslated. English retains the current
wording in the absence of a translation. The old literal keys are deliberately
extractor-visible and narrowly exempt from the terminology test. Remove the
fallbacks and exemptions once Transifex has translated the current messages;
the other renamed strings also need translations there. This does not change
an OAuth scope, setting value or protocol identifier.

### Text of Bluesky records kept as written (launch review, 2026-11-08)

List names and descriptions (`app.bsky.graph.list`), starter packs and feed
generator descriptions that a Bluesky app writes are kept as written and
published without passing the review rules posts go through. There is no clean
hook for them: `PostReviewService` holds a post request and publishes it
through `PostService::createPost()` on approval, and has no state for a held
repository record. Covering them needs a review path for records (hold,
approve into the repository, refuse) rather than a call from `WriteService`.
Records in collections Aloha Social has no role for at all are capped per
account (`atproto_opaque_records`, `atproto_opaque_mb`) but are not reviewed
either. The known collections kept as written have a cap of their own
(`atproto_kept_records`, `atproto_kept_mb`), read before every such write by
counting the account's rows and their sizes, so writing into a very large
list costs more with every item; a stored running total would not.

### Hidden follower lists and local suggestions (2026-11-13)

`hide_collections` (`HiddenCollectionsService`) empties the follower and
following lists, the familiar followers and the ActivityPub collections for
everybody but the account. The local friends-of-friends suggestions
(`DiscoveryRequest::friendsOfFriendsPrims()`) still count the follows of an
account that hides its lists. They never name who vouched, so no list is
disclosed, but Mastodon leaves such accounts out of that walk. Doing the same
needs the setting where the query can join it (a column on `social_actor`
rather than a user value). The flag is also reported only on accounts fetched
on their own, not on accounts embedded in statuses and notifications, for the
same reason: reading a user value per embedded account is a query per author.

### Outbound account-move creation is not replayable (2026-12-28)

`MoveAwayService::start()` asks the target PDS to create the account before it
inserts the local move row. If that local insert fails after the remote
side-effect succeeds, the new account can be left without a local session to
resume it. The target's invite lookup accepts only `STEP_INVITED`; after a
successful create it advances the move, so blindly repeating the request is
not idempotent. Local and remote databases cannot share a transaction; a safe
repair needs a durable operation intent plus idempotent target-PDS replay or a
reconciliation API across both PDS implementations. Discuss that protocol
change with maintainers before implementation rather than reordering the
existing writes or retrying blindly.

### Media quotas do not measure total per-account disk use

The quota sums the stored size of each local attachment and profile banner. It
does not include generated previews, video variants, custom video posters or
Nextcloud-managed avatars, so it is a limit on accounted original media rather
than a strict ceiling on all disk bytes. Group-specific quota overrides are
also not supported.

### Media quotas can be exceeded by uploads at the same moment

An upload waits ten seconds for the one before it and is then stored without
the lock, and a locking provider that is local to one web server does not
coordinate several of them. Either way the account can go over its quota by the
files that were being stored at that moment.

### Schema history is an upgrade contract

The 82 migration classes include paths for existing installations, not only
fresh installs. Do not squash or reorder migrations based solely on the current
schema fixture: an older supported app version may have applied a different
subset. Update the schema fixture and exercise upgrade paths when changing
storage. See [Architecture.md](Architecture.md) and
[tests/Integration/README.md](../tests/Integration/README.md).

### Deprecated helpers still need a caller-by-caller plan

There are 11 `@deprecated` markers today. They include older query-builder
helpers and traits/interfaces retained for compatibility. The count alone does
not show whether removal is safe. Before removing one, search production and
extension callers, replace internal use, and cover the behavior on all supported
databases. Do not treat the marker as a scheduled removal date unless one is
documented.

### Performance evidence is stronger, but not production evidence

A nightly benchmark now seeds 100,000 posts and times timeline/search queries
on MySQL and PostgreSQL. The most recent successful run available during this
review is dated 2026-10-27 and is documented in
[Performance.md](Performance.md). It uses app version 0.26.278, before
this checkout's 1.0.1. The benchmark does not measure remote delivery,
AppView indexing, background queue delay, real user profiles, populated direct
messages or browser rendering. Treat the figures as a repeatable query baseline,
not a production service-level objective.

## Standing rules

These are not open items; they say how compatibility work is done.

### Compatibility surfaces

Aloha Social exposes its own Nextcloud API, a broad but partial Mastodon client
API, ActivityPub federation and an optional native AT Protocol PDS/XRPC surface.
Some features are served through more than one of them on purpose: For You has
the `/api/v1/recommendations/` envelope for the web app and
`/api/v1/timelines/interests` for Mastodon clients, over one ranking that
[For-You.md](For-You.md#how-the-feed-is-assembled) describes once. Keep each
surface labelled in [API.md](API.md) and [Integrations.md](Integrations.md).
Retiring a route needs usage evidence, a migration path for the clients that
call it and an API compatibility decision; a client that still calls a removed
route is a defect to record here.

Remote behavior is configuration-dependent: ActivityPub delivery and profile
imports rely on Nextcloud background work; Mastodon clients need root rewrite
rules; AT Protocol hosting needs reachable PLC, relay, AppView and optional
Chat services. Unit tests cannot establish those remote services are
available. Keep the operator checks and live-test procedures current rather
than describing a successful local route as proof of federation. Defects of a
remote server that nothing sent from here can work around are recorded with
the peer, as in
[Federation-Compatibility.md](Federation-Compatibility.md#edits-shown-by-older-pixelfed-servers),
not here.

## Current priorities

1. Keep the API and integration matrix accurate as features evolve; clearly mark
   partial client parity and remote-service dependencies.
2. Continue reducing legacy compatibility code only when real usage and upgrade
   evidence support removal.
3. Preserve migration and repository invariants across SQLite, MySQL and
   PostgreSQL, including upgrades from supported releases.
4. Extend performance measurements to meaningful direct-message data and
   representative profile/feed shapes, and retain run artifacts for comparison.
5. Use live interoperability checks for DNS, TLS, proxying, background jobs and
   public indexing; unit tests cannot validate those deployment conditions.

## What this document does not claim

This is a source-based maintenance review, not a full dead-code proof, security
audit, benchmark of a production instance or proof that all CI checks pass. The
[API reference](API.md) is mechanically checked against registered routes;
other behavior claims still need review when the implementation changes.
