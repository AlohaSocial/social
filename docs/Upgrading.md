<!--
  - SPDX-FileCopyrightText: 2026 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Upgrading Aloha Social

For administrators who update an existing installation: from Social 0.23 or
0.24, or from the older Nextcloud Social releases 0.6 to 0.10. A new
installation starts at [Admin.md](Admin.md#before-it-federates) instead. What
changed in each release is in [CHANGELOG.md](../CHANGELOG.md).

The app is now called Aloha Social, but its id is still `social`. The address
(`/apps/social`), the `occ social:…` commands, the config keys, the database
tables and the addresses other servers know the accounts by stay the same.
Accounts, followers and posts are kept.

## Which versions can upgrade

| Installed version | Runs on Nextcloud | How to upgrade |
| --- | --- | --- |
| 0.23.0 or 0.24.1 | 35–36 | Update the app. |
| 0.10.0 | 28–34 | Upgrade Nextcloud to 34 first (0.10.0 runs on it), update the app there, then upgrade Nextcloud further if you want to. |
| 0.6.x or 0.7.0 | 26–30 | Upgrade Nextcloud to 34 or later. Nextcloud disables the old app on the way because it is not compatible; its tables stay in the database. Then update the app and enable it again (see [During the upgrade](#during-the-upgrade)). |
| before 0.6 | | Not supported. Those releases kept their data in `social_a2_*` (0.2) and `social_3_*` (0.3 to 0.5) tables, which nothing after them reads; the upgrade drops those tables without carrying their data over. |

Aloha Social needs Nextcloud 34 to 36 and PHP 8.3 to 8.5.

## Before the upgrade

1. **Back up** the database, `config.php` and the data directory, from the same
   moment. Keep the `secret` in `config.php`: the accounts' signing keys are
   stored encrypted with it, and without it they cannot be used again. See
   [Backup and restore](Admin.md#backup-and-restore).
2. **Check the versions**: Nextcloud 34 to 36, PHP 8.3 to 8.5.
3. **On a large instance, time the upgrade on a copy of the database.** Some
   upgrade steps rewrite every stored post. See
   [Running a large instance](Admin.md#running-a-large-instance) ("Plan the
   upgrade window on a large instance").
4. **Decide about two defaults that change with the upgrade:**
   - Mastodon apps that nobody has used for **90 days** are signed out
     (before, 355 days). To keep the old limit for a while, set it before
     upgrading: `occ config:app:set social token_idle_days --value=355`. See
     [Mastodon app sign-ins after an upgrade](Admin.md#mastodon-app-sign-ins-after-an-upgrade).
   - **Videos are converted to H.264 MP4** where ffmpeg is installed, so that
     they play on other servers and in every browser. Install ffmpeg (it comes
     with ffprobe, which is needed too) if you want this. To keep videos as
     they were uploaded, set `occ config:app:set social video_transcode --value=0`.
     See [Videos do not play elsewhere](Admin.md#videos-do-not-play-elsewhere).
5. **Web server rules for Mastodon apps.** Phone and desktop apps expect the
   client API at the root of the domain (`/api/…`, `/oauth/…`). Unless your
   Nextcloud
   [answers there itself](Admin.md#without-rules-in-the-web-server), include the
   shipped rules from [`contrib/webserver/`](../contrib/webserver) in your
   Apache or nginx configuration and add `127.0.0.1` to `trusted_proxies`. The
   web interface and federation work without them, so this can also wait until
   after the upgrade. See
   [Mastodon apps cannot connect](Admin.md#mastodon-apps-cannot-connect).
6. **Cron and memory cache.** Background jobs must run from the system cron
   (not AJAX or Webcron), and a memory cache (APCu, or Redis on several web
   servers) is strongly recommended. See [No memory cache](Admin.md#no-memory-cache).

## During the upgrade

Choose one of these:

- **From the App Store:** `occ app:update social`. The new version is
  downloaded and its database migrations run right away, in that command. On
  a large instance, turn on maintenance mode before (`occ maintenance:mode
  --on`) and off after. Avoid the *Update* button on the Apps page for large
  instances: it runs the same steps in a browser request, which can time out.
- **From a release archive:** replace `apps/social` with the new version, then
  run `occ upgrade`. Nextcloud keeps the server in maintenance mode while it
  runs.
- **From 0.6.x or 0.7.0**, after Nextcloud has disabled the old app: once
  Nextcloud runs 34 or later, put the new version in place (`occ app:update
  social`, or unpack the release into `apps/social`) and run
  `occ app:enable social`. Enabling runs the same migrations.

How long it takes depends on how many posts the instance stores: seconds on a
small instance, a few minutes per million posts on a large one, and much longer
on a small computer such as a Raspberry Pi. If it will take more than about two
minutes, the upgrade says so before it starts, with an estimate for your server,
and shows how far it has got. The posts and accounts take up to a quarter more
space in the database afterwards, so leave some room on the disk. Run it in a terminal that
stays open (for example in `screen` or `tmux`). If it is interrupted, run
`occ upgrade`; the steps check what is already done. Coming from 0.10.0
or earlier, the upgrade also removes follows that were stored twice and, on
MySQL and MariaDB, rebuilds the two largest post tables. The details and
timings are in [Running a large instance](Admin.md#running-a-large-instance).

## After the upgrade

1. **Run `occ social:check:install`.** It runs the setup checks and only
   reads; it exits with `1` if one of them reports an error. `--offline`
   skips the checks that go out to the network. It no longer deletes anything
   by itself: removing follows and posts of unknown accounts now needs
   `--repair`.
2. **Look at Administration → Overview.** The setup checks whose name starts
   with "Aloha Social:" explain what is missing and link to
   [the setup checks](Admin.md#the-setup-checks). The ones added since 0.24.1
   are *client API*, *HTTPS behind the proxy*, *memory cache*, *video
   conversion*, *index repairs*, *table growth*, *ready to be public* and
   *Bluesky*. A warning there does not stop the app from working.
3. **Look at Administration → Aloha Social.** *Needs attention* on the
   Overview lists what is waiting, and *Server → Background jobs* shows when
   each of the app's jobs last ran. A job missing from that list means the
   migrations did not run.
4. **Let the background jobs catch up.** For a while after the upgrade, cron
   works through the posts stored by the older version: it fills the
   timeline and hashtag indexes, builds the search index, cleans stored text
   again with the current HTML sanitizer, and builds the hashtag trends. Each
   job takes a limited batch per run and stops when it is done. Until then,
   searching posts only reaches back as far as `search_window_days` (365
   days), and older posts load a little slower. Nothing needs to be done other
   than keeping cron running. A post that cannot be processed is skipped and
   counted by the *index repairs* check; see
   [Posts the index repairs skipped](Admin.md#posts-the-index-repairs-skipped).
5. **Optional processes.** `occ social:worker` delivers posts faster on a busy
   instance, and `occ social:mastodon:stream` serves live updates to Mastodon
   apps. Bluesky is off until an administrator switches it on, and it needs
   more processes and web server rules; see [Bluesky](Admin.md#bluesky).

### Commands and scripts

- The debugging commands moved under `social:debug:` (for example
  `social:note:create` is now `social:debug:note:create`). The old names still
  work, but are hidden from `occ list`. See
  [Former names](OCC-Commands.md#former-names).
- `social:check:install` only reads unless `--repair` is given (see above).
- `social:account:delete` and `social:domain:purge` ask for confirmation. With
  `--no-interaction` they need `--force`.
- The old `POST /api/v1/post` route is gone; use `POST /api/v1/statuses`.

### Contact with other servers

Searching for people now also asks the public directories of a few other
servers, sending them the search text. To search only this server, open
**Administration → Aloha Social → Server → Advanced settings → Searching for
people**, switch **Choose which servers are asked** on and leave the list empty. See
[Aloha Directory](Admin.md#aloha-directory).

A server where anybody can sign up is to be listed in the Aloha Directory unless
you switch that off. Nothing is sent before you have filled in the profile the
directory needs. To rule it out, set
`occ config:app:set social directory_advertise --value=0`.

## What users will notice

- **The name.** The app is called Aloha Social, and its entry in the
  Nextcloud top bar is called "Aloha". The address is the same.
- **Numbers are hidden.** By default nobody sees how many favorites, boosts or
  replies a post has, in the web interface or in phone apps, and the web
  interface does not show other people's follower counts. Each person can show
  them again under **Settings → Reading → Favorites and followers → Show the
  numbers**.
- **Phone apps may ask to sign in again.** An app not used for 90 days is
  signed out after the upgrade, and an app that signed in more than a year ago
  is asked to sign in once more. After that, apps that support it renew their
  sign-in by themselves. Apps only connect once the web server rules are in
  place.
- **Videos.** With ffmpeg installed, a new post with a video is sent to other
  servers once the video has been converted, at most about ten minutes later.
- **Coming from 0.24.1:** the Portfolio page is gone. A published portfolio
  address stops working; the photos and collections stay. The weekly recap
  is now on the Statistics page instead of in the feed, and the *Looking
  back* setting is gone.
- **Coming from 0.10.0 or earlier:** almost every part of the app is new or
  changed. The [User Guide](User-Guide.md) describes it as it is now.
