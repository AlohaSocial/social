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

A local post with exactly one video attachment goes to each server in the
shape it accepts: an ActivityPub `Video` for PeerTube, which drops a `Note`,
and a `Note` with its video attachment for everybody else, Pixelfed included.
This is `publish_video_objects` = `auto`, the default. A server's software
comes from a fresh NodeInfo result in the directory cache, or, when there is
none, from a NodeInfo lookup the delivery job makes just before it sends the
post (bounded per worker run, through the same outbound guard and access list
as the delivery; answers are kept for a week, failures for a day). A server
on a port of its own is asked on that port. Posting
never waits for a lookup: the inline delivery leaves such a row to the queue
worker. A PeerTube host gets the post built again and signed as a `Video`,
and the row keeps that body for retries. The stored post and its ActivityPub
IDs stay the same. When PeerTube fetches the post's address, the response is
the `Video` too, decided by the server (host and port) of the actor that
signed the fetch. `on`
sends `Video` to every server not known to be Pixelfed; `off` sends `Note`
everywhere. If a video is waiting for conversion, the queued representation
is retained when the row is released after the cache entry expires.

WebFinger advertises the existing remote-follow confirmation page using the
FEP-3b86 `Follow` relation for both local users and the instance actor. Opening
the intent does not follow an account automatically; the person confirms the
action in Social.

### PeerTube video metadata

Category, licence and language on a PeerTube `Video` are read from PeerTube's
ActivityPub shape, `{"identifier": "15", "name": "Science & Technology"}`, as
their name; the REST shape `{id, label}` found in PeerTube archives is read as
its label. A local video's category and licence are typed as free text in the
composer and published as PeerTube's fixed numeric identifiers (categories
1–18, licences 1–7), matched from the English name, common synonyms, Creative
Commons short forms or the number. Text that matches none of them is left out
of the `Video`, because PeerTube refuses a video with a malformed category or
licence.

### PeerTube comment policies

A PeerTube video whose comments need approval (`commentsPolicy` 3) takes a
reply that is marked pending until PeerTube's `ApproveReply` arrives. A video
with comments turned off (`commentsPolicy` 2, or `commentsEnabled: false` from
PeerTube before 6.2) takes no replies: the status carries
`interaction_policy.reply: false`, and a reply written here is refused with a
422 instead of being sent, since PeerTube drops it without answering.

### PeerTube HLS playback

A PeerTube video published as HLS plays through this server's playlist proxy.
The master playlist and each variant playlist it names are rewritten so every
segment is fetched through `/media/playlist/{nid}/file`, and every playlist is
served `Cache-Control: private, no-cache`, because a live stream's playlist
gains a segment every few seconds. Segments keep a long cache lifetime.

### PeerTube views

PeerTube reports a watch of one of our videos with a `View` naming the video
as its `object`, signed by its instance actor and with an activity id per
viewer. Each such `View` counts once a day by its id in the video's public
view count (the `views` our `Video` objects carry), and one server adds at
most 500 views to a video a day. A `View` with `expires` is PeerTube's
presence ping for its current-viewer count and is not counted. When someone
here first opens a PeerTube video, a `View` naming the video as its `object`
goes to its origin, which PeerTube counts.

## Emoji reactions

Misskey's `Like` activities carrying `_misskey_reaction` are mapped to the
same reaction model as Akkoma/Pleroma `EmojiReact` activities, preserving the
chosen Unicode emoji instead of counting it as a plain like. Unicode emoji
and bounded local or domain-qualified custom labels (for example,
`:blobcat@misskey.example:`) are stored and shown as text. Remote custom emoji
image tags are ignored: opening a post never fetches an arbitrary reaction
image or exposes each reader to that host. Outgoing reactions are limited to
Unicode emoji until the composer can attach verified metadata for an
instance-owned custom emoji; this avoids sending a shortcode without the
`Emoji` tag other servers need to render it. Local reaction controls can undo
either incoming form by the same label.

## Emoji reactions

Misskey `Like` activities carrying `_misskey_reaction` and Akkoma/Pleroma
`EmojiReact` activities are stored as emoji reactions rather than plain likes.
Unicode emoji and bounded custom labels are preserved. Remote custom-emoji
images remain text-only: Aloha does not fetch a peer's image URL when a user
opens a reaction bar. When reacting with a shortcode that this instance
publishes, Aloha attaches its own locally served `Emoji` tag, so the receiving
server can render it without a bare shortcode or a remote image request.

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

## GoToSocial conditional replies

Incoming GoToSocial `ReplyRequest` activities are checked against the local
target post and its current reply rules. A permitted request receives an
`Accept` with a dereferenceable `ReplyAuthorization`; a refused request gets a
`Reject`. The authorization binds the requesting reply URI to the local target
using an instance-secret signature. This covers the request/authorization
protocol path; verification against a live GoToSocial instance remains an
interop check rather than a claim that every GoToSocial interaction policy is
supported.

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
