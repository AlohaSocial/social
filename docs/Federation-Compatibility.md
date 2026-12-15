<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Remote profiles and content compatibility

This inventory describes the implemented code paths, not a claim that every
public server has been tested. ActivityPub and ATProto use their own identity,
authentication and transport; they meet in Social's local profile and status API.

## ActivityPub profiles

Profiles are resolved through WebFinger and the actor document. The actor cache
supports Person, Group, Service, Organization and Application actors. This covers
people, community/channel accounts and automated accounts without treating every
profile as a Mastodon user.

An actor's `followers` and `following` collections are only accepted on the
actor's own server, host and port. Following an actor subscribes to its
followers collection, so one naming another account's collection would show its
followers that account's followers-only posts. Mastodon, Misskey, Pixelfed,
PeerTube, GoToSocial, Lemmy, Guppe and Bridgy Fed all serve these beside the
actor; a collection elsewhere is logged and ignored, and a follow of that actor
then reaches nothing in the home timeline.

Opening a remote profile while signed in queues a bounded outbox import. The API
returns cached posts immediately and reports a pending import through
`X-Social-Remote-Profile-Filling`. The web timeline polls for up to five minutes;
older profile pages can resume the saved outbox continuation. The Nextcloud
background jobs and media worker must run for these jobs to finish. Anonymous
profile reads serve the cache and do not start arbitrary remote imports.

| Outbox content | Import behavior |
|---|---|
| `Note`, including image posts | Text, warning, language, tags, mentions, reply/quote metadata and attachment metadata use the inbox parser. Image bytes are cached separately. |
| `Question` | Poll choices, vote totals, multiple-choice mode and closing time are preserved. |
| `Article`, `Page` | Titles remain visible above non-empty bodies and are exposed separately as `article.title` with the original subtype; title edits replace or clear that field. Link attachments use the same mapping as inbox deliveries, including community link posts. |
| `Audio`, `Video` | The supported object mapping is reused; PeerTube metadata and streamed sources remain available. |
| `Event` | Event facts are retained for the event card and Calendar import. |
| `Update` | Existing posts use the inbox handler's author and edit-time checks. An update of a post not cached yet can import its current object. |
| URI-only entries and `Create.object` / `Update.object` references | Same-origin objects are dereferenced with exact ID checks. Each background page has six reference requests with a three-second request timeout; exhaustion preserves the current entry in the continuation cursor. |
| `Announce` | The outbox owner and activity origin are checked. The regular boost handler stores the boost and queues the referenced post for fetching from its own origin; embedded foreign content is not trusted. |
| `Delete` | The outbox owner is checked before the normal idempotent deletion handler is called. |

Collection `first` and `next` may be URI strings, reference objects, ActivityStreams
Links, or embedded pages. Relative continuations use the embedded page's own ID
when it has one. Page links cannot change the outbox origin, carry credentials,
or point back to the current page indefinitely.

For inbox delivery, a verified `Update` that arrives before its `Create` is held
in the shared durable cache for up to six hours. When a matching `Create` from
the same author arrives, Social applies the newest pending edit through the
normal author and edit-time checks. If the Create never arrives, the pending
update expires without creating a standalone post.

### Outbound video representation

A local post with exactly one video attachment is serialized as an ActivityPub
`Video` for peers identified as PeerTube and as a `Note` with its video
attachment for peers identified as Pixelfed. This selection uses only a fresh
NodeInfo result already in the bounded directory cache; publishing does not
make a discovery request. Unknown or stale peers use the administrator's
`publish_video_objects` default. Each per-inbox representation is separately
signed, while the stored post and its ActivityPub IDs remain the same. If a
video is waiting for conversion, the queued representation is retained when
the row is released after the cache entry expires.

WebFinger advertises the existing remote-follow confirmation page using the
FEP-3b86 `Follow` relation for both local users and the instance actor. Opening
the intent does not follow an account automatically; the person confirms the
action in Social.

## Emoji reactions

Misskey `Like` activities carrying `_misskey_reaction` and Akkoma/Pleroma
`EmojiReact` activities are stored as emoji reactions rather than plain likes,
preserving the chosen emoji. Unicode emoji and bounded local or
domain-qualified custom labels (for example, `:blobcat@misskey.example:`) are
stored and shown as text. Remote custom-emoji images are never fetched: opening
a post never fetches an arbitrary reaction image or exposes each reader to that
host. Local reaction controls can undo either incoming form by the same label.

Outgoing reactions are Unicode emoji, or a shortcode this instance publishes,
sent with its own locally served `Emoji` tag so the receiving server can render
it without a bare shortcode or a remote image request. They go out as
`EmojiReact`, which Pleroma, Akkoma, the Misskey family and Fedibird show.
Mastodon and GoToSocial drop it as an unknown activity type; to a server whose
NodeInfo software the directory cache knows to be one of those, the reaction is
not sent but kept on this server, and the person reacting is told that it is
visible here only. It is deliberately not turned into a plain `Like`, as
Misskey does toward Mastodon: there it would become a favourite shared with the
person's own favourite and their other reactions, and taking one back would
remove them all. A server whose software is not in the cache gets the
`EmojiReact`.

## Conversations

Opening a conversation reads the posts this server is missing from where they
live. Where a post names a `context` collection for its whole conversation
(FEP-7888, served by Mastodon 4.5), that collection is read, which also finds
replies nested deeper than the reply climb reaches. Otherwise, and where the
`context` is not a collection anyone serves (Pleroma and Akkoma name their
conversations with ids that are not), the post's `replies` collection is read
and followed three levels deep. Both reads are bounded by the same budget.

## Quote posts

Quotes follow FEP-044f, as Mastodon 4.5 does. A quote that arrives carrying a
`quoteAuthorization` is pending until the approval has been fetched from the
quoted post's server and found to name this quote and the quoted post's
author. A quote of a post on this server is decided by the author's quote
policy, or a permission already given, whether or not the quoting server asked:
so quotes from Pleroma, Akkoma and Misskey (`quoteUri`, `quoteUrl`,
`_misskey_quote`) of a post that allows quoting are shown, and of a post whose
author allows nobody are not. A quote of the quoting author's own post needs no
approval. Other quotes from software that never asks stay pending and are not
shown, as FEP-044f asks and Mastodon does; the link the quoting server puts in
the text is still there.

## Bluesky client writes

The existing PDS surface already supports sessions, OAuth, repository writes,
identity resolution, custom handles, blob uploads, preferences and AppView/Chat
proxying. See [ATProto compatibility](Atproto-Compatibility.md) and the
[XRPC API](API.md) for their boundaries.

Both `createRecord` and `putRecord` now import `app.bsky.embed.gallery` through
the same owned-upload path as images, including galleries beside a quoted record
in `recordWithMedia`. Galleries accept up to ten images; the older images embed
accepts four. Invalid or oversized lists are refused before upload descriptions
are changed. An empty image/video alt text clears the previous description.

### Editing reply targets

`putRecord` can replace or remove a local post's `reply` reference. The update
keeps its AT URI and uses the existing repository batch, including conditional
`swapRecord` / `swapCommit` checks. Social updates its parent columns, conversation,
reply approval state, source snapshot and both parents' reply counts. The new
parent must be readable, permit replies and pass blocking and thread-gate checks.
Public posts cannot be moved under a non-public parent, and ancestor walks reject
cycles or chains deeper than 64 posts. A missing parent is not silently accepted.
The published reference uses the mapped parent's current thread root; imported
remote copies and third-party AppViews still need to process the update.

### Ordered profile links

`app.bsky.actor.link` records can be created, replaced and deleted through the
ordinary repository endpoints, including batches. A profile's `links` property
selects up to ten strong references to link records in the same repository.
Replacing the profile updates this selection; publishing a later bio/avatar edit
preserves it. The links are stored independently of the four Mastodon profile
fields, so a six-link Bluesky profile does not silently lose two links.

The profile API exposes the selected links as `bluesky.links`, each with `url`
and `title`, in display order. Remote AppView profile links use the same shape.
The profile page renders HTTPS destinations as direct links and omits hidden,
taken-down and unsafe destinations. Link icons are not fetched for this view.

## Confirmed remaining gaps

- General XRPC account activation/deactivation, deletion, email and password
  management are not all ordinary-session handlers. Migration has its own
  restricted activation/status flow; Nextcloud owns the account credentials.

## GoToSocial interaction policies

Our posts publish a complete `interactionPolicy`, because GoToSocial reads a
clause a server leaves out as one that server does not enforce: `canLike`
names the public collection (whoever can see the post may like it),
`canReply` names whom the reply rule lets through (the public collection when
everybody may), `canAnnounce` names the public collection on a public or
unlisted post and the author alone on any other, and `canQuote` follows the
quote policy. Nothing is listed under `manualApproval`, since every request is
answered on arrival.

Incoming GoToSocial `ReplyRequest` activities are checked against the local
target post and its current reply rules. A permitted request receives an
`Accept` with a dereferenceable `ReplyAuthorization`; a refused request gets a
`Reject`. A `LikeRequest` or `AnnounceRequest` for a public or unlisted post,
whose embedded instrument is the requester's own `Like` or `Announce` of it,
is accepted: the like or boost is stored and the `Accept` names a
`LikeAuthorization` or `AnnounceAuthorization`. Other requests are rejected,
including any for a followers-only or direct post, because the authorization
is served to anybody. Each authorization binds the interaction's URI to the
local post and its kind with an instance-secret signature and is served at its
own id.

A reply to one of our posts that carries a `replyAuthorization` (or
`approvedBy`, which GoToSocial sent up to 0.20) is kept when this instance
issued that authorization for exactly that reply, even if the reply rule
would refuse its author by now. An authorization from anywhere else approves
nothing: the reply rule decides, as for a reply that claims none.

The other direction: a GoToSocial post whose policy lists the reader under
`manualApproval` (by name, as the public collection, or as the author's
followers or following collection the reader is in) is no longer refused here.
The like, boost or reply is asked for with a `LikeRequest`, `AnnounceRequest`
or `ReplyRequest` to the author alone, the interaction embedded as
`instrument`, and waits: the like is stored here, the boost and the reply go
to nobody else until the author's server sends its `Accept`. Then the boost is
published and the reply delivered, carrying the authorization from the
`Accept`'s `result` as `announceAuthorization` / `replyAuthorization`, which
other GoToSocial servers check before they show it. A `Reject` takes the like
or boost back and marks the reply rejected. The client sees the state as the
status's `interaction_requests` (and `reply_approval` for a reply). GoToSocial
before 0.21, which wrote `always` / `approvalRequired` and knew no requests,
is sent a like as it is and holds it as pending; a boost or reply it would
have to approve is refused, since it would reach everybody else before the
approval. A follower whom `automaticApproval` lets in through the author's
followers collection still interacts without asking, so GoToSocial servers
other than the author's may drop that reply or boost for want of an
authorization.

This covers the request/authorization protocol path; verification against a
live GoToSocial instance remains an interop check rather than a claim that
every GoToSocial interaction policy is supported.

GoToSocial types each attachment by its file: `Image`, `Video`, `Audio`, and
`Document` for anything else, where Mastodon says `Document` for all of them.
A `Video` or `Audio` attachment with a `video/*` or `audio/*` media type and a
link is read as the file it is, so it shows as a video or a sound. Its polls
(`oneOf`/`anyOf` with the counts in `replies.totalItems`), its `Move` and its
`Flag`, which it sends as the instance actor `/users/<host>`, are read like
Mastodon's.

GoToSocial lists an account's pinned posts in its `featured` collection by id
only. A pinned post this instance does not hold yet is fetched from the
account's own server during the background refresh of the account's details,
at most five per refresh and none while that server is behind the fetch
breaker, so the pins show on the profile after one or a few refreshes.

These gaps are distinct from an implemented endpoint returning a remote-service
error. PDS, AppView, Chat, ActivityPub delivery and background jobs require their
own failure evidence when diagnosing a live instance.

Failed reference requests are isolated to their entry, so one unavailable post does not block the remaining page. A fresh profile refresh retries the first page; older failed references require revisiting their page. An HTTP success from the outbox is not proof that all referenced servers were reachable.

Protocol references:
[ActivityPub outboxes](https://www.w3.org/TR/activitypub/#outbox),
[ActivityStreams vocabulary](https://www.w3.org/TR/activitystreams-vocabulary/),
[Bluesky gallery design](https://github.com/bluesky-social/atproto/discussions/5032),
[record-with-media lexicon](https://github.com/bluesky-social/atproto/blob/main/lexicons/app/bsky/embed/recordWithMedia.json).
The profile-link schema is vendored from the installed official ATProto SDK;
see also the [upstream link record](https://github.com/bluesky-social/atproto/blob/a6f5a3c7f5e294e96971810d61f23b8f5998a5e2/lexicons/app/bsky/actor/link.json)
and [FEP-3b86](https://fediverse.codeberg.page/fep/fep/3b86/).

## Post detail presentation

Author-only local view counts are text metadata on the post detail page, not an
eye icon in the floating interaction menu. Background thread polls that still
have no ancestors do not recenter the page. The initial ancestor reveal avoids
scrolling while an input is focused and respects reduced-motion preferences.
