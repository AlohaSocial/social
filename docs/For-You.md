<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# For You recommendations

This page describes the For You feed. It is one ranking, built from content
already available to the instance and bounded remote discovery, and the web
app and Mastodon clients read the same one. The earlier hashtag-only feed is
now one of its sources and signals. It does not promise that every remote
post has been indexed or that the ranking is better than a chronological
feed.

## What readers see

- For You is available beside My Feed and the local/federated timelines while
  the administrator has **Show a For you feed** on, which is the default. A
  reader who lets nothing be learned still has it, ranked from follows,
  content, freshness and discovery.
- Photos, Videos and Shorts can use the same personalized ranking with their
  media constraints. When eligible personalized candidates are sparse, the
  feed may use bounded discovery or popular cached media to fill a page.
- Post menus provide recommendation feedback such as hiding a post, seeing
  more from an author, or seeing less like similar content. These actions do
  not follow, mute or block anyone.
- Explanations and temporary guidance are tied to the personalized feed
  context. A recommendation reason does not leak into ordinary timelines.

The current web UI does **not** let readers add or select topics manually.
That is a separate future capability. The ranker does not require manually
chosen topics: it can use content classification, followed accounts, freshness,
discovery and cached sources to build a useful candidate pool while learning is
off or sparse.

## How the feed is assembled

This section is the one description of the ranking. Both client APIs (see
[API and operations](#api-and-operations)) serve what it produces, and their
reference entries in [API.md](API.md) point here rather than repeating it.

Candidate sources include learned/followed hashtag activity, classified post
content, followed accounts, local trends, second-degree follow relationships,
cached posts from saved Bluesky feeds and a bounded public discovery sample.
Saved-feed candidates are read from the local cache; loading a page does not
wait for an AppView request. The system applies visibility, moderation, language
and hide filters before returning posts.

One ranking combines relevance, freshness, follow relationships, explicit
feedback and (only with separate consent) behavioral signals. Topic preferences
stored by earlier versions do not steer it. Re-ranking limits
repeated authors, topics, formats and similar stories while alternatives are
available. Those limits relax when the available pool is too small, to avoid
turning diversity into an empty feed. Photos, Videos, Shorts and other media
scopes have separate cursors and snapshots.

The implementation is deliberately bounded: remote discovery has a shared
request budget, feed snapshots expire, and pagination uses opaque cursors.
Underfilled pages can schedule background refresh without holding the current
request open. A failed or stale cursor asks the client to refresh rather than
silently repeating a different ranking.

## Signals, consent and privacy

The feed can learn from explicit interactions and supported reading actions,
including skips and measured video playback. Passive time spent with a post on
screen is neutral; a dwell timer is not treated as evidence of interest.
Existing legacy aggregates may still contain older dwell-based signals and
decay over time.

Hashtag-interest learning (Settings → Reading → For you → **Learn from my
reading**) is off until the reader turns it on, unless the administrator made it
the default for readers who have not chosen (`interests_default`). Turning it
off keeps the learned hashtags, which the feed goes on using, until the reader
clears them with **Clear what was learned**.

Behavioral learning has its own user consent (**Also learn from favorites, saves
and the videos I watch**) and can be paused or cleared. The administrator's
**Show a For you feed** switch controls whether the feed is offered at all and
does not silently opt a person into behavioral learning. Learned data is private to the account and is not federated. Export,
reset and account deletion are owner-scoped.

Qualified exposure history is stored only with behavioral consent. It uses
owner-scoped keyed fingerprints rather than raw post identifiers or story
terms, and expires after 30 days. Sensitive-topic fingerprints are excluded.
Feed snapshots and recommendation explanations are short-lived serving data,
separate from the shared status index.

## API and operations

For You has two client APIs over the one ranking described above. Both stay
supported; neither is an older copy of the other.

- **The feed in two shapes.** `GET /api/v1/recommendations/timeline` answers
  a page as an envelope: the statuses in `items`, with snapshot, coverage and
  version metadata and an opaque continuation cursor. The web app reads this
  one. `GET /api/v1/timelines/interests` answers the same page as a plain list
  of statuses, paged by the `cursor` its `Link` header carries, for Mastodon
  clients.
- **The reader's controls.** `/api/v1/interests` shows the learned hashtags,
  one of the ranking's signals, and holds the hashtag-learning switches,
  reading signals, "less like this" and reset. The list is read-only: clients
  cannot add, pin, move or remove a hashtag. The other
  `/api/v1/recommendations/` routes hold the separate activity-learning
  consent, its signals, post feedback with Undo, reset and export.

The administrator's switch and default (`/admin/interests`) and the two
emergency pauses (`/admin/recommendations`) apply to both. Routes, parameters
and response fields are in [API.md](API.md#for-you), which documents each
route once and refers back here for the ranking.

Page snapshots are kept in a shared memory cache (Redis, Memcached) where
there is one, and in the app's `social_durable_cache` table where there is
not. Run `occ upgrade` after updating a release that adds a recommendation
migration. See [Admin.md](Admin.md#for-you).

## Evaluation and known limits

The deterministic offline evaluator uses synthetic profiles and posts. It is
useful for catching regressions in candidate eligibility, diversity and hard
filters; it is not a measure of real-user satisfaction or production latency.
See [ForYouEvaluation.md](ForYouEvaluation.md).

Weights are not claimed to reproduce Bluesky, Mastodon or another platform.
Recommendation quality depends on local data, remote synchronization, user
consent and available candidate diversity. Manual interest creation, changing
the ordering of an already-open feed, and proof of quality with real users are
not currently implemented.
