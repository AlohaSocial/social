# Administering Aloha Social

What an administrator has to set up, what they can change, and what tells them
something is wrong. For the routes behind the settings page see
[API.md](API.md), for the commands [OCC-Commands.md](OCC-Commands.md), and for
how the pieces fit together [Architecture.md](Architecture.md). Updating an
existing installation, from Social 0.24 or an older Nextcloud Social, is in
[Upgrading.md](Upgrading.md).

---

## The set-up guide

Open Aloha Social as an administrator. The first screen asks for the address of
this server and shows the address people here will have, such as
`@frank@example.org`. Nothing is stored until you confirm it. **Test** asks from
this server whether both addresses lead here:

- **The address of this server**, such as `https://cloud.example.org`. The test
  also finds missing pretty URLs and a redirect to another address.
- **The domain of the accounts**, if it should be another one, such as
  `example.org`. The guide shows the two rules its web server needs. See
  [Accounts on another domain than Nextcloud](#accounts-on-another-domain-than-nextcloud).

Both are permanent, because other servers keep them. A failed test does not stop
you: some networks do not let a server reach its own public address. You then
have to confirm that you want to go on.

After that the guide goes on under **Administration → Aloha Social → Set-up
guide**. Each step runs its own test and is done only when the test passed:

| Step | What is tested |
| --- | --- |
| Address and accounts | see above |
| Other servers find the accounts | a WebFinger question to the account domain comes back here |
| Background jobs | cron ran in the last 15 minutes; the guide shows the crontab line for this server |
| Mastodon apps | `/api/v1/instance` answers at the root of the domain; the guide writes the rules for your web server, if your Nextcloud needs any |
| Fast delivery and live updates | both services run |
| Contact and rules | both are filled in |
| Test message | a direct message to your account on another server is accepted there, and a reply or a like comes back |
| Bluesky | it is switched on and its checks pass |

The first three are needed. The others can be skipped and done later. You can
leave the guide at any time and take it up again.

**The rules for the web server** are filled in for this server: its domain, its
folder, and the address on this machine that answers as this Nextcloud over
plain HTTP. The guide recognises Apache, nginx, Caddy, Nginx Proxy Manager and
Nextcloud AIO, and you can switch to another one. Without such an address the
guide also shows how to add one.

**The test message** shows both directions. Another server asks this one for the
sender's key before it accepts a message, so *accepted* already means that it
can reach you.

## Before it federates

Aloha Social is a fediverse server that happens to live inside Nextcloud, so the
things it needs are the things any fediverse server needs: a stable public
address, a `.well-known` answer, and a cron that runs.

**A stable address.** The first time an administrator opens Aloha Social, it
shows the address it would build every id from and stores nothing until they
confirm it: `overwrite.cli.url`, followed by `/index.php` unless pretty URLs
are on, or the address of the page itself when `overwrite.cli.url` is not set.
The confirmed address becomes `cloud_url`, `social_url` (that address followed
by `/apps/social/`) is derived from it, and every account id, post id and
WebFinger answer is built from those copies. Set `overwrite.cli.url` — and get
it right — before anyone opens Aloha Social; changing the server's address
afterwards is the single most expensive mistake available here, because the old
address is inside every id already federated. See
[*the address Aloha Social is set up for*](#the-address-aloha-social-is-set-up-for).

The setup screen refuses an address other servers cannot reach or will not
trust: `http://`, `localhost` and other loopback names, a bare IP address, and
anything with `/index.php` in it. A test instance that needs one of those ticks
**Use this address anyway**; `occ social:reset --uri=… --allow-unsafe-uri` is
the same override on the command line. Something that is not an absolute
`http(s)` address with a host is refused either way. Once an address is stored,
the setup screen's endpoint refuses to change it (409): only
`occ social:reset --uri=…` can, because it deletes everything built from the
old one. A scripted test install can set
`occ config:app:set social cloud_url --value=…` before anybody opens the app,
which skips these checks.

Somebody who is not an administrator and opens the app before it is set up is
told to ask an administrator. Every administrator then gets one Nextcloud
notification saying the app is waiting to be set up (once, not once per
visitor; `setup_admins_notified` records it), and it is taken down when the
address is confirmed.

**`.well-known` redirects.** Another server looking for `@alice@example.com`
asks `https://example.com/.well-known/webfinger`. Nextcloud serves that from
`/index.php/.well-known/webfinger`, and the redirect from the domain root is
something the web server has to do; Nextcloud's
[documented redirects](https://docs.nextcloud.com/server/latest/go.php?to=admin-setup-well-known-URL)
are exactly the ones needed. Without them nobody outside can find an account
here, however well everything inside works.

**Pretty URLs.** An instance reachable only at
`https://example.com/index.php/apps/social/...` federates under ids with
`index.php` in them, which some peers handle poorly, so the setup screen asks
for an address without it. Turn `.htaccess`-based URL rewriting on before
opening Aloha Social for the first time. An instance set up with `/index.php`
before that can turn pretty URLs on later: its ids keep resolving, and the
address check treats the two forms as the same address.

**Behind a reverse proxy**, set `trusted_proxies` and `overwritehost`,
`overwriteprotocol` and `overwrite.cli.url` as the Nextcloud documentation
describes. Aloha Social signs its outbound requests over the `Host` and `Date`
headers and verifies the signatures on what arrives, so a proxy that rewrites
the host without Nextcloud knowing produces signature failures on both sides
that look like nothing else.

**Cron.** Background jobs must be set to *Cron* (system cron), not *AJAX* and
not *Webcron*. Everything this instance sends leaves through `Cron\Queue`,
which runs every 12 minutes; with AJAX jobs, delivery happens only when
somebody happens to load a page, and on a quiet instance that can be hours.
Both run a single job per request. The setup check warns about either.
See [*the delivery job has not run*](#the-delivery-job-has-not-run).

**Outbound HTTP.** The server must be able to reach the rest of the fediverse
over HTTPS. Requests to local and private addresses are refused unless
Nextcloud's `allow_local_remote_servers` is on, which is a development setting
and not one to carry into production. A host is resolved once, every address
it answers with is checked, and the request — and each redirect it follows —
is sent to exactly those addresses.

**Coming from Nextcloud Social before 0.6** is not supported. Those releases
kept their data in `social_a2_*` (0.2) and `social_3_*` (0.3 to 0.5) tables
that nothing since reads; the upgrade drops them, and what was in them is not
carried over.

---

## The setup checks

Aloha Social registers its own checks in **Administration → Overview**, beside
Nextcloud's own. They are the things that break federation, or stop clients
connecting, without anything else saying so, and each links back to this page.

**`occ social:doctor` runs all of them at once**, the worst first, and so does
**Administration → Aloha Social → Health**. `--fix`, or **Repair** on the page,
repairs what is safe to repair: missing background jobs, lost upgrade jobs,
interrupted deliveries, stopped services. It deletes nothing and changes no
setting. `--report`, or **Create a support report**, writes a text for a bug
report, with versions, checks and queues and without names, addresses or
folders.

`occ social:check:install` runs the same classes (`lib/SetupChecks/`), except
the two named below, prints each with its severity and exits `1` if any of them reports an error, so
a deployment script can run it. It changes nothing unless `--repair` is given.
`--offline` leaves out the ones that go out on the network. The checks of the
upload size and the memory cache are only on the page, because the command line
has PHP settings of its own.

**Aloha Social: Aloha Directory.** On a server that is to be listed in the
[Aloha Directory](#aloha-directory), which is the default while anybody can
sign up, what the directory still needs before it can be. Information only.

**Aloha Social: upload size.** Whether PHP will accept the uploads this app promises
to. PHP's `upload_max_filesize` and `post_max_size` are enforced before a byte
reaches this app's code, so `/api/v1/instance` and `/api/v2/instance` advertise
`image_size_limit` and `video_size_limit` as the smaller of the app's own
(`max_size`, `max_video_size`) and PHP's. When PHP's is the smaller, every
client is held to it: an upload over it is refused with a 422 naming the limit
(`the file is larger than this server accepts (2 MB)`), and a warning in the
Nextcloud log names the setting it went over. To let the app's own ceiling
apply, raise both PHP values; see
[Raising the upload limit](#raising-the-upload-limit).

**Aloha Social: video conversion.** Whether the videos posted here will play
anywhere else. A warning when **ffmpeg is missing**: iPhone `.mov` videos and
HEVC videos are then stored and sent as they were uploaded, and will not play
on other servers — Pixelfed refuses anything that is not an MP4 — or in Chrome
and Firefox. Information, not a warning, when ffmpeg is there and
`video_transcode` has been switched off, because that is a decision. See
[Videos do not play elsewhere](#videos-do-not-play-elsewhere).

**Aloha Social: reachable by other servers.** Whether the strict peers will talk to
this instance at all. Federation does not fail all at once: a plain-HTTP
instance, or one on a private address, federates happily with a permissive
server and is refused at the first gate by a strict one. The strictest in
common use is **Pixelfed**, which is also the network a photo server most wants
to reach — it refuses any peer that is not HTTPS on a publicly resolvable name,
before it checks a signature, from its inbox, its delivery and its actor fetch,
with nothing to configure. This is expected on a development or intranet
instance and is a warning rather than an error. The check asks the server's own
DNS. On a home network that often gives the local address, while public DNS
gives a public one. The check then shows information instead of a warning: use a
public DNS service to check that the name has a public address.

**Aloha Social: client API.** Whether a Mastodon app can reach this instance at all.
See below — this is the one check that is about apps rather than about
federation, and it is a warning rather than an error, because everything else
works without it.

**Aloha Social: index repairs.** Whether the two repair jobs that walk the
posts stored by an older version got past every one of them. `Cron\Index`
gives each post its timeline and hashtag rows and `Cron\SearchIndex` puts its
words into the content search; a post that keeps failing is passed over rather
than holding every post after it back, and this check counts what was passed
over. See [Posts the index repairs skipped](#posts-the-index-repairs-skipped).
While a backfill an upgrade queued is still under way (`search_index_ready`,
`stream_author_hosts_filled` or `thread_roots_direct_filled` is not `1`) it says so,
as information only: it goes on with every cron run.

**Aloha Social: table growth.** A warning when retention is off and the post
tables have grown past the size where that starts to cost: more than a million
posts, or about thirty million words in the search index. See
[The post tables keep growing](#the-post-tables-keep-growing).

**Aloha Social: international domain names.** Whether this version of Nextcloud
can connect to servers whose domain name has characters such as `ü` or `é`.
Information, not a warning: it concerns few servers. See
[Servers with an international domain name](#servers-with-an-international-domain-name).

**Aloha Social: account keys.** Whether the keys of the accounts open with the
`secret` in `config.php`: an error when they do not, which is what a database
restored beside another secret looks like. Information until an administrator
confirms under **Health** that `config.php` is backed up, and again when the
secret changes. See [Backup and restore](#backup-and-restore).

**Aloha Social: ready to be public.** Whether a server that faces the public
says who runs it and on what terms. See [Ready to be public](#ready-to-be-public).

### Ready to be public

A server that people can sign up to, or whose posts reach other servers, should
say who to contact, what its rules are, and link a privacy policy and a legal
notice: people deciding whether to join look for them, the **About this
server** page and every Mastodon client show them, and a moderator points at
the rules. The check names whichever of the four is missing:

- **a contact** — a contact address or a contact account (either is enough),
  under **Administration → Aloha Social → About this server**, or
  `occ config:app:set social contact_email --value …`;
- **server rules** — in the same **About this server** section;
- **a privacy policy link** and **a legal notice link** — Nextcloud's own,
  under **Administration → Theming**, which the **About this server** section
  shows and links to.

The check says it in whole sentences, one per missing item, and names only the
places that hold what is missing.

It is a **warning** while people without a Nextcloud account may sign up
(`external_enabled`), **information** while the server only federates (on
Bluesky, or on the fediverse unless the allow list is empty), and quiet on a
server that does neither, or once all four are set. The same finding is a line
in **Needs attention** on the Aloha Social administration page, with the same
weight, linking to **About this server**, which lists what is missing a
sentence per item.

### Mastodon apps cannot connect

A Mastodon app is given a domain and builds `https://<domain>/api/v1/...` from
it. Not one of them accepts a path, and Aloha Social's routes live under
`/index.php/apps/social`, so out of the box adding this instance to an app
fails at its first request with nothing in the log to show for it. The web
interface and federation with other servers are unaffected.

Whether you have to do something about it depends on your Nextcloud. If it lets
the app answer at the root of the domain, no rules are needed: see
[Without rules in the web server](#without-rules-in-the-web-server). Aloha
Social finds out by itself, and only shows rules where they are needed.

Otherwise, what to paste depends on your setup:

- **Nextcloud AIO:** see [Mastodon apps on Nextcloud AIO](#mastodon-apps-on-nextcloud-aio).
- **nginx:** [`nginx-social-root.conf`](../contrib/webserver/nginx-social-root.conf).
- **Apache:** the rules below, or
  [`apache-social-root.conf`](../contrib/webserver/apache-social-root.conf).

An administrator opening Aloha Social sees this at the top of the app, with the
Apache rules to copy (on AIO, a link to its section), until the web server
answers; it is the same check as
in **Administration → Overview**, and it goes quiet within five minutes of the
rules being in place.

Nextcloud only lets a short list of apps claim URLs at the root of the domain.
Where Aloha Social is not on it, this has to be done in the web server. Ready-made
rules are in [`contrib/webserver/`](../contrib/webserver): include
`apache-social-root.conf` from the `<VirtualHost>` that serves Nextcloud, or
`nginx-social-root.conf` from its `server` block, and reload. For Apache that
is:

```apache
ProxyPreserveHost On
RequestHeader set X-Forwarded-Proto "https"

RewriteEngine On
RewriteRule ^/?api/(.*)$   http://127.0.0.1/index.php/apps/social/api/$1   [P,QSA,L]
RewriteRule ^/?oauth/(.*)$ http://127.0.0.1/index.php/apps/social/oauth/$1 [P,QSA,L]
RewriteRule ^/?\.well-known/host-meta$ http://127.0.0.1/index.php/.well-known/host-meta [P,QSA,L]
RewriteRule ^/?\.well-known/oauth-authorization-server$ http://127.0.0.1/index.php/apps/social/.well-known/oauth-authorization-server [P,QSA,L]
RewriteRule ^/?\.well-known/oauth-protected-resource$ http://127.0.0.1/index.php/apps/social/.well-known/oauth-protected-resource [P,QSA,L]
```

`mod_proxy`, `mod_proxy_http`, `mod_rewrite` and `mod_headers` have to be enabled. This cannot
go in an `.htaccess` file, because `ProxyPreserveHost` is not allowed there and
without it the app is handed `Host: 127.0.0.1` and refuses the request as an
untrusted domain.

**Check what `127.0.0.1:80` actually serves.** These rules proxy to plain HTTP
on the loopback address, which only works if something there serves *this*
Nextcloud. A server whose virtual hosts are all on `:443` — what a
certbot-managed config looks like once the HTTP ones have been commented out —
has no `:80` virtual host for the domain at all, so the request falls through
to the main server and its `DocumentRoot`, and every proxied request answers
404 from there.

That 404 is indistinguishable from having no rules at all, which is the trap:
the rules are correct, they fire, and the warning stays up. The way to tell them
apart is that an Apache error page names the port it came from —

```
/api/v1/instance  →  "Server at example.com Port 80"    the rules fired, the target is wrong
/login            →  "Server at example.com Port 443"   served by the HTTPS vhost itself
```

— and `apachectl -S` will show no `*:80` section. The app says which of the two
it is as well: the warning carries what the probe got back.

The fix is to give the proxy something to land on. A loopback-only listener
keeps plain HTTP off the public interface:

```apache
Listen 127.0.0.1:8081

<VirtualHost 127.0.0.1:8081>
    ServerName example.com
    DocumentRoot /path/to/nextcloud
    <Directory /path/to/nextcloud>
        Options FollowSymLinks
        AllowOverride All
        Require ip 127.0.0.1
    </Directory>
</VirtualHost>
```

then point the three rules at `http://127.0.0.1:8081` instead. `AllowOverride
All` is not optional here: Nextcloud's own `.htaccess` is what hands the
`Authorization` header to PHP, so without it the client API answers *the
access_token was revoked* for every signed-in request — see below.

They map three things onto the app:

| Path | Why |
| --- | --- |
| `/api/…` | every client call, from `/api/v1/instance` onwards |
| `/oauth/…` | registering the app, the consent screen, the token |
| `/.well-known/host-meta` | some clients ask for it before anything else |
| `/.well-known/oauth-authorization-server` | RFC 8414 discovery; a Mastodon 4.3 client asks for it before it registers anything, and reads a 404 as "not a server I can sign in to" |
| `/.well-known/oauth-protected-resource` | OAuth-capable Bluesky clients ask which authorization server accounts here use; the authorization-server document describes AT Protocol OAuth alongside the separate Mastodon OAuth API |

**Use an internal rewrite, not a redirect.** Nextcloud routes on the address
the request arrived at, so a plain internal rewrite to `/index.php/apps/social`
reaches PHP but not the route, and answers 404. Sending a redirect instead does
reach the route, but many HTTP clients drop the `Authorization` header when
they follow one, so every signed-in request then answers 401. The Apache rules
therefore proxy internally (`mod_proxy`, `mod_proxy_http` and `ProxyPreserveHost
On`), which keeps both the address and the header.

Apache also has to hand the `Authorization` header to PHP. Nextcloud's own
`.htaccess` does that, but only where `AllowOverride` lets it be read; with
`AllowOverride None` the rule never runs and every request from a signed-in app
answers `the access_token was revoked`. The shipped rules set it themselves for
the same reason.

**The discovery document describes the addresses it was reached at.** RFC 8414
requires the `issuer` in `/.well-known/oauth-authorization-server` to be the URL
the document was fetched from, minus the well-known suffix. A client that asks
the domain root and is told the issuer is `https://cloud.example/index.php/apps/social/`
has been handed a mismatch and rejects it — before it opens a browser, so
nothing here sees it fail. So while the rewrite is working, the document
advertises the root addresses the client used; where it is not, it advertises
the app's own, which is the only reachable answer. Which of the two it is comes
from the check below, read from its cache — an internal proxy hands PHP the app
path either way, so the request itself cannot say. Only where Nextcloud was
asked at the root itself, without rules, does the request say so.

**`X-Forwarded-Proto` is not optional.** `mod_proxy` sends `X-Forwarded-For` and
`X-Forwarded-Host` by itself and stops there, and the rules above proxy to plain
HTTP — so without that header Nextcloud believes every proxied request arrived
over `http` and builds every absolute URL it answers with accordingly. A client
is then handed `http://` addresses for avatars, posts and the instance
thumbnail, on a site that is `https`. An **iOS client refuses them outright**
(App Transport Security), and its sign-in stops dead after registering the app,
with nothing in any log to show for it. The nginx rules set the equivalent
(`proxy_set_header X-Forwarded-Proto $scheme`) and always did.

The symptom is visible without a client: `/api/v2/instance` fetched through the
root answers a `thumbnail.url` beginning `http://`, where the same document
fetched at `/index.php/apps/social/api/v2/instance` begins `https://`.

**Add `127.0.0.1` to `trusted_proxies`.** Client requests reach PHP from the
proxy afterwards, so without it every app in the world shares one address for
rate limiting, brute-force protection and the log — one client tripping a limit
locks out all of them. The real address arrives in `X-Forwarded-For`, which
Apache's `mod_proxy` sends by itself and the nginx rules set explicitly.

The check probes `/api/v1/instance` at the address Aloha Social is configured for,
then at the host the request came in on, then at the server's base URL, and
reads the answer rather than only its status, so a login page or a catch-all
`index` at the root does not pass for a client API. A success is remembered for
an hour and a failure for five minutes.

### Without rules in the web server

A Nextcloud with
[nextcloud/server#68840](https://github.com/nextcloud/server/pull/68840) lets
Aloha Social answer at the root of the domain. Mastodon apps then connect
without any rules for `/api/`, `/oauth/`, `/xrpc/` and the documents below
`/.well-known/`, and Aloha Social no longer shows them. Two things are needed:

- **Addresses without `index.php`** (pretty URLs). On Apache, run this in the
  folder of Nextcloud, as the user of the web server:

  ```
  php occ config:system:set htaccess.RewriteBase --value=/
  php occ maintenance:update:htaccess
  ```

  Apache has to read Nextcloud's `.htaccess` for that (`AllowOverride All`) and
  needs `mod_rewrite` and `mod_env`. The nginx configuration in the Nextcloud
  documentation already does it.
- **Nextcloud at the root of its domain.** In a folder, such as
  `https://example.com/nextcloud`, it cannot answer at the root, and the rules
  are still needed.

If the warning stays although pretty URLs are on, something in front of
Nextcloud takes `/api/` for itself.

Rules that are already in place keep working. You can remove the ones that lead
to `/index.php/apps/social`. Keep the ones for the live updates
(`/api/v1/streaming`) and for Bluesky (`com.atproto.sync.subscribeRepos` and
the handles): they lead to services beside Nextcloud, or to other host names.

On any other Nextcloud nothing changes: the app stays below
`/index.php/apps/social`, and the rules lead there.

### Mastodon apps on Nextcloud AIO

If your Nextcloud
[answers apps itself](#without-rules-in-the-web-server), you do not need this
section.

The Aloha Social website, federation and Aloha Social's own apps (Android, Apple,
desktop and command line) work on every AIO. You do not need to change anything
for them.

Other Mastodon apps, such as Tusky or Ivory, need extra rules in the web server.
AIO always has a container called *Apache & Caddy*. That is its own web server,
and you cannot add rules to it. So it depends on what you have in front of AIO:

- **Nothing (the default).** Other Mastodon apps cannot connect. Use the Aloha
  Social apps, wait for support in AIO, or
  [set up your own reverse proxy](https://github.com/nextcloud/all-in-one/blob/main/reverse-proxy.md).
- **The *Caddy with geoblocking* community container.** This does not help: it
  cannot change the rules for Nextcloud either.
- **Your own reverse proxy**, which you installed and set up outside AIO. Paste
  the rules below into its configuration.

In the examples, replace `cloud.example.com` with your domain. Replace
`localhost:11000` or `127.0.0.1:11000` with the address your proxy already uses
for AIO.

**Your own Caddy** (not the one inside AIO). Replace the block for your domain in
the `Caddyfile`, then reload Caddy:

```
https://cloud.example.com:443 {
    @social path /api/* /oauth/* /.well-known/oauth-authorization-server
    rewrite @social /index.php/apps/social{uri}
    reverse_proxy localhost:11000
}
```

If your block has other lines, keep them and only add the `@social` and
`rewrite` lines.

**nginx.** Add this above `location / {`, then reload nginx. In Nginx Proxy
Manager, paste it in the *Advanced* tab of the proxy host:

```nginx
location ~ ^/(api/|oauth/|\.well-known/oauth-authorization-server$) {
    rewrite ^(.*)$ /index.php/apps/social$1 break;
    proxy_pass http://127.0.0.1:11000;
    proxy_http_version 1.1;
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-Host $host;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header X-Forwarded-For $remote_addr;
}
```

**Apache.** Add this above the line that starts with `ProxyPass / `, then reload
Apache:

```apache
ProxyPass /api/ http://localhost:11000/index.php/apps/social/api/ nocanon
ProxyPass /oauth/ http://localhost:11000/index.php/apps/social/oauth/ nocanon
ProxyPass /.well-known/oauth-authorization-server http://localhost:11000/index.php/apps/social/.well-known/oauth-authorization-server
```

**Test it.** Open `https://cloud.example.com/api/v1/instance` in your browser. You
should see a page of data that starts with `{"uri":`. The warning in Aloha Social
disappears within five minutes.

**Live updates** do not work on AIO yet. Apps check for new posts regularly
instead. Do not run `occ social:mastodon:stream` on AIO.

**Bluesky** does not work on AIO yet. It also needs a service that is always
running and a certificate for every account name.

### WebFinger does not answer

Nothing answers `/.well-known/webfinger` for an account of this instance, so no
other server can find anybody here — searches for a local account fail
everywhere else, and follows from outside never arrive.

WebFinger requires a resource to look up (RFC 7033 §4.2). Opening the endpoint
without a query correctly returns HTTP 400 and does not indicate a federation
failure. Test it with an existing public account at your configured Social
address instead, for example:

```bash
curl -i --get --data-urlencode 'resource=acct:alice@example.org' \
  'https://example.org/.well-known/webfinger'
```

Replace the example username and domain with your own. A successful response is
HTTP 200 and a JRD document containing the account's subject and ActivityPub
actor link; an unknown account may return HTTP 404.

Two quite different causes, and the check cannot tell them apart from outside:

1. The redirects are missing. Add the
   [documented ones](https://docs.nextcloud.com/server/latest/go.php?to=admin-setup-well-known-URL)
   and reload the web server.
2. Aloha Social is set up for a different address than the one the request arrives
   on, so it answers for a host nobody asks about. The next check is about
   that.

The probe is tried at the address Aloha Social is configured for, then at the host
the request came in on, then at the server's base URL, and a success is
remembered for an hour. If the instance uses a certificate the server itself
does not trust — a private CA during setup — set `social.checkssl` to `false`
in `config.php` to stop the probe verifying it. That switch is for the probe
only, not for federation.

### Accounts on another domain than Nextcloud

Accounts can be named after `example.org` while Nextcloud runs on
`cloud.example.org`: that is what the app setting `social_address` is for. See
what is set, where empty means that accounts use the Nextcloud host:

```bash
occ config:app:get social social_address
```

Other servers then look accounts up on `example.org`, so its web server has to
send two kinds of address on to Nextcloud. For nginx:

```nginx
location = /.well-known/webfinger {
    return 301 https://cloud.example.org$request_uri;
}
# the profile link Nextcloud shows for a fediverse address
location ~ ^/@[^/]+$ {
    return 302 https://cloud.example.org/apps/social$request_uri;
}
```

The setup check warns when `example.org` does not answer. It asks from this
server: if `example.org` resolves to a local address here, the check cannot reach
it although others can.

Decide on this before the first account exists. An account's handle changes with
the setting, and other servers keep the old one until they look it up again. To
name accounts after the Nextcloud host again, delete the setting:

```bash
occ config:app:delete social social_address
```

In the web server's log, a request for `example.org@cloud.example.org` is
normal: it is another server checking the account Aloha Social itself signs its
requests with, which is named after the domain.

### The address Aloha Social is set up for

Aloha Social builds every id from its stored `cloud_url` and the server now reports
something else. Accounts here cannot be found under the address the server
advertises, and every new post carries an id that resolves nowhere.

To see the two values:

```bash
occ config:app:get social cloud_url
occ config:system:get overwrite.cli.url
```

The same check compares the scheme, host and port of `social_url` — the base
the ids are actually minted from — with `cloud_url`. They can only disagree on
an instance set up by an earlier version, which took `social_url` from the
first request that opened the app: an internal hostname, or `http` behind a
proxy that does not pass the scheme on. If nothing has federated yet,
`occ config:app:delete social social_url` and it is derived from `cloud_url`
the next time the app is opened; otherwise start over with that address, under
**Server → Tools → Start over** or with `occ social:reset --uri=<address>`.

Aloha Social reports the mismatch and will not correct it, because the stored address
is inside every id already written. Either point `overwrite.cli.url` back at
the address Aloha Social knows, or accept the rename and start over under
**Server → Tools → Start over** (`occ social:reset --uri=<new address>`), **which deletes everything Aloha Social holds** — every post,
follow and cached account, local and remote alike.

An address with and without `/index.php` is the same address here. An instance
set up as `https://example.com/index.php` that turns pretty URLs on later is
not reported: Nextcloud still answers every id that has `/index.php` in it, so
there is nothing to reset.

### The delivery job has not run

`Cron\Queue` is the send job. It is meant to run every 12 minutes; the check
warns once an hour has passed without it, and errors if the job is not
registered at all (disabling and re-enabling the app registers it again).
Installing or updating the app registers the job anew, so the hour then counts
from that moment.

Nothing posted here leaves the server while it is not running, and nobody is
told: the author sees their post in their own timeline and nowhere else. Check
that background jobs are set to Cron (the check warns while they are set to
AJAX or Webcron, even if the job has just run), that the system cron is
actually running `cron.php`, and that no other job is monopolising the runs.

### Deliveries are stuck

Two things in the outbound queue do not move on their own: a delivery the drain
has given up on after every retry (16 attempts over a widening delay, the last
gap fourteen hours), and one it should have come back for a day ago and has
not. The first usually means an instance that is gone or refusing us; the
second means the drain is not draining.

```bash
occ social:queue:status                  # the same summary the settings page shows
occ social:queue:retry --min-tries 16    # give the abandoned ones the full run again
occ social:queue:retry --flush --min-tries 16   # or drop them, for a peer that is gone
```

The **Deliveries** section of the Aloha Social settings names the instances
the failures are stacked against, with the highest attempt count so far and
when each was last tried. Each instance given up on has a **Retry deliveries**
button for an administrator (not a delegate): once the reason is fixed, it does
what `occ social:queue:retry --instance HOST --force` does — every delivery to
that host that has failed at least once, the abandoned ones included, goes back
on standby with its attempts reset, at most 500 a press — and says how many it
queued. It is limited to twenty presses an hour per administrator.

### Mastodon app sign-ins after an upgrade

Refresh tokens came with a lower limit on how long an unused Mastodon app
stays signed in: 90 days (`token_idle_days`) instead of 355. Tokens issued before
the upgrade keep working, with two differences: an app nobody has used for 90
days is signed out by the first background run after the upgrade, and an app
that held a token from before has no refresh token, so when `token_max_days`
ends — a year after the grant, as before — it asks the person to sign in once
more and receives one with the new token. To keep the old idle limit for a
while, set `token_idle_days` to `355` before upgrading.

### Stored posts and bios after an upgrade

Post bodies and the bios of cached accounts are stored already cleaned by the
HTML sanitizer and stamped with its version, so reading them does not run it
again. Text stored by an older version, or under the other HTML parser (PHP
8.3 against 8.4 and later), is cleaned on every read as before until
`Cron\Resanitize` has rewritten it: every five minutes it takes up to 10,000
posts and as many bios, walking each table once from a cursor in the app
settings, and does nothing once both walks have reached the end. A row it
cannot rewrite is logged (`cannot bring a stored text up to the current
sanitizer`) and passed over; it still reads correctly, only slower.

### Reading posts without their wire object

A timeline reads a post's emoji and the counts its server stated from a small
digest stored beside the post rather than from the whole ActivityPub document
it arrived as. Posts stored before the digest existed are read from the
document as before until `Cron\SourceDigests` has given them one: every five
minutes it takes up to 10,000 posts, walking the table once from a cursor in the
app settings (`source_digest_walk`, `done` once finished). It starts only after
the `BackfillStreamPostFields` repair step has run on the instance. A row it
cannot write is logged (`cannot digest the source of a stored post`) and passed
over; it still reads correctly, only slower.

### Hashtag trends after an upgrade

The trending hashtags are counted from hourly tallies per hashtag rather than
from every post of the last ten days. The first background run after the
upgrade that introduced them builds the tallies of the current ten days in one
pass, which costs what a single trends update used to cost; every later run
recounts only the hours that changed. Nothing needs doing, and the trends read
the same numbers as before.

### Posts the index repairs skipped

Two background jobs walk the posts an older version stored, oldest first, from
a cursor kept in the app settings: `Cron\Index` writes the timeline and hashtag
side rows of posts that lack them, and `Cron\SearchIndex` (queued once by the
upgrade that added the word index) adds the words of every older post to the
content search. A post that one of them cannot read — a malformed row, a type
this version does not know — would otherwise fail on every run and hold the
cursor, and with it every post after it, for good. So a post that has failed
five passes of the timeline repair is skipped, and a chunk the search backfill
fails twice is indexed one post at a time until the one that fails is found and
skipped. Each skip is a warning in the Nextcloud log — `skipping stream` with
the post's primary key and type, `skipping post` with its nid — carrying the
error that stopped it, and this check counts them (`index_skipped`,
`search_index_skipped`).

A skipped post is still in the database and still served where it is read by
its own id; what it lost is its place in the timelines or in the search. Fix or
delete the row the log names. Then, under **Server → Tools → Database**,
**Rebuild the timelines** (`occ social:check:install --index --force`) rebuilds
the side rows of everything, and **Rebuild the search**
(`occ social:search:rebuild`) has the background jobs index every post again
and sets both counters back to zero.

### The post tables keep growing

Retention is off unless an administrator turns it on (`retention_days`, `0` by
default), and that default is deliberate: deleting what other servers sent is a
decision about the instance, not a tuning knob. Without it, `social_stream`,
its recipient rows (`social_stream_dest`, one per recipient), its hashtag rows,
its words (`social_search_term`) and the cached attachments grow with
everything the instance has ever received. The check counts the posts up to a
million (it stops counting there) and reads the word index's highest id, and
warns past either.

```bash
occ config:app:set social retention_days --value 180   # remote posts nobody here touched, after 180 days
occ social:stream:prune --dry-run                      # what the next pass would remove
```

Retention never touches a local post, a direct message, a post somebody here
favorited, boosted, bookmarked or replied to, a post a local post boosts or replies
to, or anything by an account somebody here follows. The cron pass removes up to
5,000 posts a run; `occ social:stream:prune` removes all of them at once. Their
cached media goes with them, and the orphaned-media sweep takes what is left.

### The media cache fills the disk

Every picture and video in a post from another server, every remote
account's avatar and header, and every custom emoji of another server, is
copied into appdata (`appdata_<instanceid>/social/<2-hex>/…`) so it loads
quickly, and so that readers' browsers and apps only ever fetch pictures from
this server. Retention and the
orphaned-media sweep only reach the copies whose post or account goes; the
copies on posts that are kept — everything by an account somebody here follows
— are bounded by the two media cache limits alone. `Cron\MediaSweep` applies
them once a day: copies older than `media_cache_days` (default 30) go, and then
the oldest go until the rest fit in `media_cache_mb` (default 5120, i.e. 5 GiB).
`0` turns either off. Both are on the Storage card, which also shows what the
last run removed. A remote avatar is kept twice: the original, and a thumbnail at most 128 px
across that the web app draws (WebP where PHP's GD can write it); the purge
takes both, and both come back when the avatar is next looked at.

A deleted copy is fetched again from its origin the next time somebody looks at
it, under the same name, so links already handed out keep working; one whose
origin has since deleted it stays missing. Uploads from here are never touched.

Another server's custom emoji is fetched in the background, at most 256 KiB
and only as a PNG, GIF, WebP or JPEG, and shown as text until it is there. Its
row in `social_emoji_remote` (one per server and shortcode, a few hundred bytes)
is kept, as Mastodon keeps them; only its picture is subject to the limits above.
`occ social:domain:purge` removes an instance's emoji with the rest of what it
sent, and `occ social:emoji disable blobcat@spam.example` stops one being shown
here without blocking anything.

```bash
occ social:media:usage                        # what is on disk, uploads and cache apart
occ social:media:purge --dry-run              # what the configured limits would remove now
occ social:media:purge --max-size=2G          # trim to 2 GiB now, oldest first
occ social:media:purge --all                  # empty the cache
```

Do not delete the hash folders by hand: Nextcloud's file cache keeps listing
the files, and nothing marks the rows to be fetched again. Should it have
happened, the next purge marks the rows whose files are gone (it says how many)
and those copies come back on demand.

### No memory cache

Without `memcache.local` or `memcache.distributed` in `config.php`, every cache
Aloha Social asks Nextcloud for is one that forgets each write. Nextcloud's own check
already says a memcache would be faster; this one is there because, for this
app, some of what is lost is protection:

- **Kept in the database instead** (`social_durable_cache`, expired rows
  deleted by `Cron\Cache`): the client API's rate limits (`rate_limit_user`,
  `rate_limit_anon`, one row per caller and window, read and updated on each
  API request; a request already refused is not written), the inbox
  throttle (`inbox_throttle`), the
  records of Linked Data signatures and of signed requests already accepted,
  which are what refuse a replayed activity, the limit on how often an
  unknown signer's key is fetched, the `Idempotency-Key` record that
  keeps a client's retried post from being published twice, the statistics
  page's fifteen-minute copy, and what other servers answered: the network
  figures, other servers' trends and directories, follow suggestions, and
  Bluesky's trends, labelers and app permissions. All of it works; each
  costs a few queries.
- **Always in the database**, memcache or not: the per-server delivery and
  fetch breakers (`social_host_breaker`), which every process and the cron
  share.
- **Not kept at all**: the results of the setup checks, the word lists For
  you compares articles by, and a minute's reuse of a Bluesky name search.

APCu (`memcache.local = \OC\Memcache\APCu`) is enough for all of it on a
single web server; Redis is what several need. With APCu alone each web
server keeps its own copy: behind a load balancer a client gets the API
budget and the inbox throttle once per server, and a replayed activity or a
retried post that reaches another server is not recognised. The check then
says so as information rather than a warning.

### Servers with an international domain name

A profile on a domain such as `schächner.de` does not load ("Could not load
this profile!"), its posts and pictures are missing and nothing is delivered
there, while the server itself answers. The Nextcloud log says `No DNS record
found for cloud.xn--schchner-2za.de`.

The cause is in Nextcloud, not in this app: its HTTP client looked the name up
in Unicode, which DNS does not know, instead of in punycode
([nextcloud/server#53185](https://github.com/nextcloud/server/issues/53185)).

| Nextcloud | Affected | Fixed in |
|---|---|---|
| 34 | up to 34.0.7 | 34.0.8 |
| 35 | up to 35.0.4 | 35.0.5 |
| 36 | no | |

Update Nextcloud to fix it; there is nothing to set in this app. A profile that
failed is asked for again after half a minute, and deliveries that failed go
out with a later run of the send job, for up to three days. Do not turn
`allow_local_remote_servers` on to get around it: that also takes away the
protection against requests into your own network.

### Videos do not play elsewhere

An iPhone records `.mov`; Android phones, and iPhones exporting through some
apps, write **HEVC** inside an `.mp4`. Pixelfed's default `media_types` accepts
`video/mp4` and nothing else and drops the rest the moment it arrives, and
Chrome and Firefox do not play HEVC. Aloha Social converts such videos to H.264 in an
MP4 (`video_transcode`, on by default) — **but only where ffmpeg is installed**.
Install it from the distribution's packages (`apt install ffmpeg`,
`dnf install ffmpeg`, …); ffprobe comes with it, and is what tells an H.264
MP4, which is never re-encoded, from an HEVC one. ffmpeg is also what takes
the container metadata — where and with what a video or a recording was made,
its title, its chapters — off every video and sound file as it is stored, by
copying its streams into a fresh container (whatever `video_transcode` says);
without ffmpeg such a file is stored as it was uploaded. Files stored before
that are rewritten the same way by `occ social:media:strip-metadata` (except
those published on Bluesky, whose bytes a CID names). Pictures have their
metadata taken off by PHP alone. Nextcloud looks for both on the
`PATH` of the PHP process and in the directories `binary_search_paths` in
`config.php` names, only where PHP's `exec` is not disabled, and remembers the
answer for five minutes.

Nothing needs restarting. Videos uploaded before ffmpeg was there are picked up
by the background sweep, one every quarter of an hour, or all at once with
`occ social:media:transcode`. Posts that already went out with the old file are
not sent again. Their poster frames — the still the Videos page and the player
show before anything is played — are made by another background job
(`Cron\VideoPosters`), five videos every quarter of an hour, or all at once
with `occ social:media:posters`.

### Raising the upload limit

A client is told, and held to, the smaller of Aloha Social's own ceilings and
PHP's. PHP's is the smaller of `upload_max_filesize` and `post_max_size`; its
own default is 2 MB and 8 MB. A refused upload leaves a warning in the
Nextcloud log saying which of the two it went over (`file upload refused:
larger than this server accepts, over upload_max_filesize`, or `… the request
body is over post_max_size`).

Raise both, with `post_max_size` a little above `upload_max_filesize` so the
rest of the form fits beside the file, wherever this PHP reads its settings:
the `php.ini` of the PHP-FPM pool or Apache module, a `.user.ini` in
Nextcloud's directory (PHP-FPM, picked up within five minutes), or
`php_value` lines in Nextcloud's `.htaccess` (Apache with `mod_php`). For
videos up to 2 GB:

```ini
upload_max_filesize = 2G
post_max_size = 2050M
```

Restart PHP-FPM or Apache after editing `php.ini`. A reverse proxy or web
server in front has a body limit of its own (`client_max_body_size` in nginx,
`LimitRequestBody` in Apache) that refuses a larger request before PHP sees
it. A refusal there never reaches Nextcloud's log.

---

## Bluesky

Every account on this instance can be a Bluesky account as well: this Nextcloud
is its personal data server (PDS), `alice.<host>` its handle, and a Bluesky
relay reads what it publishes. Nothing is asked of the person; the
administrator switches it on once, on the administration page, after the
requirements below are met. The design and what each phase delivers is in
[docs/Atproto-Compatibility.md](Atproto-Compatibility.md). Once it is on,
`contrib/atproto-live-probe.sh <host> <handle>` checks from outside that the
network can reach everything it needs, and
[docs/Atproto-Live-Test.md](Atproto-Live-Test.md) goes through the rest by hand.

### Bluesky, step by step

Most of it is done on the Bluesky card in Administration settings → Aloha
Social. Only the DNS record, the certificate and the web server rules have to be
set up on the server, because Nextcloud may not change those.
The order matters: the switch refuses while a step before it is missing.
Replace `/var/www/nextcloud` with the folder of your Nextcloud,
`social.example.com` with the *Handle host* and `https://cloud.example.com` with
the *PDS endpoint* that the Bluesky card shows. Both name the same host, unless
accounts are on [another domain than Nextcloud](#accounts-on-another-domain-than-nextcloud).
The requirements below explain each step.

1. **Allow the account addresses.** Every account gets an address of its own,
   such as `alice.social.example.com`. Press "Allow the addresses" on the card
   (press Re-check first if the card shows no checks yet).
2. **Make the account addresses work.** Point the DNS record
   `*.social.example.com` at this server, get a certificate and add the virtual
   host at the end of `contrib/webserver/apache-social-root.conf`. A wildcard
   certificate needs a check through DNS. With only a few accounts, a
   certificate that lists each address is easier. "How to fix" on the card shows
   this command with the addresses of your accounts filled in. Do not run it with
   the example names: the certificate then covers those and not your accounts.
   Run it again with all names when an account is added:

   ```
   sudo certbot certonly --apache --cert-name bluesky-handles -d alice.social.example.com -d bob.social.example.com
   ```
3. **Add the web server rules** for `/xrpc/` from the same folder, and restart
   the web server. If your rules for Mastodon apps use another address than
   `http://127.0.0.1`, such as `http://127.0.0.1:8081`, use that one here too.
   Do not change the `ws://` line.
4. **Start the Bluesky service** with "Start the service" on the card. Nextcloud
   then runs it and starts it again when it stops, which needs background jobs
   to run with cron. A busy server is better served by the systemd unit below.
   The service waits until Bluesky is on.
5. **Test that the web server reaches the service.** See the table below for
   the answers:

   ```
   curl -i https://cloud.example.com/xrpc/com.atproto.sync.subscribeRepos
   ```
6. **Switch Bluesky on** in Administration settings → Aloha Social → Bluesky. If
   it refuses, fix what is listed under "Fix these first", from top to bottom.
7. **Tell Bluesky about this server** with "Tell the relays now" on the same
   page, before the first account is made. Relays only read what happens after
   they have connected.
8. **Put accounts on Bluesky.** An account gets its Bluesky name with its first
   public post. To do it now, use "Put on Bluesky" or "Put all accounts on
   Bluesky" in the list of accounts on the card. The entry in the public
   directory stays there. An account appears on Bluesky within a few minutes.

What the test in step 5 answers:

| Answer | Meaning |
| --- | --- |
| `426 Upgrade Required`, with the text "The service is running" | The web server reaches the service. This is the expected answer, because curl does not ask for a WebSocket connection here. |
| `426` with `UpgradeRequired`, or `501` with `MethodNotImplemented`, in a JSON text | The request reached Nextcloud instead of the service. The `subscribeRepos` rule is missing, or it is below the general `/xrpc/` rule. |
| `502` or `503`, with an error page of the web server | The rule works, but nothing answers behind it. The service is not running, or it uses another port than the rule. |
| `404` | The web server has no rule for `/xrpc/`. |

This shows that the service is reached, not that WebSocket connections work: a
proxy that drops the `Upgrade` header gives the same answer. Once Bluesky is on,
"Web server reaches the Bluesky service" on the card opens a real one. While
Bluesky is off, the service answers a WebSocket connection with `503` and the
text "waits until it is switched on".

What the card says while everything is fine, or nearly:

| Message | What to do |
| --- | --- |
| Under "Checked later, nothing to do now" | Nothing. These need Bluesky to be on, an account or a post. |
| "has not read the account … yet", or "Bluesky does not show the account … yet" | The account existed before the relay connected. The server notices and announces it again by itself. To do it now, press "Announce again" behind the account on the card, or write a public post with it. |
| Bluesky shows "Invalid handle" | Open `https://alice.social.example.com/.well-known/atproto-did`. If it shows a text that starts with `did:plc:`, the next public post corrects the name. If not, the certificate or the virtual host of step 2 is missing. |

### Bluesky requirements

**Requirements**, each a check on the Bluesky card and in the Overview's setup
checks, and the card refuses to switch Bluesky on while one fails. On the card,
"How to fix" behind a failing check, and the (i) behind one that is worth a look,
open what to do about it, with the commands and rules for this server to copy:

- **https** on the instance host. A PDS is reached by relays and apps on the
  public network, and a plain-http one is not a PDS to them; the one exception is
  a development server nobody else talks to.
- **A wildcard host for the handles.** Every account's handle is
  `alice.<host>` and is resolved by `GET https://alice.<host>/.well-known/atproto-did`,
  so a DNS record `*.<host>` must point at this server and the certificate must
  cover it (a Let's Encrypt wildcard needs the DNS-01 challenge). The
  web-server rules for that host are in `contrib/webserver` (the handles block
  at the end of each file).
- **`*.<host>` in `trusted_domains`.** Nextcloud answers a request for a host it
  does not trust with an error page, before the app sees it. "Allow the
  addresses" on the card adds the entry. With a read-only `config.php`, or by
  hand, with the next free number in place of `3`:

  ```
  php occ config:system:set trusted_domains 3 --value='*.social.example.com'
  ```
- **The root rules.** The DID document names the bare host as the PDS, so
  `/xrpc/` has to be served at the root exactly as `/api/` is for Mastodon apps,
  along with `/.well-known/did.json`. The rules are in the same files:

  ```
  RewriteRule ^/?xrpc/com\.atproto\.sync\.subscribeRepos$ ws://127.0.0.1:8787/xrpc/com.atproto.sync.subscribeRepos [P,QSA,L]
  RewriteRule ^/?xrpc/(.*)$ http://127.0.0.1/index.php/apps/social/xrpc/$1 [P,QSA,L]
  RewriteRule ^/?\.well-known/did\.json$ http://127.0.0.1/index.php/apps/social/.well-known/did.json [P,QSA,L]
  ```

  `curl https://<host>/xrpc/_health` answers with the app's version once they
  work. "301 Moved Permanently" means the rules work but `http://127.0.0.1` only
  redirects to https: point them at the address your `/api/` rule uses, or set up
  the loopback listener the file describes.

  Apache needs `mod_proxy_wstunnel` for the first of them; nginx the
  `Upgrade`/`Connection` headers the shipped block sets, and
  `X-Forwarded-For`: without it every relay reaches the daemon from the
  loopback and counts as one address (the daemon logs a warning when it sees
  that).
- **The firehose daemon.** `occ social:atproto:serve` is a long-running process
  that serves the event stream relays subscribe to. It holds at most 256
  connections, 8 from one address (an IPv6 address counts with its /64), and
  answers 503 past that. The address is the connection's peer, or, when the peer
  is the loopback or in the server's `trusted_proxies`, the client its proxy
  names in `X-Forwarded-For`. A connection that has not sent its upgrade request
  within 10 seconds is closed, every subscriber is pinged every 30 seconds and
  closed after two minutes without an answer, a replay from a cursor is sent as
  fast as the relay reads it without holding up anybody else, and one address may
  start 6 replays a minute. A pass that fails, the database gone for a moment, is
  logged and tried again a second later; the process and its connections stay up.
  There are two ways to run it. *From the card:* "Start the service" makes
  Nextcloud start it in the background as the user of the web server, and a
  background job (`Cron\AtprotoServices`) starts it again when it has stopped,
  within one cron run. It is replaced by a fresh one once a day and after an
  update of the app, and "Stop the service" ends it. PHP has to be allowed to
  start programs (`proc_open`), and the PHP command line has to be installed.
  *As a system service*, back within seconds and the better choice on a busy
  server; when it runs, Nextcloud starts nothing beside it.
  Under systemd, as `/etc/systemd/system/aloha-social-bluesky.service`:

  ```
  [Unit]
  Description=Aloha Social Bluesky firehose
  After=network.target mariadb.service

  [Service]
  User=www-data
  WorkingDirectory=/var/www/nextcloud
  ExecStart=/usr/bin/php occ social:atproto:serve --bind 127.0.0.1:8787
  Restart=always
  RestartSec=5

  [Install]
  WantedBy=multi-user.target
  ```

  In a container, the same command under the container's supervisor. The daemon
  reports to the card every fifteen seconds; a report older than a minute shows
  as "not running".
- **The Jetstream listener (optional).** With a Jetstream endpoint set on the
  card (`wss://jetstream2.us-east.bsky.network`, Bluesky's own, or one you run),
  `occ social:atproto:listen` brings the posts of the Bluesky accounts people
  here follow within seconds rather than on the poller's next pass. Nextcloud
  runs it too when the service was started from the card; otherwise it is a
  second unit like the one above, with
  `ExecStart=/usr/bin/php occ social:atproto:listen`. It reports to the card's
  "Reading Bluesky" part every fifteen seconds; without it, the poller does all
  the reading, as before. Where it got to and its reports are kept in the
  database rather than in the app's settings, so they cost the rest of the
  server nothing; a value an older version kept in the settings is moved over
  once.
- **The relays.** The card's "Relays know this server" check asks each
  configured relay how it sees this server: crawled or not, how many of its
  accounts it carries, and whether it throttles or bans it. A relay limits
  how many accounts and events a new server may have; when it throttles,
  the posts of the accounts over the limit do not reach Bluesky, and only
  the relay's operator can raise the limit. It is a warning, never a reason
  the switch refuses.
- **Cron.** The maintenance job (every five minutes) brings Bluesky up to
  date with the last day's public posts — a post the listener missed is
  published, an edit within the grace period is replaced, a deleted post's
  record is removed — resends directory operations, prunes the firehose
  past its window, drops retired keys, announces accounts again that the
  first relay in the list has not heard of, and removes Bluesky posts read here
  that their authors deleted there. The ordinary cron requirement
  covers it.
- **Direct messages (on by default).** The card's chat service
  (`https://api.bsky.chat`, Bluesky's own) is where people's direct messages
  with Bluesky accounts are kept. With it set, a message from somebody on
  Bluesky arrives in the person's Messages here, and one written here to
  somebody on Bluesky is sent there; the sync cron reads each account's
  messages every two minutes while it has any and at least every half hour.
  A Bluesky app signed in here with an app password that allows direct
  messages reaches the same conversations. Empty turns direct messages with
  Bluesky off, both here and in the apps.

**Switching on.** The Bluesky card checks the requirements and flips the switch.
Start the daemon before: it waits until Bluesky is on, and the switch refuses
while it is not running. While Bluesky is off, Re-check cannot judge what this
server only offers with it on, and says so; the switch checks that too.
The handle addresses are tested for every account here, up to twenty: a missing
certificate shows before anybody is on Bluesky. The switch refuses when none of
them works, and warns when some do not.
Then "Tell the relays now" or `php occ social:atproto:crawl` tells the relays to
subscribe, and the list of accounts on the card or
`php occ social:atproto:identities` gives every existing account its identity
(new accounts, and any account the command missed, get one on their first public
post; `--user alice` makes only one). In this order: a relay reads only what
happens after it has connected, so an account made before that stays unknown to
it until its next public post, or until the maintenance job announces it again. An identity is entered in the public PLC
directory and stays there. An identity is `pending` until the PLC directory has taken it —
at once when the directory answers, else when the maintenance job gets the
operation through; nothing goes to Bluesky for it before, and the posts
written meanwhile follow within a day of the directory taking it. From then on every public post of every account goes to Bluesky as
it is made, edits within five minutes replace the Bluesky copy and later ones
leave it standing with its link to the current post here, and a deleted post is
deleted there. Direct, followers-only and unlisted posts never leave. The other
way, people here follow Bluesky accounts by their bare handle
(`alice.bsky.social`) and read them in their home feed; the sync job reads the
followed authors' feeds from Bluesky's public AppView, and asks the AppView,
as each local account, what Bluesky did to it — follows, likes, reposts,
replies, mentions — which arrive in Activities like anything else. Each
person can switch their own presence on Bluesky off in Settings → Apps and
account → Bluesky ("Be on Bluesky"): their account is then deactivated there,
as Bluesky deactivates one — not shown, nothing published, Bluesky apps signed
out — and comes back as it was when they switch it on again; what they wrote
in between stays off Bluesky. Nothing an administrator runs switches it back
on or makes the identity again: `occ social:atproto:identities` leaves it as
it is and shows `(deactivated)` beside it, and `--list` shows each identity's
state.

**What the card shows.** The handle host, the PDS endpoint and the instance's
`did:web`; the relays (`https://bsky.network` by default; "Tell the relays now"
sends the crawl request again); the PLC directory and the AppView the instance
talks to (the defaults are Bluesky's; the interop job points them at its own —
`atproto_appview` for public reads, `atproto_appview_auth` and
`atproto_appview_did` for the reads made as a user, which the public AppView
refuses); how many identities and repositories there are — and how many of
those identities their owners switched off — how many events the
replay window holds and the head sequence number; the daemon's last report;
the age of the instance rotation key; and the reading side — how many Bluesky
authors are followed, how many accounts' notifications are asked for, and how
far behind the slowest of each is. `atproto_sync_ceiling` (default 200) caps
the AppView requests one sync pass makes.

The readiness checks also fetch the public OAuth protected-resource and
authorization-server documents from the configured PDS origin. They require
HTTP 200 JSON responses without redirects, one matching authorization server,
and the AT Protocol OAuth requirements: PAR, DPoP with ES256, authorization
code and refresh grants, S256, the `atproto` scope, public and confidential
client authentication, and the shared authorization and token endpoints. A
failed check means the public root rewrite is incomplete or the OAuth metadata
is not suitable for Bluesky sign-in.

The relay checks distinguish host discovery from repository visibility: each
configured relay is asked both whether it has crawled the PDS host and whether
it has synchronized one active local DID. The latter catches a relay that
knows the host but has not yet indexed the sampled account.

**Bluesky figures.** Beside the card, under Federation, a read-only section
shows how Bluesky is doing here: the accounts with a Bluesky identity and how
many of their owners switched it off; the posts written to Bluesky from here
in the last day and week; the repositories with their records and the size of
the media in them; how many Bluesky accounts are read and, with a Jetstream
endpoint set, how far behind its stored cursor is; and the firehose — the
subscribers the daemon last reported, the newest event and how many events
are kept for replay. Everything is counted from this server's own tables, at
most a minute ago; while Bluesky is off the section says so. The number of
blocks in the repositories is not shown, because only a count of the whole
block table could give it.

**Blocking on Bluesky.** The card's *Blocked on Bluesky* list (or `occ
social:atproto:block`) blocks a Bluesky account by its DID, or a whole PDS
host and the hosts under it. A blocked account is not resolved, read or heard
from, and one that people here follow is removed with its posts — the
Bluesky counterpart of a domain block. Reports people file about Bluesky
accounts with *forward* ticked go to Bluesky's moderation service
(`atproto_moderation_did`, Bluesky's own by default), sent by this server, not
in the reporter's name. They are sent to the `#atproto_labeler` endpoint that
service's DID document names, which has to be `https` and a public address;
set **Send reports to another address** under **Server → Advanced settings →
Bluesky** (`atproto_moderation_endpoint`, for example
`http://ozone.internal:3000`) to send them
somewhere else, such as a moderation service on the local network.

**Video.** A video posted here goes to Bluesky as a Bluesky video: it is sent
to Bluesky's video service (`atproto_video_service`, `https://video.bsky.app`
by default, and `atproto_video_service_did`) in the poster's name, and the
post follows once the service has made it, usually within a few minutes.
A video Bluesky does not take — over 100 MB or three minutes, or past the
account's daily limit — goes out as a link to the post here. Set
`atproto_video_service` to an empty value to publish every video as a link.

**Blobs.** The pictures and videos of an account's Bluesky records are its
blobs, counted in the Bluesky figures' blob bytes. A blob a Bluesky app uploads is
temporary until a record names it; one no record names within a day is
removed by the Bluesky maintenance job, and a blob goes with the last record
that names it. Nothing is removed while the account is moving, nor a video
the video service stored for a post not yet written. The file of a removed
blob goes at once when nothing else on the instance uses it, otherwise it
stays with what uses it. Details: [ATProto compatibility](Atproto-Compatibility.md#blob-lifecycle-boundary).

**Keys and backups.** Each account's signing key and the instance's rotation and
service keys are stored sealed with the instance secret, like actor keys. They
are the identities: a DID whose keys are lost can no longer be updated, and the
person's recovery phrase (Settings → Bluesky → Your Bluesky account) is their own way back. Back
up the database *and* `config.php`'s `secret` together. If the secret changes,
no key opens any more and nothing can be signed; the Bluesky card and the
setup check then say how many keys cannot be opened, and
`OC_OLD_SECRET=<previous secret> php occ social:atproto:keys:reseal
--old-secret-from-env` seals every key again under the new secret while the
old one is still known. Without the old secret, the keys are lost. After a restore from an
older backup the firehose sequence goes backwards; run `php occ
social:atproto:crawl` and the relays re-read every repository.
`php occ social:atproto:rotate-key` replaces the instance rotation key; the old
one stays valid for the directory's 72-hour window.

**Switching off** keeps every identity and repository and stops the daemon's
work (it closes its connections within a few seconds and waits), the maintenance job and the publisher; the handles stop resolving until
it is switched on again.

## The administration page

**Administration → Aloha Social.** The sections are in six groups, by what an
administrator came to do, and one group is shown at a time:

| Group | Sections |
| --- | --- |
| **Overview** | Needs attention, Health, Activity here |
| **Moderation** | Reports, Posts waiting for review, Accounts, Verified accounts, Refused photos, Blocked addresses |
| **Sign-ups** | Who may sign up, Waiting and invited, External accounts, Aloha Directory (only when the server sends them, see [External users](#external-users)) |
| **Discover and features** | Topics on Discover, What may trend, Custom emoji, GIF library, Announcements, Starter packs, Features, For you |
| **Federation** | Allowed and blocked servers, Block lists, Relays, Bluesky and Bluesky figures (while Bluesky is on, see [Bluesky](#bluesky)), Deliveries |
| **Server** | About this server, Server settings, Advanced settings, Retention, Storage, Background services, Background jobs, Tools |

On a wide screen the groups are a list beside the page, each with a line saying
what is in it, and the sections of the open group are listed under it. On a
narrow one they are a row of tabs above it. **Find a setting** searches every
group at once, by a section's name, its description or a word it is known by
("cron", "spam", "blocklist").

The page opens on **Overview**, and **Needs attention** at the top of it lists
what is waiting, most urgent first, each line a link to the section that deals
with it: background jobs that are late or not registered, deliveries close to
being given up on, open reports, posts waiting for review, sign-ups waiting for
approval, what a public server should show and does not (see
[Ready to be public](#ready-to-be-public); administrators only), and deliveries
that failed and will be tried again. The groups with something waiting carry
the number beside their name; a retried delivery, and the basics of a server
that only federates, are listed but not counted, because they are information
rather than work waiting.

Each section has an id, and the address names the one on screen:
`/settings/admin/social#reports` opens Moderation at Reports. The report
notification and the Reports dashboard widget link to `#reports`, the
Federation health widget to `#federation`.


- **Reports** — what people here and peers elsewhere have complained about.
  The open ones are the table; the resolved ones are folded away below them and
  read a page at a time when the fold is opened. Fifty to a page, server-side,
  with a *Show more* under each.
- **Activity here** — posts written on this server in the last day and the last
  week, and how many accounts wrote them. Local posts only: a count that
  included what arrived would be a number about other servers and about this
  one's retention setting.
- **Posts waiting for review** — the review queue: the first post of a
  new account, and posts that tripped one of the spam rules. Each row carries
  the text, because a held post is in no timeline and there is nowhere else to
  go and read it. *Publish* sends it out; *Refuse* deletes it and tells its
  author. Three switches at the top turn first-post review, the spam rules and
  holding every post with a video on it on and off.
- **Features** — what this instance offers the people using it. Three switches,
  **all on by default**: *24-hour shorts* (shorts that only followers see
  and that are gone after a day), and the *Photos* and *Videos*
  timelines. Turning one off takes it out of the sidebar and stops it being
  offered; nothing already posted is touched, so a video posted while Videos
  was off is still a video and appears again the moment it is turned back on.
  The fourth setting is the Nextcloud groups that become Aloha Social lists, and it is
  **empty by default**: everybody in a chosen group gets a list for it holding
  the members who have an Aloha Social account, nobody is followed by it and nothing
  federates, but a group list does tell everybody in the group who else is in
  it -- which is why no group becomes one until an administrator chooses.
  Deselecting a group takes its lists away on the next cron reconcile.
  The last switch is the *animated emoji* in the GIF picker (`gif_pack`, on by
  default), and the card says where they come from: the server fetches each
  picture once from Google's `fonts.gstatic.com`.
  Administrators only, not delegates.
- **Accounts** — every account this instance knows, whether or not anybody has
  complained. Search by username, by handle or by instance, filter by origin
  and by what stands against them, and act on any of them.
- **Refused photos** — files this instance will not store, named by their
  sha256. The one thing the account-level tools do not do is stop a *file*
  coming back; a refused one is turned away wherever it arrives, an upload here
  or an attachment fetched from another server. The list shows the newest 100;
  when there are more it says how many, and **Show more** adds the next 100
  below. **Allow again** works on any row, on whichever page.
- **Blocked addresses** — IP addresses and ranges this instance answers nothing
  from, for a while or until they are unblocked, and email domains whose people
  get no new account. See *IP blocks* under
  [the commands by task](#commands-by-task).
- **Topics on Discover** — a few named subjects, each a handful of
  hashtags, shown at the top of the **Discover** page above the trending lists.
  Trending on a small server is four hashtags and a wedding; this is the part
  of that page chosen rather than counted, and it is what makes Discover look
  like somewhere to start. (The sidebar's **Explore** entry is something else:
  the hashtags and lists each person follows, with its own binoculars icon.) Nothing is named by default and the section of the page is absent
  until something is.
- **What may trend** — Explore shows whatever is being talked about, counted
  and nothing else, so the first ugly hashtag to catch on does so on
  everybody's Explore page and the only remedy used to be waiting. Keeping one
  out hides it from every trending list here and from the discover grid; the
  counters keep counting, so letting it back in restores the number it would
  have had. Hashtags can be kept out from the live trending list beside them;
  a link or a post is kept out by pasting its address. What is kept out is one
  list whatever kind it is, because the question is "what am I keeping out of
  Explore".
- **Custom emoji** — the pictures people here can write into a post as
  `:shortcode:`. They travel with the post, so somebody on another server sees
  them too. The upload goes through the same code `occ social:emoji` uses, so
  what is refused here is exactly what the command refuses.
- **GIF library** — this server's own pictures in the composer's GIF picker,
  offered to everybody before the animated emoji: list them, add one (a name,
  what people search for, and a GIF, animated WebP or MP4 of at most 8 MiB) and
  remove one. Adding under a name already in the library replaces it; removing
  one leaves posts that attached it as they are. The upload goes through the
  same code `occ social:gif add` uses, with the same checks. Open to delegates,
  as Custom emoji is.
- **About this server** (in the **Server** group) — everything the user-facing
  **About this server** page in the account menu shows, in one place:
  - the **name**, which is Theming's, shown with a link to Theming;
  - the **description** (`extended_description`), which is also what Mastodon
    apps are given as this server's description, its first paragraph where an
    app lists servers; without one they get Theming's slogan;
  - the **contact address** and **contact account** (`contact_email`,
    `contact_account`);
  - the **server rules**, one per line. Every client shows them to somebody
    deciding whether to join, `/api/v1/instance/rules` serves them, and a report
    for a rules violation names them. Moderators the section is delegated to
    can edit the rules; the description and the contact are for an
    administrator;
  - Theming's *Privacy policy link* and *Legal notice link*, shown with a link
    to Theming, where they are set.

  When the server faces the public and something of this is missing, the
  section says what, one sentence each. The rules and the emoji were `occ`-only
  once, which is why most instances had neither.
- **Retention** — how long remote statuses nobody here cares about are kept.
- **Media & Storage** — what is on disk, split into what was posted here (somebody's
  own work, not going anywhere) and what is cached from other servers. Added up
  by the background job once a day, because counting it is one file lookup per
  stored file; the page says when it was measured. `occ social:media:usage`
  measures it on demand. Below the figures, the two limits of the cache of
  other servers' media — days a copy is kept (default 30) and the most it may
  take up (default 5 GiB) — and what the daily purge last removed. See
  [The media cache fills the disk](#the-media-cache-fills-the-disk).

  Not a card, but the thing to know beside this one: a **rejected remote
  attachment** — after changing this instance's media limits or fixing a
  temporary origin problem, retry just that file with
  `occ social:media:retry <remote_url>`. Use the exact `remote_url` reported
  by the attachment; Aloha Social clears the stored refusal for that one uncached
  row and tries it immediately. The normal media checks still apply, so a
  retry can be refused again. A picture that simply took too long to arrive
  while its post was being received is not refused: the background job fetches
  it again, and it and the retry command allow a download two minutes.
- **Deliveries** — what the outbound queue is doing, including how long
  the longest-failing delivery has been failing: the counts say how much and
  where, and that says whether it started an hour ago or a week ago, which is
  the difference between a peer rebooting and a delivery that is never going to
  happen.
- **Background jobs** — when each of this app's cron jobs last ran, and whether
  that is later than it should be. Almost everything the app does away from a
  page happens on a schedule: posts go out, 24-hour shorts expire, media is swept,
  videos are transcoded, the storage figures are taken. When cron stops, the
  symptom is a post that never arrives and a disk that never shrinks, and
  nothing in the app said so. A job is called late after **three** of its own
  intervals, because Nextcloud's cron is itself periodic and a five-minute job
  on a fifteen-minute timer is always two intervals behind with nothing wrong
  with it. A job missing from the list altogether is what an upgrade whose
  migrations have not run looks like; the page says so rather than showing a
  zero. Read from Nextcloud's own job list, so it cannot drift from what
  actually happened.
- **Tools** — the maintenance commands of the app as forms: accounts and team
  accounts, deliveries, media, the database, Bluesky, metrics, and starting over.
  A short one answers at once. One that walks over every post or file runs with
  the next background job, and the page shows what it printed once it is done.
  What deletes something counts first or asks, and deleting everything needs the
  address of the server typed in. Every run asks for the password and is noted
  in the Nextcloud log. The page can run these commands and no others.
- **Allowed and blocked servers** — the block list or the allow list, the same
  one `occ social:fediverse` manages. A list of more than ten servers shows the
  first ten, with a search and **Show more**.
- **Block lists** — import a list of servers to block, with a preview of what it
  would do, or follow one somebody else publishes; see
  [*following a published list*](#commands-by-task) under Moderation below.
- **Announcements** — a notice every account here is shown once.
- **Server settings** — the instance-wide settings below, which had no interface at all
  before and could only be set with `occ config:app:set`; the contact and the
  description are under **About this server**. Among them is whether
  the public instance metadata shows how many accounts and posts this server
  has (`hide_instance_counts`).
- **Advanced settings** — everything a few servers need to change and most never
  do: how many follows and app requests are allowed, how long app sign-ins,
  notifications and unused accounts are kept, which servers are asked when
  people search for somebody, how For you ranks hashtags, and the limits and
  services behind Bluesky. Each group opens with a press and says how many of its
  settings are not at their default; **Use the default** puts one back.
- **Starter packs** — whether new people are suggested accounts to follow, the
  packs of this server, and where others are read from. Changing a pack that
  comes with the app keeps your version of it; removing your version brings the
  original back.
- **Relays** — the relays this server subscribes to. A new server sees only
  what the people on it follow, so its federated timeline is empty on the first
  day and thin for months, and nobody out there has heard of it either. A relay
  breaks that circle: it rebroadcasts the public posts of every server
  subscribed to it, and sends this server's public posts on to all of them.
  Paste the relay's address — relays publish it on their own front page, and it
  usually ends in `/actor` — and the row will say **Waiting for an answer**
  until the relay replies, which for some relays means when a human has looked
  at the request. **Public posts and nothing else** are shared: a
  followers-only post has an audience that was chosen, and a relay is the
  opposite of a chosen audience. A relayed post is fetched from the server that
  wrote it rather than believed from the relay, so it arrives as the post it is
  and not as "relay.example boosted this".

Each section is one card with its name and a line saying what it is for, and
the three things that cannot be taken back — suspending an
account, taking a post down, removing an announcement — ask in a dialog that
says what they will cost before they do it.

The page can be **delegated**: hand the Aloha Social section to a group under
*Administration privileges* and that group can moderate without administering
the server. Server settings, Advanced settings, Starter packs, Blocked addresses, Tools, Health, Background services and Relays are the exception — none is rendered for a
delegate and their endpoints refuse them, because what they hold is a decision
about the server rather than about a report: a relay changes what every
federated timeline here holds and where every public post written here is
sent. A delegate cannot act on a Nextcloud administrator's account, and
nobody — administrator or delegate — can silence, suspend, lift or purge their
own.

### For you

**Administration → Aloha Social → For you** has one switch for the feed,
**Show a For you feed**, on by default. For you ranks posts for each person
from the people they follow, the hashtags they read, post content, freshness
and what is popular here and on other servers; readers do not choose topics.
The web app and the mobile apps read the same ranking
(`/api/v1/recommendations/timeline`, and `/api/v1/timelines/interests` for
Mastodon clients). Turning it off hides the feed and stops all learning,
keeping what was learned. See [For-You.md](For-You.md) for the data and
consent model.

Learning is **opt-in** for each reader. **Learn from my reading**, in their
own For you settings, lets the hashtags they read count; **Also learn from
favorites, saves and the videos I watch** is a second consent on top of it. The
card's **Learn from reading for people who have not chosen** switch
(`interests_default`) is off by default; turning it on makes the first of the
two the default for every reader who has not chosen, which may need their
consent where profiling from reading requires it. Learned interests are kept
while learning is off.

Two pauses under **If something goes wrong** are for an incident:
**Pause fetching posts from other servers** (`rec_remote_discovery_paused`)
leaves For you with the posts this server already has, and **Pause learning
from favorites, saves and watching** (`rec_learning_paused`) stops activity
learning for everyone. The four numbers that tune the hashtag interests
(`interests_half_life`, `interests_threshold`, `interests_cap`,
`interests_window`) are under **Server → Advanced settings**.

---

## External users

People without an account on this server can register one themselves, when
an administrator switches it on. They log in through the normal login page
and reach Aloha Social and nothing else. It is off by default, and the three cards
are in the **Sign-ups** group of the administration page, for
administrators proper only: who may have an account here is not a
moderator's decision.

**Registration.** The switch *Let people register*, the maximum number of
external accounts (registration closes when that many exist, with a message
saying so), the megabytes of media each may upload, and the minimum age a
person confirms. *Who gets an account* is anybody who registers, anybody an
administrator approves, or only the holders of an invitation link; an
invitation admits its holder in every mode, without approval. With *Confirm
the email address* on, which is the default, the account is made when the
link in the confirmation email is followed, so the server needs working
mail. With *Anybody who registers* and confirmation off, every registration
is an account at once, made with whatever address was typed; the card shows
a warning while the form is set that way, and leaves the choice to you. The form also asks to accept the server rules (in the **About this server** section) and
links the privacy policy and legal notice set in Administration → Theming.
The additional registration and privacy information box is plain text shown
on the introduction page and beside the form. It starts with a translated
template and can be adapted for this instance. *Require registrants to accept
this notice* adds a required checkbox. When enabled, Aloha Social records the text
version, the time and the accepted text with the account. The record remains
for the lifetime of that account and is removed when the account is deleted.
Pending records transfer the acknowledgement to the account when it is made;
rejected records are removed, and unconfirmed registrations expire after 24
hours. These
settings provide an audit trail, not legal advice or a guarantee that a notice
is sufficient for a particular jurisdiction. The operator remains responsible
for local policies and any consent required.
*Make the browser solve a puzzle before registering*, on by default, asks
for a proof of work with every registration that does not come with an
invitation link: when the form opens, the browser is given a puzzle and
works at it in the background (a Web Worker) while the person types, and the
registration carries the answer. Nothing is sent to a third party, unlike a
captcha service. Each answer is accepted once and for 20 minutes. It makes
every registration cost some seconds of computation, which a person filling
in the form hardly notices and a script registering thousands of accounts
pays thousands of times; it does not stop a determined attacker with enough
computers. It is on in approval mode too: there, automated registrations
would otherwise fill the approval queue, which stops taking registrations at
1000, and send a confirmation email each. *Difficulty* is in bits, 12 to 24,
and every step doubles the work: at the default of 20 a computer needs about
a second and a phone a few seconds, now and then more than ten, which mostly
passes while the form is filled in. The page is allowed to start a worker
from this server's own scripts (`worker-src 'self'`); where a browser cannot
start one, the puzzle is solved on the page itself. Raise it when automated registrations get through, lower it
when people give up waiting.

*Usernames nobody may register* adds to a built-in list (`admin`, `root`,
`support`, `social`, `postmaster` and similar). Email domains on the access
block list are refused here as they are for every account.

The form does not tell whoever fills it in whether an email address is
already registered here, or whether a username is the login of a Nextcloud
user without an Aloha Social account. Either is answered like a new
registration, with "check your email", and the email goes to that address
instead: *You already have an account*, or *Choose another username*. Such a
registration counts towards the limit of registrations per address like any
other. With *Confirm the email address* off a new registration is answered
differently, so there the answers can be told apart.

So that the form cannot be used to fill a stranger's inbox from many
addresses, the mails it sends are also limited per recipient: one *You
already have an account* or *Choose another username* per email address
every 6 hours (a confirmation link starts the same wait), and at most 3 mails
of any kind from the form to one address in 24 hours. The address is counted
as its inbox receives it — case, a `+tag` and Gmail's dots do not make it
another — and only as a hash keyed with the instance secret. A mail held back
is answered exactly like one that was sent; a held-back confirmation link
stores no registration, so the address is free again when the limit runs out.

*Require two-factor authentication* is Nextcloud's own mandatory two-factor
setting for the `social-external` group, the same one as in Administration →
Security; changing it asks for your password. With it on, external users set
up a second factor when they first log in.

Where Aloha Social is enabled for some groups only, external users are let in by
adding `social-external` to them. Switching registration on does that, and
the card warns and offers a button when the restriction leaves them out.

**Waiting and invited.** The registrations waiting for approval, with
*Approve*, which makes the account and emails the person, and *Reject*, which
deletes the registration and emails them, with a reason if you give one.
Below it, the invitation links: a note to remember who each is for, how many
registrations it admits (0 for any number) and how many days it works (0 for
ever). *Let everybody here send invitation links* also gives every user an
*Invite people* section in their Aloha Social settings, single-use links that work
for a week, at most ten open at a time. External users are never offered it and
cannot send invitations: an invited registration skips approval, so their
invitations would let each invitee bring in more without anybody approving
them. A suspended account cannot send invitations either, and the links it
sent before it was suspended stop working. A registration confirmed after you switched to approval waits for it
too, even if it was sent before.

**External accounts.** Every external account with its email and verification
status, enabled or disabled status, registration source, when it registered
and last logged in, media usage, and the version and time of any accepted
registration notice. Search matches the username and display name. Sort by username or registration
date, newest or oldest. Filters cover account status, registration source and
date, login activity, minimum media usage and notice acceptance. The list is paged and scans at most a
bounded number of candidates per request.
*Disable* and
*Enable* are Nextcloud's own. *Promote* makes one an ordinary account of this
server with the same username, password, two-factor setup and Aloha Social
account; from then on the groups and apps you give them apply, and there is
no way back. *Delete* removes the account and its Aloha Social account, the way
deleting any Nextcloud user does. Both ask for your password. External users
also appear on the Users page, with *Aloha Social* as their backend and in the
`social-external` group.

**Guests app.** Aloha Social's self-registered accounts use Aloha Social's own `Social`
user backend and the `social-external` group. They are distinct from accounts
created by the [Guests app](https://github.com/nextcloud/guests), which uses
the `Guests` backend and `guest_app` group. Aloha Social's account restrictions and
collaborator filtering target only its own backend, so they do not classify a
Guests-app account as an Aloha Social external account. The two apps can be installed
together, but the Guests app controls which Nextcloud apps its accounts may
open: add `social` to its app whitelist if those accounts should use Aloha Social.
This setting does not grant a Guests account the Aloha Social-only restrictions;
Guests accounts remain governed by the Guests app and Nextcloud group policy.

What an external user reaches: Aloha Social, logging in and out, their personal
settings for their details, language, security, appearance and
notifications, and their notifications. Everything else is refused before it
runs, including every app installed later, and WebDAV, CalDAV and CardDAV are
refused altogether, so Nextcloud's desktop and mobile clients and Talk do not
work for them; Mastodon apps do. Nobody outside Aloha Social finds them in the
share dialog, the contacts menu, the user status list or the system address
book. See [Architecture.md](Architecture.md#external-users) for how.

`occ social:reset` refuses to run while external accounts exist: their logins
are rows of this app.

## Aloha Directory

The [Aloha Directory](https://directory.aloha.social) is where the Aloha apps
find a server to suggest to people who sign up. Curators review every server
before it is listed and check it every hour afterwards.

**The listing is on by default** on a server where anybody can sign up, openly
or with approval, and that has a public `https` address. A server that is
closed, full, takes invitations only or has an internal address is not listed.
Switch it off or on with *Listed in the Aloha Directory* under *Administration
→ Aloha Social → Sign-ups → Aloha Directory*; your choice is kept, whatever
happens to the sign-ups later. From the command line, before opening sign-ups:
`occ config:app:set social directory_advertise --value=0`.

**What it still needs from you.** The directory lists no server without
knowing who runs it, so nothing is sent before this is complete; the check
*Aloha Directory* in the administration overview says what is missing:

1. Open sign-ups under *Who may sign up*, openly or with approval.
2. Fill in the profile: the operator, where the server is, the moderation
   commitments and the storage per account. Empty fields use what the server
   already says about itself; the rules come from *About this server*.
3. Set the contact address under *About this server*. The directory sends the
   curators' decisions there, and the warning when the server's directory key
   is replaced.

Then the server asks the directory by itself, within a few minutes (*Ask now*
does it at once). It creates a key used only for the directory and serves a
challenge at `/.well-known/aloha-directory`, which the directory fetches over
HTTPS together with NodeInfo. When that fails, the section says why and the
server tries again after an hour, then less and less often, up to once a day.
Where the listing is only the default and the server's own DNS gives no public
address for its name, it does not ask; press *Ask now* if other servers can
reach it.

The directory reaches the server at its Nextcloud address. It needs
`/.well-known/aloha-directory`, `/.well-known/nodeinfo`, `/status.php` and
`/api/v2/instance` at the root of that host: the web server rules in
`contrib/webserver` forward the last one.

Afterwards a background job sends a heartbeat every hour: whether sign-ups
are open, how many free accounts there are (at most the number you set), how
long the approval queue is and whether deliveries are moving, and the number
of accounts unless the counts are hidden (`hide_instance_counts`). The
directory publishes only rough figures ("plenty of places"). Questions from the curators
and complaints they share appear in the section, where you can answer them.
Switching the listing off immediately records the administrator's choice and
stops advertising. If verification or withdrawal is still pending, the key is
kept for the original domain and the background job retries cleanup, showing
the error in the section. Switching on again waits for that cleanup to finish.

**Search.** When people look for somebody to follow, the server asks up to four
search providers the curators accepted, from the signed `search.json`, instead
of a fixed list of large servers. Providers sharing the server's language come
first. Turn this off in the same section, or name your own servers
under **Server → Advanced settings → Searching for people** (`directories`).

**Being a search provider.** A listed server also offers to answer account
searches of other Aloha servers. They then ask it for accounts
(`/api/v1/accounts/lookup` and `/api/v1/directory`) without signing in, at most
30 times a minute each. Both answer anybody already; the offer only tells other
servers about them. *Answer account searches from other Aloha servers*, under
*Search for other servers* in the profile, switches it off. The offer needs one
thing only you know: how many days searches stay in the logs of your web
server, at most 7. Until you enter it, the server is listed without search. The
page *About this server* then tells people what can be found and how long
searches are kept; name another address if you have a policy of your own. The
curators decide whether the server becomes a provider.

**Lists are only used when they verify.** Every list is signed. The server
checks the signature against the directory's root key and refuses an older list
than the one it has. A list counts only while a key that signed it is still
trusted: when the directory revokes a list key, the server drops what only that
key signed and accepts the next signed list. The app pins the root key shown on
[directory.aloha.social/keys](https://directory.aloha.social/keys).
`directory_root_keys` replaces it for a staging directory; while that setting
holds no usable key, nothing is read and the section says so under the search
switch.

## Moderating

Reports arrive from two directions: a local user reporting somebody through a
client, and a peer instance sending `POST /api/v1/reports` about one of its
own users' complaints. Both land in the same table, and the administrators (and
the delegated group) are notified. In the web interface a user reports a post
from its menu or an account from its profile, choosing a category (spam,
breaking the server rules, illegal, other); for a rules violation they pick the
rules involved, which the Reports table lists under the category with the text
each rule had when the report was filed. A report about an account on another
server can also be forwarded there, in this server's name.

There are five things a moderator can do to an account, in order of weight:

| Action | What it costs | Reversible |
|--------|---------------|------------|
| **Warn** | Nothing. The account is told there is a problem and everything else stays as it is. | n/a |
| **Mark everything sensitive** | Every post the account makes from now on is marked sensitive, whatever it said. It stays in the timelines and its followers still see it — behind a click. | yes, completely |
| **Silence** | The account leaves the public and global timelines. Whoever deliberately follows it still sees it. | yes, completely |
| **Take down** | One post is deleted. A local post is deleted everywhere it reached; a remote one only here. | no |
| **Suspend** | Everything the account posted here is deleted, its cached actor is dropped, its follows in both directions go, and everything it sends afterwards is refused. A **local** account's suspension is federated as a `Delete`. | the refusal stops; nothing deleted comes back |

*Resolve* marks the complaint handled and changes nothing about the account, so
a report can be closed with any of the four applied, or with none.

**Disabling the Nextcloud user** is not a moderation action, and it deletes
nothing: the account's posts, followers and fediverse and Bluesky identity
stay. It stops the person's apps. Mastodon app tokens, Bluesky app-password
and sign-in (OAuth) sessions, a Bluesky account moving here, and video
uploads in the account's name are all refused while the user is disabled, and
no push notification goes to the person's devices. Nothing is revoked, so
enabling the user again brings the apps back without signing in again.

**The reporter is told the outcome** (DSA Art. 16(5)). Resolving a report filed
by somebody on this server sends them a Nextcloud notification saying whether
the moderators *took action* or *took no action*, never which moderator
decided. *Action* means a warning, a silence, a suspension or a takedown
recorded against the reported account since the report was filed, or taken
from the report itself; marking the account's media sensitive and a lift do not
count. Reopening the report withdraws the notification, and resolving it again
sends a new one. A report that arrived from another server has nobody here to
tell.

**What is recorded.** `social_moderation` holds what stands *now* — one row an
account, replaced by the next decision and gone when it is lifted.
`social_strikes` is the history: a warning, a silence, a suspension, a takedown
and a lift each write a row naming the moderator, and nothing removes one
except the account itself going. The strike count in the account browser counts
what stands against the account, so a lift is in the history and not in the
count.

**Verified accounts.** This server can vouch for accounts — a company verifying
its own people, a community the accounts it knows — and a verified account
carries a check beside its name everywhere here, labelled *Verified by* and a
name. Moderators verify an account under **Moderation → Verified accounts**
(by its handle, which lists every verified account, who verified it and when)
or from the account's profile menu (*Verify account*, *Remove verification*).
Any account can be verified: one here, one on another Fediverse server, one on
Bluesky.

The name after *Verified by* is the **verifying account**'s, which an
administrator (not a delegate) chooses in the same section: a local account
that stands for the server or the organisation. Without one, the checks are
given in the server's own name (Theming). With Bluesky switched on, the
verifying account is given a Bluesky identity, and each verification of an
account that has one — every local account, every Bluesky account — is also
published from it as a Bluesky verification, written again by itself when the
verified account changes its handle or display name. **Bluesky apps show those
checks only once Bluesky trusts the verifying account as a verifier**, which is
Bluesky's decision and not one this server can make (Bluesky's announcement:
https://bsky.social/about/blog/04-21-2025-verification); until then they are
shown here only. A Fediverse account without a Bluesky identity is verified
here only, and the list says so. Choosing another verifying account moves every
verification to it in the background; choosing none takes the published ones
back.

**The audit log.** Suspending, silencing, lifting, taking a post down and
blocking or unblocking an instance each emit
`OCP\Log\Audit\CriticalActionPerformedEvent`, so with core's `admin_audit` app
enabled they land in the audit log beside "user X was added to group Y", naming
the moderator who acted. Without that app nothing listens and nothing is
written.
On Nextcloud 36 and later each entry carries an operation id:

| Operation | Logged when |
| --- | --- |
| `social.account.silenced` | An account is silenced |
| `social.account.suspended` | An account is suspended |
| `social.account.forced_sensitive` | Posts an account makes from now on are marked sensitive; earlier posts keep their own flag |
| `social.account.forced_sensitive_lifted` | That marking is lifted |
| `social.account.lifted` | A silence or suspension is lifted |
| `social.post.taken_down` | A moderator takes a post down |
| `social.instance.blocked` | An instance is added to the block list |
| `social.instance.unblocked` | An instance is removed from the block list |
| `social.instance.allowed` | An instance is added to the allow list |
| `social.instance.disallowed` | An instance is removed from the allow list |

**Before anybody sees it.** Two rules hold a post back instead of publishing
it. The spam rules are on by default; first-post review is off until an
administrator turns it on:

- **first-post review** (`review_first_post`) holds the first post of an
  account that has published nothing here yet. Accounts here are Nextcloud
  users, so a spammer has to be given an account by this server before they can
  post at all — and on an instance that hands accounts to strangers, the
  cheapest thing that can be done about it is that the first thing they write
  is seen by a person. **Off by default**: on the ordinary instance, whose
  accounts are people an administrator created, it held every new person's
  first post and made their first five minutes look broken — the composer
  closed, the post did not appear, and it existed only in a panel nobody had
  opened yet. Turn it on where registration is open.
  **An administrator's own posts are never held**: somebody who can empty the
  queue is not somebody to put in it, and the first post on a brand-new
  instance is the administrator's — held, it made a fresh install look broken,
  because the post did not appear and the only place it existed was a panel
  they had not opened yet.
- **autospam** (`autospam`) holds a post that trips one of a very short list of
  rules: more than five links in a short post, or more than five mentions from
  an account that nobody follows and that follows nobody. There is no wordlist
  and no score — "seven links" is something a moderator can agree or disagree
  with in a second, and "0.82" is not.

A **direct message is never held**, whatever it says: holding one would put
private correspondence in front of a moderator who was not written to, for a
machine's reason. Nor is a post by an account a decision already stands
against — that account is being dealt with by the decision.

Nothing is published, and nothing is deleted, without somebody pressing
something. A held post is stored as the *request* the client sent, not as a
post: it is in no timeline, no profile, no outbox and no search, not even its
author's, and their own copy of it is in **your profile → Drafts → Waiting for review**,
where they can take it back. Approving replays the request down the path an
immediate post takes and dates it now. Refusing deletes it, tells the author,
and records a takedown strike. One account may have twenty waiting; past that
its posts are refused outright, because nobody is going to read the fortieth.

**Instances, not accounts.** *Allowed and blocked servers* is the instance-wide list.
In block-list mode (the default, `access_type=all_but`) everything on it is
refused, including every subdomain, and blocking a domain queues a purge of
everything it ever sent. In allow-list mode (`none_but`) the list is the only
instances this server will talk to at all — and it is matched exactly, so a
subdomain of a listed domain is a different instance and is not covered.

The one thing an entry does cover is **what an allowed instance holds
elsewhere**. A post's pictures are fetched from whatever host the post says
holds them, and that is routinely not the host the post came from: a post on
`mastodon.xyz` carries its media on `6-28.mastodon.xyz`, and object storage or
a CDN is common besides. Those hosts are judged as the instance that named
them, because nobody can list the buckets another server keeps its pictures
in. Judging them on their own refused every picture from every allowed
instance, so allow-list mode federated text and nothing else.

In block-list mode an instance that is a nuisance rather than a menace can be
**silenced** instead of blocked: its accounts leave the public timelines and
stay readable for the people who follow them, and nothing is deleted. The
*Add instance* form asks which (*Block* or *Silence*), and an entry already on
the list can be switched with its **Edit** button; `occ social:fediverse
silence` does the same from a shell. Each entry may carry two reasons:
a **note for moderators**, which only the people who may open this page and
the Mastodon admin API see, and a **reason shown publicly**, which
`/api/v1/instance/domain_blocks` gives as `comment` when the server publishes
its list (*Publish the list of blocked instances* on the Server card,
`publish_blocks`). Both are kept in `social_server_block` beside the domain, at
most 1000 characters each, and go when the instance is taken off both lists —
blocking it again later starts without a reason. A list imported as a CSV
brings the reasons in its `#public_comment` column (the one Mastodon's export
writes) for the instances the import adds; one already listed keeps what was
written here.

---

### From a Pixelfed admin app

The administration screens of Pixelfed's official app call Pixelfed's own
`/api/admin/*` routes, and this instance answers them — behind the same gate
as everything above, and through the same service, so a takedown from the app
is the same takedown as one from this page. Users, open reports and the
instances this server federates with are all there; Pixelfed's `unlisted` on
an instance is the silence tier and its `banned` the deny list. Its **autospam**
screen draws this instance's own review queue, with *not spam* publishing a held
post and *delete* refusing it. What this instance does not have — per-account
"unlisted" or "content warning" flags, switches that flip from the app — is
answered as absent or refused with a reason, never as a 200 that changed
nothing. The
routes and their answers are in [API.md](API.md).

## Configuration

Everything below is app configuration under `social`, read and written with:

```bash
occ config:app:get social <key>
occ config:app:set social <key> --value=<value>
```

Nothing here is reachable through core's app-config API: the settings page
writes through its own validated endpoints, and a delegate can write only what
the moderation routes accept.

### Set by the app, not by you

| Key | Default | Meaning |
|-----|---------|---------|
| `cloud_url` | *(empty)* | The base address every id is built from, confirmed by an administrator on the setup screen (see [Before it federates](#before-it-federates)). Changing it by hand does not rewrite the ids already issued. |
| `setup_admins_notified` | *(empty)* | When the administrators were told, as a Unix timestamp, that somebody opened the app before it was set up. Written once so they are told once. Bookkeeping, not a setting. |
| `social_url` | *(empty)* | The app's own base URL (`…/apps/social/`), which every id is minted from and which profile links, WebFinger and NodeInfo use. Derived from `cloud_url` — never from the request — the first time the app is opened with `cloud_url` set, and again by `occ social:reset`. |
| `social_address` | *(empty)* | The hostname accounts are federated under, when it is not the host of `cloud_url`. Only set this if the fediverse address genuinely differs from the Nextcloud host, and only before the first account exists. The domain then needs [redirects to Nextcloud](#accounts-on-another-domain-than-nextcloud). |
| `service` | `1` | Unused; a leftover of the original installer. |
| `installed_version` | | Written by the upgrade machinery. |
| `media_cache_purged` | *(written by the purge)* | What the last purge of the media cache removed, as JSON with the moment it ran: files and bytes, per kind, and the rows whose files were already gone. Written by `Cron\MediaSweep` and by `occ social:media:purge` (not by a dry run); the Storage card shows it. Bookkeeping, not a setting; stored lazily, so Nextcloud loads it only when it is read. |
| `media_usage` | *(written by the job)* | The last measurement of what is on disk, as JSON with the moment it was taken. Bookkeeping, not a setting: the walk is a `stat` per stored file and belongs in the cron, so the administration page reads this rather than counting on page load. Stored lazily, so Nextcloud loads it only when it is read; a value an earlier version stored the other way is moved over the first time it is read or written. |
| `mastodon_stream_heartbeat` | *(written by the daemon)* | When `occ social:mastodon:stream` last said it was serving, as a Unix timestamp, renewed every 30 seconds and set to `0` when it stops. Bookkeeping, not a setting: the instance entity advertises a streaming address (`urls.streaming_api`, `configuration.urls.streaming`) only while this is less than 90 seconds old, so apps on a server without the daemon poll. Stored lazily. |
| `health_alert_mail` | `0` | Whether administrators also get an email about a problem, see [What to watch](#what-to-watch). |
| `health_alerts` | *(written by the job)* | The problems found, since when, and whether the administrators were told, whom that did not reach, and which notification still has to go, as JSON. Bookkeeping, not a setting. |
| `health_cron_asked` | *(written by page loads)* | When a page load last looked at whether cron runs. Bookkeeping, not a setting. |
| `setup_guide` | *(empty)* | How far the [set-up guide](#the-set-up-guide) is, as JSON; empty on a server that was set up before there was one. Bookkeeping, not a setting. |
| `test_message` | *(written by the guide)* | The last test message to another server and what became of it, as JSON. Bookkeeping, not a setting; stored lazily. |
| `secret_backup_confirmed` | *(empty)* | Which `secret` an administrator confirmed is backed up, as a fingerprint it cannot be read from. |
| `worker_heartbeat` | *(written by the worker)* | The same for `occ social:worker`, which counts as running for five minutes after it. Stored lazily. |
| `worker_managed` | `0` | Whether Nextcloud itself keeps `occ social:worker` running. Set with the button under **Background services**. |
| `stream_managed` | `0` | The same for `occ social:mastodon:stream`. |
| `directory_known` | *(written by the job)* | What `Cron\Cache` last found out about the servers the Discover page may ask: the `fediverse.info` server list and each federated peer's NodeInfo software, as JSON with when each was read. Bookkeeping, not a setting: the page reads this rather than asking those servers while somebody waits. |
| `polls_swept` | `0` | How far the closed-poll sweep has got, as a timestamp. |
| `stream_author_hosts_filled` | `0` | Set to `1` by `Cron\StreamAuthorHosts` once every post carries the host of its author in `social_stream.author_host`. Until then the domain-block and silenced-instance filters also match a post by its actor id, which is slower. Bookkeeping, not a setting. |
| `thread_roots_direct_filled` | *(unset)* | Set to `1` by `Cron\ThreadRoots` once the direct-root backfill has examined stored direct messages, repairing missing roots and roots crossing a known non-direct parent. Bookkeeping: `Cron\BackfillWatch` queues the job again while it is missing. |
| `stream_card_urls_filled` | `0` | Set to `1` by `Cron\BackfillCardUrls` once every link preview carries the hash of its address in `social_stream_card.url_prim`. Until then the timeline of a link also looks at the previews without one, which is slower. Bookkeeping, not a setting. |
| `story_secret` | *(generated)* | The secret a 24-hour short's fetch capability (the bearcap Pixelfed fetches it with) is derived from, made the first time one is published. Changing it invalidates every outstanding capability at once, which is the only revocation it needs: a 24-hour short lives a day. Never set this by hand. |
| `cache_cron_start` | `0` | Which of `Cron\Cache`'s steps the next pass begins with. Written by the job when it runs out of its five-minute budget, so the steps at the end of its list are not the ones that never run on a busy instance; a pass that finishes starts from the top again. Bookkeeping, not a setting. |
| `poster_backfill_cursor` | `0` | The nid of the last stored video `Cron\VideoPosters` looked at for a poster frame. Written by the job, five videos every fifteen minutes; a video it could not take a frame from is behind it and is not tried again by the job — `occ social:media:posters` tries every video that still has none. Bookkeeping, not a setting: delete it to have the job go through every video again. |
| `avatar_thumb_cursor` | `0` | The nid of the last cached remote avatar `Cron\Cache` gave the small thumbnail the web app draws, or `done` once it has been through them all. Written by the job, 100 avatars a pass; avatars cached since are stored with their thumbnail. Bookkeeping, not a setting: delete it to have the job look at every cached avatar again. |
| `orphaned_accounts_cursor` | *(empty)* | The `id_prim` of the last account `Cron\OrphanedAccounts` looked at for a deleted Nextcloud user; empty to start from the first. Bookkeeping. |
| `orphaned_accounts_seen` | *(empty)* | The accounts of deleted Nextcloud users `Cron\OrphanedAccounts` found, as JSON from user id to when it first saw each; it deletes them a day later. Bookkeeping. |
| `notification_digests_cursor` | *(empty)* | The user id `Cron\NotificationDigests` visited last. A run visits at most 1000 users with digests or quiet hours, in user id order, and the next one goes on from the user after this one, wrapping round to the first, so every such user gets a turn however many there are. Bookkeeping, not a setting. |
| `backups_cursor` | *(empty)* | The user id `Cron\Backups` visited last. A run queues at most 200 backups, in user id order, and the next one goes on from the user after this one, wrapping round to the first. Bookkeeping, not a setting. |
| `client_api_root` | *(unset)* | Whether the client API answered at the domain root the last time the *Mastodon apps cannot connect* setup check probed it: `1`, `0`, or unset where nothing has asked yet. Written down rather than only cached because the OAuth discovery document is built from it, and that is a route any client may call. |
| `client_api_scheme` | *(unset)* | Whether that probe's answer carried addresses in the scheme it was asked over: `0` once a proxy that drops the scheme has been seen (every absolute URL says `http` on an `https` site), which the same setup check reports. |
| `dest_nid_filled` | `0` | Set to `1` by `Version1000Date20260917000001`, or by the repair step `RaiseRecipientNidFlag` on a server first installed with 0.24.1, once every recipient row carries the post's numeric id, which is what lets the home timeline use its fast page query; a flag, because asking the table for a row with a zero nid is a full scan of the largest table the app has. Bookkeeping, not a setting. |
| `atproto_service_managed` | `0` | Whether Nextcloud runs the Bluesky service itself: set by "Start the service" and "Stop the service" on the Bluesky card, read by `Cron\AtprotoServices` and by the processes it started, which end when it is `0`. |
| `atproto_firehose_status` | *(empty)* | The firehose daemon's last report (`occ social:atproto:serve`), as JSON: whether it runs, its pid, when it started and last reported, the head sequence number and how many relays are subscribed. The Bluesky card and the setup check read it; a daemon that has not reported for a minute is shown as stopped, after the value was read again from the database, since a cron run keeps what it read at its start. |
| `atproto_crawl_accepted` | `0` | Unix time of the latest relay crawl request accepted for this PDS. Bookkeeping used by the automatic retry schedule; do not edit it by hand. |
| `atproto_crawl_attempted` | `0` | Unix time of the latest automatic relay crawl attempt, including attempts no relay accepted. Bookkeeping used to avoid requesting crawls too often; do not edit it by hand. |
| `atproto_crawl_results` | `[]` | JSON result of the latest automatic relay crawl request, keyed by relay, or an error when the request failed. Shown in the Bluesky status diagnostics; do not edit it by hand. |
| `atproto_delete_cursor` | `0` | Where the Bluesky deletion sweep got to in its slow pass over all stored Bluesky posts, 25 a run. The pass restarts at the end so posts with temporarily unavailable PDSes are retried. Bookkeeping, not a setting. |
| `atproto_delete_recent_cursor` | `0` | Where the deletion sweep's fast pass got to over the Bluesky posts published in the last seven days, up to eight pages of 25 a run. It restarts at the end of the window. Bookkeeping, not a setting. |
| `atproto_delete_max_nid` | `0` | Highest post id captured at the start of the current deletion-sweep pass. New posts wait for the next pass, so a growing timeline cannot keep the sweep's end moving forward. Bookkeeping, not a setting. |
| `atproto_detach_cursor` | `0` | The same for the sweep over the last month's local quotes of Bluesky posts, which marks a quote the quoted author detached as revoked here too. |
| `stream_archived_filled` | `0` | Set to `1` by `Version1000Date20261013100500` once every post carries a value in `social_stream.archived`. Until then every list of posts also admits a post whose column is still empty, an `OR` the database plans badly. |
| `stream_media_kind_filled` | `0` | Set to `1` by `Version1000Date20261013100500` once no post is left without a `media_kind`. Until then the Photos, Videos and media filters also judge a post by its attachments, and the narrowed timelines use the slower joined query. |
| `retention_checked` | *(written by the prune)* | How far today's retention walk has judged the old remote posts, as `day\|creation\|id_prim`. Each run carries on from it, so a post retention keeps is looked at once a day; the first run of a new day starts again from the oldest post. Deleting it restarts the walk. |
| `index_skipped` | *(unset)* | How many posts the timeline index repair (`Cron\Index`) gave up on; shown by the *index repairs* setup check. See [Posts the index repairs skipped](#posts-the-index-repairs-skipped). |
| `search_index_skipped` | *(unset)* | How many posts the search backfill (`Cron\SearchIndex`) left out of the word index; shown by the same check. |
| `search_index_failing` | *(unset)* | `cursor:count` of the chunk the search backfill keeps failing on; after two failures it indexes one post at a time until it finds the post to skip. |

### Server settings

Instance-wide settings. Every one of them is on the settings page: most on
**Server settings** and **Advanced settings** (both in the Server group), the
contact and description on **About this server**. The page validates the ranges
given here, and every one can be set with `occ` too.

| Key | Default | Meaning |
|-----|---------|---------|
| `contact_email` | *(empty)* | Who to write to about this instance. Mastodon's `instance.email`: every client reads it on its first request and shows it on the server's about page. Empty until somebody fills it in, which until now most instances never did, because nothing said it existed. |
| `contact_account` | *(empty)* | The local Aloha Social account responsible for this instance. Choose a local account by username under About this server; remote accounts and team accounts without a Nextcloud user are refused. Aloha Social stores the owning Nextcloud user id and resolves the current account when it builds `/api/v1/instance` and `/api/v2/instance`, so profile changes are reflected without rewriting the setting. Clearing the field omits the contact account. |
| `extended_description` | *(empty)* | What this instance is, written under About this server: the About page shows it, Mastodon apps get it as the instance `description` (its first paragraph as `short_description` and in `/api/v2/instance`, Theming's slogan when it is empty), and `/api/v1/instance/extended_description` serves it. Up to 10000 characters. |
| `max_size` | `10` | The largest picture or file an upload may be, in MB. 1–10240. |
| `max_video_size` | `2048` | The largest video, in MB. 1–102400. A peer will refuse a great deal less than the ceiling. |
| `image_max_edge` | `0` | The longest edge a **stored** picture may have, in pixels. `0` stores every upload exactly as it arrived — the default, and the only setting that loses nothing: this app strips metadata losslessly and re-encodes only a picture it has to rotate. Set it (480–16384) on an instance where storage costs money or whose people post from a 48-megapixel phone. A picture already inside the ceiling is not re-encoded, because shrinking nothing and losing a generation anyway is the worst of both. A picture over 5000 pixels on an edge is sent to other servers without its size, since Pixelfed drops a post that states more. |
| `image_quality` | `85` | What a re-encoded picture is stored at, 40–100. Only consulted when `image_max_edge` is set. |
| `video_transcode` | `1` | Whether videos uploaded here are re-encoded to H.264 in an MP4 by a background job; a video cached from another server is never touched. **On by default, and it does nothing where ffmpeg is not installed** — the *Aloha Social: video conversion* setup check says which it is. What it converts: `.mov`, WebM, Matroska and the other formats in `VideoTranscodeService::CONVERTIBLE`, and an MP4 whose video ffprobe does not report as H.264 (HEVC, which phones write and only Safari plays). An H.264 MP4 is never re-encoded; without ffprobe an MP4 is left as it is. Why: **Pixelfed's default `media_types` accepts `video/mp4` and nothing else**, so every `video/quicktime` posted from here, which is every video straight off an iPhone, is dropped by its inbox without a word to anybody, and Safari will not play WebM. **The converted file replaces the original, which is deleted** — re-encoding is lossy, so switch it off where the uploaded files must be kept exactly as they are. Never runs during an upload: converting a video is minutes rather than the seconds a poster frame takes, so the upload finishes as it always did. A **new post** carrying such a video is queued but **held back** while the video it carries is converted by a job of its own at the next cron run, and goes out naming the MP4 — for at most ten minutes (`VideoDeliveryHold::HOLD_SECONDS`), after which it is delivered as it is. Posts without such a video, and every post on a server without ffmpeg or with this off, are not held at all. Older videos are converted by a sweep, one every quarter of an hour, or `occ social:media:transcode` to work through a backlog now. An instance that never saved this key has it on after upgrading. |
| `video_max_height` | `1080` | The tallest a converted video is written, 240–2160. Only smaller, never larger: a 480p video is left at 480p. Only consulted when `video_transcode` is on. |
| `video_ladder` | `0` | Whether each stored MP4 is **also** written at a ladder of smaller sizes, as HLS, so a player can pick the one that fits the connection. A different question from `video_transcode`, which is about a video being playable at all elsewhere; this is about it being watchable on a phone on a train. Off by default, because it is several ffmpeg encodes per video on this server. Each rung is one file — `-hls_flags single_file` writes the rendition as a fragmented MP4 and the playlist addresses its segments as byte ranges — so a forty-minute video is three files rather than a thousand, which is also the shape PeerTube publishes. The original is kept and is what a player without HLS falls back to. Needs ffmpeg **and** ffprobe. One video every half-hour, or `occ social:media:ladder` to work through a backlog now. Built from `video/mp4` only: a `.mov` goes through the transcoder first. |
| `video_ladder_heights` | `360,720,1080` | Which heights, comma-separated, 144–2160. Heights at or above a video's own are skipped rather than upscaled, and the video's own height is always a rung, so the best rung is never worse than the file beside it. A list with nothing usable in it is refused by the admin card rather than silently replaced with the default. Only consulted when `video_ladder` is on. |
| `search_window_days` | `365` | How far back a content search scans while it cannot use its word index: before `Cron\SearchIndex` has indexed the posts stored before the upgrade (until `search_index_ready` is `1`), for a query that is only the beginning of a word, and for one made only of the English and German function words the index leaves out (`the`, `and`, `der`, `und` …). Such a search is a range rather than one indexed word, and unbounded it reads every post the instance has ever stored; a year covers what anybody is looking for. `0` searches everything, which an instance small enough can afford to say. A search for whole words reads the index and is not bounded by this. |
| `rec_remote_discovery_paused` | `0` | Stops For you's remote Fediverse and Bluesky discovery requests; posts already here are still ranked. |
| `rec_learning_paused` | `0` | Stops For you's activity learning for everyone, including accounts that opted in. |
| `local_actor_cursor` | `''` | Bookkeeping, not a setting: where the cron's local-account refresh walk got to. It used to read every local account into memory on every pass; it pages now, and this is what makes the next pass carry on rather than start again. |
| `profile_link_cursor` | `''` | Bookkeeping, not a setting: where the cron's walk over the local accounts whose profile fields carry a link got to, so the next pass checks the next ones. |
| `video_quota` | `0` | How many megabytes of video **one account** may keep here; `0` is no quota, which is what every instance has in effect today. A different question from `max_video_size`, which is a ceiling on one file: that is about a single request, this about a year of them. Off by default because an instance that has been running without a quota and acquires one on upgrade would start refusing uploads from exactly the accounts that use it most. Checked once, where an upload is written, against the size recorded on each stored file — so a video uploaded before this app recorded sizes counts as nothing until the daily usage job has been past it, which fills the column in as it walks. The **ladders this server builds do not count against it**: they are made because an administrator asked for them, are several times the size of the upload, and would turn a quota somebody was told about into one several times smaller. They are counted in what an administrator is shown, because they are real disk. Who is holding what is under **Administration → Aloha Social → Media & Storage**. |
| `nsfw_policy` | `default` | What happens to media somebody marked sensitive, for readers who have not chosen for themselves. PeerTube's three NSFW policies under Mastodon's names for the same three states: `show_all` (PeerTube's *display*), `default` (its *blur* — covered, the blurhash showing, one press away, and what this app has always done) and `hide_all` (its *hide* — not drawn, and no button to draw it). Anybody can override it for themselves under **Settings** in the app, and "follow the instance" stays a state of its own, so changing this moves everybody who is following it and nobody who has chosen. A **content warning is a different thing** and always covers its post, whatever this says. |
| `review_videos` | `0` | Whether every post with a video on it waits for a moderator. The third rule of the review queue, beside a new account's first post and the spam rules, and the one an instance that hosts video wants: a video is minutes of somebody's attention and a great deal of somebody else's disk. **Unlike the other two it is not about the account** — a trusted account with a thousand posts behind it is held by it too, every time, because what it is about is the video. A moderator's own video is not held, and neither is a direct message. Under **Administration → Aloha Social → Moderation → Posts waiting for review**, as **Hold every post with a video on it**. |
| `inbox_throttle` | `300` | Incoming inbox requests allowed per minute, per source address (an IPv6 address by its /64) before the signature is checked, and four times that per verified origin host. `0` accepts everything, which is what an instance behind its own rate limiter wants. |
| `rate_limit_user` | `900` | How many client API requests one **signed-in account** may make per window, whether it comes with its Nextcloud session or with a Mastodon app's token. The routes that fan out — search, the directories, the follow graph, threads, an account's collections, related hashtags — carry limits of their own and Nextcloud enforces those (for a token the app does, as Nextcloud does not know the token's account); this is the budget for everything else, which was some three hundred routes with no limit at all. Generous on purpose: it exists to stop a scraper reading the whole instance at machine speed, not to pace an app. One budget for the whole API, not one per route. `0` switches it off, which is what an instance behind its own limiter wants. Federation, the internal queue and the routes that serve bytes (attachments, avatars, emoji, GIFs) are never counted, and an account's RSS feed has a limit of its own, 300 a minute per address — one public page is forty requests for pictures, and deliveries arrive in bursts from a handful of addresses. |
| `rate_limit_anon` | `300` | The same budget for a caller with **no account**, counted per address (an IPv6 address by its /64). |
| `rate_limit_window` | `300` | How long that window is, in seconds. |
| `token_max_days` | `365` | How many days an OAuth access token works from the moment it was issued, **however much it is used**, for an app that has never refreshed it. Almost every Mastodon app is one of those — Mastodon itself issues tokens that never expire and no refresh tokens, so the apps never learned to refresh — and for them this is how often they ask the person to sign in again; a year keeps that to once a year, as before. An app that refreshes is not affected: past this its access token is refused, it refreshes, and from then on `refreshed_token_hours` applies. Each person sees when an app signs out by itself under **Settings → Apps → Authorized apps**. `0` lets a token in use live for ever. |
| `token_idle_days` | `90` | How many days an app may go **unused** — no request with its access token, no refresh — before it is signed out and its push subscription removed. Every use moves the date on, so an app in daily use never meets it; a phone in a drawer does. At least `1`. |
| `refreshed_token_hours` | `24` | How many hours an access token works when it was issued by a **refresh**. An app that has refreshed once has shown that it renews its token by itself, so its tokens can be short-lived: a token copied off the device stops working within this, and the app does not notice. The refresh token itself is rotated on every use, and one used twice signs the app out. `0` counts these tokens by `token_max_days` like any other. |
| `follow_limit` | `100` | How many follows **one account** may send in an hour. A compromised account, or one running a script, can fan out follows to thousands of servers from this instance's address in a few minutes — every one a signed request this instance is answerable for. An hour rather than a day because what this catches is a burst. Imports have a limit of their own, the next row, and while one is recent it is added to this one, so a person can follow somebody while their import runs. Following again an account that is followed already is never refused. Counted from the rows, so it holds on an instance with no memcache. `0` is no limit. |
| `import_follow_limit` | `1000` | How many accounts an **import** may follow for one account in an hour: moving here from another server, a follows file, an archive, the follows of a Bluesky account. An import that reaches it waits and goes on by itself, so a person who follows 4500 accounts is through after about five hours. Lower it on a small server if the deliveries are too many at once. `occ social:account:import-follows` has no limit, since it cannot wait and the administrator chose the file; `occ user:import` cannot wait either, and names what was over the limit: run `social:account:import-follows` with the archive's `following_accounts.csv` afterwards. `0` is no limit. |
| `atproto_opaque_records` | `10000` | How many records **one account** may keep in its Bluesky repository in collections Aloha Social has no role for — anything other than posts, likes, reposts, follows, blocks, the profile, the chat setting, lists, list items, starter packs, feed generators, gates and profile links. Apps can write such records and this server stores and publishes them as written, so without a cap one app could fill the repository and every relay copying it. A write past the cap is refused with an `InvalidRequest` error naming the limits; deleting such records stays possible. Records brought by a move are counted but never refused. `0` is no limit. |
| `atproto_opaque_mb` | `50` | The same cap in megabytes: the total size of those records, as stored. `0` is no limit. |
| `atproto_kept_records` | `100000` | How many lists, list items, starter packs, feed generators, thread and post gates and profile links **one account** may keep in its Bluesky repository, counted together. Bluesky apps write these and this server stores and publishes them as written; the limit is far above what a person collects and there to stop an app that writes without end. A write past it is refused with an `InvalidRequest` error naming the limits; deleting stays possible, and what this server writes itself or a move brings is counted but never refused. `0` is no limit. |
| `atproto_kept_mb` | `100` | The same cap in megabytes: the total size of those records, as stored. `0` is no limit. |
| `atproto_move_repo_mb` | `256` | The largest repository, in megabytes, a Bluesky account moving here may bring, whether this server downloads it (*Bring your Bluesky account here*) or a tool sends it (`com.atproto.repo.importRepo`). The repository is read into memory whole and takes about three times its size while it is checked and written, so the limit that applies is also never more than a quarter of PHP's `memory_limit` in the process doing it: the background job for a move started here, the web server for a tool's import. With Nextcloud's recommended 512 MB that is 128 MB; raise `memory_limit` (for `php-cli` and the web server) together with this to take larger accounts. A repository over the limit stops the move with `repo-too-large` (a tool gets **413**). An account of 100,000 posts and likes is roughly 30 to 50 MB. `0` is no limit but memory's. |
| `domain_media_quota` | `0` | How many megabytes of media **one other server** may keep here. Every picture on a post somebody here follows is fetched and cached, and nothing bounded that by where it came from: one server posting large images at a high rate fills the disk of every instance that follows anybody on it. The server is the host of the file's own address (its `url`), which for a Mastodon instance is often a separate media host. Counted from the figure the daily storage walk takes, plus successfully cached bytes from that host since — rejected or unreadable downloads do not spend quota. The figure is up to a day coarse and errs towards refusing early. Off by default, because an instance that has been federating for a year and acquires a quota on upgrade would start refusing the pictures of the servers it talks to most. Who is holding what is under **Administration → Aloha Social → Media & Storage**. |
| `secure_mode` | `0` | Refuse ActivityPub fetches that are not signed. Mastodon's secure mode. Turning it on makes this instance invisible to every peer that does not sign what it asks for, and to every anonymous reader; it is a decision about who to federate with, not a hardening step to apply by default. |
| `publish_blocks` | `0` | Publish the blocked and silenced instances, with their public reasons, on `/api/v1/instance/domain_blocks`, the way Mastodon does, so somebody choosing a server can see who it will not talk to. Whether *this* server wants that read by anybody is a disclosure decision. |
| `allow_self_signed` | `0` | Accept peers whose certificates do not check out. **Development only**: on a server anybody else uses, this hands every federated request to whoever can answer for the address. |
| `hide_instance_counts` | `0` | Keep the number of accounts and posts out of the public instance metadata, which anybody can read without logging in and fediverse crawlers collect: `/api/v1/instance` and `/api/v2/instance` then report `0`, NodeInfo leaves `usage.users.total` and `usage.localPosts` out, and `/api/v1/instance/activity` reports `0` posts a week. Either way the account count is the accounts of this app — local accounts that are not deleted or suspended — never every Nextcloud user. Set from the Server card. |
| `stories` | `1` | Whether this instance offers Shorts — a picture or a video that is gone in a day. Off, the bar goes from the timeline and nothing new is taken; what was posted expires as it would have. Set from the Sections card. |
| `gif_pack` | `1` | Whether the composer offers the animated emoji pack (Google's Noto Animated Emoji). What ships is the list, not the pictures: the server fetches each picture once from `fonts.gstatic.com` and keeps it in appdata — `Cron\GifPack` the first screenful ahead of time, the rest as somebody picks them. Readers' browsers only ever ask this server. `0` fetches nothing and leaves the picker with what `occ social:gif add` added. On a server whose `config.php` sets `has_internet_connection` to `false` the pack is not offered and nothing is fetched, whatever this says. Set from the Features card. |
| `section_photos` | `1` | Whether the Photos section is offered in the sidebar: the same posts read through one filter. Turning it off hides the section and stops it being offered; the posts are not touched, and turning it back on shows them again. Set from the Sections card. |
| `section_videos` | `1` | The same for the Videos section. |
| `group_lists` | `[]` | Which Nextcloud groups become lists for their members, as a JSON array of group ids; at most 100. Empty is no groups, which is the default: every group a person was in used to become a list, which tells everybody in a group who else is in it. A group that no longer exists is dropped when the setting is read, not written back. Set from the Sections card. |
| `interests` | `1` | Whether For you is offered. Off hides the feed and stops all learning, keeping what was learned. Changing it invalidates pending learning events from open pages. An upgrade that finds the retired `rec_v4_enabled` on turns this on, then removes that key and `rec_force_legacy_feed` (`Version1000Date20261213000001`). See [For-You.md](For-You.md). |
| `interests_default` | `0` | Whether hashtag-interest learning is on for a user who never set **Learn from my reading** themselves. **Off by default, so learning is opt-in**: each user turns it on under Settings → Reading → For you. `1` makes it the default for everyone who has not chosen; a user's own choice always wins. Switching it off does not delete anything learned, and For You keeps using it; learning resumes when it is on again. An upgrade removes a stored `1` once (`Version1000Date20261108400000`), because the For You card used to save it with every other value. It does not grant consent to the separate activity learning. |
| `interests_half_life` | `30` | How fast a learned hashtag's score fades, in days (1–365). Set from the Advanced settings card. |
| `interests_threshold` | `3` | The score a learned hashtag needs to count as an interest (0.5–20). Set from the Advanced settings card. |
| `interests_cap` | `30` | The most hashtag interests one reader has (5–100). Set from the Advanced settings card. |
| `interests_window` | `7` | How many days back the hashtag ranking that feeds For you looks for posts (1–30). Set from the Advanced settings card. |
| `cache_actor_days` | `180` | Days to keep a cached remote account nobody here refers to any more — not followed, not following, no post stored, no relation pending — before `Cron\Cache` evicts it with its avatar. `0` disables the sweep. |
| `media_cache_days` | `30` | Days to keep a cached copy of another server's media — an attachment, a remote account's avatar or header, or a custom emoji — before `Cron\MediaSweep` deletes it; it is fetched again when somebody next looks at it. `0` disables the age limit. Set from the Storage card. See [The media cache fills the disk](#the-media-cache-fills-the-disk). |
| `media_cache_mb` | `5120` | Megabytes the cached copies of other servers' media may take up in all; `Cron\MediaSweep` deletes the oldest until they fit. `0` disables the size limit. Set from the Storage card. |
| `atproto_oauth_trusted` | `[]` | The Bluesky apps an administrator vouches for, by OAuth client id, as a JSON array: the Bluesky sign-in consent page shows those apps' own name and logo, which it never takes from an app on its own word. Set from the Bluesky card. |

### Moderation and federation

| Key | Default | Meaning |
|-----|---------|---------|
| `access_type` | `all_but` | `all_but` — federate with everyone except the listed instances (block list). `none_but` — federate only with the listed ones (allow list). |
| `access_list` | `[]` | The instances on that list, as a JSON array of hostnames. An entry covers every subdomain of itself. Managed from the settings page and by `occ social:fediverse`. |
| `silenced_list` | `[]` | Instances whose accounts are kept out of the public and global timelines but stay readable for whoever follows them. The middle tier a block does not have. |
| `retention_days` | `0` | Remote statuses older than this that no local user interacted with, follows the author of, or replied below are deleted, with their cached attachments. `0` disables it. Local content is never touched. |
| `notification_retention_days` | `90` | In-app notification rows older than this are deleted by the same prune, whether or not `retention_days` is set. `0` keeps them for good. |
| `notification_policy_defaults` | *(calm)* | What the notification policy of a **new** local account starts as, as JSON with the five keys of Mastodon's policy, each `accept` or `filter`. Unset, it is the calm policy: people the account does not follow, accounts younger than 30 days, private mentions it did not ask for and accounts this server limited are **held for review** (no bell, push or mail; they wait in the account's requests), everyone else gets through. Read once, when the account is created — the first-run screen, `occ social:account:create`, an external user's sign-up and every other path go through the same `AccountService::createActor()` — so changing it **never touches an existing account**; accounts from before this setting existed keep receiving everything until their owner chooses. Written through `GET`/`POST /apps/social/admin/notification-policy` (administrators only, not delegates; any value but `accept` or `filter` is refused with a 422, because an administrator decides what waits for review, never what is thrown away), whose current value the settings page receives as `notificationPolicyDefaults`. |
| `federate_blocks` | `1` | Whether a user's own blocks are federated to the blocked account's instance. `0` keeps them local. |
| `publish_video_objects` | `auto` | The wire shape of a post that is one video, per receiving server: ActivityPub `Video` (PeerTube's shape, which PeerTube requires; a `Note` it drops) or `Note` with the video attached (which Pixelfed requires; Mastodon reads either). **`auto`**: `Video` to servers running PeerTube, `Note` to everybody else. A server's software is read from its NodeInfo: from the directory's cache when it is there, and otherwise asked by the delivery job just before the post is sent (at most 8 servers per worker run, two requests each, through the same outbound guard and access list as every delivery; an answer is kept a week, no answer a day). The inline delivery inside the posting request never asks; such a row is left to the queue worker. The post's own address answers PeerTube's fetch with the `Video` too, decided by the host that signed the fetch. **`on`** (or `1`): `Video` to every server not known to be Pixelfed, with no lookups. **`off`** (or `0`): `Note` to every server, PeerTube included, and no channel is made for an account's videos — PeerTube then never shows them. Accounts get their video channel (the `Group` PeerTube files a `Video` under) the first time they post a video, unless this is `off`. |
| `starter_pack_sources` | unset | Where starter packs are read in from, as a JSON array: a handle (`"user@host"`) reads every public collection of that account, an `https://` address reads that one collection, and `"bluesky:suggested"` reads Bluesky's suggested starter packs while Bluesky is on. Unset reads the collections @Gargron curates on mastodon.social (`Gargron@mastodon.social`) and Bluesky's suggestions; `[]` reads none and removes what was read. Set from the Starter packs card. Read once a day, or now with `occ social:starter-packs:refresh`. Only collections marked discoverable and not sensitive are offered, and only the members whose own server authorized their inclusion (FEP-7aa9), at most 50 a pack. An account you silenced or suspended, one on a server you block or silence, and a Bluesky account you block is left out of every pack, and a pack by such a curator is not offered. A server that does not answer on the day keeps what was read from it last time. The `starter_packs` value set to `[]` hides these packs too. |
| `network_stats` | `1` | Whether the statistics page may ask [FediDB](https://fedidb.com) how big the fediverse is — servers, accounts, accounts that posted in the last month — to show beside the number of servers this one federates with. One request every six hours for the whole instance, carrying no account, no query and nothing about this instance; a survey that does not answer is left alone for half an hour. The request is made by a background job after somebody opened the page with figures that are due, never while the page loads: until it has run once the section is missing, and the last figures stay for up to thirty days while a survey is down. Set it to `0` and the section is absent rather than zeroed: an instance that makes no outbound request to draw a page is a legitimate thing to want. The same value governs the **growth** section below it, which asks [Fediverse Observer](https://fediverse.observer) for the last two years month by month — FediDB publishes a snapshot and no history, so the shape over time comes from a second survey, once a day. The two do not agree about the totals, because they crawl different servers and count dormant accounts differently, so the page keeps them apart and names each: a page that averaged them would produce a number neither survey would stand behind. |
| `rules` | *(empty)* | The instance rules shown by `/api/v1/instance/rules`, one per line. |
| `verification_account` | *(empty)* | The local account this server verifies accounts in the name of, by actor id; set under Moderation → Verified accounts (administrators only). See [Moderating](#moderating). |
| `review_first_post` | `0` | Hold the first post of an account that has published nothing here yet, for a moderator to see before it goes out. Off by default; turn it on where accounts are handed to strangers. An administrator's own posts are never held — a moderator waiting on themselves is a circle, and on a new instance the first post is theirs. |
| `review_posts` | `1` | How many posts an account must have had published before its posts stop being held. `1` is first-post review as it has always meant. An account graduates by having that many posts approved — a person having looked at it that many times, which is the only measure of trust here that is not a guess. Capped at 20. |
| `autospam` | `1` | Hold a post that trips one of the spam rules — more than five links in a short post, or more than five mentions from an account nobody follows and that follows nobody. Nothing is ever refused by the rules, only shown to a person. |
| `ai_tags` | *(empty)* | Hashtags that label a post as **made with AI**, comma-separated, added to the built-in list (`#aigenerated`, `#aigeneratedart`, `#generatedbyai`, `#genai`, `#generativeai`, `#madewithai`, `#midjourney`, `#stablediffusion`, `#dalle`, `#dalle3`, `#sora`, `#fluxai`, `#comfyui`). Compared without the `#` and without regard to case; a built-in tag cannot be removed. The generic topic tag `#AI` is always ignored, even if listed here; tags such as `#aiart`, `#aiimage`, `#aiphoto` and `#aivideo` are not built in but an administrator can add them. A reader who turns on **Hide posts made with AI** under Settings → Blocked and muted is shown no post carrying one of these tags, and no post whose picture states machine-generation provenance in its metadata (IPTC `DigitalSourceType` of `trainedAlgorithmicMedia` or `compositeWithTrainedAlgorithmicMedia`, in XMP or inside a C2PA manifest — read when the picture is stored, before the metadata is stripped). **What this can and cannot do:** it recognises *labels* — a hashtag the author or their tool added, a provenance mark a generator wrote into the file — and nothing else. A generated post that carries neither is not recognised; a real photograph tagged `#ai` by its author is not mistaken for generated. There is no classifier here and there should not be one. |
| `blocklist_sources` | `[]` | The published block lists this instance follows, as JSON: one object per source with its id, where it is fetched from, which format it is in, whether it is on, and what the last run did. Empty until an administrator turns one on under **Block lists**; `Cron\BlocklistSync` re-reads the sources that are on daily. See [following a published list](#commands-by-task). |

### Media & Storage

`local_media_quota` is how many megabytes of media each local account may
store. Its default is `0`, no quota: an instance that got one by updating would
start refusing uploads from the accounts that use it most, and an import would
leave out what does not fit. Once set, it applies to every local account,
existing ones and those from OIDC or another Nextcloud user backend included.
People who registered here themselves have `external_media_quota` instead, set
under [External users](#external-users-1).

The stored size of local attachments and profile banners is counted. Generated
previews, video variants, custom video posters, avatars and media cached from
other servers are not. Both quotas are separate from Nextcloud's quota for
personal files, because Aloha Social stores media in app data. Lowering one
never deletes media, but an account over it cannot add more until it uses less
or the quota is raised.

The uploads of an account with a quota are stored one after the other, through
Nextcloud's locking provider; several web servers need a shared one. An upload
that has waited ten seconds goes ahead, so uploads at the same moment can
exceed the quota by the size of the files being stored.

### External users

Set from the External users cards; these are the keys they write.

| Key | Default | Meaning |
|-----|---------|---------|
| `external_enabled` | `0` | Whether people without an account may register one for Aloha Social. |
| `external_max` | `100` | How many external accounts may exist. |
| `external_media_quota` | `1024` | Megabytes of media each external user may upload. `0` is no quota. |
| `external_signup_mode` | `approval` | `open`, `approval` or `invite`. |
| `external_verify_email` | `1` | Whether the email address is confirmed before the account is made. |
| `external_min_age` | `16` | The age a person confirms at registration. `0` asks nothing. |
| `external_reserved` | `[]` | Usernames nobody may register, as a JSON array, on top of the built-in ones. |
| `external_user_invites` | `0` | Whether every user may send invitation links. |
| `external_signup_notice` | *(empty)* | The additional registration and privacy information shown on the introduction page and beside the form, as plain text. Empty shows the translated template text. |
| `external_signup_pow` | `1` | Whether a registration without an invitation has to carry a proof of work that the browser computes. `0` switches it off. |
| `external_signup_pow_bits` | `20` | The difficulty of that proof of work, in leading zero bits of a SHA-256 hash, `12` to `24`. Each step doubles the work. |
| `external_signup_notice_required` | `0` | Whether registering requires ticking that the notice was read. With it on, the notice's version, the time and the text as accepted are recorded with the account (the per-account keys below). |

### Aloha Directory

| Key | Default | Meaning |
|-----|---------|---------|
| `directory_advertise` | *(empty)* | Whether the server is listed in the Aloha Directory. Empty means yes while anybody can sign up and the server has a public address, once its profile is complete. Set by *Listed in the Aloha Directory* or an explicit request to enrol; automatic enrolment preserves an unset choice. See [Aloha Directory](#aloha-directory). |
| `directory_advertised_accounts` | *(empty)* | The most free accounts the heartbeat reports. Empty reports all of them. |
| `directory_aloha_list` | `1` | Whether search asks the curated providers of `search.json`. |
| `directory_list_mirror` | *(empty)* | An `https://` address to read the lists from instead of the directory. |
| `directory_url` | `https://directory.aloha.social` | The directory itself; change it only for a staging directory. |
| `directory_root_keys` | *(empty)* | A JSON object of root key ids and base64url public keys, used instead of the keys the app pins. For a staging directory. |

### Per account

User values under the app `social`, written by the app for one account and
read back by it; `occ user:setting <user> social <key>` shows them. The For
you learning switches a reader sets for themselves are listed in
[For-You.md](For-You.md).

| Key | Default | Meaning |
|-----|---------|---------|
| `app_settings` | *(unset)* | The Pixelfed app's own switches for this account, as JSON (`updated_at` and the `common` groups), stored for `/api/v1.1/compose/settings` the way Pixelfed stores them so that a reinstalled app finds itself as it was left. Only Pixelfed's own switches are kept; the server interprets none of them. |
| `break_reminder_minutes` | *(unset)* | After how many minutes of continuous use the apps suggest a break: each person's own choice under **Settings → Reading → Break reminder** (or from an Aloha Social app), 30 while unset, `0` off. There is no server-wide setting. |
| `external_signup_notice_version` | *(unset)* | The version of the signup notice an external user accepted, when `external_signup_notice_required` was on at registration. Removed with the account. |
| `external_signup_notice_accepted` | *(unset)* | When they accepted it, as a Unix timestamp. |
| `external_signup_notice_snapshot` | *(unset)* | The notice's text as it was when they accepted it. |
| `handle_publish_failed` | *(unset)* | When Nextcloud last refused the account's fediverse handle on its profile, as a Unix timestamp. Publishing the handle is not tried again for a day after that, and the value is cleared once a publish succeeds. |
| `keyboard_shortcuts` | *(unset)* | `0` once the account turned the web app's one-key shortcuts off with **Use keyboard shortcuts** in the Keyboard shortcuts list (`?`); anything else leaves them on. |

### System configuration

Two `config.php` values, neither documented anywhere else:

| Key | Default | Meaning |
|-----|---------|---------|
| `social.checkssl` | `true` | Whether the WebFinger setup check verifies the certificate it is offered. Set it to `false` on an instance using a certificate the server itself does not trust. It affects the probe only — federation still verifies. |
| `social.tests` | *(unset)* | Enables `GET /apps/social/test/{account}/`, a WebFinger self-test. Leave it unset outside development. |

And two of Nextcloud's own that matter here: `allow_local_remote_servers`,
which must be on for an instance to federate with anything on a private
address — a development arrangement — and `has_internet_connection`, which,
set to `false`, stops the animated emoji pack being offered or fetched.

---

## Commands by task

The full reference is [OCC-Commands.md](OCC-Commands.md); these are the ones an
administrator reaches for.

**Is it working?**

```bash
occ social:check:install            # the setup checks; reads only, changes nothing
occ social:check:install --offline  # the same without the ones that use the network
occ social:queue:status             # what the outbound queue is doing
occ social:debug:details <id>       # who can see one post and where it lands
```

`social:check:install` also counts the follows and posts that point to an
account that is no longer cached. It only reports them.
`occ social:check:install --repair` removes them and gives every local account
the self-follow its Home timeline needs. `--config` prints the app
configuration too.

Aloha Social also repairs the recipient and hashtag side indexes automatically in
bounded five-minute cron passes. Each pass visits at most 500 streams, stores
its last fully indexed NID, and resumes from there; a failed row is retried on
the next passes, and after five failures it is logged as skipped and the walk
moves on. Once the walk reaches the newest post the repair is complete
(app config `index_done` = `1`) and the job does nothing more; deleting that
key runs it again from the stored cursor. Keep Nextcloud background jobs
working as `Cron\Index` relies on them. The manual `occ social:check:install --index --force` remains a full
rebuild for administrators; it clears and repopulates both indexes and should
not be scheduled as a cron command.

**External users**

```bash
occ social:external list                                        # who, and how many of how many
OC_PASS=... occ social:external add <handle> --email EMAIL --password-from-env
occ social:external promote <handle>                            # make one an ordinary account
```

**Users deleted while the app was disabled**

```bash
occ social:account:orphans                  # accounts whose Nextcloud user is gone
occ social:account:orphans --delete         # delete the ones Nextcloud deleted
```

Deleting a Nextcloud user deletes their Aloha Social account, but only while
the app is enabled. An account whose user was deleted while it was disabled
stays live: it still resolves, and no `Delete` reaches other servers. The
`Cron\OrphanedAccounts` job finds such accounts every day and deletes them a
day after it first sees them; `social:account:orphans` lists them now. An
account counts as orphaned only when Nextcloud itself deleted the user: no
user backend knows the id and Nextcloud holds no settings for it any more.
While a user backend such as LDAP or SAML is switched off or unreachable its
users still have their settings, so their accounts are listed as
`unconfirmed` and never deleted automatically.

**Delivery is behind**

```bash
occ social:queue:process            # drain it now instead of waiting for cron
occ social:queue:retry              # give failing deliveries the full run of retries again
```

**Moderation**

```bash
occ social:fediverse list                  # the access list; bare, it prints the mode
occ social:fediverse add <instance>        # block it (or allow it, in allow-list mode)
occ social:fediverse remove <instance>
occ social:fediverse import <csv_file>     # add reviewed CSV domains to a block list
occ social:fediverse import <csv_file> --dry-run   # print what it would add, change nothing
occ social:fediverse silence <instance>    # out of the public timelines, still followable
```

`import` reads the first CSV column, accepts a `#domain`/`domain` header or a
plain one-domain-per-line file, validates the complete file before changing
anything, and adds the domains to the existing `all_but` block list. It refuses
allow-list mode, does not fetch or enable a list on its own, and applies the
normal audit and queued domain-purge behavior to every new entry.

The same import is on the admin page under **Block lists**, with a file picker
and a preview: it reads the file, says how many servers it would block and how
many it would silence, and changes nothing until the button under that number
is pressed. The page and the command run the same code, so a list imported one
way cannot turn out to have been read differently the other.

**Following a published list.** The same section offers two sources, both off
until an administrator turns one on:

| Source | What it is |
|--------|------------|
| `mastodon.social` | that server's own moderated-servers list, through Mastodon's `/api/v1/instance/domain_blocks` |
| `thebad.space` | a shared list rather than one server's, as a CSV export by how many of its participating servers agree. The default is `/80`: what eighty per cent of them block |

A Mastodon server answers `/api/v1/instance/domain_blocks` only where its
administrators turned publishing on, and most have not — which is why one such
server is offered rather than a row of them. Point either source at another
server's endpoint to follow that one instead; a server that does not publish
answers "that server did not hand over a list" rather than failing.

A followed source is re-read once a day by `OCA\Social\Cron\BlocklistSync`.
**Check now** reads one immediately; for a source that is off it reports what
following it *would* do, which is how to read a list before adopting it.

Turning a source off stops it being re-read. It does not undo what it already
applied: a block purges what this instance held of that server, and that does
not come back.

**Severity is honoured.** A row marked `suspend` blocks the server; a row
marked `silence` silences it — out of the public, global and hashtag timelines,
still followable — and a row marked `noop` does nothing. Reading the column and
blocking everything would delete what this instance holds of servers the source
merely limits: of mastodon.social's 276 entries, 30 are silences, and of The
Bad Space's 200 at the 80% threshold, 2 are. A list with no severity column is
a list of blocks, which is what a bare one-domain-per-line file has always
meant here.

Every entry added queues a domain purge, which deletes what this instance holds
of that server, so the import asks before it writes — `--no-interaction` skips
the question, and `--dry-run` prints the domains and changes nothing. A row
naming a single label (`com`, `localhost`) is refused, because an entry covers
every subdomain of itself and one such row would block a whole top-level
domain; so is a row naming this instance. That is not a public-suffix check:
`co.uk` still passes, which is what `--dry-run` is for. Files over 8 MB are
refused unread. An
administrator can download and review a [The Bad Space CSV export](https://tweaking.thebad.space/exports)
before importing it; the export source and moderation policy remain the
administrator's choice.

**IP blocks**

An IP block refuses an address or range everything Aloha Social serves. Blocks
are made under **Moderation → Blocked addresses**, or through the admin API
(`POST /api/v1/admin/ip_blocks`). Both refuse
a range wider than a /16 (IPv4) or a /32 (IPv6) and one holding your own
address as the server sees it: behind a reverse proxy that Nextcloud does not
trust (`trusted_proxies`), that address is the proxy's, and blocking it would
shut everybody out. Nextcloud administrators also reach the admin API and the
settings page from a blocked address, so they can always lift a block. Where
that is not enough, for example from a token or a script, use the console:

```bash
occ social:ip-blocks:list                     # every block, with its id
occ social:ip-blocks:remove <id-or-range>     # lift one; the range completes in the shell
```

**Housekeeping**

All of these are also under **Server → Tools**.

```bash
occ social:stream:prune             # apply retention, purge finished queue rows and old notifications
occ social:media:purge              # apply the media cache limits now (see --help for one-off limits)
occ social:cache:refresh            # re-fetch cached remote accounts and waiting remote media
occ social:domain:purge <instance>  # remove what a now-blocked instance sent
```

**Starting over**

Also under **Server → Tools → Start over**.

```bash
occ social:reset                    # empties every Social table; asks twice
occ social:reset --uninstall        # removes everything the app stored and disables it
```

---

## Running a large instance

Everything below is optional and nothing on a small instance needs any of it.
These are the three things that stop working first as an instance grows, and
what to do about each.

**Install `notify_push`.** Without it every open tab asks the server for the
home timeline and the unread count **every thirty seconds**; with it the server
tells the client instead and the poll drops to once every five minutes — a
tenfold cut in the request volume, for one app install. The polls also answer
`304` now when nothing has changed, so even without it most of them cost an
index probe and an empty response rather than a rendered page, and a tab
nobody is looking at does not poll at all: it catches up once when it is
returned to, and while the server keeps failing it backs off to one attempt
in five minutes.

**Run delivery workers.** One is a click away: **Start** next to "Fast delivery"
under **Administration → Aloha Social → Server → Background services**.
Nextcloud then runs it, and a background job starts it again within minutes
when it ends, so cron has to work. **Live updates for apps** beside it does the
same for `occ social:mastodon:stream`; the web server has to pass
`/api/v1/streaming` on to it, and the page says so when it does not. Where cron
runs in another container than the web server, start both as services of your
own instead: a process Nextcloud starts runs where its cron runs.

`Cron\Queue` delivers twenty servers at a time and
takes batch after batch for its 240 seconds: with peers that answer within a
second that is up to 6,000 deliveries a run, some 30,000 an hour, and when every
batch runs into a dead peer's 30-second timeout still about 160 a run. A peer
that fails is left alone — from a minute, doubling to an hour — and that is
kept in the database (`social_host_breaker`), so it holds without a memcache and
across runs: a dead server costs one timeout per wait, not one per row. An
instance whose accounts are followed across tens of thousands of servers still
outgrows that with a popular post, and `occ social:worker` is the same delivery
in a loop that does not stop; **several may run at once**, see
[OCC-Commands.md](OCC-Commands.md) for a systemd unit. Each delivers in the same
waves of twenty servers, so it is more processes, not wider ones, that add
capacity. It also sends the push notifications of Mastodon apps within seconds,
which otherwise wait for the next cron run.

**Watch the cron actually finish.** The steps are budgeted at 300 seconds a pass
and resume where they stopped, so a pass that runs out of time is normal. A pass
that *never* reaches the later steps is not: `social:check` and the Nextcloud log
are where that shows.

**Cached remote accounts** are refreshed by `Cron\Cache` for up to 90 seconds
a pass, and their details (counts, pinned posts, verified links) for up to 90
more, batch after batch of fifty, the longest-waiting first. A refresh is one
fetch, so at a third of a second to a second each that is 90 to 300 accounts a
pass, 11,000 to 36,000 a day — enough for the ten-day refresh cycle to hold
over roughly 110,000 to 360,000 cached accounts, where one batch of fifty a
pass held to about 60,000. A details refresh is three or more fetches, so it
covers fewer, 30 to 90 a pass. Past those sizes the cycle stretches and the
stalest still go first; a key that rotated in between is fetched again the
first time a signature fails to verify.

**Remote media** is fetched in the background where it cannot be fetched at
once. A post that arrives in the inbox has its attachments downloaded before
it is stored, all of them within ten seconds. Its files not here by then, and
those of a post fetched from its server or brought in by a remote timeline
sync, are queued and fetched by the queue drain — `Cron\Queue` or `occ social:worker` — eight at a
time, at most four from one server, with up to 120 seconds per wave.
`Cron\Cache` sweeps whatever still waits for up to 90 seconds a pass, the files
of posts before profile pictures, newest first. A picture somebody looks at
before then is fetched at that moment, at most eight of them at once on each web
server; without a local memory cache (`memcache.local`) they are not counted. A
server behind the fetch circuit breaker is not asked, and one whose downloads
failed is not asked again in the same run. Run `social:worker` if pictures from busy accounts appear late: without it the queue is drained every
twelve minutes.

**Plan the upgrade window on a large instance.** `occ upgrade` holds the
server in maintenance mode while the app's migrations run; `occ app:update
social` runs them at once without it, so turn maintenance mode on yourself
first (see [Upgrading](Upgrading.md#during-the-upgrade)). Upgrading from
0.24.1, what takes that time is:

- **Schema changes to `social_stream`**, the largest table:
  `Version1000Date20221118000002` (the squashed schema, which adds what 0.24
  lacked), `Version1000Date20261004000001`, `…20261008000400`,
  `…20261008000501`, `…20261008000503`, `…20261009004200`, `…20261012500100`
  and `…20261016100400`. On SQLite each of them copies the whole table, 15 to
  40 seconds per million posts apiece; PostgreSQL and MySQL/MariaDB add a
  column without rewriting the table and build an index in one pass over it.
- **Three row passes that stay in the upgrade**, because the app cannot work
  without them: `Version1000Date20260920000002` (the server of every cached
  account) and `…20260925000002` (its lowercased handle, which every lookup
  of an account by handle reads), in proportion to the cached accounts, and
  `…20261110000001` (the key `/media` finds a stored copy by, and which tells
  the media cache what is already downloaded), in proportion to the media
  documents. `…20261012500100` also reads the video posts, through an index.
- **Two one-time repair steps** on an instance that never ran them (one
  installed fresh on a 0.2x release): `BackfillStreamPostFields` and
  `BackfillRemoteVisibility` each read every post once.
- **A fixed cost per step**: Nextcloud reads the database schema for each of
  the 78 steps since 0.24.1, a fraction of a second each — about 15 seconds on
  PostgreSQL and 30 on MariaDB in all, whatever the amount of data.

The other row passes run after the upgrade, as background jobs
(`Cron\Backfill*`): which posts are news, the one spelling of each hashtag,
the counters, the quote counts, when favourites and bookmarks were set, and
the poll of each vote. Each works for up to a minute per cron run and queues
itself again until it is done; one whose process is killed goes on an hour
later from where that run started. Until a job reaches a row the app shows it
degraded rather than wrong: an older post is not in the News timeline yet,
misses the timeline of a tag it spelled differently, shows zero likes,
boosts and replies, an older favourite or bookmark sorts last in its list,
and a voter in an older poll is not told the poll closed. Keep cron running
after the upgrade; `occ background-job:worker` works through them faster.

Measured on an Apple Silicon Mac with a local SSD, PHP 8.3, SQLite 3.55,
PostgreSQL 17 and MariaDB 13.1, upgrading 0.24.1 to 1.0. The data: 100,000
posts by 2,000 accounts (0.24.1's `social:benchmark`), three in five with
like, boost and reply counts, three in a hundred quoting another, 150,000
hashtag rows of which a third are not lowercase, 30,000 favourites and
bookmarks, 30,000 media documents, 100,000 likes, boosts and poll votes and
22,000 cached accounts; and the same ten times over on SQLite.

| Database | Posts | `occ upgrade` | of which row passes | background jobs after |
|---|---|---|---|---|
| SQLite | 100,000 | 26 s (35 s before 1.0 moved them) | 2 s (9 s) | 6 s |
| PostgreSQL | 100,000 | 23 s (31 s) | 3 s (13 s) | 16 s |
| MariaDB | 100,000 | 44 s (49 s) | 4 s (16 s) | 13 s |
| SQLite | 1,000,000 | 5.6 min (6.5 min) | 47 s (144 s) | 110 s |

Runs vary by about a tenth. Time grows with the posts, the cached accounts
and the media documents roughly in proportion, so on SQLite expect around six
minutes of maintenance mode per million posts, most of it the schema changes;
on PostgreSQL and MySQL/MariaDB the schema changes cost far less. Time it on
a copy of the database first.

**From a release before 0.23** (0.10.0 and earlier) the upgrade also removes a
follow that is recorded twice — once pending and once accepted, which those
releases allowed — keeping the accepted one, and gives `social_stream_dest` and
`social_stream_tag` a primary key, which on MySQL/MariaDB rebuilds both tables.
Those releases run on Nextcloud up to 34, and that is the path the upgrade is
tested on: upgrade the app on Nextcloud 34 first, then Nextcloud.

Settings exist for size and are listed above: `search_window_days` bounds
what a content search scans when it cannot use its word index, `retention_days` bounds the remote posts kept,
and `media_cache_days` and `media_cache_mb` bound what cached remote media
costs. Both trade completeness for a bounded cost, and the default of each
is the one a medium instance wants.

`occ social:debug:benchmark` seeds a realistic amount of content and times the
timeline queries against it. Run it only on a fresh isolated database named
`social_benchmark_*` with explicit `SOCIAL_BENCHMARK_ISOLATED=1`; never on
production. See [Performance.md](Performance.md) for staged fixtures and limits.

## Backup and restore

Aloha Social keeps its state in three places, and a backup needs all three,
taken together:

- **The database**: every post, follow, account, list, notification and
  queued delivery, in the `social_*` tables (with Nextcloud's table prefix).
  Back up the whole Nextcloud database, as the Nextcloud documentation
  describes; a dump of only these tables is not a consistent backup, because
  accounts are Nextcloud users.
- **`config.php`, and in it `secret`.** Every account's ActivityPub signing key,
  and every Bluesky key (see [Keys and backups](#bluesky)), is stored sealed with
  that secret. A database restored next to another secret has accounts that can
  no longer sign anything: other servers then refuse everything they send.
- **The data directory**: the app's files are in
  `appdata_<instanceid>/social/` — the pictures and videos posted here, custom
  emoji, the instance's own GIFs and the animated emoji it fetched, imports in
  progress, and the cached copies of media from other servers.

Restore all three from the same moment, with the app at the version it had
when the backup was taken, then run `occ social:check:install`. It only reads:
it runs the setup checks and counts the follows and posts whose account is
not in the account cache. After a complete restore that count is small. A
large one means the `social_*` tables were not all restored from the same
moment. Restore the database whole again rather than running `--repair`,
which would delete the follows and posts of every account it cannot find.

**What cannot be recovered without the secret.** The ActivityPub keys cannot be
opened again: the accounts keep their posts and followers, but other servers
only accept what is signed with the key they already know, so the accounts can
no longer federate, and nothing in this app can mint a replacement other servers
would trust. The Bluesky keys can be re-sealed under a new secret only while the
old one is known (`occ social:atproto:keys:reseal`). Keep a copy of `secret`
with the database backups, and as safe as they are.

**What a smaller backup gives up.** The cached copies of other servers' media
are the largest part of the data directory and the least valuable: the
originals are on the servers that posted them. Leaving them out keeps a backup
small, at the price of those pictures being missing here after a restore. The
files posted here exist nowhere else.

## External monitoring

If you run Prometheus or Grafana, an external scheduled process can run
`occ social:metrics` as the Nextcloud service account. The command performs
only aggregate database reads and reads Nextcloud's job scheduler. It does
not execute background work, start network requests, or reveal account IDs,
tokens, post contents or peer addresses. There is no new HTTP route.

For example, with the [node_exporter textfile collector](https://github.com/prometheus/node_exporter#textfile-collector)
configured to read a private directory, use an independent systemd timer or
system cron every five minutes. Adapt paths and permissions to your deployment:

```sh
#!/bin/sh
set -eu
umask 027
directory=/var/lib/node_exporter/textfile_collector
tmp=$(mktemp "$directory/aloha_social.XXXXXX")
trap 'rm -f "$tmp"' EXIT HUP INT TERM
sudo -u www-data php /var/www/nextcloud/occ social:metrics --no-interaction --no-ansi >"$tmp"
# Publish only a complete successful collection; the temporary file has no .prom suffix.
chmod 0640 "$tmp"
mv -f "$tmp" "$directory/aloha_social.prom"
```

Arrange for the monitoring service to have read access (for example a
set-group-ID directory owned by the collector group) without making the
directory world-readable. The `task` label is distinct from Prometheus's
scrape-target `job` label. Keep the collector separate from Nextcloud's
background jobs: if Nextcloud cron stops, its own scheduled export would
stop as well. If the command fails, keep the previous successful snapshot
and alert when it becomes stale. Alert on `absent(aloha_social_snapshot_timestamp_seconds)`
or a snapshot age of more than 900 seconds, as well as an unavailable exporter
(`up == 0`). Use scrape target labels to distinguish servers.

Example PromQL expressions (adjust thresholds for your deployment):

- `time() - aloha_social_snapshot_timestamp_seconds > 900`: collector is stale.
- `aloha_social_delivery_queue_rows{state="abandoned"} > 0`: retained deliveries
  already given up on, not a lifetime count.
- `(time() - aloha_social_delivery_queue_oldest_pending_timestamp_seconds > 3600) and (aloha_social_delivery_queue_oldest_pending_timestamp_seconds > 0)`:
  an old pending delivery. Legitimate retry or media hold delays can contribute;
  investigate rather than automatically retrying it.
- `aloha_social_job_registered{task="delivery"} == 0`: delivery job is absent.
- `(time() - aloha_social_job_last_run_timestamp_seconds{task="delivery"} > 2160) and (aloha_social_job_last_run_timestamp_seconds{task="delivery"} > 0)`:
  the delivery job last ran more than three of its usual twelve-minute
  intervals ago.
- `(aloha_social_job_registered{task="delivery"} == 1) and (aloha_social_job_last_run_timestamp_seconds{task="delivery"} == 0)`:
  the delivery job is registered but has never run. Use `for: 36m` in this
  alert rule to give a new installation time to run once; keep the exporter
  availability and snapshot freshness alerts separate. This still catches a
  scheduler that never started, even when the independent collector works.

The delivery queue counts and oldest timestamp come from one aggregate query,
so a concurrent retry cannot make the failing count exceed the waiting count.
The scheduler timestamps are read separately; the entire export is not an
atomic snapshot across queue and scheduler. The earliest creation timestamp excludes finished rows and is zero if
no known creation time exists. Scheduler timestamps report when a job was
last run, not whether all deliveries succeeded. Do not treat them as proof
that remote federation worked. Keep scrape and dashboard access restricted;
even aggregate operational volumes may be sensitive.

## What to watch

Administrators are told by a notification, once per problem, when background
jobs have not run for two hours (only with Nextcloud set to **Cron**), at least
20 deliveries have been overdue for more than a day, less than 2 GiB and 3 % of
the data folder's disk is free, or a service Nextcloud runs does not come back.
The notification goes when the problem does. **Also send an email** under
**Administration → Aloha Social → Health** adds an email. Beyond that:

- **Administration → Overview.** The setup checks above are there precisely so
  that an administrator who never opens Aloha Social still hears about it.
- **The delivery queue.** A rising count of failing deliveries against one host
  is that instance's problem; a rising count against all of them is this one's.
- **`social.log` / the Nextcloud log.** Signature verification failures on
  inbound requests, and `could not federate` warnings on outbound ones.
- **Disk.** Cached remote attachments are the largest thing this app stores.
  `media_cache_days` and `media_cache_mb` are what bound them (30 days and
  5 GiB by default); turning both to `0` means keeping every picture anybody
  here ever scrolled past.
- **The audit log**, if `admin_audit` is enabled: every moderation decision,
  with the moderator who took it.
