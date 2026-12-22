<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Bluesky and AT Protocol compatibility

**Reviewed against:** Aloha Social **1.0.0-beta.1** on **2026-10-27**.

**Current scope:** native AT Protocol hosting is an optional integration in
Aloha Social. It runs alongside ActivityPub; it does not convert a Fediverse
account into a Bluesky identity or use an existing Bluesky account as the local
PDS identity. Service availability and AppView indexing remain external.

For shared remote ActivityPub profile behavior, see
[Federation-Compatibility.md](Federation-Compatibility.md). For operator setup,
see [Admin.md — Bluesky](Admin.md#bluesky); for endpoint details, see
[API.md — Bluesky/AT Protocol](API.md). The real-network
checklist is [Atproto-Live-Test.md](Atproto-Live-Test.md).

## Supported capabilities

| Area | Implemented behavior | Boundary |
|---|---|---|
| Identity | Local accounts can have a `did:plc`; assigned and verified custom handles are resolved; profiles and ordered profile links are served | PLC directory and DNS/HTTPS handle proofs must be reachable and valid. ActivityPub identity remains separate. |
| Repository | Signed local repositories, commits, records and blobs; repository export/import and account moves; `getRepo` with `since` serves only what the commits after that revision wrote | Social records are projected into Aloha's social model. Other valid collections are retained as opaque records; without a vendored Lexicon their schema cannot be checked locally. |
| Posts | Public posts, replies, embeds, images/galleries, video, self-labels, edits, deletes and supported reply/quote rules. Sensitive media carries the self-label its author chose in the composer (`porn`, `sexual`, `nudity`, `graphic-media`), `porn` when none was chosen; a content warning adds `!warn`. Those labels on a Bluesky post read here, or written by a Bluesky app, make the post sensitive with the label named as its warning | The social model and publication pipeline define supported post records. Long text or unsupported embeds may be mapped or refused; inspect the specific write path. |
| Other records | Supported profile links, lists and list items, starter packs, feed records, thread gates and post gates can be retained or processed | Keeping a record does not mean Aloha provides a native editor or operates the referenced feed generator. |
| Client authentication | PDS sessions, app passwords and OAuth are available for supported clients and permissions | OAuth scopes and permission sets are checked. A request may include at most five permission sets (`include:`); the reference PDS sets no number. A request spends at most ten seconds fetching sets that are not cached. General Nextcloud account password/email administration is not delegated to XRPC. App passwords are made and revoked in the account's settings only: `createAppPassword` and `revokeAppPassword` are refused to every app, and `listAppPasswords` to OAuth apps. `updateHandle` needs an app password or an `identity:` grant, not `transition:generic`. Calls are rate limited per account for a signed-in app (by its token's DID: 600 queries and 300 procedures a minute) and per address otherwise; a refusal is `429 RateLimitExceeded` with the reference PDS's `RateLimit-*` headers, which every XRPC answer carries. |
| XRPC | PDS methods are handled locally; supported `app.bsky.*` and `chat.bsky.*` methods not hosted locally are proxied to configured services, with the AppView's `atproto-content-labelers`, `atproto-repo-rev`, `Content-Language`, `Cache-Control` and `Retry-After` headers passed back. While the AppView has not indexed the account's latest commit, the account's own profile in `getProfile`/`getProfiles` is shown as its repository holds it (read-after-write) | Proxying depends on AppView/Chat service authentication and availability. A successful response does not prove feed indexing. Read-after-write covers the own profile only: a post just written is not merged into `getAuthorFeed`, `getPostThread` or `getTimeline` before the AppView has it, as the reference PDS does. |
| Reading | Profiles, author feeds, threads, custom feeds, lists, starter packs, search/discovery and interactions are available through supported local and proxied paths | AppView results can lag behind the PDS or omit content according to its policies. |
| Synchronization | Relay firehose, background polling and optional Jetstream listening can ingest remote activity. Following a Bluesky account imports its posts of the last 30 days, at most ten pages of 50, while its newest posts keep arriving. An account Bluesky deactivates, suspends or takes down is hidden and restored when it returns; only a deleted one is removed with the follows of it | Cron, relay configuration and optional daemons must be running. A stopped or delayed source can leave the local view stale. Older history of a followed account is read on demand when its profile is opened, not imported. |
| Chat and notifications | Supported Bluesky chat methods are proxied; inbound messages, messages sent in Bluesky clients, unread backfill, read state, and emoji reactions in both directions are synchronized where a message has a known local-to-remote mapping. Reactions use the existing local message reaction summaries; a reaction cannot be displayed if its message is not stored locally. The first backfill paginates until it has found the conversation's reported number of unread incoming messages, retains own messages in that range, and counts deleted-message placeholders without importing them as content. If history ends before the boundary is found (messages deleted since they were counted), what was found is imported and the conversation counts as complete. Incremental `getLog` is revision-based and has no page-size or page-cursor parameter; Aloha handles each returned event before its revision counts. Unknown or incomplete event records, and messages from accounts Bluesky no longer knows, are logged and passed over; any other failure keeps the revision of the last event handled and retries the failing one up to five times before passing it over. The mapping between a message sent from here and its Bluesky id is kept in the database for the lifetime of the message. | The Chat lexicon exposes `unreadCount` but no per-conversation read cursor in `convoView`, so the boundary is derived from sender identities and the count. `getLog` is not a multi-page endpoint; pagination applies to `listConvos` and `getMessages`. A structurally valid but incomplete `getLog` batch cannot be detected if the service does not report an error. The Chat service is separate from the PDS and requires its own service-auth configuration. Group membership and invitation management have no complete native UI. Verify live behavior with the checklist. |
| Moderation | Supported labels, blocks/mutes, reports and moderation-list behavior are integrated with local controls | Labeler and AppView decisions remain external; not every moderation method has a local UI. |
| Account migration | Supported flows can bring an account and repository here or move one away, including supported Bridgy Fed twins. A migration tool can move an account away as from the reference PDS: `requestPlcOperationSignature` e-mails a code through Nextcloud's mailer to the account's address, and `signPlcOperation` signs the tool's operation with it. Both take an app-password session (what `goat account login` opens) or an OAuth session granted `identity:*`; the code is stored hashed, bound to the account's DID, valid once for fifteen minutes. A repository moving here may be as large as `atproto_move_repo_mb` (256 MB by default) | Migration is a multi-step protocol operation. Follow the UI/commands and keep backups; it is not a generic identity takeover. The reference PDS asks for the account password where this server takes an app password, as no Bluesky session here is opened with the Nextcloud password; the e-mailed code is the factor that authorises the signature in both. The repository CAR is read into memory whole (about three times its size at the peak), so the limit is also kept within a quarter of PHP's memory limit; the reference PDS streams it. |

## Blob lifecycle boundary

Blob CIDs identify the bytes served by `getBlob`, and duplicate registration is
scoped to the account DID. Concurrent duplicate registration preserves the
first document mapping, does not count its repository bytes again, and removes
the copy the losing upload stored. Blobs uploaded before the account's first
repository commit are counted when that commit creates the repository.

`uploadBlob` stores accepted files byte for byte, including image metadata,
without resizing or transcoding. The returned CID and size describe the original
upload. Type, size, quota and blocked-media checks still use the shared storage
policy; this does not accept every possible file format. Normal Social uploads
continue to remove image metadata and prepare media for publishing. ATProto
clients must remove unwanted metadata before uploading.

Blobs follow the reference PDS's lifecycle. An upload is temporary until a
record names it: `getBlob` answers `404 BlobNotFound` for it, to its owner as
well, and `listBlobs` does not list it. Writing a record (`createRecord`,
`putRecord`, `applyWrites`, and the records Aloha publishes itself) that
names the blob makes it permanent; a record naming a blob this account does
not hold is refused with `400 BlobNotFound` ("Could not find blob: <cid>")
and nothing is written. When the last record naming a blob is deleted, or
replaced by one that no longer names it, the blob is deleted, leaves the
repository's byte count, and its stored copy is removed unless a Social post
or another registration still uses it. A temporary blob no record named
within a day is removed by the Bluesky maintenance job, which runs every
five minutes. Nothing is removed while a move of the account is open: a blob
whose last record goes then becomes temporary, and a temporary blob's day
starts again. The same holds for a blob a video upload still waits on (the
video service stores it before the post naming it is written). An imported
repository (`importRepo`, account moves) records what its records name, so
blobs uploaded after the import are permanent at once; `listMissingBlobs` is
unchanged. On upgrade, blobs that existing records name stay available; the
others become temporary from the upgrade and are removed a day later at the
earliest. See the [ATProto blob specification](https://atproto.com/specs/blob).

Remaining differences from the reference implementation:

- The grace period is a day, where the reference's is about an hour, so a
  move or a slow video job does not lose a blob.
- Uploading bytes that are already a temporary blob restarts its day; the
  reference keeps the first upload time.
- `listBlobs` lists blobs that records name and that are stored here. The
  reference lists every CID its records name, including blobs not uploaded
  yet. Its `since` parameter is not supported.
- When a blob becomes permanent, its type and size are not checked again
  against the record field's lexicon constraints (`accept`, `maxSize`). The
  shared storage policy checks them at upload.
- There is no per-blob takedown state.

## How posting works

Public local posts can be published to the ActivityPub network and the native
AT Protocol repository as separate writes. Each side has its own identity,
records, delivery, deletion and indexing behavior. ActivityPub visibility
choices that are not public are not published as public Bluesky posts.

Bluesky clients can write through `com.atproto.repo.createRecord`,
`putRecord`, `deleteRecord` and `applyWrites`. Social records are projected
into Aloha's model where a corresponding action exists. Other collections are
kept as protocol-native records and are not converted to ActivityPub posts or
other Social objects. A vendored Lexicon receives full schema validation;
an unknown Lexicon is bounded by structural, DAG-CBOR and record-size checks
but cannot be validated against its application schema. Explicit `validate: true`
refuses unknown schemas, `false` skips schema checks, and omission validates
known schemas. `false` is not honoured for the records Aloha Social reads back
(lists, list items, starter packs, feed generators, thread and post gates,
profile links): those are always checked against their schema, since they are
not counted against the cap below. A schema check does not bound a record's
size, since a lexicon object may carry properties it does not declare: every
record written to a repository here is limited to 1,000,000 bytes of DAG-CBOR,
the sync protocol's limit for a record, and the records of one commit to
1,500,000 bytes together, so a `#commit` frame stays within the protocol's
2,000,000 bytes of blocks; a larger write is refused with an `InvalidRequest`
error. The reference PDS bounds the same writes by refusing JSON request bodies
over 150 KiB. Single and batch responses distinguish `valid` from `unknown`.
Social adapters still enforce their action, ownership and representation
constraints regardless of schema validation. A block (`app.bsky.graph.block`)
made in an app is a block here and its record is kept in the repository, as
on Bluesky, whether or not the person publishes the blocks they make in
Aloha Social. A list block (`app.bsky.graph.listblock`) subscribes the person
to that moderation list as a block list here: every account on it that the
AppView lists, at most 1,000 per list and 20 lists, is blocked and kept in
step every six hours, and the record is kept. A list the AppView cannot read
is refused with `InvalidRequest`. Deleting either record in the app takes
the block or the subscription back here too. Records in collections Aloha Social has
no role for count against a per-account cap, by default 10,000 records and
50 MB (`atproto_opaque_records`, `atproto_opaque_mb`, see
[Admin.md](Admin.md#server-settings)); a write past it is refused with an
`InvalidRequest` error, and deleting such records is always possible. Lists,
starter packs, feed generators and the other known Bluesky collections kept as
written count against a cap of their own, by default 100,000 records and
100 MB (`atproto_kept_records`, `atproto_kept_mb`), refused the same way, and
their text does not pass through the review rules posts do.
`com.atproto.repo.getRecord` honors an optional `cid`: a matching current
version is returned, while a different version answers `RecordNotFound` rather
than silently returning the latest bytes. Older record revisions are not
retained as a historical read API. An omitted CID reads the latest version.
Conditional writes are checked against the repository under its write lock.
Post updates preserve the record URI where supported.
A post's `langs` names its language first. A Bluesky app may name up to three
languages; Social keeps the first as the post's language and the list with the
post (`Details::ATPROTO_LANGS`), so a republished record names all of them. An
edit that changes the language elsewhere (the Mastodon API, the web) publishes
that language alone. External link embeds,
record embeds, combined media and supported profile-link records are mapped
explicitly. The collection mapping is defined in
`lib/Atproto/Client/WriteService.php` and
`lib/Atproto/Publisher/RecordMapper.php`.

A post that the review rules hold for a moderator is kept in the review queue
and answered with an `InvalidRequest` error saying so, whether it came through
`createRecord`, `putRecord` or `applyWrites`. In `applyWrites` the held post
ends the batch where it stands: the writes before it are committed together
with the queue entry, and the held post and every write after it in the same
call are not applied. For a thread posted in one call, the posts above the held
reply and their gates are published; the held reply's own gates and the replies
below it are not, and the error names how many writes were left out. An
approved post is published as a new post with the text, media and reply target
it was held with; gates written for it in the held call are not kept.

The AT Protocol does not make an uploaded post instantly visible in every
Bluesky surface. The sequence is: PDS commit, relay crawl, AppView indexing,
then client refresh. A relay's acceptance or a local XRPC success only proves
the earlier step. Use the live checklist to distinguish those states.

## Deliberate limits

- Opaque record storage does not make Aloha a native client for every ATProto
  application: unknown Lexicons have no app-specific validation or UI here.
- Native Bluesky draft synchronization, Live Now profile controls,
  full starter-pack editing, and a hosted custom-feed generator are not
  represented as complete features here. Opaque repository storage allows
  other apps to persist records, but does not provide their native UI or
  app-specific validation when their Lexicons are not vendored.
- Bluesky account activation/deactivation, deletion, email and password
  management are not a replacement for Nextcloud account administration. A
  Bluesky app can switch the account off and on (`deactivateAccount`,
  `activateAccount`, as **Be on Bluesky** does) and confirm its e-mail
  address with an e-mailed code (`requestEmailConfirmation`, `confirmEmail`),
  which the Bluesky app asks for before it uploads a video. Changing the
  address, resetting the password and deleting the account are refused with
  a message saying where they are done: the address and the password belong
  to the Nextcloud account, and a Bluesky account here is deleted with its
  Aloha Social account. The reference PDS deletes an account only with its
  account password, which no app has here.
- A Bluesky app can use supported APIs while a local web feature is absent; API
  proxy availability and a first-party user interface are different capabilities.
- A public profile or post can be fetched locally while it is still absent from
  an AppView or search index. This is an indexing/availability distinction, not
  proof that an XRPC route is missing.
- Bluesky chat reaction synchronization does not imply that every reaction
  feature available in the native chat client has a local visual equivalent;
  verify the deployed client and Chat service combination separately.

## Operations and verification

The administrator must configure the PDS host and public endpoints, PLC access,
relay/firehose service and the AppView/Chat destinations. The root `/xrpc/`
route must reach Social through the web-server configuration shipped in
`contrib/webserver/`. Configure system cron for background work; optionally run
`occ social:atproto:serve` for the firehose and `occ social:atproto:listen` for
Jetstream. The exact setup checks and service requirements are in
[Admin.md](Admin.md#bluesky) and [OCC-Commands.md](OCC-Commands.md).

The codebase includes unit, integration and protocol interoperability tests.
These do not establish live public relay/AppView indexing. For a production-like
check, use [Atproto-Live-Test.md](Atproto-Live-Test.md) with test accounts and
record which service acknowledged each step.

## Account recovery phrase

The account settings can create a twelve-word recovery phrase after password
confirmation. It is shown once; creating a replacement rotates the recovery
key, so store the new phrase safely. This key can sign supported PLC rotation
operations, but the instance key still ranks above it while the account remains
hosted here. Keep the phrase private and offline.

The words encode 128 bits of entropy using the standard English BIP-39 word
list and checksum. The private key is the big-endian secp256k1 scalar derived
as `SHA-256("social.atproto.recovery.v1" || entropy)`. This is **not** the
standard BIP-39 PBKDF2 wallet derivation. The offline helper is
[`resources/atproto/recovery-key.py`](../resources/atproto/recovery-key.py),
with the word list at
[`resources/atproto/bip39-english.txt`](../resources/atproto/bip39-english.txt).

Reference vector:

- Phrase: `abandon abandon abandon abandon abandon abandon abandon abandon abandon abandon abandon about`
- Secret key hex: `950f8acc1852f1a2562b2851457a04b1ba22541dd0f3b95ab9302d2894f29397`
- Private-key multibase: `z3vLe2mABz9GSzoARHpVNW8P1rnySJ8rmfg3AKSpyVfHE526`
- Public `did:key`: `did:key:zQ3shX448VC3xo912wY7zzdUFdMqGifmFTv9GomCodivqkgkt`

The code and offline helper are checked against this vector in
`tests/Atproto/Identity/MnemonicTest.php`.

## Runtime configuration keys

These persisted keys identify the primary AT Protocol controls and the
Jetstream listener state. Configure service endpoints and enablement through
the Bluesky administration card where available; cursor and status keys are
runtime bookkeeping and should not be edited manually.

| Key | Purpose |
|---|---|
| `atproto_enabled` | Enables or disables native AT Protocol hosting. |
| `atproto_relays` | Configured relay endpoints used for repository synchronization. |
| `atproto_plc_directory` | PLC directory endpoint used for DID operations. |
| `atproto_chat` | Configured Bluesky Chat service endpoint. |
| `atproto_moderation_endpoint` | Where forwarded reports go; empty for the `https` labeler endpoint of `atproto_moderation_did`'s DID document. Only this configured endpoint may be on the local network. |
| `atproto_jetstream` | Optional Jetstream source for remote repository events. |
| `atproto_jetstream_cursor` | Last consumed Jetstream cursor; internal listener state. |
| `atproto_jetstream_status` | Listener health/status state; internal bookkeeping. |

Other `atproto_*` values may hold credentials, service DIDs, crawl cursors or
backfill progress. These are operational state, not general user preferences.
See [Admin.md](Admin.md#bluesky) for setup and secret-handling guidance.

## Protocol references

- [AT Protocol documentation](https://atproto.com/guides/overview)
- [AT Protocol specifications](https://atproto.com/specs/atp)
- [Bluesky lexicons](https://github.com/bluesky-social/atproto/tree/main/lexicons)
- [ActivityPub compatibility](Federation-Compatibility.md)
