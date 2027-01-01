# Aloha Social — OCC Commands Reference

All commands are invoked via `php occ <command>` from the Nextcloud root directory.

This page documents the commands the app registers in
`appinfo/info.xml`. Every command extends `OCA\Social\Command\SocialCommand`,
the app's own base class, which extends Symfony's `Command` — nothing here
reaches into the server's private `core/`. That base class declares the generic
`--output plain|json|json_pretty` option, so the option exists on all of them,
but only `social:debug:timeline` reads it (see below).

None of them is needed to run a server: what an administrator does with them is
also in the administration settings, most of it under **Server → Tools**. The
commands for debugging are the exception.

---

## Account Management

### `social:account:create`

Create the Aloha Social actor for an existing Nextcloud user.

```
php occ social:account:create [--handle HANDLE] <userId>
```

| Argument | Required | Description |
|----------|----------|-------------|
| `userId` | Yes | Nextcloud username of the account |

| Option | Value | Description |
|--------|-------|-------------|
| `--handle` | required | Aloha Social handle. If omitted, the `userId` is used as the handle. |

Fails with `Unknown user` if no such Nextcloud user exists. On success the command
prints nothing.

---

### `social:account:delete`

Delete a local Aloha Social account.

```
php occ social:account:delete [-f|--force] <account>
```

| Argument | Required | Description |
|----------|----------|-------------|
| `account` | Yes | Local Aloha Social account (the handle / preferred username) |

| Option | Value | Description |
|--------|-------|-------------|
| `-f`, `--force` | none | Delete without asking. Required with `--no-interaction`, which otherwise refuses with exit code 1 |

Asks before it deletes: the account's posts go, and its deletion is sent to
every server that knows it, which cannot be undone. Prints the handle once it
is deleted. A handle with no local account is an error (exit code 1).

---

### `social:account:orphans`

List the accounts whose Nextcloud user is gone, or delete them.

```
php occ social:account:orphans [--delete] [-f|--force] [--output FORMAT]
```

| Option | Value | Description |
|--------|-------|-------------|
| `--delete` | none | Delete the accounts listed as `orphaned` instead of listing them |
| `-f`, `--force` | none | With `--delete`, delete without asking. Required with `--no-interaction`, which otherwise refuses with exit code 1 |

A user deleted while Aloha Social was disabled keeps a live account: the app
did not hear of the deletion, so the account still resolves and no `Delete`
was federated. Without options the command reads every live account of a
person (team and channel accounts are not) and prints, as a table or with
`--output json`, the user id, the handle and one of two states:

- `orphaned`: no user backend knows the user, and Nextcloud holds no settings
  for it any more, or holds the `core/deleted` flag of a deletion it has not
  finished. Nextcloud deleted the user.
- `unconfirmed`: no user backend knows the user, but Nextcloud still holds its
  settings. Its user backend (LDAP, SAML, OpenID Connect) may only be switched
  off or unreachable, so the account is never deleted by this command or by the
  background job. If the user really is gone, delete the account with
  `social:account:delete`.

Self-registered [external users](Admin.md#external-users) are Nextcloud users
of this app's own backend and are never listed.

With `--delete` it asks once, then deletes each `orphaned` account the way
deleting its Nextcloud user would have: the account and what it posted, its
For You data, its Bluesky identity (tombstoned at the PLC directory) and a
`Delete` sent to every server that knows it. It prints each handle it deleted.
The `OrphanedAccounts` background job does the same on its own, see
[Background Jobs](#background-jobs).

---

### `social:account:following`

Follow or unfollow an account on behalf of a local user.

```
php occ social:account:following [--local] [--unfollow] <userId> <account>
```

| Argument | Required | Description |
|----------|----------|-------------|
| `userId` | Yes | Nextcloud user performing the action |
| `account` | Yes | Account to follow (e.g. `user@example.org`) |

| Option | Value | Description |
|--------|-------|-------------|
| `--local` | none | Resolve `account` as a **local** account first, and use its canonical account name |
| `--unfollow` | none | Send an `Undo`/unfollow instead of a follow |

Prints progress lines (`Following account...`, the resolved local actor id and nid,
then the result). This is the only command that returns exit code `1` on a handled
failure; the rest let the exception surface.

---

### `social:account:alias`

Since 0.20.6 an account's own aliases are also settable by its owner, in **Migration → Accounts you also answer to** (`/api/v1/migration/aliases`) — setting one federates nothing. This command stays for an administrator acting on somebody else's account, and for scripting a migration.

Manage the `alsoKnownAs` list of a local account: the actor ids it also answers
to. Setting one is the first step of moving an account **to** this server — a
Mastodon (or other) server refuses to start a Move towards an account that does
not list the moving one here.

```
php occ social:account:alias [--add URL] [--remove URL] [--list] <userId>
```

| Argument | Required | Description |
|----------|----------|-------------|
| `userId` | Yes | Nextcloud user whose actor is aliased |

| Option | Value | Description |
|--------|-------|-------------|
| `--add` | required | The old account, as its `alice@mastodon.example` handle (resolved through WebFinger) or its `https://mastodon.example/users/alice` actor id; the id is what is stored. Adding one that is already listed changes nothing. |
| `--remove` | required | Actor id to remove. Removing one that is not listed changes nothing. |
| `--list` | none | Print the current list. This is also what happens with no option at all. |

`--add` and `--remove` cannot be combined in one run. Every change refreshes the
actor cache, so the new list is on the actor document at once; the remote server
reads it when the Move is started there.

Prints `added <url>` / `removed <url>` followed by the list, or `no alias set.`.
Exit code `1` when `userId` has no actor or the value is not an `http(s)://` URL.

---

### `social:account:move`

Move a local account to one on another server, the way Mastodon's account
migration works: the new account has to list this one in its `alsoKnownAs`, every
follower is sent a `Move`, and the account here is marked as moved.

Since 0.26.113 a person can do this themselves, in **Migration → Move
your account away** (`POST /api/v1/migration/move`), behind their password, their
own handle typed back and a thirty-day cooldown between moves. This command stays
for an administrator acting on somebody else's account, and it **skips the
cooldown**. Undoing a move (clearing `movedTo`) is on the same page.

```
php occ social:account:move [-f|--force] [--bluesky=deactivate|keep|move] <userId> <target>
```

| Argument | Required | Description |
|----------|----------|-------------|
| `userId` | Yes | Nextcloud user whose actor moves away |
| `target` | Yes | The new account, as `@you@new.example` or its `https://…` actor id |

| Option | Value | Description |
|--------|-------|-------------|
| `-f`, `--force` | none | Do not ask for confirmation (required with `--no-interaction`) |
| `--bluesky` | `deactivate` (default), `keep`, `move` | What becomes of the account's Bluesky identity: switched off, kept as it is, or moving on its own — `move` only once its Bluesky move away is done or under way |

What happens, in order:

1. The target is fetched fresh from its server (not read from the cache) and
   must list this account's actor id in `alsoKnownAs` — the same check
   `MoveInterface` applies to an incoming Move. Without it the command stops
   with exit code `1` and nothing changes; add the alias on the new account
   first (in Mastodon: *Preferences → Account → Moving from a different
   account*).
2. A `Move{actor, object: this actor, target}` is signed and queued through the
   ordinary delivery queue to every follower's inbox and to the new account's
   inbox. Servers that support migration re-follow the target for their users
   and drop the follow of the old account.
3. `movedTo` is recorded on the actor: it appears on the actor document and as
   `moved` on the account entity, so clients show the "has moved" banner.
4. Followers **on this server** never receive the Move (deliveries to ourselves
   are dropped), so the command follows the new account on their behalf through
   the ordinary follow path. A follower who blocked the new account or its
   server, or was blocked by it, is left out. One follower that cannot be
   re-followed is logged and does not stop the others.

The command asks for confirmation first; under `--no-interaction` it refuses
unless `--force` is given, rather than moving an account because nobody was
there to say no. Posts stay where they are — like Mastodon, a move carries the
followers, not the content.

---

### `social:account:import-posts`

Bring an account's own posts over from the server it wrote them on, with their
pictures: the same importer the Migration page uses, for the archives a browser
cannot upload.

```
php occ social:account:import-posts [--no-media] [--limit LIMIT] <userId> <archive>
```

| Argument | Required | Description |
|----------|----------|-------------|
| `userId` | Yes | Nextcloud user whose account the posts are written as |
| `archive` | Yes | Path to the export: a zip with an `outbox.json` (this app's, under `social/`; Mastodon's and GoToSocial's, at the root), an **Instagram** archive (the JSON one — `content/posts_*.json` and the reels beside them, with the pictures under `media/`), or a JSON export on its own — an `outbox.json`, or Pixelfed's `pixelfed-statuses.json` |

| Option | Value | Description |
|--------|-------|-------------|
| `--no-media` | none | Do not fetch the pictures an export names only by their address. The ones inside the archive are still restored |
| `--limit` | number | How many posts to write at most (default and ceiling 2000). The command says when it stopped there; run it again to carry on |

Each post is written as a **new local post** of that account, dated when it was
written. **Nothing is federated** — not one delivery is queued — because
re-publishing somebody's years of posts would put them into the timeline of
every person who follows them, on every server, at once. The original id is
remembered in `social_import_post`, so running the command twice over the same
archive writes nothing the second time, and a reply keeps its parent where the
archive holds both. Deleting an imported post forgets it as well, so a later
run of the same archive brings that post over again.

What is left alone: boosts (somebody else's post), direct messages (addressed
to accounts on the old server, so a copy here would be addressed to nobody),
and items with neither words nor pictures. Every file goes through the same
upload path a post's own attachment does, so an imported picture is stripped of
its metadata and held to the sizes and types this instance accepts.

A picture named only by an address is fetched from the server it is still on,
which means that server learns the import is happening and that it has to be
running. `--no-media` is the way to import the words without either.

### `social:account:import-follows`

Follow every account of a follows export — Mastodon's `following_accounts.csv`
or Pixelfed's `pixelfed-following.json` — from a local account: the other half
of moving an account **to** this server.

```
php occ social:account:import-follows <userId> <csv>
```

| Argument | Required | Description |
|----------|----------|-------------|
| `userId` | Yes | Nextcloud user whose actor follows the accounts |
| `csv` | Yes | Path to the export. The current Mastodon format with the header `Account address,Show boosts,Notify on new posts,Languages` is read by its `Account address` column wherever it is; the older format — one handle per line, no header — works too. A file that parses as JSON is read as Pixelfed's export: an array of actor URLs (or handles, or objects naming one), each URL fetched and followed as the actor it resolves to. |

Each entry goes through the same path as `social:account:following`: the
account is resolved (WebFinger for a handle, an actor fetch for a URL), a
`Follow` is queued, and an account already followed is left alone. A leading
`@` is dropped, repeats are followed once, and an entry that is neither a
`user@host` handle nor an actor URL is ignored. The other columns (boosts,
notifications, languages) are not imported.

One handle that fails — an unreachable instance, an account that no longer
exists — is reported and does not stop the rest. The command prints how many
were followed, how many were skipped (followed already, or the importing
account's own handle) and
how many failed, each with its reason. Exit code `1` when the file cannot be
read, or when something was asked for and none of it could be followed.

---

## Timeline & Stream

### `social:stream:prune`

Deletes remote statuses older than the retention period, together with their
recipient/action/tag rows and cached attachments.

```bash
php occ social:stream:prune [-d|--days DAYS] [--dry-run]
```

- Without `--days`, the `retention_days` app setting decides the period; `0`
  (the default) disables status retention and no status is touched.
- Two sweeps run on every call whatever `retention_days` says: the queue rows
  nothing will act on again (exhausted deliveries, finished cache items) are
  purged, and in-app notification rows older than `notification_retention_days`
  (default 90; `0` keeps them) are deleted. The notification count is printed
  on its own line.
- `--dry-run` only counts what would be deleted, including the notifications.
- A status is kept when a local user favorited, boosted, replied to or bookmarked
  it, when a local user follows its author, when a local status replies to it
  or boosts it, or when it is a direct message. Local content is never touched.
- The same pruning runs from the `Cron\Cache` background job (bounded to 5000
  statuses per run) whenever `retention_days` is greater than 0; the admin can
  change the period in the Aloha Social section of the administration settings.

---

## Queue Management

### `social:worker`

Drain the queues continuously, instead of once every twelve minutes.

```
php occ social:worker [--once] [--max-seconds SECONDS] [--quiet-log] [--managed]
```

| Option | Value | Description |
|--------|-------|-------------|
| `--once` | none | Drain what is queued now and return, instead of waiting for more — what a cron entry wants |
| `--max-seconds` | int (0) | Stop after this long, so a supervisor can restart it; `0` runs until stopped |
| `--quiet-log` | none | Do not print a line per batch |
| `--managed` | none | Used by Nextcloud when it runs the service itself ("Background services" on the administration page): ends when that is switched off or the app is updated. Not for a system service |

**Why it matters:** `Cron\Queue` runs every twelve minutes with a 240-second
budget for deliveries (and 120 seconds of its own for the inbound queue). It
delivers twenty servers at a time and takes batch after batch of 200 while time
is left — up to 6,000 deliveries a run when peers answer within a second, and
about 160 when every batch runs into a dead peer's 30-second timeout — and Nextcloud runs one `cron.php` at a time, so that is its ceiling.
An instance whose accounts are followed across tens of thousands of servers
reaches it with one popular post.

This is the same delivery in a loop that does not stop, in the same waves of twenty servers. A healthy peer answers in
a fraction of a second, so one worker moves thousands of rows an hour rather than
a thousand a day — and because claiming a row is already atomic (an
`UPDATE … WHERE status = standby` that throws when it loses the race),
**several workers may run at once** and will not collide. Run as many as the
instance needs, under systemd. For a single one, **Start** next to "Fast delivery"
under **Background services** on the administration page is enough: Nextcloud
then runs it.

```ini
[Unit]
Description=Aloha Social delivery worker %i
After=network.target

[Service]
User=www-data
ExecStart=/usr/bin/php /var/www/html/occ social:worker --max-seconds=3600 --quiet-log
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
```

`systemctl enable --now social-worker@{1..4}` for four of them. It finishes the
row in hand on `SIGTERM` rather than abandoning a delivery the receiving server
may already have taken, sleeps (with a growing wait) when there is nothing to do,
and hands rows back to standby when an attempt fails outside the delivery
service's own error handling — without that a killed worker leaves a row
`running`, which nothing retries until the stale reaper an hour later.

Each pass starts with the Web Push notifications of Mastodon apps that are due.
Without a worker they wait for the next cron run, up to five minutes for a
direct message; with one they leave within seconds, fifteen at most when it was
idle.

Between two batches of deliveries it works on what has arrived — parents of
replies, link previews, media — for about five seconds at a time, so a pile of
slow downloads does not hold back a post on its way out. It starts nothing new
after `--max-seconds`; a download already running may take up to two minutes
longer.

**The cron jobs are unchanged** and may run beside it: a push notification, like
a delivery, is sent by whichever claims it first. An instance that will not run a daemon keeps
exactly the behaviour it has; one that will gets the throughput.

---

### `social:atproto:serve`

Serve the Bluesky firehose: the WebSocket a relay subscribes to.

```
php occ social:atproto:serve [--bind ADDRESS:PORT] [--max-seconds SECONDS] [--managed] [--once]
```

| Option | Value | Description |
|--------|-------|-------------|
| `--bind` | string (127.0.0.1:8787) | Where to listen; the web server proxies `/xrpc/com.atproto.sync.subscribeRepos` here with the WebSocket upgrade |
| `--max-seconds` | int (0) | Stop after this long, so a supervisor can restart it; `0` runs until stopped |
| `--managed` | none | Used by Nextcloud when it runs the service itself ("Start the service" on the Bluesky card): ends when that is switched off or the app is updated. Not for a system service |
| `--once` | none | Serve what is queued now to whoever is connected and return — what a test wants |

**Why it matters:** a PDS is only a PDS while something serves its event stream. The
web requests append frames to `social_atproto_event`; this process reads them in
order and hands each to every connected relay, replaying from the cursor a relay
reconnects with out of the 72-hour window the table keeps. While Bluesky is
switched off it says so, waits and refuses connections, and it notices the switch
by itself, so it can be started first and left running. Opened in a browser or
with curl, its address answers `426 Upgrade Required`: that is the right answer
and means that the service is running. If the port is in use, mostly because the
service already runs, the command says so and ends. Start it on the Bluesky card, or run it under systemd
(see [Admin.md](Admin.md#bluesky)); the setup checks say when it is not running.

### `social:atproto:listen`

Read the Bluesky accounts somebody here follows from Jetstream, as they post.

```
php occ social:atproto:listen [--max-seconds SECONDS] [--managed] [--once]
```

| Option | Value | Description |
|--------|-------|-------------|
| `--max-seconds` | int (0) | Stop after this long, so a supervisor can restart it; `0` runs until stopped |
| `--managed` | none | Used by Nextcloud when it runs the service itself: ends when that is switched off or the app is updated. Not for a system service |
| `--once` | none | Read what is there now and return |

**Why it matters:** without it, a followed Bluesky account's new post arrives
when the poller next reads that account's feed — two minutes at best, hours for
an account that posts rarely. With it, the post is here within seconds. It holds
one WebSocket to the Jetstream set on the admin page (`atproto_jetstream`),
naming the followed accounts (at most 10,000) and nothing else — a listener
with nobody to listen for does not connect at all, since an empty list would be
the whole network. A post or a repost makes it read that account's feed the way
the poller does; a changed profile or handle is read again. Jetstream sends
no signatures, so nothing is taken from an event as it is: a deleted post is
deleted here once the AppView, or the author's PDS, no longer has it; a block
of somebody here is recorded once the AppView says so; an account's status
change is asked of the account's own PDS. Where it got to is kept, and a restart picks up from a few
seconds before. The poller keeps running beside it, so the listener being down
costs latency and nothing else. Run it under systemd beside the firehose daemon
(see [Admin.md](Admin.md#bluesky)).

### `social:mastodon:stream`

Serve Mastodon's authenticated user and public WebSocket and SSE streams.

```
php occ social:mastodon:stream [--bind ADDRESS:PORT] [--max-seconds SECONDS] [--max-connection-seconds SECONDS] [--managed]
```

| Option | Value | Description |
|--------|-------|-------------|
| `--bind` | string (127.0.0.1:8788) | Where to listen; the shipped root proxy rules send `/api/v1/streaming`, `/api/v1/streaming/user`, `/api/v1/streaming/user/notification`, `/api/v1/streaming/direct`, `/api/v1/streaming/list`, `/api/v1/streaming/public`, `/api/v1/streaming/public/local`, `/api/v1/streaming/public/remote`, `/api/v1/streaming/hashtag`, `/api/v1/streaming/hashtag/local` and `/api/v1/streaming/health` here |
| `--max-seconds` | int (0) | Stop after this long, so a supervisor can restart it; `0` runs until stopped |
| `--max-connection-seconds` | int (86400) | Close each connection after this long; clients reconnect. `0` keeps connections open until the client leaves |
| `--managed` | none | Used by Nextcloud when it runs the service itself ("Background services" on the administration page): ends when that is switched off or the app is updated. Not for a system service |

The daemon requires a user access token with `read` or both `read:statuses` and
`read:notifications` for user streams. Direct and list streams require
`read:statuses`; a list stream also requires a list owned by that account. It
checks each connection's token again every minute and closes the connection
once the token is revoked or expired or the account is suspended or gone.
Once per second it asks whether anything new was stored and reads the same
filtered timelines used by the REST API only when something was, and every 30
seconds regardless. Run it under a process supervisor; the
streaming health path returns `OK` while the process is accepting requests.
Every 30 seconds it renews a heartbeat in the app config
(`mastodon_stream_heartbeat`, cleared when it stops), and the instance entity
advertises the streaming address (`urls.streaming_api`,
`configuration.urls.streaming`) only while that heartbeat is less than 90
seconds old; otherwise the address is empty and apps poll.

### `social:atproto:identities`

Give every local account its Bluesky identity now, rather than on first need.

```
php occ social:atproto:identities [--user USER] [--list]
```

| Option | Value | Description |
|--------|-------|-------------|
| `--user` | string | Only this Nextcloud user |
| `--list` | none | List the identities there are instead of making any |

An identity is a `did:plc` registered with the PLC directory, a handle
`alice.<host>` and a signing key, and the profile record is written with it. An
account that already has one is left alone, so the command is safe to run
again — one its owner switched off stays off, marked `(deactivated)`, and
`--list` shows every identity's state. Tell the relays about this server first
(`social:atproto:crawl`): they read only what happens after they have connected.
While Bluesky is switched off the command makes nothing and says where to switch
it on; a registration the directory refused is logged and resent by the
maintenance job and by `social:atproto:plc --repair`.

### `social:atproto:plc`

This app's log of PLC directory operations beside what the directory holds, or
the resend of what never got through.

```
php occ social:atproto:plc [DID] [--repair]
```

| Argument | Required | Description |
|----------|----------|-------------|
| `did` | No | The DID or handle to show; none with `--repair` |

| Option | Value | Description |
|--------|-------|-------------|
| `--repair` | none | Send every operation the directory never confirmed again |

Each row of the log says when the operation was sent and confirmed, or when it
was given up on (`dead`) and what the directory said (`reason`). `--repair` is
what the maintenance job does every five minutes: for each DID with a pending
operation it compares the log with the directory's audit log — an operation
the directory holds is confirmed, one it nullified is dead, one it holds that
this log does not is taken into the log — then sends the pending operations in
order, each built on the directory's latest confirmed operation and signed
again when that moved. One the directory refuses is dead and never sent again;
the next one follows the confirmed operation instead. One the directory could
not be asked about (unreachable, a 5xx, a 429) waits, with everything behind it.

### `social:atproto:resolve`

What a handle or DID is: the local identity, and the DID document the directory
serves.

```
php occ social:atproto:resolve IDENTIFIER
```

| Argument | Required | Description |
|----------|----------|-------------|
| `identifier` | Yes | A handle (`alice.social.example.com`) or a `did:plc` |

Exits 1 when neither this instance nor the directory knows it.

### `social:atproto:repo`

A user's Bluesky repository: its head commit, what it holds, and whether it
checks out.

```
php occ social:atproto:repo USER [--verify]
```

| Argument | Required | Description |
|----------|----------|-------------|
| `user` | Yes | The Nextcloud user id, the handle or the DID |

| Option | Value | Description |
|--------|-------|-------------|
| `--verify` | none | Recompute the Merkle search tree from the records and check the head's signature; exits 1 when either differs |

### `social:atproto:block`

The administrator's Bluesky block list: an account by its DID, or a PDS host
and every account on it.

```
php occ social:atproto:block [<target>] [--unblock] [--reason=REASON] [--list]
```

| Argument | Required | Description |
|----------|----------|-------------|
| `target` | No | A DID (`did:plc:…`), or a PDS host (`pds.example.com`); none lists the blocks |

| Option | Value | Description |
|--------|-------|-------------|
| `--unblock` | none | Take the target off the list |
| `--reason` | string | Why, shown in the list |
| `--list` | none | List the blocks (also what no target does) |

A blocked account is not resolved, its posts are not read, its follows,
favorites and replies are dropped on arrival, and it does not appear in search.
Blocking one that is followed here purges it as a domain block purges a Fediverse
account: its posts, the follows, and the watch. A host blocks every account
whose PDS it is, and the hosts under it. The list is never published.

### `social:atproto:crawl`

Ask the configured relays to subscribe to this instance's firehose now.

```
php occ social:atproto:crawl
```

Sends `com.atproto.sync.requestCrawl` to every relay in `atproto_relays`. A relay
keeps the subscription from then on. It reads only what happens after it has
connected, so an account it does not know yet appears with its next public post. Maintenance also requests the initial crawl
after Bluesky is enabled and requests a new crawl after the firehose has been
unreachable longer than its 72-hour replay window. If a relay accepted the
request but an active repository or profile is still missing from relay/AppView
checks after an hour, maintenance retries at most every six hours. Failed
initial requests retry after 15 minutes. Use this command when an administrator
wants to request a crawl immediately.

### `social:atproto:rotate-key`

A new instance rotation key, and a PLC update for every identity so the new key
is the one in charge.

```
php occ social:atproto:rotate-key [--force]
```

| Option | Value | Description |
|--------|-------|-------------|
| `--force` | none | Do it without asking |

The old key is kept, retired, for the PLC's 72-hour recovery window and dropped
by the maintenance job after it. Each active or pending identity gets one
directory operation, paced so the directory's limits are respected; one the
directory does not confirm is resent by the maintenance job, a pending
identity's behind its genesis.

### `social:atproto:keys:reseal`

Every Bluesky key — the instance rotation keys, the retired ones included, the
service key and each account's signing key — sealed again under the instance
secret in use, for after `config.php`'s `secret` changed.

```
php occ social:atproto:keys:reseal
OC_OLD_SECRET=... php occ social:atproto:keys:reseal --old-secret-from-env
```

| Option | Value | Description |
|--------|-------|-------------|
| `--old-secret-from-env` | none | Read the previous instance secret from the `OC_OLD_SECRET` environment variable |

Without the option it counts the keys that do not open with the current secret
and exits 1 when there are any; the Bluesky card and the setup check report the
same count. With it, each key that does not open is opened with the previous
secret and stored sealed with the current one — the same key, so every DID stays
as it is — and a key neither secret opens is counted as failed and left alone.
The previous secret is read from the environment only, never from the command
line, so it stays out of the shell history and the process list. Keys of
tombstoned and moved-away identities sign nothing any more and are not touched.

### `social:queue:process`

Process both queues once: the outbound request queue (federation delivery) and the
stream queue (caching of not-yet-resolved incoming objects).

```
php occ social:queue:process
```

No arguments or options. Prints how many items are in each queue, how many are
processable right now, and a `.` per processed item.

---

### `social:queue:status`

Report the state of the outbound delivery queue, dump the rows belonging to
one request token, or diagnose one peer.

```
php occ social:queue:status [-t|--token TOKEN] [-H|--host HOST]
```

| Option | Value | Description |
|--------|-------|-------------|
| `-t`, `--token` | optional | Token of the request; without it, the whole queue is summarised |
| `-H`, `--host` | hostname | Diagnose one peer: its open delivery and fetch circuit breakers, and its failing or given-up deliveries |

With a token, each matching row is printed as one line of JSON.

Without one, the command prints how many deliveries are waiting and how many are
being sent, how many have already failed at least once and how many are close to
being abandoned (a delivery is dropped after 16 attempts), followed by the worst
instances — how many deliveries are stacked up for each, the highest attempt
count so far and when it was last tried. The same figures appear in the
Deliveries section of the administration settings.

`--host` answers the narrower question of why one peer is silent: whether the
delivery or fetch circuit breaker holds it back, since when and until when, and
which deliveries to it are failing or have been given up on.

Then the half that matters most: what this instance has **given up on**. An
abandoned delivery used to appear nowhere — it left the failing count the moment
it was abandoned, so the queue looked healthiest exactly when a peer had been
lost for good. The count covers the last seven days, which is how long a
finished row is kept, and is followed by the same per-instance table under
"given up". `occ social:queue:retry --instance HOST` puts those deliveries back
in the queue once the reason they failed has been dealt with; the **Retry
deliveries** button beside each of those instances on the admin page does the
same.

---

### `social:metrics`

Print a read-only, instance-wide snapshot in Prometheus text exposition format
0.0.4. No HTTP endpoint, user credentials or external network access is needed.

```
php occ social:metrics
```

The command reports exact retained outbound waiting, running, failing and
abandoned row counts (not the capped per-host diagnostics), earliest known
pending creation time, and registration and last scheduler run of four
background jobs. A zero timestamp means unknown/not run, not the Unix epoch.
The snapshot uses separate reads, so concurrent delivery can change counts
between them. These are gauges, not historical counters or measured API latency.

Only plain output is supported. A failed read returns exit code 1 with no metric
data; an unsupported generic output format returns 2. Run as the normal
Nextcloud OCC service account. See [external monitoring](Admin.md#external-monitoring)
for safe textfile collection and example alerts.

---

### `social:queue:retry`

Put queued deliveries back on standby, or drop them.

```
php occ social:queue:retry [-t|--token TOKEN] [--min-tries N] [-i|--instance HOST]
                           [--limit N] [--stream] [--flush] [-f|--force]
```

| Option | Value | Description |
|--------|-------|-------------|
| `-t`, `--token` | optional | Act on one delivery only, by the token `social:queue:status` prints |
| `--min-tries` | int (1) | Without a token, act on the rows that have already failed at least this many times |
| `-i`, `--instance` | hostname | Act on the deliveries for one host only, including the ones already given up on. Cannot be combined with `--stream`, which holds what came in rather than what was going out |
| `--limit` | int (500) | How many rows one run touches at most; run it again to work through the rest |
| `--stream` | none | Act on the inbound stream queue (`social_stream_queue`) instead of the outbound delivery queue |
| `--flush` | none | Delete the matching rows instead of queueing them again |
| `-f`, `--force` | none | Do not ask for confirmation (required with `--no-interaction`) |

Retrying clears the attempt count and sets the row back to standby, so it gets the
full run of retries again on the next queue cron (or `occ social:queue:process`)
rather than being abandoned on its next failure. `--flush` deletes the rows: those
activities are never delivered, which is what you want for a delivery that will
never succeed — a peer that is gone, or an activity it refuses.

Rows that already succeeded are never touched, so a retry cannot send an activity
twice. Rows that were *abandoned* are: they are exactly what this command is for,
and they are still in the table for seven days after the drain gave up on them.
`--instance` is the form that answers `social:queue:status`, which names the
hosts this instance has stopped delivering to:

```
php occ social:queue:retry --instance gone.example
```

The host is matched in PHP — it lives inside the JSON `instance` column — so the
table is read in pages of 1000 rows until `--limit` matching rows are found.

The command prints how many rows matched, across how many delivery tokens
and with what spread of attempt counts, and asks before it changes anything.

---

## Cache

### `social:cache:refresh`

Run the cache maintenance steps once, printing a counter per step.

```
php occ social:cache:refresh [-f|--force] [--rotate-keys]
```

| Option | Value | Description |
|--------|-------|-------------|
| `-f`, `--force` | none | Refresh cached remote actors even if they are not due — including the ones whose refresh has been given up on after ten consecutive failures, so this is also how an instance that has come back is asked again straight away. Every attempt is recorded either way, and one that works clears the failure count |
| `--rotate-keys` | none | Renew the RSA key pair of local actors older than `AccountService::KEY_PAIR_LIFESPAN` (60) days. Blind rotation: no `Update` is federated, remote servers pick the new key up when they next fetch the actor (most do so after a failed signature check), so expect a short delivery hiccup. Deliberately opt-in and never run by the cron |

Steps and their output lines: local accounts deleted, local accounts regenerated,
remote accounts created, remote accounts updated, remote accounts details updated,
documents cached, hashtags updated. With `--rotate-keys`, `N key pairs refreshed`
is printed first. The documents step is the background media sweep of
`Cron\Cache` (`RemoteMediaPrefetcher::prefetchPending()`): the remote files
still waiting, newest first, several at a time, for up to 90 seconds.

Rotation is the only step that is opt-in, and it is the only way to rotate a key
pair: nothing else calls `AccountService::blindKeyRotation()`, and the cron never
does.

### `social:counts:refresh`

Ask where each remote post lives — its own server, or the AppView for a post
read from Bluesky — what its counts are right now, and store what it says. Local
posts of the last seven days that went to Bluesky are asked about too, for the
likes and reposts there whose notification never arrived.

```
php occ social:counts:refresh [-f|--force] [-l|--limit LIMIT]
```

| Option | Value | Description |
|--------|-------|-------------|
| `-f`, `--force` | none | Ask about every post, remote ones of any age, rather than only those of the last seven days not asked about in the last `RemoteCountService::TTL` (7200) seconds |
| `-l`, `--limit` | required | Stop after this many remote posts, and as many local posts on Bluesky. `0`, the default, means all that are due, which is what a backfill wants |

A post's counts were a snapshot of the moment it was imported and nothing ever
looked again, so a status sitting at two favorites an hour ago still reads as two.
This asks each post's origin server for the `likes` and `shares` totals of its
own document and replaces the stored figure with what comes back — the answer
is only taken if the document's `id` is the one that was asked for, and a post
that answers with nothing keeps the count it had and is asked about again at
the next window rather than every pass.

The stated total is split as `stated - local` before it is stored, so what is
displayed stays the origin's number while the favorites, boosts and replies made
here keep counting on top of it. Without `--force` only the remote posts of
the last seven days not asked about within the window are, as in the cron's
pass; with it every remote post is, however old, which is the backfill after a
version that never refreshed counts at all. A post whose server answers that it
is not there (404) or gone (410) is not asked about again for thirty days.

Reply counts are the limit of this: ActivityPub documents publish
`replies.totalItems` on almost no server, so the reply figure is what this
instance holds and not a number the origin supplies.

The cron (`OCA\Social\Cron\Cache`) runs the same work on its own schedule for
at most a minute per pass, `RemoteCountService::BATCH` posts at a time, and the
posts people look at are asked about again as they are seen (every quarter of
an hour while a post is less than a day old, every six hours after that; see
**Counts where a post lives** in Architecture.md), so this command is for the
other moments. It prints `N post(s) asked, M answered with a
count`.

### `social:starter-packs:refresh`

Read the starter packs other servers publish again — the fediverse's
collections (Mastodon's Collections, FEP-7aa9 `FeaturedCollection`s) and
Bluesky's suggested starter packs — now rather than at the next daily run of
`Cron\StarterPackSources`, and store them.

```
php occ social:starter-packs:refresh
```

It reads every source the `starter_pack_sources` app value names (see
Admin.md), checks each member's consent to be in a fediverse collection
(`featureAuthorization`), reads Bluesky's suggestions while Bluesky is on,
and prints the sources, then `N starter pack(s)
with M account(s) read from S source(s)`, how many accounts were left out
without a valid authorization and how many sources or collections could not
be read. A source or collection that cannot be read keeps the packs read from
it last time, and a member whose server does not answer stays in a pack it
was in before. Unlike the daily job, the command has no time limit.

### `social:media:retry`

Retry one remote attachment which was previously rejected by the media cache.
This is useful after an administrator raises a size limit or the remote origin
recovers from a temporary access problem.

```
php occ social:media:retry <remote_url>
```

| Argument | Required | Description |
|----------|----------|-------------|
| `remote_url` | Yes | Exact HTTP(S) URL shown in the attachment's `remote_url` field |

The argument must be the exact HTTP(S) `remote_url` exposed by Aloha Social. The
command finds the cache row by that media URL and only resets a row with a
stored media error and no local copy; it does not touch healthy cached files or
retry every failed attachment at once. It clears the old error and caching
timestamp, then fetches that one document immediately through the usual MIME,
size, quota, blocklist, and image-decode checks. Exit code 0 means the copy was
stored. If it is still refused, the command reports failure and the new
rejection remains recorded for diagnosis.

### `social:media:recover`

Restore missing pictures on remote posts whose saved ActivityPub original still
contains attachments. It does not rewrite post text, audience or date.

```
php occ social:media:recover [--dry-run] [--limit LIMIT]
```

| Option | Value | Description |
|--------|-------|-------------|
| `--dry-run` | none | List affected posts without downloading or changing anything |
| `--limit` | required | Examine at most this many candidate posts; `0` (default) examines all |

Only remote posts with an empty stored attachment list are candidates. For
each original attachment, the normal federated media importer validates the
URL and caches the file, then the command updates the post's attachment list
and Photos/Videos index. Posts without usable media remain unchanged and are
reported; run the command again after fixing a remote or local cache error.

### `social:media:posters`

Make the poster frames of videos that have none, so a client shows a still
instead of a black rectangle before anybody presses play.

```
php occ social:media:posters [--dry-run] [--limit LIMIT]
```

| Option | Value | Description |
|--------|-------|-------------|
| `--dry-run` | none | Print the videos that have no poster and change nothing |
| `--limit` | required | Stop after this many videos. `0`, the default, means all of them |

A video uploaded here is given a still on its way in. Videos stored before that
existed, or while the server had no ffmpeg, have none and would never get one:
the frame is taken from the bytes as they are written and they are only written
once. This reads them back and takes it now — the same frame, the same JPEG and
the same `resized_copy` an upload gets, with the duration and the dimensions
written into the document's `meta` alongside it. **The video itself is not
touched**: nothing is transcoded, re-encoded or re-written.

Exits 1 without doing anything if ffmpeg is not on the server. A video ffmpeg
cannot read is counted, reported and left alone, so the run finishes and the
video can be tried again after whatever was wrong with it is fixed.

The background job `Cron\VideoPosters` does the same on its own, five videos
every fifteen minutes and each video once, so an instance gets its posters
without anybody running this. The command is for doing all of them at once, and
for trying again the videos the job could not take a frame from: it reads every
video that still has no poster, however far the job has got.

### `social:team`

Give a Nextcloud group an account to post from.

```
php occ social:team <group> <username>
php occ social:team --list
php occ social:team --remove <username>
```

| Argument | Required | Description |
|----------|----------|-------------|
| `group` | No | The Nextcloud group. Required unless `--list` or `--remove` is used |
| `username` | No | The handle the team posts under. Required unless `--list` or `--remove` is used |

| Option | Value | Description |
|--------|-------|-------------|
| `--list` | none | Show the team accounts there are, group by group |
| `--remove` | required | Stop a handle being a team account. The account itself stays; delete it with `social:account:delete` if that is what you want |

**What it is.** Pixelfed's answer to "several people, one voice" is its
`Group*` family: twenty models, still in beta, and a second social graph beside
the one it already has. Nextcloud's answer is the one it has had all along — a
group of people who already work together — and this gives that group an
account. It is the one thing in this comparison Nextcloud can do and Pixelfed
cannot, because Pixelfed has no idea who works with whom.

A team account is **an actor like any other**: a key pair, a followers
collection, an inbox and an outbox, followable from Mastodon and Pixelfed,
moderatable and suspendable. What is new is only who may speak as it — and that
is whoever is in the group, asked live every time rather than copied into a list
that would drift.

**A command rather than a route, deliberately.** Creating an actor makes an
address other servers will follow, cache and keep, which is an administrator's
decision. Posting as one afterwards needs no administrator at all: everybody in
the group finds it in the composer.

Who wrote each post from a team account is recorded and shown to the team and to
moderators, and to nobody else — outside the team, one voice is the point of
having a team account; inside it, and in a report, the trail is.

A group that does not exist, and one that already has an account, are each
refused by name.

### `social:media:transcode`

Convert stored videos to H.264 in an MP4, which is the one format the rest of
the network plays.

```
php occ social:media:transcode [--limit LIMIT]
```

| Option | Value | Description |
|--------|-------|-------------|
| `--limit` | required | Stop after this many videos. 25 by default |

**Why it matters:** Pixelfed's default `media_types` accepts `video/mp4` and
nothing else, so every `video/quicktime` posted from here — which is every video
straight off an iPhone — is dropped by its inbox without a word to anybody.
Safari will not play WebM either, and only Safari plays the HEVC that phones
write into an `.mp4`, so an MP4 whose video ffprobe does not report as H.264 is
converted too. An H.264 MP4 is never re-encoded; without ffprobe an MP4 is left
as it is.

On by default, and nothing happens on a server without ffmpeg. An administrator
can switch it off — re-encoding is lossy, and **the converted file replaces the
original** — under **Administration → Aloha Social → Server → Convert videos to MP4
in the background**, or with `occ config:app:set social video_transcode
--value=0`. The command exits 1 and changes nothing when it is off, or when the
server has no ffmpeg.

A new post does not wait for this command or the sweep: the video it carries is
converted by a job of its own at the next cron run, and the post's delivery is
held until then (at most ten minutes). The same work also runs by itself in the
background for everything else, one video every quarter of an hour, which is
about a hundred a day — fast enough that a backlog clears and slow enough that a
server converting one is never the reason its cron is late. An MP4 found to be
H.264 costs a copy and a probe rather than a conversion, and a run reads up to
five of those. This command is for an administrator who has just installed
ffmpeg and would rather not wait a week. Posts that went out before their video
was converted are not sent again.

### `social:media:ladder`

Write stored videos at a ladder of smaller sizes, as HLS, so a player can pick
the one that fits the connection.

```
php occ social:media:ladder [--limit LIMIT]
```

| Option | Value | Description |
|--------|-------|-------------|
| `--limit` | required | Stop after this many videos. 10 by default |

**Why it matters:** a stored video is one file at whatever height it was
uploaded at, and a reader on a phone on a train downloads the 1080p of it or
nothing. A ladder is the same video written two or three more times, smaller,
plus a playlist that lets the player move between them as the connection
changes. It is also the shape PeerTube publishes, so a laddered video reaches a
PeerTube reader the way a native one does.

Each rung is **one file**: `-hls_flags single_file` writes the whole rendition
as a fragmented MP4 and the playlist addresses each segment as a byte range into
it, so a forty-minute video is three files rather than a thousand. Rungs at or
above a video's own height are skipped rather than upscaled.

Off unless an administrator turned it on: **Administration → Aloha Social → Server →
Build a ladder of video sizes**, or `occ config:app:set social video_ladder
--value=1`. Which heights, with `occ config:app:set social video_ladder_heights
--value=360,720,1080`. The command exits 1 and changes nothing when it is off,
or when the server has no ffmpeg and ffprobe.

Slower per video than `social:media:transcode` by however many rungs the ladder
has — worth knowing before starting it on a library of ten thousand. The
background job does one video every half-hour.

The converted file is written before the row is pointed at it and the original is
deleted last, so a failure anywhere leaves a document pointing at a file that
exists, and the posts carrying the video are pointed at the new file before the
original goes. A video ffmpeg cannot read is recorded as tried and left alone
rather than retried for ever, and one that is already an H.264 MP4 is passed
over without being re-encoded into a second generation of loss.

### `social:media:strip-metadata`

Take the container metadata — where and with what it was recorded, its title,
its chapters — off the video and sound files that were uploaded before uploads
lost it on the way in, or while the server had no ffmpeg.

```
php occ social:media:strip-metadata [--dry-run] [--limit LIMIT]
```

| Option | Value | Description |
|--------|-------|-------------|
| `--dry-run` | none | Print the files that would be rewritten, and those left because they are on Bluesky, and change nothing |
| `--limit` | required | Stop after this many files. `0`, the default, means all of them |

Each local upload is read back and remuxed with ffmpeg (`-c copy -map_metadata -1
-map_chapters -1`): the streams are copied into a fresh container of the same
kind, nothing is re-encoded. The documents are walked fifty at a time, one line
per file, and the run ends with how many were rewritten, already clean, left
because they are published on Bluesky, had no stored file, or could not be
rewritten.

A rewritten file is stored under a new name and the old one deleted, with the
document's size updated and the posts carrying it pointed at the new copy —
a stored file is served as immutable by its name, so changing the bytes under
the same one would leave the old ones in every cache that holds them. A video's
ladder (`social:media:ladder`) is rebuilt from the new copy. A file ffmpeg
cannot rewrite, or whose rewrite is the same bytes, is left exactly as it is,
and the first is logged.

**A file published on Bluesky is left as it is**: a blob in a Bluesky repository
is named by the hash of its bytes (its CID), and so is a video handed to
Bluesky's video service, so rewriting it would break the record that names it.
The output counts these.

Exits 1 without doing anything if ffmpeg is not on the server. A run over a
file that is already clean changes nothing, so it can be repeated.

### `social:media:usage`

Report what the app's media occupies on disk, split into what was uploaded here
and what was cached off other servers.

```
php occ social:media:usage
```

No options of its own. `--output=json` (or `json_pretty`) prints the same
figures as a structure, for a monitoring script.

The two halves are very different things: an upload is the only copy there is,
and a cached remote file is a copy that can be thrown away and fetched again.
Each half is broken down into attachments and the avatars and headers of
accounts. Every row of `social_cache_doc` is walked and the size of each stored
copy — the original and the resized one — is read from appdata, file by file,
rather than taken from anything the row claims:

```
12043 document row(s) in social_cache_doc

Uploaded here                   842 files     2.1 GiB
  attachments                   808 files     2.0 GiB
  avatars and headers            34 files    41.3 MiB
Cached from other servers     19664 files     8.7 GiB
  attachments                 15912 files     8.4 GiB
  avatars and headers          3752 files   311.0 MiB

Total on disk                 20506 files    10.8 GiB
```

Four counts are printed after the total when they are not zero: copies that are
*streamed* (a pointer at a file on the server that holds it, so no bytes here),
copies served from Nextcloud's own avatar store rather than by this app, cached
remote copies that are **not on disk** (`evicted`: purged by
`social:media:purge` or the daily job, or deleted by other means; each is
fetched again when it is next viewed), and copies of **uploads from here** a
row names that are not in appdata (`missing`), which are lost.

No quota accounting: this is what is on disk, not what anybody is allowed. It
also does not walk appdata looking for files no row names — the path of a copy
is derived from its own name, so finding an orphan means listing a four-level
tree with a directory per file, and there is no safe way to delete a file this
app cannot name.

The numbers to read it against are the two limits of the media cache,
`media_cache_days` (default 30) and `media_cache_mb` (default 5120), which
`social:media:purge` below and the daily `Cron\MediaSweep` apply, and
`cache_actor_days` (default 180), which is how long a cached remote account
nobody here refers to survives before the cache cron evicts it with its avatar;
`occ config:app:set social cache_actor_days --value 0` turns that sweep off.

### `social:media:purge`

Delete cached copies of other servers' media — attachments, and the avatars and
headers of remote accounts — to free disk. A deleted copy is fetched again from
its origin when somebody next looks at it.

```
php occ social:media:purge [--older-than DAYS] [--max-size SIZE] [--all] [--dry-run] [--output=plain|json|json_pretty]
```

| Option | Value | Description |
|--------|-------|-------------|
| `--older-than` | required | Delete the copies cached more than this many days ago (1 or more) |
| `--max-size` | required | Delete the oldest copies until the cache fits in this size: bytes, or a number with `K`, `M`, `G` or `T` (binary; `5G`, `5GB` and `5GiB` are the same) |
| `--all` | none | Delete every cached copy; does not combine with the two above |
| `--dry-run` | none | Count what would be deleted, and change nothing |

Without `--older-than`, `--max-size` or `--all` it applies the two limits the
administrator set, `media_cache_days` (default 30) and `media_cache_mb`
(default 5120, i.e. 5 GiB) — the same purge `Cron\MediaSweep` runs once a day. With either
of the first two, only what was given applies. When both settings are `0` and
no option is given, it says so and does nothing.

Only what can be fetched again is touched: rows of `social_cache_doc` nobody
here uploaded (`account` empty), that name the file at its origin and are not
marked as refused, and whose id is not one this instance gives its own
documents. Uploads from here, local avatars and banners, the GIF pack and
custom emoji are never touched, and no file is deleted that a row does not name.

The copies are taken oldest first, by when the copy on disk was written (the
`cached` column). With `--max-size` the cache is first added up from the files
themselves — a row's `size` covers neither the preview nor the rows written
before the column existed — and then trimmed from the oldest end. Both passes
read 500 rows at a time, so memory stays flat however large the cache is.

Files are deleted through Nextcloud's appdata API, so the file cache stays
right, together with the folder named after each file. The row stays, names and
all, with `cached` cleared: the names are in every link this instance has
already served, and the next request for one fetches the file again under the
same name (`DocumentService`). A row whose files were already gone — deleted
by hand, say — is marked the same way and counted on its own line rather than
as freed.

```
Deleted 9412 file(s), 11.6 GiB
  attachments                  8890 files     11.4 GiB
  avatars and headers           522 files    203.0 MiB
Cache before: 16.6 GiB, after: 5.0 GiB
```

`--output=json` (or `json_pretty`) prints the same as a structure: `files`,
`bytes`, `attachments` and `avatars` (each `files` and `bytes`), `gone`,
`cache_bytes` and `remaining_bytes` (null when no size limit applied),
`dry_run` and `complete`. Exits 1 when an option is malformed or the app has no
cloud url yet.

---

## Federation

### `social:fediverse`

Inspect and change the Fediverse access list.

```
php occ social:fediverse [-t|--type TYPE] [--dry-run] [-f|--force] [<action>] [<address>]
```

| Argument | Required | Default | Description |
|----------|----------|---------|-------------|
| `action` | No | `''` | One of `list`, `add`, `remove`, `import`, `test`, `reset`, `silence`, `unsilence`, `silenced`, or empty |
| `address` | No | `''` | Host for single-address actions, or a readable CSV path for `import` |

| Option | Value | Description |
|--------|-------|-------------|
| `-t`, `--type` | required | Set the access type. Only `all_but` (deny-list, the default) and `none_but` (allow-list) are accepted; anything else throws `invalid type` (`FediverseService::setAccessType()`). |
| `--dry-run` | none | For `import`: read and validate the CSV, print the domains it would add, and change nothing. |
| `-f`, `--force` | none | For `import`: skip the confirmation prompt. Required with `--no-interaction`; without it a non-interactive run prints `Refusing to run non-interactively without --force` and returns 1. |

Passing `--type` **sets the type and exits** — the `action` argument is not executed
in the same invocation (`Fediverse::typeAccess()` returns true and the command
returns). Without `--type`, the
command first prints the current access type and then runs the action:

| Action | Effect |
|--------|--------|
| _(empty)_ | Print the access list under `- List:` |
| `list` | Print `- Known address:` followed by the access list |
| `add <address>` | Add the address to the list |
| `remove <address>` | Remove the address from the list |
| `import <csv_file>` | Read domains from the CSV's first column and add them to the existing `all_but` block list, after asking |
| `test <address>` | Print `Authorized` or `Unauthorized` for that address |
| `reset` | Empty the list |
| `silence <address>` | Silence the instance: keep it out of the public, global and hashtag timelines |
| `unsilence <address>` | Lift the silence |
| `silenced` | Print the silenced instances under `- Silenced:` |

`import` accepts a first-column `#domain`/`domain` header or a plain
one-domain-per-line file. It validates the entire file before mutation, skips
duplicates, caps an import at 10,000 unique domains and the file at 8 MB, and
refuses allow-list mode. Each new domain receives the same audit entry and
queued purge as an individual block — which is why it asks before writing, and
why `--dry-run` exists. A row naming a single label (`com`, `localhost`) is
refused: an entry covers every subdomain of itself, so one such row would block
a whole top-level domain. So is a row naming this instance. Neither is a
public-suffix check — `co.uk` still passes — so read a file with `--dry-run`
before applying it. It does not fetch remote sources; review an export before
running it. An unknown action throws
`specify action: add, remove, import, list, reset, silence, unsilence, silenced`.
`silence` and `unsilence` without an address throw `specify an address to
silence` / `... to unsilence`.

**Silencing, the tier between a block and nothing.** A block cuts the instance
off in both directions and `social:domain:purge` deletes what it already sent,
which also cuts off the local users who deliberately follow somebody there — so
the tool was too blunt to reach for and the nuisance stayed. A silence stores
the host in a second list (`silenced_list`) and changes one thing: posts whose
author is on that instance are left out of the **public**, **global**,
**hashtag** and **followed-tag** timelines (`StreamRequest::filterSilencedInstances()`).
Delivery, fetching, webfinger, search by address, following, and the home
timeline of somebody who follows the account are all untouched — a silence is
not enforced in `authorized()`. Nothing is deleted, so `unsilence` brings the
posts back.

The match is on the author's actor id, so it covers the domain **and everything
under it** the way a deny-list entry does: silencing `noisy.test` also silences
`sub.noisy.test`, and not `notnoisy.test`. The two lists are independent — an
instance can be silenced, blocked, both or neither.

**What is actually enforced.** There is a single list (`access_list`) whose meaning
depends on `access_type`: with `all_but` every address that is *not* listed is
allowed; with `none_but` only listed addresses and the local host are allowed.
`FediverseService::authorized()` is enforced on both inbox routes in
`ActivityPubController` and on every outgoing HTTP request in `CurlService`, so the
list does take effect for inbox delivery and for fetching remote data. A refused
inbox delivery is answered **403**, not 500, so the peer stops redelivering it —
see the rejection table in `docs/Architecture.md`.

**How an address is matched.** Case-insensitively, and without the trailing dot of
the absolute form. The two modes then read the list differently, on purpose:

- With `all_but`, a listed domain covers the domain itself **and everything under
  it** (`isListed()`). Blocking `evil.test` while `www.evil.test` walks straight
  back in is not a block.
- With `none_but`, an entry matches **exactly** (`isExactlyListed()`). A subdomain
  of an allowed domain is a different instance, and whoever runs the parent domain
  was never asked before it appeared.

There is no wildcard syntax; `add` stores what you type, and `remove` takes it away
by the same exact comparison.

**Known limitations:**

- `list` always prints an empty `Known address:` section, because
  `FediverseService::getKnownAddresses()` returns an empty array.
- The older two-list implementation (`blockAddress()`, `allowAddress()`,
  `isBlocked()`, `isAllowed()`, and the separate blacklist/whitelist config keys) is
  commented out at the end of `lib/Service/FediverseService.php`. Only the single
  `access_list` above exists; there is no separate block list.
- Webfinger lookups are not filtered per address; `WebfingerHandler` only calls
  `jailed()`, which refuses service when the instance is in `none_but` mode with an
  empty list.

### `social:emoji`

The custom emoji this instance publishes, and whether another server's are
shown here.

```
php occ social:emoji [-c|--category CATEGORY] [--hidden] [<action>] [<shortcode>] [<file>]
```

| Argument | Required | Default | Description |
|----------|----------|---------|-------------|
| `action` | No | `list` | One of `list`, `add`, `remove`, `disable`, `enable` |
| `shortcode` | No | `''` | Required by `add` and `remove`. The name between the colons: 2–64 characters of `a-z`, `0-9` and `_`. Read lowercase and trimmed, so `BlobCat` and `blobcat` are the same emoji. For `disable` and `enable`, another server's emoji as `shortcode@domain` |
| `file` | No | `''` | Required by `add`. A readable path to the picture |

| Option | Value | Description |
|--------|-------|-------------|
| `-c`, `--category` | required | Group it under this in a client's picker |
| `--hidden` | none | Store it usable by name but not offered in a picker (Mastodon's `visible_in_picker: false`) |

| Action | Effect |
|--------|--------|
| `list` _(the default)_ | Print every emoji with its category, whether a picker offers it, and the URL it is served from |
| `add <shortcode> <file>` | Publish the picture under that shortcode |
| `remove <shortcode>` | Stop publishing it |
| `disable <shortcode@domain>` | Stop showing another server's emoji here: posts and names that use it read `:shortcode:` as text. A later post with it does not bring it back |
| `enable <shortcode@domain>` | Show it again |

An unknown action throws `specify action: list, add, remove, disable, enable`;
removing one that is not there throws `no emoji is published as :<shortcode>:`,
and disabling or enabling one no post or account here has used throws
`no emoji :<shortcode>: of <domain> is known here`.

**What is accepted.** A PNG, GIF, WebP or JPEG of at most **256 KiB** — the
bytes decide, not the extension, because this is served to every reader of
every post that uses it. Anything else is refused with a reason.

**What `add` does to a shortcode already in use.** Replaces the picture. A
shortcode names one emoji, and an admin re-uploading under a name in use means
to replace it rather than to be told it exists.

**What a post carries.** The shortcode stays in the content as text, and an
`Emoji` tag beside it says where the picture is — which is how every fediverse
server does it, and why an instance that has never heard of `:blobcat:` still
renders the post. A shortcode this instance has no picture for is left as the
text it already was. Editing a post rebuilds its tags, so a shortcode added by
an edit renders and one removed by an edit takes its tag with it.

**What `remove` does to posts that used it.** Nothing. What they carry is the
tag they were federated with; this instance no longer offering the picture does
not rewrite what was already said. Locally, the picture stops being served, so
the shortcode shows as text again.

### `social:gif`

The shared pictures the composer offers in its GIF picker, on top of the 881
animated emoji every instance has (`gif_pack`, on by default — see
[Architecture](Architecture.md)). These are the ones that are *this* instance's:
the in-joke, the team's own, the thing nowhere else has. They are offered first,
above the emoji.

```
php occ social:gif [-t|--title TITLE] [<action>] [<slug>] [<file>]
```

| Argument | Required | Default | Description |
|----------|----------|---------|-------------|
| `action` | No | `list` | One of `list`, `add`, `remove` |
| `slug` | No | `''` | Required by `add` and `remove`. What the picture is served and searched under: 2–64 characters of `a-z`, `0-9`, `-` and `_`. Read lowercase and trimmed |
| `file` | No | `''` | Required by `add`. A readable path to the picture |

| Option | Value | Description |
|--------|-------|-------------|
| `-t`, `--title` | required | What the picker searches on — "the one with the cat" is how anybody actually looks for one of these |

| Action | Effect |
|--------|--------|
| `list` _(the default)_ | Print every picture in the library with its title and the URL it is served from |
| `add <slug> <file>` | Put the picture in the library under that slug |
| `remove <slug>` | Take it out |

An unknown action throws `specify action: list, add, remove`; removing one that
is not there throws `there is no library picture called <slug>`.

**What is accepted.** A GIF, an animated WebP or an MP4 of at most **8 MiB** —
the bytes decide, not the extension. Animated formats only: a library of stills
is what the Files picker beside it is already for. The metadata is stripped the
way every other upload's is, because these end up attached to posts that leave
this instance.

**The same from the admin page.** The **GIF library** card of the Aloha
Social settings lists, adds (by upload) and removes the same pictures through
the same `GifService`, so a file this command refuses is refused there too.

**Why there is no Giphy or Tenor.** Both would mean every composer on the
instance talking to a third party: the search terms people type go there, and
every thumbnail is a request from a reader's browser to a host the instance does
not control. That is not a decision this app should make on an administrator's
behalf, and a setting to turn it on would still be a setting that quietly sends
what people are looking for to somebody else's server.

**What `add` does to a slug already in use.** Replaces the picture, for the
reason `social:emoji add` does.

**What `remove` does to posts that used it.** Nothing. An attachment is a copy
taken when the post was written, so a post keeps the picture it was published
with.

### `social:domain:purge`

Delete everything an instance already sent this one. Blocking the domain
(`social:fediverse add`) is what stops it coming back; this removes what arrived
before the block.

```
php occ social:domain:purge [-b|--batches BATCHES] [--check] [-f|--force] <domain>
```

| Argument | Required | Description |
|----------|----------|-------------|
| `domain` | Yes | The instance to purge, e.g. `spam.example`. Accepts what a user would type — `https://spam.example/@someone`, `@someone@spam.example`, `Spam.Example:8443` — and reduces it to the host |

| Option | Value | Description |
|--------|-------|-------------|
| `-b`, `--batches` | required | Stop after this many batches of 50 accounts instead of running to the end. Without it the command runs until nothing of the domain is left |
| `--check` | none | Only report whether anything of the domain is still stored; deletes nothing |
| `-f`, `--force` | none | Purge without asking. Required with `--no-interaction`, which otherwise refuses with exit code 1 |

**What goes.** For every account of that instance still known here: its cached
actor, its posts (with their recipient, tag, action, card, revision and cached
attachment rows), the notifications they caused, the follows in **both**
directions, the per-user blocks, mutes and notes about it, and the deliveries
still queued towards it. Then the instance's custom emoji and their cached
pictures. Leaving the follows behind kept the instance in the
delivery fan-out of every local post.

**This cannot be undone.** Unblocking the domain lets it reach the instance
again; it does not restore anything deleted here. The command says so and asks
before it deletes anything.

**Safe to interrupt and safe to repeat.** Each pass asks what of the domain is
still stored rather than counting off a position, so a run that is killed half
way is resumed by running it again, and a run against an already-purged domain
does nothing. Accounts are found from three places — the actor cache, the
authors of stored posts, and the follow rows — because a post can outlive the
actor it was cached from and a follow can name an account this instance never
cached.

**The exact host, not subdomains.** A deny-list entry covers everything under
the domain (`isListed()`), but the purge does not: refusing traffic from one
instance too many is undone by editing the list, and deleting one is not. Purge
each subdomain you mean to include.

**This normally runs on its own.** Adding a domain to the deny list queues
`OCA\Social\Cron\DomainPurge`, which does 10 batches per cron run and re-queues
itself until the instance is gone. Use this command for a domain blocked before
the purge existed, for a job that failed part way, or to finish without waiting
for cron.

---

## Access

### `social:ip-blocks:list`

List the IP blocks: the addresses and ranges every route of Aloha Social
refuses with a 403 (`AccessBlockMiddleware`).

```
php occ social:ip-blocks:list [--output=json]
```

Each row has the `id`, the `range` (a bare address is stored as the range
holding only itself), the `severity` (always `no_access`), the `comment` and
when the block `expires` (`never`, or a UTC time). A block past its expiry is
still listed but no longer refuses anything.

### `social:ip-blocks:remove`

Lift one IP block. Blocks are made through the admin API, which this app
serves behind the blocks themselves; this is the way back in when a block
shuts out the address the administrator, or every request, arrives from.

```
php occ social:ip-blocks:remove <block>
```

| Argument | Required | Description |
|----------|----------|-------------|
| `block` | Yes | The `id` from `social:ip-blocks:list`, or the range as it lists it (`203.0.113.0/24`; a bare address means its single-address range). The shell completes it from the ranges blocked now |

An unknown id or range prints an error and exits with 2.

The web servers keep the IP blocks in Nextcloud's distributed cache. With a
cache the console shares with them (Redis, Memcached) the lift applies to
their next request; with APCu, which the console does not share, it applies
within a minute (`AccessBlockService::IP_CACHE_TTL`).

---

## External Users

### `social:external`

Self-registered external users: list them, add one without the registration
form, or promote one to an ordinary local user.

```
php occ social:external list
OC_PASS=... php occ social:external add <handle> --email EMAIL --password-from-env
php occ social:external promote <handle>
```

| Argument | Required | Description |
|----------|----------|-------------|
| `action` | Yes | `list`, `add` or `promote` |
| `handle` | No | The user id, which is also the Aloha Social handle; needed by `add` and `promote` |

| Option | Value | Description |
|--------|-------|-------------|
| `--email` | required | The email address of a new external user, for `add` |
| `--password-from-env` | none | Read the password of a new external user from the `OC_PASS` environment variable, for `add` |

`add` checks the handle, the email address and the room left under the
maximum the same way the registration page does, and needs external users to
be switched on. It skips email confirmation and approval. `promote` moves the
user to Nextcloud's database backend with the same user id and password hash;
from then on the normal app and group rules apply to them. A refusal prints
the reason and exits with 1.

---

## Installation & Maintenance

### `social:doctor`

Check everything the app needs, the worst first.

```
php occ social:doctor [--fix] [--report] [--offline] [--output FORMAT]
```

| Option | Value | Description |
|--------|-------|-------------|
| `--fix` | none | Repair what is safe to repair first: missing background jobs, lost upgrade jobs, interrupted deliveries, stopped services Nextcloud runs. Deletes nothing and changes no setting |
| `--report` | none | Print a report for a bug report instead: versions, checks, jobs and queues, without names, addresses or folders |
| `--offline` | none | Leave out the checks that go out on the network |
| `--output` | plain, json, json_pretty | The format; as JSON, `repaired` and `failed`, a line per repair, and `checks` with `id`, `name`, `severity`, `description` and `link` |

Exits `1` when a check reports an error or a repair failed, with `--report` too. The checks on PHP's upload limits and
the memory cache are left to the web page, because the command line has PHP
settings of its own.

### `social:check:install`

Run the setup checks without changing anything. `--repair` fixes what can be
fixed, and `--index` rebuilds the timeline index.

```
php occ social:check:install [--repair] [--config] [--offline] [--index] [-f|--force]
```

| Option | Value | Description |
|--------|-------|-------------|
| `--repair` | none | Remove the follows and the notes whose account is no longer cached, and give every local account the self-follow its Home timeline needs. Without it they are only counted |
| `--config` | none | Print the app configuration as pretty JSON after the checks |
| `--offline` | none | Leave out the checks that go out on the network: WebFinger, the client API, whether strict servers can reach this one, and Bluesky |
| `--index` | none | Rebuild the timeline index from the posts instead of running the checks (asks first) |
| `-f`, `--force` | none | Skip the confirmation of `--index` (required with `--no-interaction`) |

Without `--index`, the command:

- counts the follows and the notes whose account is no longer cached, walking both tables 200 rows at a time. Without `--repair` it only prints the count, `N follows and M notes point to an account that is no longer cached`, and says that `occ social:check:install --repair` removes them. Nothing is written. With `--repair` it deletes them (`CheckService::checkInstallationStatus()`), prints how many, and makes every local account follow itself,
- runs the checks that Administration → Overview shows (`lib/SetupChecks/`) and prints each with its severity. The checks of the upload size and the memory cache are left to that page, because the command line has PHP settings of its own. A check that fails links to [Admin.md](Admin.md), where [each is described](Admin.md#the-setup-checks),
- prints a verdict line, `all N checks passed` or `M of N checks reported an error`, and **exits 1** when any check reported an error, so the command can stand in a deployment script,
- with `--config`, prints the current app configuration as pretty JSON. Without it the configuration is not printed.

`--offline` is for a machine with no route out; the checks that are left read
only the database, the configuration and the server itself.

A large count straight after restoring a backup usually means that the
`social_cache_actor` table was restored from another moment than the rest.
Restore the database whole instead of running `--repair`, which would delete
the follows and posts of every account it cannot find in the cache.

With `--index` the checks are skipped entirely. The command warns that the operation
takes a while, asks `Do you confirm this operation? (y/N)`, and on confirmation
empties `stream_dest` and `stream_tags` and rebuilds both from `social_stream`, a
few hundred rows at a time, with a progress bar. Answering anything but `y` exits
without changes; under `--no-interaction` it refuses unless `--force` is given
(exit code `1`), because the index tables are truncated before the rebuild starts
and a run that stops there leaves every timeline empty.

Rows it cannot parse are reported at the end (the first ten in full, then a count)
and make the command exit `1`; the rest of the index is still rebuilt.

---

### `social:search:rebuild`

Go through all stored posts again for the word index of the search.

```
php occ social:search:rebuild
```

It takes no options. It forgets how far `Cron\SearchIndex` has got and how many
posts the index repairs skipped, and adds the job again. The background jobs do
the work; until they are done, the search covers the newer posts only. See
[Posts the index repairs skipped](Admin.md#posts-the-index-repairs-skipped).

---

### `social:reset`

Delete all Aloha Social data, or remove everything the app stored and disable it.

```
php occ social:reset [--uninstall] [--uri ADDRESS] [--allow-unsafe-uri] [-f|--force]
```

| Option | Value | Description |
|--------|-------|-------------|
| `--uninstall` | none | Full removal and disabling of the app instead of a data flush |
| `--uri` | address | The cloud base address to rebuild every id from, instead of being asked for it. This is the option `social:check:install` names when the configured address no longer matches the server. After the flush `social_url`, the base ids are minted from, is derived from the cloud address again, with or without this option |
| `--allow-unsafe-uri` | none | Accept an address the setup screen refuses: `http://`, `localhost` or another loopback name, a bare IP address, or one with `/index.php` in it. Only for a test instance; an address that is not an absolute `http(s)` URL is refused either way |
| `-f`, `--force` | none | Skip both confirmations (required with `--no-interaction`) |

The command asks **two** confirmations before doing anything:

1. `Do you confirm this operation? (y/N)`
2. `Operation is destructive. Are you sure about this? (y/N)`

Answering anything but `y` to either question aborts with exit code `0` and changes
nothing. Under `--no-interaction` the command refuses with exit code `1` unless
`--force` is given: a confirmation prompt answers itself with its default when
nobody is there, so without this the command would exit `0` having done nothing.

It refuses with exit code `1`, before deleting anything, when `--uri` names
an address the setup screen would refuse and `--allow-unsafe-uri` is not
given. An address typed at the prompt is checked the same way, after the flush:
a refused one leaves the old address in place and exits `1`.

It refuses with exit code `1`, before asking anything, while self-registered
external users exist: their logins are rows of this app, and flushing them
would leave Nextcloud users nobody can log in as. Delete them, or promote them
with `social:external promote`, first.

Before asking, it says how many Bluesky identities hosted here it will
tombstone, with or without `--uninstall`.

Without `--uninstall`:

- tombstones the Bluesky identities hosted here at the PLC directory, as
  `--uninstall` does (below): flushing deletes their keys, so this server
  could never sign for those DIDs again,
- empties every Aloha Social table (`CoreRequestBuilder::emptyAll()`),
- re-runs `checkInstallationStatus(true)`,
- sets the cloud base address to `--uri`, or, with somebody at the keyboard and no
  `--uri`, offers to change it, pre-filled with the current one; entering the same
  value leaves it unchanged. Non-interactively and without `--uri` the address is
  left as it was.

With `--uninstall`:

- tombstones at the PLC directory every Bluesky identity this server still
  controls (active or switched off; not one that moved to another server or
  whose genesis the directory never took), as deleting the account does. The
  directory is asked once and nothing retries afterwards: the DIDs it did not
  confirm are printed, and stay registered, pointing at this server, unless
  their owner holds a recovery key,
- removes every background job of the app, whatever its argument (every job
  class under `OCA\Social\`, including the ones queued at runtime),
- drops every table of the app (`CoreRequestBuilder::$tables`, which
  `tests/Migration/ResetTablesTest.php` keeps equal to the tables the
  migrations create) and removes the app's rows from the migrations table,
- deletes the app's files in app data (`appdata_<instanceid>/social`:
  media posted here and cached from other servers, custom emoji, GIFs,
  import archives),
- deletes the app's Nextcloud notifications, every user preference of app
  `social` and the app configuration,
- disables the app.

The app's files stay in `apps/`: `occ app:remove social` removes them, and
`occ app:enable social` installs the app again from scratch. The command
prints both.

What stays:

- copies of posts, follows and profiles on other servers. Nothing is sent to
  the fediverse: the accounts stop resolving, but no `Delete` goes out. To
  announce that the accounts are gone, delete them first with
  `social:account:delete` and let cron deliver the deletions,
- entries the app wrote to the Activity stream, which the Activity app expires
  on its own schedule,
- files in users' own Files that they attached to posts or shared,
- entries in Nextcloud's memory cache, which expire.

---

## Debugging and development

These commands are for trying things by hand and for development
instances: they post, favorite and boost as a user, print a timeline or the
audience of one post, or seed test content. They live under `social:debug:`
so that `occ list social` keeps them apart from the commands an
administrator runs.

### Former names

The debugging commands had shorter names before they moved under
`social:debug:`. The old names still work, with the same arguments and
options, so existing scripts keep running; they are hidden from
`occ list`.

| Former name | Name now |
|-------------|----------|
| `social:note:create` | `social:debug:note:create` |
| `social:note:like` | `social:debug:note:like` |
| `social:note:boost` | `social:debug:note:boost` |
| `social:timeline` | `social:debug:timeline` |
| `social:details` | `social:debug:details` |
| `social:benchmark` | `social:debug:benchmark` |

---

### `social:debug:note:create`

Create a note (post) as a given user and federate it.

```
php occ social:debug:note:create [-r|--replyTo REPLYTO] [-t|--to TO] [-y|--type TYPE] [-g|--hashtag HASHTAG] <user_id> <content>
```

| Argument | Required | Description |
|----------|----------|-------------|
| `user_id` | Yes | Nextcloud user ID of the author |
| `content` | Yes | Content of the post |

| Option | Value | Description |
|--------|-------|-------------|
| `-r`, `--replyTo` | optional | Id of the post this one replies to |
| `-t`, `--to` | optional | A single mentioned account |
| `-y`, `--type` | optional | Visibility: `public` (the default when the option is left out), `unlisted`, `followers` (Mastodon's `private` is accepted as a synonym) or `direct`. Anything else is refused with `unknown type` and exit code `1`, before anything is posted. |
| `-g`, `--hashtag` | optional | A single hashtag, without the leading `#` |

`--to` and `--hashtag` each accept only one value. In addition,
`PostService::fixRecipientAndHashtags()` scans the
content for `@mentions` and `#hashtags` and adds those too.

Prints the resulting activity as pretty JSON followed by `token: <request token>`.
The inherited `--output` option does not change it.

---

### `social:debug:note:boost`

Boost (`Announce`) a note, or undo a boost.

```
php occ social:debug:note:boost [--unboost] <user_id> <note_id>
```

| Argument | Required | Description |
|----------|----------|-------------|
| `user_id` | Yes | Nextcloud user ID boosting the note |
| `note_id` | Yes | Id of the note |

| Option | Value | Description |
|--------|-------|-------------|
| `--unboost` | none | Undo the boost instead of creating one |

Prints the activity as pretty JSON plus `token: <request token>`.

---

### `social:debug:note:like`

Favorite a post, or remove it from favorites.

```
php occ social:debug:note:like [--unlike] <user_id> <note_id>
```

| Argument | Required | Description |
|----------|----------|-------------|
| `user_id` | Yes | Nextcloud user ID favoriting the post |
| `note_id` | Yes | Id of the note |

| Option | Value | Description |
|--------|-------|-------------|
| `--unlike` | none | Remove the post from favorites instead |

Prints the activity as pretty JSON plus `token: <request token>`.

---

### `social:debug:timeline`

Print a timeline as seen by a given local viewer.

```
php occ social:debug:timeline [--local] [--min_id MIN] [--max_id MAX] [--since SINCE] [--limit N] [--account ACCOUNT] [--crop N] <userId> <timeline>
```

| Argument | Required | Description |
|----------|----------|-------------|
| `userId` | Yes | Nextcloud user whose view is used. Fails with `Unknown user` if unknown. |
| `timeline` | Yes | See the table of supported values below |

| Option | Value | Default | Description |
|--------|-------|---------|-------------|
| `--local` | none | off | Restrict to local content |
| `--min_id` | required | `0` | Pagination bound: a status id (`nid`); rows newer than it |
| `--max_id` | required | `0` | Pagination bound: a status id (`nid`); rows older than it |
| `--since` | required | `0` | Pagination bound: a status id (`nid`); rows newer than it |
| `--limit` | required | `5` | Number of items |
| `--account` | required | `''` | A **local** account, resolved with `CacheActorService::getFromLocalAccount()`; used as the account filter |
| `--crop` | required | `0` | Truncate the printed content to N characters (`0` = no cropping) |

The three bounds are taken as the decimal strings they are typed as, so a status id wider than a PHP integer is not rounded; one that is not a decimal integer fails with `--<option> must be a status id`.

Supported `timeline` values (the `switch` in `StreamRequest::getTimeline()`):

| Value | Meaning |
|-------|---------|
| `home` | Own posts plus posts of followed accounts |
| `public` | Public timeline |
| `direct` | Direct messages |
| `account` | Posts of one account (combine with `--account`) |
| `favourites` | Favorites |
| `bookmarks` | Posts the viewer bookmarked |
| `notifications` | Notifications (rendered in the notification format) |
| `#<tag>` | A leading `#` selects the hashtag timeline for `<tag>` |

Matching is case-insensitive. `ProbeOptions` also defines `followers` and
`following`, but `getTimeline()` has no case for them and silently returns an
empty list. Any other value behaves the same way.

Output is a table (`Nid`, `Id`, `Source`, `Type`, `Author`, `Content`).
`--output json` switches this command to a JSON dump of the streams.

---

### `social:debug:details`

Print who can see one stream item and which timelines it lands on.

```
php occ social:debug:details [--json] <streamId>
```

| Argument | Required | Description |
|----------|----------|-------------|
| `streamId` | Yes | Id of the stream item. Fails with `Unknown item` if it does not exist. |

| Option | Value | Description |
|--------|-------|-------------|
| `--json` | none | Dump the details object as pretty JSON |

Without `--json` it prints the item id, author and type, then `Affected Timelines`
with the `Home` viewers, the `Direct` viewers, and the `Public` / `Federated` flags.
This command uses its own `--json` flag; the inherited `--output` option is ignored.

---

### `social:debug:benchmark`

Seeds a plausible amount of content and times the queries behind the timelines, because a query's cost cannot be judged on the couple of dozen rows a development instance holds. **For development instances only** — it writes thousands of rows.

```
php occ social:debug:benchmark [--workload=public|mixed] [--epoch=UNIX] [--actors=200] [--notes=5000] [--follows=150] [--followers=0] [--viewer=USER]
                         [--seed-only] [--time-only] [--runs=3] [--output=json|json_pretty]
                         [--fail-over=MS] [--threshold=PROBE[@LIMIT]=MS ...]
                         [--baseline=FILE] [--baseline-factor=3] [--clean] [-f|--force]
```

| Option | Value | Description |
|--------|-------|-------------|
| `--workload` | public or mixed (public) | Legacy uniform public posts, or versioned mixed-v1 feed and direct threads |
| `--epoch` | Unix timestamp (now) | Mixed fixture newest time; recorded for reproducibility |
| `--actors` | int (200) | Remote actors to seed |
| `--notes` | int (5000) | Notes to seed (maximum 1,000,000), spanning five-second intervals |
| `--follows` | int (150) | How many of those actors the viewer follows, which is what the home timeline joins through |
| `--followers` | int (0) | How many of those actors follow the viewer **back**, which is what delivery reads: one queue row per distinct inbox when the viewer posts. An instance seeded without it measures reads and says nothing about writes |
| `--viewer` | username | The local account the timelines are read as; the first local actor by default. It needs a Social account (`social:account:create`) |
| `--seed-only` | none | Write the rows without timing anything |
| `--time-only` | none | Time what is already seeded; for mixed fixtures recheck the existing counts and direct-message ordering/privacy first |
| `--runs` | int (3) | Timed runs after one warm-up; p50 and nearest-rank p95 (1–1,000 samples) |
| `--fail-over` | ms | A ceiling for every probe that has no `--threshold` of its own |
| `--threshold` | `PROBE=MS` or `PROBE@LIMIT=MS` | A ceiling for one probe, at every page size or at one (`home=150`, `home@20=120`). Repeatable |
| `--baseline` | file | A JSON file of earlier timings, keyed by database (`pgsql`, `mysql`, `sqlite`) and then by `probe@limit`; mixed runs require the top-level `workload` to equal `mixed-v1`; compare the same stage and conditions |
| `--baseline-factor` | number (3) | How many times its baseline entry a probe may take |
| `--clean` | none | Delete everything the command wrote and nothing else |
| `-f`, `--force` | none | Seed without asking (required with `--no-interaction`) |

**Legacy public workload.** Every note is public, by one of the seeded actors in turn,
and says one of thirteen topic words. One note in ten carries a picture and one
in twenty-five a video — the share of media a real timeline has, so that the
Photos and Videos probes measure a page narrowed out of mostly text rather than
an empty answer or the home timeline again. One note in twenty mentions the
viewer and comes with the notification the inbox would have written; one in four
carries one of twenty hashtags. The notes' recipient rows (public collection,
author, the author's followers, and the viewer when mentioned) carry the note's
nid, as the home timeline's page query reads it, and the hashtag rows and the
words of the search index are written with them. The mixed workload additionally uses fixed times and IDs, skewed authors, followers-only and unlisted posts, and private direct threads; see [Performance.md](Performance.md) for the versioned distribution and stage parameters. The tables are then analysed
(`ANALYZE`), so that the plans timed are the ones a live instance gets rather
than ones made from the statistics of the tables before the seed.

Seeding writes **multi-row `INSERT`s directly**, not through the model layer: a
`Note` built and saved one at a time is three statements and a transaction per
row, about 400 rows a second, which makes ten million posts a seven-hour wait —
so nobody ever seeded enough to find out what the queries cost. The rows are
still *shaped* like real ones (the prim hashes, the recipient rows, the follower
collections), because a query plan is only worth measuring against rows the
planner sees the way it sees real data. The cost is that a column added to
`social_stream` later is one this command forgets to write; that is the right
trade for a development-only command and would be the wrong one anywhere else.

**What is timed.** Ten probes, each at a page of 20 and of 50 (the largest
page a client may ask for): `home`, `public`, `direct`, `notifications`,
`photos` and `videos` (the home timeline narrowed as the web client's Photos
and Videos pages narrow it), `hashtag` (the probed tag, `benchtag0`), `account`
(the first seeded actor's profile), `search` (the word `harbour`) and
`direct-thread` (messages between the viewer and actor0). Each is read once
to warm caches and then `--runs` times; median and p95 are reported. Empty
probes fail in the mixed workload.

**Limits.** A probe's ceiling is its `--threshold`, else `--fail-over`; its
baseline allowance is `--baseline-factor` times its `--baseline` entry. It is
held to the larger of the two, so a two-millisecond baseline does not fail on a
shared runner's noise and a probe that was always slower than its ceiling only
fails when it gets that much slower again. A probe with neither has no limit.
Any probe over its limit makes the command exit 1 and name it. Every option is
checked before anything is seeded.

`--output=json` (or `json_pretty`) prints one JSON document on stdout — each
probe's median, rows, limit and verdict, the database, what was seeded, and the
two switches that decide which query answers (`search_index_ready`,
`dest_nid_filled`) — and sends the progress lines to stderr, so the output can
be redirected into a file. `.github/workflows/perf-nightly.yml` runs it that way
every night on MySQL and PostgreSQL with 100,000 mixed notes, and keeps each
night's report as an artifact. Legacy baseline files are not comparable to the
mixed fixture.

Every invocation requires a separately provisioned database named
`social_benchmark_*` and environment variable `SOCIAL_BENCHMARK_ISOLATED=1`.
Never point it at production. Seeding also requires confirmation, or `--force`
for unattended runs. `--clean` deletes fixture rows; `--time-only` reads without
seeding. Mixed seeding refuses even a partial existing fixture and verifies
actual actor, note, follow and visibility totals, and direct-message ordering
and privacy. Mixed time-only runs perform the same direct verification and
report observed totals, not a new seed manifest.

Every row it writes carries `benchmark.invalid` in its id, which is what `--clean` matches on.

---

## Exit Codes

| Code | Meaning |
|------|---------|
| 0 | Success, and also a confirmation prompt answered with "no" |
| 2 | `social:ip-blocks:remove` with an id or range no block has |
| 1 | A refusal to act non-interactively without `--force` (`social:reset`, `social:check:install --index`, `social:benchmark`, `social:queue:retry`), a `social:benchmark` probe over its limit or an invalid limit option, a failed flush or uninstall in `social:reset`, `social:reset` while external users exist or with a refused address, streams `social:check:install --index` could not parse, a setup check that `social:check:install` reports as an error, `social:account:following` handled failure, or an uncaught exception in any command |

---

## Background Jobs

The `TimedJob`s below are among those registered in `<background-jobs>` in
`appinfo/info.xml` (that list is the complete one), run by Nextcloud's cron;
the last four are queued on demand instead:

| Job | Class | Description |
|-----|-------|-------------|
| Media sweep | `OCA\Social\Cron\MediaSweep` | Daily. Removes the cached documents whose post, cached actor or story is gone, fills in the media type of rows stored without one, and applies the two media cache limits (`media_cache_days`, default 30; `media_cache_mb`, default 5120) like `social:media:purge` does, for up to 15 minutes a run. |
| Cache maintenance | `OCA\Social\Cron\Cache` | Every 12 minutes, with a 300-second budget. Same steps as `social:cache:refresh` (deleted actors, local actor cache, remote actors and their details, documents, hashtags), and additionally closes polls, prunes remote statuses past retention, evicts cached remote accounts nobody here refers to, syncs the timelines of the cached remote actors somebody here follows, verifies profile links, reconciles group lists, finds out which servers the Discover page may ask and deletes the expired rows of the durable cache. A run that spends its budget logs which steps it skipped, and the next run starts with the first of them, so the steps at the end of the list are not the ones that never run. No key rotation is performed. |
| Queue processing | `OCA\Social\Cron\Queue` | Every 12 minutes. Processes the outbound request queue **and** the stream queue, like `social:queue:process`. |
| Expired 24-hour shorts | `OCA\Social\Cron\ExpiredStories` | Hourly. Deletes the 24-hour shorts whose day is up, at most 500 per run. The second of the two guards on a short's expiry: every read already filters on `expires_at`, so an instance whose cron has stopped shows nothing it should not — but without this the rows and their pictures would pile up for ever, and "it disappears after a day" would be true of what people can see and false of what is stored. |
| Scheduled posts | `OCA\Social\Cron\ScheduledPosts` | Every 5 minutes. Publishes the posts whose `scheduled_at` has passed, at most 50 per run. Shorter than the other two on purpose: a scheduled post may be published up to one cron period late, and a longer period would promise a precision the five-minute minimum on `scheduled_at` implies but the app could not keep. |
| Block lists | `OCA\Social\Cron\BlocklistSync` | Daily. Re-reads the block lists an administrator follows and applies what they say; does nothing while no source is on. |
| External registrations | `OCA\Social\Cron\ExternalSignups` | Hourly. Forgets registrations of external users whose email was not confirmed within a day, and invitations that expired or were used up. A registration waiting for an administrator is kept until somebody decides on it. |
| Interrupted imports | `OCA\Social\Cron\ResumeImports` | Every five minutes. An import whose process was killed goes on from where it was; one that dies five times without getting any further is failed |
| Accounts of deleted users | `OCA\Social\Cron\OrphanedAccounts` | Daily, time-insensitive. Looks at up to 5000 accounts a run, from where the last run stopped, for accounts whose Nextcloud user was deleted while the app was disabled (`orphaned` in `social:account:orphans`), and deletes the ones it found at least a day earlier that are still orphaned, at most 100 a run. `unconfirmed` accounts are kept and logged as a warning. |
| Bluesky sync | `OCA\Social\Cron\AtprotoSync` | Every 2 minutes, only while Bluesky is on. Reads the feeds of the Bluesky authors somebody here follows — the newest page of each due watch from the public AppView, what is new stored, the next read soon after a page with posts and doubling up to six hours after empty ones — then the AppView's notifications of each due local account, asked for as that account; both passes stop at the instance's request ceiling (`atproto_sync_ceiling`). |
| Bluesky maintenance | `OCA\Social\Cron\AtprotoMaintenance` | Every 5 minutes, only while Bluesky is on. Requests the initial relay crawl and recrawls after a firehose outage exceeds the 72-hour replay window. It also retries every six hours when relay/AppView checks still cannot find an active repository after an hour; failed initial requests retry after 15 minutes. Asks the first relay about up to 10 accounts a run and announces the ones it has not heard of again, each at most once an hour. Reconciles the last day's public posts with their Bluesky records — a post the listener missed is published, an edit within the grace period replaced, a deleted post's record removed; each run looks at the newest 100 and the next 100 of the rest of the day, so a busy day is covered over a few runs — resends directory operations the PLC refused, prunes the firehose past its replay window, drops retired instance keys, checks a page of 25 Bluesky posts read here in the last week against the AppView, deleting the ones it no longer has, checks custom handles once a day (dropping one that failed a week in a row), and picks up account moves whose job stopped (queued again once after an hour without progress, then failed with `move-interrupted`). |
| Bluesky services | `OCA\Social\Cron\AtprotoServices` | Every minute, only after "Start the service" was pressed on the Bluesky card. Starts `social:atproto:serve`, and `social:atproto:listen` when a Jetstream is set, again when they are not running. |
| Bluesky video | `OCA\Social\Cron\AtprotoVideo` | Every minute, only while Bluesky is on and `atproto_video_service` is set. Sends up to three queued videos of posts published here to Bluesky's video service, asks after the jobs it is making, and publishes each post whose video has ended: with the video when the service stored it here, otherwise as text and a link to the post here. |
| Domain purge | `OCA\Social\Cron\DomainPurge` | Queued with a domain when one is added to the deny list — not registered in `appinfo/info.xml`, because a job listed there is added once at install time with no argument. Does 10 batches of 50 accounts per run and re-queues itself while anything of the domain is left. |
| Hidden servers | `OCA\Social\Cron\HiddenServerFollows` | Queued with an account and a domain when somebody hides a server they have follows with — not in `appinfo/info.xml`, for the same reason as the domain purge. Ends those follows in both directions and tells the other server, 100 accounts per run, and re-queues itself while there may be more. |
| External promotion | `OCA\Social\Cron\ExternalPromoted` | Queued with a user id when an external user is promoted to a local one — not in `appinfo/info.xml`, for the same reason as the domain purge. Writes the user's system address book card, which external users do not have, in a request that sees them on their new backend. |
| Bluesky publish | `OCA\Social\Cron\AtprotoPublish` | Queued by the post listener with a post id and an action (publish, edit, delete) or by the account service for a profile — not in `appinfo/info.xml`, for the same reason. Does the work off the request that made the post. A failure that may pass is tried again later, up to eight attempts over about 80 minutes, and the last is logged as given up; the maintenance job catches the posts a job that failed or was never queued left behind. |
| Bluesky move | `OCA\Social\Cron\AtprotoMove` | Queued when a person starts moving their Bluesky account away — not in `appinfo/info.xml`, for the same reason. Copies the repository, the blobs and the preferences to the other PDS, points the DID there, activates the account there and switches it off here; stops at a step that fails, which the person can start again. |
| Actor cleanup | `OCA\Social\Cron\ActorCleanup` | Queued with an actor id when a deleted account is addressed by more posts than one inbox request should rewrite — not in `appinfo/info.xml`, for the same reason as the domain purge. Rewrites 2000 posts per run and re-queues itself while any remain. Without it, the rewrite ran inline in the request a peer was waiting on for its `Delete`, so the peer timed out, re-sent, and the work started over. |
