<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Performance and scalability

**Reviewed against:** Aloha Social **1.0.1** on **2026-10-27**; source
branch `main` at `33935993`. The latest successful repeatable benchmark
available that day is the [Nightly performance run 40426921866](https://github.com/AlohaSocial/social/actions/runs/40426921866).
It ran the benchmark from `main` commit `2ab03f1` (app **0.26.278**), so it is
behind this checkout. No benchmark of 1.0.1 itself was available
at review time.

## Latest CI query snapshot

The workflow seeded 100,000 public posts from 2,000 actors, with 300 followed
accounts, enabled the search index and recipient `nid` backfill, then took the
median of five runs. It used PHP 8.3.36, PostgreSQL 14 and MySQL 8.4 on GitHub
Actions. Values are milliseconds for a page of 20 records:

| Query | MySQL 8.4 | PostgreSQL 14 |
|---|---:|---:|
| Home timeline | 27.96 | 57.80 |
| Public timeline | 8.74 | 12.07 |
| Notifications | 14.88 | 88.98 |
| Photos | 11.33 | 45.54 |
| Videos | 16.24 | 52.28 |
| Hashtag | 21.59 | 58.91 |
| Account posts | 10.08 | 42.32 |
| Search | 35.37 | 80.77 |

All populated probes returned the requested 20 rows and stayed under their
configured guardrails in that run. The direct-message probe returned **zero
rows** in both databases, so its timing is not evidence about a populated
inbox. Page-size-50 timings and row counts are in the run artifacts. The run
checks query behavior on a synthetic fixture; it does not represent the spread
of real media, follow graphs, blocks, retention or database hardware.

## What the benchmark covers

The versioned `mixed-v1` fixture extends the existing public-only fixture.
It seeds 70% public, 10% unlisted, 10% followers-only and 10% direct
posts. Half of non-direct posts are concentrated among the most active tenth
of actors; 75% of the ten-message threads include the viewer, with a mix of
sent and received messages. The remaining threads are synthetic private
distractors not visible to the viewer. Media is still a minority and consists
of attachment metadata, not media files. The fixture fixes ID suffixes and author distribution and records the explicit
epoch (default: current time) and actual verified visibility totals. Supply
`--epoch=UNIX_TIMESTAMP` to recreate exact timestamps. For representative
warm-read timing use a recent epoch; old fixtures force the home query through
additional time windows.

The OCC command measures the real StreamRequest query and hydration path,
including the direct timeline and `directBetween()` two-party thread query. Before
timing, both DM queries must return the exact expected message IDs and order,
and the same thread query from a nonparticipant must return no messages;
otherwise the run fails.
Each probe has one untimed warm-up, followed by 20 timed samples in CI. Reports
include p50 (legacy `ms` alias), nearest-rank p95, and minimum returned rows;
an empty mixed-workload probe fails. The older public-only baseline does not
apply to this new workload; CI uses a coarse 2,000 ms median safety ceiling, not a measured SLA or
a calibrated regression baseline. More meaningful limits require comparable
fresh CI results.

This is still a sequential, warm-cache, read-focused synthetic benchmark. It
does not measure concurrent traffic, ActivityPub delivery, remote imports,
Bluesky indexing, cron backlog, media decoding/transcoding, first paint or
production latency. These are separate workload gaps.

## Cold URL retrieval

An untyped Mastodon-compatible search with `resolve=true` checks both actors
and statuses when a URL is pasted. For a cold lookup, the two checks can
share one raw ActivityPub response within that invocation, while validating
the object independently and fetching a different canonical id or author
when required.

The following request counts were measured using the production
`CurlService` with a controlled OCP HTTP transport double; the post was
initially absent and every scenario had a fresh service instance. The
separate-fetch path represents the previous behavior. Both paths returned
the same post and applied the viewer-aware read.

| Cold lookup | Separate fetches | Shared response |
|---|---:|---:|
| Direct post URL, author already known | 2 | 1 |
| Direct post URL, new author | 3 | 2 |
| Same-origin post URL alias, author already known | 3 | 2 |
| Same-origin post URL alias, new author | 4 | 3 |

The saved request is the duplicate GET of the pasted URL; canonical id
validation and author reads remain. These counts do not measure real network
latency. Ordinary failed requests are not reused; an HTTP 429 or positive
`Retry-After` is remembered only within the search so an untyped lookup
makes one request rather than two after the peer asks it to wait. The raw
response and backoff exception are never persisted or shared with a later search.

Reproduce from the app root with installed development dependencies:

```sh
php vendor/bin/phpunit -c tests/phpunit.xml tests/Service/ColdUrlSearchTest.php
```

## Running a comparable local benchmark

Provision a **fresh disposable Nextcloud instance**, named
`social_benchmark_local` (or any database name beginning
`social_benchmark_`). Never use a production or shared database. The command
refuses every mode including cleanup unless that database name and
`SOCIAL_BENCHMARK_ISOLATED=1` are both set. The guard checks explicit names and
opt-in, not ownership or whether your database server hosts other databases.

Create a local Social account and enable the completed search and recipient
backfills as in [the workflow](../.github/workflows/perf-nightly.yml).
Run these commands only in the isolated Nextcloud installation:

```sh
export SOCIAL_BENCHMARK_ISOLATED=1
php occ social:debug:benchmark --viewer=admin --workload=mixed \
  --actors=200 --notes=5000 --follows=100 --followers=100 \
  --force --no-interaction --runs=20 --output=json_pretty > smoke.json
php occ social:debug:benchmark --clean --force --no-interaction
```

Benchmark-related pull requests run the 5,000-post smoke stage. The default
nightly stage is 100,000 posts; the manual workflow supports
500,000 and 1,000,000 posts as separate fresh database runs. Use these exact
stage parameters when comparing versions:

| Posts | Actors | Follows / followers |
|---:|---:|---:|
| 5,000 (smoke) | 200 | 100 |
| 100,000 | 2,000 | 300 |
| 500,000 | 10,000 | 500 |
| 1,000,000 | 20,000 | 700 |

The combined seed-and-measure command includes the verified fixture manifest.
Do not reuse a mixed or legacy seed when changing parameters; clean first, or
provision a fresh database. Even a partially interrupted seed that left only
actors or follows is refused. A mixed `--time-only` run rechecks the existing
actor, note, follow and visibility totals, exact DM order and outsider privacy
before timing; its JSON includes `existing_fixture_verification`, but no original
seed manifest, epoch, or seed duration. Record the Social commit,
Nextcloud version, PHP/database versions, cache/index state, seed parameters
and artifact with measurements. No fresh 100k/500k/1M timings are stated here.

## Direct-message thread walk microbenchmark

The fallback walk used to read replies that were already loaded through the
stored root index. In a nearly full thread, those duplicates could consume
the remaining SQL limit, leaving genuinely unrooted direct replies out. The
root-aware walk skips already loaded root rows while retaining null and stale
roots, and applies the same final viewer-specific `dm` recipient intersection.

`python3 tests/perf/dm-thread-walk-sqlite.py --notes 100000 --threads 100`
reproduces a synthetic, in-memory SQLite comparison of the complete structure
walk and final recipient query. Use `--notes 500000` for the larger fixture.
It uses the production index shapes, 100 messages/thread, late joiners, group
recipients and missing/differing stored roots. Each 100-thread sample includes
10 late-joiner and 50 group-recipient reads. Every timed thread is warmed
in both paths and their measurement order alternates. Visible result maps are
compared exactly, and an outsider with only ordinary recipient rows is
denied on both paths.

Measured on SQLite 3.55.0 / Python 3.12.16; these are **SQL-only fixture**
measurements, not application, inbox-list, or network latency:

| Fixture posts / recipient rows | Path | p50 ms | p95 ms | SQL rows returned across 100 thread walks |
|---:|---|---:|---:|---:|
| 100,000 / 324,000 | Existing | 0.7288 | 0.8888 | 25,300 |
| 100,000 / 324,000 | Root-aware | 0.6232 | 0.8767 | 16,300 |
| 500,000 / 1,620,000 | Existing | 0.7888 | 1.0833 | 25,300 |
| 500,000 / 1,620,000 | Root-aware | 0.6706 | 0.9056 | 16,300 |

Both paths executed 500 SQL statements per 100 timed threads. Descendant
queries returned 9,900 rows before and 900 afterwards; final visible maps were
identical for those ordinary threads. A separate crowded fixture with 190
already rooted messages and additional unrooted replies returned 190 eligible
messages before, and the full 200-message width limit after; the public reply
and outsider were still excluded. No production data was used.

Times vary by hardware, cache and query planner. This does not claim
measurements on PostgreSQL, MySQL/MariaDB, or the full Nextcloud endpoint.

## Counts of posts on screen

The web app keeps the favorite, boost, reply and quote numbers under visible posts
current without re-reading whole statuses:

- **What it asks.** `GET /api/v1/social/status_counts` with up to twenty ids
  answers the five numbers of each post and nothing else. It records no view,
  so scrolling writes no `social_stream_view` rows and sends no PeerTube
  `View`s.
- **When it asks.** A timeline watches its entries with an
  `IntersectionObserver` and asks once scrolling has rested for 1.5 s, then
  every 2 minutes for the posts still on screen. A post is never asked about
  twice within 110 s, and nothing runs per scroll event. An opened post is asked
  about every 30 s. Opening a post (`GET /api/v1/statuses/{nid}`) is still a
  full read and counts as a view.
- **When the origin is asked.** `CountService::VISIBLE_WINDOWS` sets how long
  a post's counts stand once read, by the post's age: 10 s under 15 minutes,
  30 s under an hour, 1 minute under 6 hours, 5 minutes under a day,
  15 minutes under a week, 1 hour after that. The window is shared by every
  reader through the durable cache, so it caps origin load per post, not per
  reader. The due posts of one request go to their networks together, at most
  one ActivityPub round and one AppView `getPosts` call, within the
  three-second interactive timeout.

For scale: before this, a timeline asked for up to four whole statuses every
5 s and on every scroll event, and each could start origin reads on a 5 s
window. That is about 80 requests a second for 100 idle readers. Now 100 idle
readers showing about eight posts each make under 2 requests a second, and an
old post costs its origin at most one read an hour however many people have
it on screen.

## Current performance risks to investigate

- **Synthetic query results may not match real distributions.** Follow graph
  shape, post visibility, notification policies and media density can change
  query plans. Compare query plans and latency at multiple instance sizes before
  adding indexes or denormalized data.
- **Federation freshness is a separate latency budget.** A fast timeline query
  can still show stale remote data when cron, a poller, relay or remote server is
  delayed. Diagnose queue and synchronization health before attributing that
  symptom to SQL.
- **Parallel remote fetch depends on the Nextcloud HTTP client API.** The app
  supports Nextcloud 34, while `IClientService::newClient($handler)` was added
  in 35. The batched `CurlService` paths therefore use Nextcloud's default
  client on 34 and can run serially there. Any alternative must preserve the
  server's proxy, TLS, federation and local-address protections; replacing it
  with an unconfigured HTTP client is not a safe optimization.
- **Large multi-protocol reads have external dependencies.** Bluesky AppView,
  Chat, PLC and relay calls and ActivityPub remote imports must be timed and
  reported separately from local DB response time.
- **The Mastodon streaming daemon is one process polling for every
  connection.** Once per second it reads the newest stored post id once for
  all subscribers and reads a subscriber's timelines only when that moved; the
  notification, direct, public and hashtag probes are further gated by their
  own index-only newest id, edits by one batched membership query per
  subscriber, and everything is read regardless every 30 seconds. On a busy
  instance the newest id moves every second, so each subscribed home timeline
  is still read about once per second; up to 256 connections share one loop.
  Measure the pass time at that size before raising the connection limit.
- **Synthetic direct threads are not inbox throughput measurements.** Measure conversation-list rendering, unread updates and concurrent senders separately.

For schema and data-flow context, see [Architecture.md](Architecture.md). For
operator checks and queue health, see [Admin.md](Admin.md).

### Native chat job admission

A disposable Nextcloud 35.0.4.3 SQLite test combining this native-chat
change and the companion worker change checked the actual worker and job
list: a cron-style claim excludes a second worker claim, an
expired deadline consumes nothing, one native job is dispatched, and an
unrelated ordinary publication remains queued. Twelve checks passed, including detection of the optional job class.
The native job had an invalid action so that it performed no networking;
the measured 3.308 ms is synthetic job dispatch time, not Bluesky
delivery time. The ordinary cron remains the fallback if the worker is off.
