<div align="center">

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="img/social.svg">
  <img src="img/social-dark.svg" alt="Aloha Social" width="72">
</picture>

# Aloha Social

**Your own social network, on a server you run, connected to the whole open social web.**

Aloha Social is an app for Nextcloud. Everybody on your server gets an account that can follow
and be followed by people on Mastodon, Pixelfed, PeerTube and, if you like, Bluesky.

[Features](#features) · [Works with](#works-with) · [Apps](#apps-for-every-device) · [Install](#install) · [Documentation](#documentation)

</div>

<p align="center">
  <img src="img/readme/tour.webp" alt="A short tour of Aloha Social: My Feed, the photo grid, the Videos page and a short playing full height" width="100%">
  <br>
  <sub>My Feed, Photos, Videos and Shorts · <a href="img/readme/tour.mp4">Watch as video</a></sub>
</p>

## Why Aloha Social

- **Your posts stay with you.** Posts, pictures and videos live on a server you run, not in
  somebody else's advertising business.
- **Follow anyone on the open social web.** Talk to people on Mastodon, Pixelfed, PeerTube, Loops,
  Misskey and every other ActivityPub server. Your administrator can also put every account here
  on Bluesky, with a handle under your own domain.
- **Made for pictures and video.** Photos, Videos and Shorts each have a feed of their own, and a
  short can stay on your profile or last 24 hours.
- **Calm by design.** No ads. Favorite counts stay hidden until you choose to see them, For you learns
  from your reading only if you switch it on, and a gentle reminder suggests a break after a long
  stretch of scrolling.
- **Use the apps you like.** The web app works on any screen, Aloha Social for Android and Aloha Social for
  Apple platforms are native apps, and Mastodon apps can sign in too.

## Features

### A feed that is yours

My Feed shows the people and hashtags you follow, newest first. Local shows the public posts written
on your server, Global everything your server has received, and the round faces at the top hold
the 24-hour shorts of the people you follow. A thin line marks where you stopped reading last time,
and your apps keep the same place.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="img/readme/dark.jpg">
  <img src="img/readme/home.png" alt="My Feed with a row of shorts at the top and a post with photos of a mountain lake">
</picture>

### Photos

Photos collects every post with a picture in it, as a feed or as a grid of tiles. The feed shows one
picture after another at the full width of the column, with a double-tap for your favorites and the
comments beside the picture. Up to ten
pictures fit in one post, each with a description for people who cannot see it. Location and
camera data are removed from every photo before it is stored or sent anywhere.

![The Photos page as a grid of landscape pictures](img/readme/photos.jpg)

### Videos and shorts

Videos looks like a video site's front page: large cards with running times, categories to narrow
them down, and *Continue watching* for the ones you started. The PeerTube channels people here follow
show up too. Shorts are upright videos, watched one at a time at full height, with favorite and reply
on the side.

<p align="center">
  <img src="img/readme/videos.jpg" alt="The Videos page with video cards and a Continue watching shelf" width="49%">
  <img src="img/readme/shorts.jpg" alt="A short playing in the Shorts player, a sailboat on the sea" width="49%">
</p>

### Writing a post

Write a few words or attach pictures, videos and sound, add a poll, a content warning or a place,
and choose who sees it. Pictures can have a gentle filter, and a quiet nudge reminds you to
describe them. A post can wait for a time you pick, and your draft is kept if you close the window,
ready to be finished on your phone or another computer.

<p align="center">
  <img src="img/readme/post-photo.webp" alt="Writing a post: typing the text, adding a picture, choosing a filter, describing the picture and posting it" width="100%">
  <br>
  <sub>Posting a photo with a description · <a href="img/readme/post-photo.mp4">Watch as video</a></sub>
</p>

### Conversations

Favorite, boost and reply right from the feed, or open a post to read the whole conversation. Quote
posts, emoji reactions and edits with their history are there too, and you decide who may quote
you. Direct messages are private chats, one per person, with people here, on the fediverse and on
Bluesky.

<p align="center">
  <img src="img/readme/like-boost-reply.webp" alt="Favoriting, boosting and replying to a post with a photo of green hills" width="100%">
  <br>
  <sub>Favorite, boost and reply · <a href="img/readme/like-boost-reply.mp4">Watch as video</a></sub>
</p>

<p align="center">
  <img src="img/readme/thread.png" alt="A conversation about a reading group, with replies from several people" width="49%">
  <img src="img/readme/messages.png" alt="A direct message conversation between two people planning a hike" width="49%">
</p>

### Activities

Mentions, favorites, boosts, new followers and poll results arrive in one calm list, sorted by day,
with several favorites of one post folded into one line. Filters keep just the mentions or just the
follows, and the same news reaches the Nextcloud notification bell.

![Activities: a mention, private messages, a favorite and a boost, marked as new](img/readme/notifications.jpg)

### Discover

Find people to follow, starter packs of accounts, and the photos, videos and hashtags people are
looking at. Search reaches past your own server: type a full handle or paste a profile link and
the other server is asked.

![Discover showing the photos people are looking at](img/readme/discover.png)

### Your profile

Your profile shows your posts, photos, videos and collections, the albums you put together. Only
you see your saved posts, your drafts and scheduled posts, and the statistics on how your posts are
doing. Moving is easy: bring your follows and posts over from another server, and take your
follows, blocks and lists with you when you leave.

![Maya's profile with a sunset header, a short bio and her photos](img/readme/profile.jpg)

### Time for a break?

After a long stretch of scrolling, Aloha Social quietly suggests a pause. Nothing else happens: no
sound, no notification, and one button to carry on. You choose the length in your settings, from
15 minutes to two hours, or turn it off.

<p align="center">
  <img src="img/readme/break.png" alt="A calm screen with a hammock between two palm trees asking: Time for a break?" width="70%">
</p>

### On your phone, in light and dark

The web app fits a phone screen, with the places you go most in a bar at the bottom, and follows
your device's light or dark setting.

<p align="center">
  <img src="img/readme/phone.png" alt="My Feed on a phone" width="30%">&nbsp;
  <img src="img/readme/phone-shorts.png" alt="A short playing on a phone" width="30%">&nbsp;
  <img src="img/readme/phone-dark.png" alt="My Feed on a phone in the dark theme" width="30%">
</p>

<p align="center">
  <img src="img/readme/phone-tour.webp" alt="Scrolling My Feed on a phone, then opening Discover and Activities from the bar at the bottom" width="300">
  <br>
  <sub>The phone layout · <a href="img/readme/phone-tour.mp4">Watch as video</a></sub>
</p>

### Part of Nextcloud

Share pictures straight from Files, get link cards in Talk, Text and Deck, find posts in unified
search, follow along with Activity entries and dashboard widgets, and add events from the
fediverse to your calendar.

### For administrators

Reports, a review queue for new accounts, block lists, relays, server rules, announcements, custom
emoji and statistics, with setup checks that say what is missing before your server goes public.
If you like, people without a Nextcloud account can join Aloha Social on its own: by invitation,
with approval or openly.

![The Aloha Social administration overview with setup checks](img/readme/admin.png)

## Works with

Aloha Social speaks ActivityPub, a large part of the Mastodon client API and the AT Protocol. It is
not a drop-in replacement for a Mastodon server; the [integrations guide](docs/Integrations.md)
says what is supported and where the limits are.

| Network or app | What you can do |
|---|---|
| **Mastodon** | Follow, reply, favorite, boost and send direct messages, in both directions. |
| **Mastodon apps** | Sign in from phone and desktop apps, once the app answers at the root of the domain: [by itself](docs/Admin.md#without-rules-in-the-web-server) where Nextcloud allows it, otherwise through the web server ([rules included](contrib/webserver/)). |
| **Pixelfed** | Share photo posts both ways; your 24-hour shorts appear in Pixelfed's stories bar. |
| **PeerTube** | Follow channels and watch their videos in your Videos feed. |
| **Loops** | Follow each other and share short videos both ways, with favorites and comments. |
| **Bluesky** | Optional: your server becomes a Bluesky host, so accounts here are on Bluesky too, and Bluesky apps can sign in. |
| **Misskey, GoToSocial, Akkoma and more** | Follow and talk to people on other ActivityPub servers. |
| **Lemmy and PieFed** | Read community posts; voting and community moderation stay on those servers. |
| **Gancio and Mobilizon** | See event cards and add the events to your calendar. |

## Apps for every device

The web app comes with Aloha Social and works in any browser. There are native apps as well, and
the break reminder length you choose applies in them too.

**Aloha Social for Android** · [AlohaSocial/Android](https://github.com/AlohaSocial/Android)

<p align="center">
  <img src="img/readme/apps/android-feed.png" alt="Aloha Social for Android: My Feed with photos of a mountain lake" width="30%">&nbsp;
  <img src="img/readme/apps/android-shorts.png" alt="Aloha Social for Android: a short playing full screen" width="30%">&nbsp;
  <img src="img/readme/apps/android-photos-dark.png" alt="Aloha Social for Android: the photo grid in the dark theme" width="30%">
  <br>
  <sub><a href="img/readme/apps/android-tour.mp4">Watch a tour of the Android app</a></sub>
</p>

**Aloha Social for Apple platforms**, for iPhone and iPad, with a native Mac app from the same project · [AlohaSocial/Apple](https://github.com/AlohaSocial/Apple)

<p align="center">
  <img src="img/readme/apps/iphone-feed.png" alt="The iPhone app: My Feed with photos of a mountain lake" width="30%">&nbsp;
  <img src="img/readme/apps/iphone-shorts.png" alt="The iPhone app: a short playing full screen" width="30%">&nbsp;
  <img src="img/readme/apps/iphone-photos-dark.png" alt="The iPhone app: Photos in the dark theme" width="30%">
  <br>
  <sub><a href="img/readme/apps/iphone-tour.mp4">Watch a tour of the iPhone app</a></sub>
</p>

<p align="center">
  <img src="img/readme/apps/ipad-feed.png" alt="The iPad app: My Feed beside the sidebar" width="49%">
  <img src="img/readme/apps/ipad-shorts.png" alt="The iPad app: a short playing beside the sidebar" width="49%">
</p>

<p align="center">
  <img src="img/readme/apps/mac-feed.png" alt="The Mac app: My Feed beside the sidebar" width="49%">
  <img src="img/readme/apps/mac-photos-dark.png" alt="The Mac app: Photos as a grid in the dark theme" width="49%">
  <br>
  <sub>The native Mac app</sub>
</p>

**A desktop app for Linux and Windows**, in development · [AlohaSocial/Desktop](https://github.com/AlohaSocial/Desktop)

<p align="center">
  <img src="img/readme/apps/desktop-gnome.png" alt="The desktop app in its Linux (GNOME) look: My Feed with a thread open beside it" width="49%">
  <img src="img/readme/apps/desktop-windows-dark.png" alt="The desktop app in its Windows look, dark: Photos as tiles with a thread beside it" width="49%">
  <br>
  <sub>The Linux and Windows looks</sub>
</p>

<p align="center">
  <img src="img/readme/apps/desktop-tour.webp" alt="The desktop app: scrolling the feed, a quick look at a post, and switching to dark" width="80%">
  <br>
  <sub>Scrolling, a quick look at a post, and dark mode · <a href="img/readme/apps/desktop-tour.mp4">Watch as video</a></sub>
</p>

## What it supports

For administrators deciding whether it fits: what each part does, and where it stops. The
[integrations guide](docs/Integrations.md) goes into the details.

| Area | Supported features | Important limits |
|---|---|---|
| ActivityPub | Profiles, follows, posts, replies, edits, deletes, favorites, boosts, polls, warnings, media and federated timelines | Remote delivery and imports depend on the other server, network access and scheduled Nextcloud jobs. |
| Mastodon clients | A broad Mastodon-compatible API, OAuth, app passwords, media uploads, notifications and timelines | Not a full Mastodon replacement. Many clients need the root `/api` and `/oauth` rules; some optional API features are not implemented. |
| Bluesky / AT Protocol | Optional hosted identities and PDS/XRPC, posts, profiles, follows, favorites, custom feeds, lists, starter packs, chat proxying and synchronisation | Needs administrator setup and reachable PLC, relay, AppView and (for chat) chat services. A reachable endpoint does not guarantee indexing or remote availability. |
| Pixelfed | Federated photo posts and media, profile collections and supported 24-hour short flows | Pixelfed's own app API is partly covered; it is not a complete Pixelfed server replacement. |
| PeerTube | Read and publish federated video posts, channels, playback and video metadata | PeerTube's creator, moderation and administration APIs are out of scope. Video processing depends on server configuration. |
| Events | ActivityPub event cards and one-click import to Nextcloud Calendar where available | Calendar import copies an event; it is not an RSVP. |
| Other fediverse services | Compatible ActivityPub profiles, posts and interactions; recognised articles, pages, audio, video, polls and events | Rendering and actions depend on the remote server's object types and extensions. Lemmy and PieFed community moderation and voting are not fully supported. |

## Install

Aloha Social needs **Nextcloud 34 to 36** with **PHP 8.3 to 8.5**. Install it from the Nextcloud
App Store, or put the app into Nextcloud's `apps/` directory and enable it with
`occ app:enable social`. Then run the setup check:

```sh
occ social:check:install
```

To federate, your server needs a stable public address with HTTPS, the `.well-known` redirects,
outgoing HTTPS and system cron. Mastodon apps also need the
[web-server rules for the API and OAuth](contrib/webserver/) at the domain root. Bluesky hosting is
optional and has its own requirements. Read the [administrator guide](docs/Admin.md) before you
open a new server to the public, and [Upgrading.md](docs/Upgrading.md) when you update an existing
one.

## Documentation

| Document | Use it for |
|---|---|
| [User guide](docs/User-Guide.md) | Posting, reading, accounts, settings and everyday use |
| [Administration](docs/Admin.md) | Setup checks, federation, Bluesky, media, moderation and configuration |
| [Integration support matrix](docs/Integrations.md) | Supported networks, data flows, dependencies and known limits |
| [Moving](docs/Moving.md) | Coming from another server, and leaving for one |
| [Upgrading](docs/Upgrading.md) | Updating from Social 0.24 or an older Nextcloud Social |
| [API reference](docs/API.md) | Mastodon-compatible, local and Bluesky/XRPC endpoints |
| [ActivityPub compatibility](docs/Federation-Compatibility.md) | Remote profile import behaviour and known federation boundaries |
| [Mastodon compatibility](docs/Mastodon-Compatibility.md) | Client API coverage and intentional differences |
| [AT Protocol compatibility](docs/Atproto-Compatibility.md) | PDS/XRPC behaviour, identity and protocol limits |
| [Events and Calendar](docs/Events.md) | Event cards, ICS import and supported behaviour |
| [For you](docs/For-You.md) | Recommendation design, privacy and controls |
| [Architecture](docs/Architecture.md) | Services, storage, queues and protocol flows |
| [Performance](docs/Performance.md) | Query measurements and benchmark limits |
| [Technical debt](docs/Technical-Debt.md) | Current maintenance inventory and priorities |
| [OCC commands](docs/OCC-Commands.md) | Command-line administration and maintenance |
| [Security policy](SECURITY.md) | Reporting a security issue |

## Develop

```sh
composer install
npm ci
npm run build
```

Enable the app in a development Nextcloud. `composer install` puts Psalm and Infection into
`vendor-bin/`, each with its own dependencies, so their packages never reach
`vendor/autoload.php`, which Nextcloud loads, and the app can run next to apps such as Mail. A
production install from source takes only the runtime dependencies:
`composer install --no-dev --prefer-dist --no-interaction`.

A successful webpack build does not exercise Nextcloud's bootstrap, so afterwards check
`/status.php`, `occ status` and the app in a browser. `npm run watch` rebuilds the frontend as you
work. The everyday checks are:

```sh
composer run test:unit
npm test
npm run lint
npm run stylelint
npm run typecheck
```

`make check-pr` runs the local PHP and JavaScript checks, rebuilds the shipped bundles and checks
that the generated `js/` files are committed. Database integration and real-peer interoperability
run as separate CI checks. Integration and browser tests need a running Nextcloud; see
[`tests/Integration/README.md`](tests/Integration/README.md) and [`tests/e2e/`](tests/e2e/).
`make appstore` builds a release archive, and [CONTRIBUTING.md](CONTRIBUTING.md) has the rest.

## Licence

Aloha Social is licensed under [AGPL-3.0-or-later](LICENSES/AGPL-3.0-or-later.txt).
Third-party assets and dependencies keep their own licences; see their `*.LICENSE.txt` files and
[`REUSE.toml`](REUSE.toml).
