<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Mastodon client and federation compatibility

**Reviewed against:** Aloha Social **1.0.1** on **2026-10-27**.

Aloha Social implements a broad portion of the Mastodon client API and speaks
ActivityPub to Mastodon and other Fediverse servers. It is **not a drop-in
Mastodon server**. This page summarizes the practical compatibility boundary;
the route-by-route reference is [API.md](API.md).

## Mastodon clients

The client API supports common account and profile operations, timelines,
publishing, media uploads, replies, polls, likes, boosts, notifications, lists,
search, moderation and OAuth. An optional streaming daemon serves supported
WebSocket and SSE streams. Consult the API tables for exact methods, scopes,
request shapes and any endpoint that is partial or unavailable.

Newer Mastodon routes apps call without checking first are served too: the
batch fetches of Mastodon 4.3 (`GET /api/v1/statuses?id[]=`, at most 20, and
`GET /api/v1/accounts?id[]=`, at most 40, each leaving out what the caller may
not see), Mastodon 4.4's `endorse`/`unendorse` (the older `pin`/`unpin` stay)
and `DELETE /api/v1/media/:id` (only an upload nothing carries yet), and
`GET /api/v1/instance/languages`. Another account's featured accounts
(`GET /api/v1/accounts/:id/endorsements`) are not served.

Most Mastodon clients assume the API is at the domain root:

- `/api/...` must reach Social's client API;
- `/oauth/...` must reach Social's OAuth endpoints;
- `/xrpc/...` must reach the Bluesky service when that integration is enabled.

The app is mounted inside Nextcloud, so a web-server rule is required for those
root paths. The Apache/nginx examples and setup check are in
[`contrib/webserver/`](../contrib/webserver/) and
[Admin.md — Mastodon apps cannot connect](Admin.md#mastodon-apps-cannot-connect).
Browser-based clients also depend on the documented CORS behavior.

### Streaming

Streaming is optional and separate from ordinary REST requests. The
administrator must run `occ social:mastodon:stream` as a managed service and
proxy the streaming route as a WebSocket where applicable. Supported WebSocket
and SSE streams, health checks and authorization are documented in [API.md —
Streaming](API.md). If the daemon or proxy is unavailable, clients
should use REST polling; a successful REST request does not prove that the
stream is connected.

The instance entity advertises the streaming address (`urls.streaming_api`,
`configuration.urls.streaming`) only while the daemon runs, judged by a
heartbeat it renews every 30 seconds; otherwise the address is an empty string,
which an app that checks for an address reads as "no streaming", so it polls. A streaming
request that reaches PHP instead of the daemon, the health check included, is
answered 503 rather than with the 404 Mastodon's documentation reads as
"stream from this host". Mastodon always sends a `wss://` address here; an app
that requires one may not cope with the empty string.

The daemon checks each connection's access token again every minute and closes
the connection when the token was revoked or has expired, or the account was
suspended; it also closes every connection after 24 hours by default
(`--max-connection-seconds`). Clients are expected to reconnect, as they do
with Mastodon. New posts and notifications arrive within about a second;
a post stored out of order (a second post in the same second can sort below
the first) can take up to 30 seconds. Edits reach public and hashtag streams
only when the public timeline would show the post to that reader, after its
blocks, mutes and the instance's silences.

Mastodon Web Push subscription endpoints are part of the API, but delivery also
depends on client subscription, VAPID configuration, outbound connectivity and
the push provider. Nextcloud's own notification channel is a separate feature.

### Quote posts

Apps quote the way Mastodon 4.5 documents it: `quoted_status_id` on
`POST /api/v1/statuses` (also for a scheduled post). `quote_id`, which this
app's own web, Apple and Android clients send, is the same parameter under
another name. A post that may not be quoted is refused with a 422 and an
`error` saying why, rather than published without its quote; Mastodon's
documentation names no status code for this case. As on Mastodon, an edit
(`PUT /api/v1/statuses/:id`) cannot add, change or remove a quote.

### Lists, filters and search

Exclusive lists take their members' posts and boosts off the home timeline,
and list timelines apply the reader's filters with the `home` context, as on
Mastodon; the streaming `user` stream does not apply exclusive lists yet.
Filters accept Mastodon 4.4's `blur` action and send it back as `blur`; the
status is kept with its `filtered` entry, as for `warn`. This app's web
client covers a `blur` match like a `warn` one, and its filter editor saves
`warn` or `hide`. `/api/v2/search` honours `following` for accounts.

### Intentional differences

- Registration and core account credentials belong to Nextcloud. Social does
  not replace Mastodon's full sign-up, email or password-management system.
  `POST /api/v1/accounts` cannot register accounts. The instance entities
  still report Aloha Social's own sign-up for accounts without Nextcloud
  access as it stands: `registrations`, `approval_required` and
  `invites_enabled` in v1, `registrations.enabled`, `approval_required` and
  `url` (the sign-up page) in v2, and NodeInfo's `openRegistrations`. A client
  sends people to `registrations.url` instead of calling the API.
  As in Mastodon, changing or resetting the password revokes every OAuth
  token of the account; the change itself is made in Nextcloud.
- `POST /oauth/token` answers an account token with `refresh_token` and
  `expires_in` and accepts `grant_type=refresh_token`, which Mastodon does
  not. A client that ignores both keeps working as with Mastodon: its token
  works for `token_max_days` (a year by default) and while it is used at
  least once every `token_idle_days` (90), then it signs in again. A client
  that refreshes gets a new refresh token each time and must keep the newest;
  sending an old one again signs it out.
- `hide_collections` is honoured as in Mastodon: the lists read empty to
  others through the client API, the ActivityPub collections carry only
  `totalItems`, and the counts stay visible. It is reported on a local
  account's entity where the account is fetched on its own (by id, by
  lookup, and the credentials), not on accounts embedded in other entities.
  Local friends-of-friends suggestions also exclude accepted relationships
  from local accounts that hide their collections; a missing cached actor is
  excluded conservatively.
- `POST /api/v1/apps` drops a scope this server does not define and keeps
  the rest (`read` when none is left); Mastodon refuses such a registration
  with a 422. A client written for a newer Mastodon thus still registers.
- Consent to an `admin:*` scope (or `write:migration`) takes the account's
  password, through Nextcloud's password confirmation; Mastodon asks for no
  password there. The device flow does not grant these scopes at all.
- Mastodon-specific endpoints may be absent or return a documented partial
  result. `API.md` is the source of truth for the current route surface; a
  route being registered does not guarantee identical Mastodon semantics.
- Pictures in the entities are served by this instance, never by the server
  they came from, so a client does not tell other servers who is reading.
  A status card's `image` is this instance's copy of the linked page's
  picture, and `null` until that copy has been fetched in the background
  (Mastodon also fetches it before it shows it).
  A remote account's `header` and `header_static` are this instance's copy
  of the banner, and the placeholder (with `header_default: true`) until
  that copy has been fetched in the background.
  A remote status's or account's `emojis` point at this instance's copies of
  the custom emoji; one whose copy has not been fetched yet, or that the
  administrator disabled, is left out, so its shortcode reads as text.
- Some Aloha features have no Mastodon equivalent, and some Mastodon client
  features have no Aloha web interface.
- Public client API compatibility does not imply that Aloha can take over an
  existing Mastodon server's actor IDs, keys, host domain or followers in place.
- The instance entity's `stats.user_count` (and NodeInfo's `usage.users.total`)
  counts the accounts of this app, not every Nextcloud user. An administrator
  can hide the account and post counts (`hide_instance_counts`); the client API
  then reports `0`, because the entity requires numbers, and NodeInfo leaves
  them out. `description` is the instance's own text, or empty.

## ActivityPub federation

Mastodon peers communicate with Aloha Social through signed ActivityPub
activities and WebFinger actor discovery. Supported posts, visibility,
interactions, media, polls, edits and deletions are handled by the shared
ActivityPub implementation, not by a Mastodon-only transport. See
[Federation-Compatibility.md](Federation-Compatibility.md) for outbox imports,
object types and remaining remote-profile boundaries.

Federation is asynchronous. A post accepted locally may still be waiting in
Nextcloud's delivery queue, refused by the remote server, or not displayed by a
particular Mastodon view. Check the delivery queue and the remote server's
response before describing a delivery as accepted. See
[Admin.md — delivery troubleshooting](Admin.md#deliveries-are-stuck).

## Moving accounts

The Fediverse account-move protocol is supported where the source and target
servers support ActivityPub `Move` and `alsoKnownAs`. A move redirects the
follow relationship; it does not transfer the old server's database, keys,
post identifiers or full archive. Aloha Social's export/import tools can bring
supported account data and media into a local account, but imported posts use
local identifiers. See [Moving.md](Moving.md).

Replacing an existing Mastodon instance while keeping its domain, actor URLs,
keys and post IDs is a different migration problem and is not supported by a
normal account move. Aloha Social's ActivityPub identities are minted under
its own URL space. Do not change the configured public URL after identities
have been federated; see [Admin.md](Admin.md#the-address-aloha-social-is-set-up-for).

## Pixelfed and other servers

Pixelfed, PeerTube, GoToSocial, Akkoma and other implementations share
ActivityPub but have different client APIs and extensions. Aloha Social
supports interoperability for common posts and interactions; it does not
implement each product's entire server API. For concrete behavior, see the
[integrations overview](Integrations.md) for Pixelfed, PeerTube and community
software, and [remote profile and content compatibility](Federation-Compatibility.md)
for the per-server details such as Misskey and Akkoma emoji reactions and
GoToSocial's conditional replies.

## Verification

Unit and integration tests validate local behavior. The
[`tests/Interop/`](../tests/Interop/) suite exercises real servers in
containers, each through its own API: Mastodon (4.3, and 4.5 on the scheduled
run) and PeerTube (`interop.yml`), Pixelfed (`interop-pixelfed.yml`),
GoToSocial (`interop-gotosocial.yml`), Loops (`interop-loops.yml`) and
Bluesky (`interop-atproto.yml`) on pull requests that touch federation and
nightly, and Misskey (`interop-misskey.yml`) and Akkoma
(`interop-akkoma.yml`) weekly. [tests/Interop/README.md](../tests/Interop/README.md)
lists what each suite covers and what it cannot prove. A test that skips
because its peer is not configured is not evidence of a live exchange. For production issues, record the remote host, activity or request,
delivery state, response status and relevant time before deciding whether the
problem is local or remote.
