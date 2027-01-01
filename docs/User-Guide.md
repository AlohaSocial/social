# User guide

**Reviewed against:** Aloha Social **1.0.1** on **2026-10-27**.

How to use Aloha Social as a person with an account on this Nextcloud:
getting onto the fediverse, following people, writing and reading posts, and
looking after the account. It describes the web client that comes with the
app; where something is only reachable through the Mastodon-compatible API or
a Mastodon client, it says so.

Menu and button names are the English strings of the web client. How
federation, third-party clients and other setups behave can vary; the
[integrations guide](Integrations.md) and the
[administrator guide](Admin.md) describe those limits.

## Contents

- [Getting an account](#getting-an-account)
- [Finding and following people](#finding-and-following-people)
- [Writing a post](#writing-a-post)
- [Reading](#reading)
- [Filtering out words](#filtering-out-words)
- [Managing your account](#managing-your-account)
- [Keyboard shortcuts](#keyboard-shortcuts)
- [What the web client does not do yet](#what-the-web-client-does-not-do-yet)

---

## Getting an account

A Nextcloud account is the account: the first time you
open **Aloha** from the app menu, a short screen asks whether you want a
fediverse identity here, or would rather name the one you already have
somewhere else. Nothing is created until you choose. You pick your handle on
that screen — it starts out as a suggestion made from your Nextcloud user id,
may use letters, digits and underscore with dot and dash inside, and **cannot
be changed later** — and your address is `@handle@your-nextcloud-host`. Anyone
on Mastodon, Pixelfed, PeerTube or any other server that speaks ActivityPub can
follow it. Where the administrator has Bluesky switched on, the screen also
shows the Bluesky address the account gets, `@handle.your-nextcloud-host`, as
Bluesky writes it: small letters, digits and dashes only, so `Frank_K` becomes
`frank-k`, and a handle starting with a digit gets `u-` in front. If another
account here already has that Bluesky address, a number is added to it.

**Link an existing account** creates nothing here: it writes the address you
already have elsewhere into your Nextcloud profile, so the people on this
Nextcloud can find you. The screen then says it is done and offers **Back to
Nextcloud**; opening Aloha Social again shows the same choice with a note of the
account you linked, so you can still create an account here later.

Your display name and avatar come from your Nextcloud account and are changed
there. The rest of the profile — banner, bio, profile fields — is edited in
Aloha Social (see [Managing your account](#managing-your-account)).

On the first visit the app shows a four-step introduction: your address with a
copy button (and your Bluesky address under it, where the account has one), people to follow, a way to bring the follows you already have from
another server, and a button that puts you in the composer, above the *Use it
in an app* card (see [Using it from an app](#using-it-from-an-app)). Every step can be
skipped; once closed it stays closed, and **Show the introduction again** in the command palette (⌘K or Ctrl+K) shows it
again.

### Signing in from an app for the first time

You can start with an app on your phone or computer instead of the web page:
a Mastodon app, or a Bluesky app where the administrator has Bluesky switched
on. The app opens a sign-in page in your browser, and after you log in to
Nextcloud that page first asks you to choose your username, with the same
rules and the same address preview as the screen above. **Create account**
makes your account, and the page goes straight on to asking whether to let
the app in. **Cancel** sends you back to the app, and nothing is created.
Linking an account you have somewhere else is not offered there: the app
needs an account on this server to sign in to.

An app that signs in with a Nextcloud app password instead is told, until you
have an account here, that your account is not set up yet, with the address
of the setup page: open it in a browser, choose your username, and try the
app again.

### Using it from an app

The **Use it in an app** card says what to type into an app on your phone or
computer. It is in the last step of the introduction, in **Settings → Apps → Authorized apps** while no app is signed in, and on **About this
server**. It shows only what works on this server:

- **In a Mastodon app**, the server's domain, with a copy button. The app opens
  the sign-in page in your browser, so your password is never given to the app.
  The domain is shown only once the administrators have set the server up for
  Mastodon apps; until then the card says that Mastodon apps cannot sign in
  yet.
- **In a Bluesky app**, where Bluesky is switched on, the hosting provider
  address, and a link to the app passwords in **Settings → Bluesky**
  (see [Bluesky apps](#bluesky)).
- **Which apps to use**, each with a link: the Aloha Social apps for Apple
  devices, Android, the desktop and the terminal; other Mastodon apps
  (Mastodon, Ice Cubes, Ivory, Mona, Moshidon, Tusky, and Elk and Phanpy in the
  browser), with a link to Mastodon's list of more; and the Bluesky app. The
  card has no QR code.

### Registering without a Nextcloud account

Where the administrators allow it, the login page has a **Create an account**
button, and an invitation link from somebody here leads to the same form. The
username you choose is your handle, so the same rules apply, and your address
is `@username@your-nextcloud-host` from the start; where Bluesky is switched
on, the form shows the Bluesky address it gets as well. Depending on the server you
confirm your email address first, and an administrator may look at the
registration before it becomes an account; you are emailed either way.
The confirmation email has a link and a six-digit code: type the code into the
page you registered on, or follow the link within 24 hours.

From the Aloha Social app on a phone, **Create an account** opens the same form
inside the app's sign-in window. Once the account exists you are logged in
there and taken back to the app, which then asks you to allow it, as any app
sign-in does. Where an administrator approves new accounts first, the email
saying yours is ready has a **Log in** button that continues the same sign-in.

Such an account is for Aloha Social only. You log in on the normal login page, with
two-factor authentication if you set it up or the server requires it, and
land in Aloha Social. Your personal settings for your details, password, security,
appearance and notifications are there; Files, Talk and the other apps are
not, and Nextcloud's own desktop and mobile clients are refused. Mastodon apps
can. **Settings → Apps → Your storage** shows how much of the space the server gives
each such account your pictures and videos take up. Deleting your Aloha Social
account deletes the whole account.

Where the administrators let everybody invite people, **Invite people** on
the People tab of **Discover** makes an invitation link: it works once and for a week. Such an
account for Aloha Social only cannot invite people.

## Finding and following people

- **Search.** The search box at the top of the sidebar looks through the
  people, hashtags and posts this server knows. Somebody this server has never
  met is found by their full handle, `@someone@example.org` — or, where this
  server is connected to Bluesky, `@someone.example.com` — or a profile or post
  link: press **Enter**, or **Look up** under the heading, and their own server
  is asked. While you type, only this server is searched. When nobody is
  there, the page says so.
- **Discover** (in the sidebar) has five tabs: **People** (suggestions, with
  the people who share your Nextcloud and have said where they are on the
  fediverse listed first under *On your Nextcloud*), **Starter packs**,
  **Photos** and **Videos** being looked at, and **Hashtags** that are
  trending, ranked over a window you pick.
- **Find people across the fediverse** opens the People tab. Type a
  name, a handle or a subject and this server asks several directories at once —
  its own first, then the ones its administrator configured — and offers a
  **Follow** on every row. Pick one directory with the buttons under the box to
  ask only that one. Servers that did not answer are named under the results, so
  a short list is never mistaken for an empty fediverse. Somebody this server
  already knows opens here; a stranger opens on their own server. Somebody who
  is in none of these directories is found by their full handle in the search
  at the top of the sidebar.
- **Look at who they follow**, on the People tab, suggests the people the
  people you follow follow. Once it has answered, **Constellation** shows the
  same suggestions as a small sky: you in the middle, the people you follow who
  led somewhere around you, and the suggestions at the edge, tied to whoever
  they came through. It settles by itself; drag a star anywhere and it stays
  there, and press one to follow. **List** puts it back. Every star is a
  button that says who it is and why, so a keyboard gets there too.
- **Your island and its neighbours** closes the People tab: a map of the
  fediverse as islands. Your own server is in the middle, with your picture on
  it. Around it is an island for each server you follow people on (up to
  eight, larger where you follow more people), each joined to yours by a canoe
  route, and the sentence under the map says how many there are.
- **Starter packs** are named handfuls of accounts. Open one to see who is in
  it: everybody you do not follow yet has a **Follow** of their own, and one
  button follows them all, counting as it goes, asking first when that is more
  than ten people, and saying how many could not be followed. Once you follow
  everybody it says so. Curated packs ship with the app: the projects behind
  the network and photography (English); news, weather and civil protection,
  science and space, and digital security (German); and international news,
  science and space, weather and climate, and global health (English). The
  international packs appear only when the administrator has enabled Bluesky,
  and an administrator can curate more or replace a shipped pack. Built-in
  packs identify English or German as their intended language; this is not a
  filter or a guarantee about every post, and collections from other servers
  may use other languages. The news packs use official publishers and
  institutions, but cannot ensure that every post avoids disputed or sensitive
  topics. The collections
  curators publish on Mastodon and the starter packs Bluesky
  suggests are starter packs here too, and open the same way: they say who
  curated them, link to where they live, and are read again every day. An
  opened pack shows the people this server already knows; anybody it has not
  met yet is looked up in the background and is there the next time you open
  the pack, and following everybody follows them either way. Accounts your
  administrator has blocked or limited are never offered.
- **Follow** on a profile, in search results or on a Discover card sends a
  follow request. On an open account it is accepted at once; on a locked
  account the button reads **Requested** until the owner answers. Pointing at
  it or tabbing to it turns it into **Withdraw request**: press it and confirm
  to take the request back. **Unfollow** asks you to confirm, because on a
  locked account you would have to ask again.
- **Followed hashtags.** A hashtag timeline (`#tag` in a post, or a trending
  tag) has a follow button; following a tag puts the *public* posts carrying
  it into your home feed. It is not a relationship with anybody, and the tags
  you follow are listed above any hashtag timeline.
- **Coming from another server?** Every Mastodon-like server exports the
  people you follow as `following_accounts.csv`, and Pixelfed as
  `pixelfed-following.json`. Upload it in the first-run
  introduction or in **Settings → Moving your account** and each account is followed
  again from here.

## Writing a post

**New post** at the top of the sidebar (the **+** in the bar at the bottom on
a phone), the compact post field on a feed or profile, or `n` opens the shared
composer. The compact field sends a simple
text post directly; expand it to open the full popup for attachments, polls,
events, warnings, scheduling and other options. Replies use the same compact
entry and popup with the reply context. An empty composer greets you by first
name: "Aloha, Frank. What’s new?" A post may be up to
5,000 characters, content warning included. What is in the composer is kept
as a draft across a failed post, a reload or leaving the page: the words, the
content warning, the audience, the language, who may reply, the team account
you write as, the poll, the time it is scheduled for, the place, a video's
title and a card. Attachments are kept too, with their descriptions, focal
points and filters. When the draft comes back the server is asked about each
attachment again; one it has cleared away in the meantime is taken off, and a
short message says so. An attachment that is still uploading cannot be kept
yet, so leaving the page while one is on its way asks you first. Drafts
are for your account only, and are the same on all your devices (see
[Drafts on all your devices](#drafts-on-all-your-devices)). A reply keeps its own draft, under the
post it answers, and so does a quote, so starting one does not take the place
of a post you were still writing. A resumed reply keeps the audience you chose
for it. Opening a post is not a draft: a reply that holds only the names it is
addressed to is not kept. **Drafts (N)** at the top of the full composer
lists every kept draft — new posts, replies, quotes and re-drafts —
newest first; pick one to continue it, or delete it there. The same list is
always at hand under **your profile → Drafts**, whatever page you are
on; drafts of direct messages stay in their conversations and are not listed
in either place. A re-draft of a
deleted reply or quote is still that reply or quote: the post it answered and
the post it quoted come back with it, shown above the box. If the post it
answered is gone, none is shown and the re-draft goes out on its own.
An event needs a title and a start time, and an end after the start; the
composer says so once you leave the event fields incomplete or try to post, not
while you are still filling them in. Some apps show only the post text of an
event, without its dates or location.
**Ctrl+Enter** (**⌘+Enter** on a Mac) sends from the full composer. Closing the
popup preserves the draft; unsaved edits and unfinished uploads ask before
discarding. **Escape** closes the popup subject to that protection.

- **Visibility** is chosen with the globe menu next to the post button. The
  choice decides who receives the post on the fediverse, not only who sees it
  here:
  - **Public** — visible to everyone; appears in the Local and Global
    timelines of every server it reaches, and on your profile to anyone.
  - **Unlisted** — visible to everyone who has the link or follows you, but
    kept out of public timelines and discovery features.
  - **Followers** — delivered to your followers only. It cannot be boosted,
    pinned or quoted, because those would carry it to people it was not
    written for.
  - **Direct message** — delivered to the people mentioned in it and nobody
    else. The button will not send a direct post without at least one
    `@mention`.

  Where your account is on Bluesky, Unlisted, Followers and Direct message
  say *Not on Bluesky* in the menu: only a public post goes there, so people
  who follow you from Bluesky do not see the others.
- **Mentions and hashtags.** Type `@` and the first letters of a name to pick
  an account, or `#` for a hashtag; both are also recognised when typed in
  full. A mention makes that person a recipient of the post; a hashtag makes
  the post part of that tag's timeline everywhere it is delivered.
- **Content warning.** The speech-bubble button adds a warning field. Readers
  see the warning and a **Show more** button; the body stays out of the page
  until they ask. Attachments on a post with a warning are treated as
  sensitive. Warnings written on other servers are honoured here the same way.
- **Attachments.** Up to ten per post: pictures (JPEG, PNG, GIF, WebP, AVIF,
  and HEIC/HEIF from a phone, converted on the way in), video (MP4, WebM,
  QuickTime) and audio (MP3, AAC, OGG/Opus, WAV, FLAC). A video other
  servers cannot play as it is gets converted before the post leaves: it is
  on this server straight away, and your own copy says *Converting video —
  reaches other servers when done* until it has. Drag them in, use
  **Add attachment**, or **Add from Files** to attach something already in
  your Nextcloud without uploading it again — the Files app's own menu also
  has **Share to Aloha Social** for the same thing. Attachments show under the
  box you write in. Every picture has its Exif
  metadata (including the location a phone writes) removed before it is
  stored or sent anywhere. A picture can be given one of eight mild filters,
  previewed live and baked into the copy that is posted when you press Post,
  in every browser, Safari and iPhone included. A photo larger than 4096 pixels
  on its longest side, or larger than the size your server takes, is made
  smaller before it is uploaded. Animated GIFs and WebPs are never changed, so
  one that is too large is refused before it is sent. A video has its own,
  larger ceiling, and one over it is refused before it is sent too — the
  message names the size your server takes. When the server itself refuses an
  upload, its reason is what you are shown. A file that did not upload is not
  part of the post: a note beside Post says how many there are, with a way to
  try them again, or to take off one that is too large.
- **The GIF button** opens a picker with 881 animated emoji in it, searchable by
  name — "party", "sad", "hedgehog" — plus whatever your administrator has added
  for this instance, which comes first. Nothing you type goes anywhere but your
  own Nextcloud, and neither does your browser: your server keeps its own copy of
  every picture it has been asked for. Picking one attaches it to the post you are
  writing, exactly as though you had uploaded it.
- **Alt text.** Each attachment has a **Describe this for people who cannot
  see it** field. Posting with an undescribed attachment shows a nudge, never
  a refusal.
- **Polls.** **Add poll** gives two to four options, a **Multiple choice**
  switch and a duration from 30 minutes to 7 days. Readers on any server
  vote; the totals come back and are shown under the poll, with when it
  closes or that it has.
- **Emoji.** The smiley opens a Unicode emoji picker. A custom emoji this
  instance publishes is written by its shortcode, `:name:`, and renders here
  and on other servers.
- **Send it later.** The clock button turns **Post** into **Schedule**: pick a
  time at least five minutes from now and the post waits on the server until
  then. What is waiting is listed under **your profile → Drafts**, where
  one can be cancelled or moved: the clock beside an entry opens the same
  picker at the time it has, and **Save** sends the new one. The five-minute
  rule applies again, and so does the limit of 25 posts a day; a time the
  server refuses leaves the post where it was, and the reason is shown.
  What a waiting post says cannot be changed there. A post that could not go
  out is tried a few more times; if it still fails, you get a notification and
  the post stays in that list, where you can **Try again**, give it another
  time or delete it.
- **A card.** While a post is short (up to 120 characters) and has nothing
  attached, the card button draws it big on one of six backgrounds. It goes
  out as a picture of the words, described with those words, and the words
  stay in the post as well.
- **Games.** `/dice` rolls a six-sided die (`/dice 20` a twenty-sided one),
  `/flip` tosses a coin, and `/pick tea, coffee` picks one of the options on
  the rest of the line. A line under the box says they will be played; when
  you post, the dice tumble for a moment, and what is sent is the result as
  plain text, so everybody sees the same one.
- **Replying and quoting.** **Reply** under a post opens the composer
  addressed to its author; **Quote** in a post's menu embeds it in yours. Only
  public and unlisted posts held by this server can be quoted, and the quoted
  author receives the post that carries their words.

Your own posts carry more in their `…` menu: **Edit** (saved and sent to the
servers that have the post as an update), **Delete** (removed here, and a
deletion is sent to every server that received it — this cannot be undone),
**Pin to profile** (up to five public or unlisted posts), and **Delivery
status**, which says which servers received the post, which are still being
tried and which gave up.

### Putting a post away

A post you no longer want on your profile does not have to be deleted. **Archive**,
in the post's own `…` menu, takes it off your profile and out of every timeline,
search and hashtag page on this server, and leaves it exactly where it is
otherwise: nobody is told, nothing is sent anywhere, and you can put it back at
any time from **your profile → Drafts**.

What archiving is not is a way to take a post back from the fediverse. Other
servers that received it still have it, and somebody who kept the link still
opens it — that is what **Delete** is for, and deleting cannot be undone.

### If your post is kept back

Your server may show some posts to a moderator before they go out. There are
two reasons it does: the **first post** of an account that has not published
anything here yet, and a post that tripped one of the server's spam rules — a
lot of links, or a lot of mentions from an account nobody follows yet. Your
administrator can turn either off, and neither applies to a **direct
message**: nobody reads those but the people you wrote to. If you are an
administrator of this server, nothing of yours is ever held — you are the
person the queue is waiting for.

When it happens the app says so at once, and your writing is kept — there is
no need to write it again, and writing it again only finds the copy already
waiting. Nobody but you and the moderators can see it in the meantime: it is
in no timeline, not even your own. **your profile → Drafts** is
where yours are, and you can take one back from there, which deletes it and
tells nobody.

If it is approved, it goes out as an ordinary post, dated the moment it was
approved rather than when you wrote it. A post you schedule is looked at when
you schedule it, so you hear about it then; approved, it goes out at the time
you picked, or at once if that time has passed. If it is refused, it is deleted and
you are told.

### Drafts on all your devices

Your drafts are kept in your Nextcloud, in the folder **Aloha Social/Drafts** of
your Files, and the Aloha Social apps for iPhone, iPad, Mac, Android and the
desktop use the same folder. A post you began on the phone is under
**Drafts** here a moment later, and the other way round. Pictures already
uploaded come along; one that was not is still on the device you wrote it on, and
the list says how many.

- A draft is synced once you close the composer, not while you type. One that is
  open somewhere is left alone.
- Changed a draft on two devices before they could sync? You keep both: the
  newer version stays the draft, and the older one is beside it with a note.
- Deleting or posting a draft removes it on every device. Editing it elsewhere
  after that brings it back.
- A thread begun in one of the apps can be read in full here, and deleted, but
  is continued in the app: the composer here writes one post at a time.
- Synced drafts do not expire. A new post still opens empty after a week; what
  you had begun is then under **Drafts**.

The list says when drafts were last synced, and what is wrong if they could not
be, for example when your storage is full. Until then they are in this browser
only.

This is on unless you turn it off: **Settings → Apps → Drafts on all your
devices → Sync drafts**. The switch is for the browser you are in. With it off,
or if your account has no Files, a draft is kept in this browser for a week.

### Replies in Files

A picture or video you post from Files — with **Share to Aloha Social** or
**Add from Files** — keeps a link to its file. Public and unlisted replies to
the post then appear in that file's **Comments** tab in Files, each one naming
who wrote it, so the conversation sits next to the picture it is about. Replies
from people or servers you blocked or muted are left out, and a reply with a
content warning shows only the warning there.

A comment **you** write on that file is posted as your reply, to everyone who
can see the post. Comments from anybody else who can open the file stay on this
server, as they always did. Editing or deleting your comment edits or deletes
the reply.

This is on unless you turn it off: **Settings → Apps → Replies in Files**. Followers-only
posts and direct messages are never linked.

### Where it was taken

The pin in the composer's toolbar says where a post was taken. It offers the
places people on this server have already posted from as you type; a name
nobody here has used yet becomes a place the moment your post goes out, with
a country if you add one. **Nothing is looked up on a map service** — the app
never sends your location anywhere to work out what it is, which is the same
promise it keeps by stripping the camera's location from your pictures. The
place shows as a small marker under the post, and tapping it opens the page
of everything public that was taken there. Release the pin and the post has
no place.

## Following events from Gancio

Gancio publishes events over ActivityPub from one instance-wide account. Search
for and follow that account from Social: it is usually `@events@gancio.example`
on Gancio 1.24 and newer, or `@relay@gancio.example` on older instances. The
Gancio administrator can customize this name, so use the federation address
shown on that Gancio site's follow link when it differs. The Gancio instance
must have federation enabled. Once the follow is accepted, new public events
that Gancio delivers appear in Social like other followed ActivityPub posts,
with a card for the event title, time and venue. Following alone does not
backfill the instance's existing event catalogue. To look for older events,
open the followed Gancio account's profile in Social; Social reads its public
ActivityPub outbox in bounded pages, including Gancio `Event` objects, as you
open and page through that profile. This uses ActivityPub rather than Gancio's
instance-specific API, and only imports entries the Gancio outbox exposes.

On a signed-in Social timeline, choose **Add to Nextcloud Calendar** on an
event card to import it directly into your first writable Nextcloud calendar.
The event keeps its title, start and end time, venue and source link. Social
detects an event that is already in a calendar and avoids adding it twice. If
the Calendar app is unavailable or no writable calendar exists, the card offers
an `.ics` download instead. Public status pages offer the `.ics` download;
direct import requires a signed-in Nextcloud session and a writable calendar.
For a Mobilizon event that uses an external participation flow, the card also
offers **Respond on the event website**. This opens Mobilizon's participation
page; adding the event to Calendar does not RSVP.
The calendar entry is a copy, not a live subscription. If Gancio later changes
an event, Social updates the event in its timeline when it receives the
ActivityPub update or reads the changed event from the followed account's
outbox. Social also applies a Gancio `Delete` found in that outbox to the
timeline copy. An entry already imported into Calendar stays as it was, even
if the event is changed or deleted. To import changed details, delete the old
entry in Calendar first and then import the event again from Social.

## Reading

The browser tab names the page you are on — the feed, the account, the author
of the post, *Settings* — in front of the app's name, so the history and a
screen reader can tell the pages apart. A link to a page that does not exist
says *Page not found* and offers the way back to your feed.

The sidebar is the map. On a phone it folds away behind the button at the
top left, and a bar along the bottom of the screen holds the four places you
go most: **My Feed**, **Discover**, **Activities** and **Messages** (your
direct messages), each with the same badge as in the sidebar, and a **+** in
the middle that opens **New post**. The page you are on is highlighted. The
bar slides away while you scroll down and comes back as soon as you scroll up
(without the slide when your device asks for less motion); everything else is
in the sidebar.


- **My Feed**, **Local**, **Global** — a switcher above the posts. My Feed is
  what the people and hashtags you follow post; Local is every public post
  written on this Nextcloud; Global is every public post this server has
  received. **Photos** and **Videos** carry the same switcher over posts that
  are pictures, or videos — including videos from PeerTube channels anyone
  here follows — with **For you** in it as well (see below). A thin line
  across My Feed — *You're all caught up*, with *Your last visit was 2 hours
  ago* beside it — marks where you had got to last time, and the posts below
  it are drawn a shade quieter. It is the position
  Mastodon apps keep too: read your feed on your phone and the line here has
  moved, and the other way round.
- **Videos** looks like a video site's front page: large cards, four to a
  row on a wide screen, two on a tablet and one on a phone. Each card shows the
  video's picture with its running time (or **Live**), the channel's face, the
  title, the channel, and how many views it has and how long ago it was
  published — the views of a video posted here are counted here, those of a
  video from elsewhere only where its own site counts them, and none at all
  while you hide the numbers (see **Favorites and followers** below). Rest the
  mouse on a card and after a moment it plays a silent preview; it does not on
  a touch screen, when your device asks for less motion, or when it asks to
  save data. Press a card to watch the video. Chips above the cards narrow
  what you see: **All**, **Live** when anything is live, the categories of the
  videos shown, and **Recently uploaded** (the last seven days). Between the
  rows are shelves: **Shorts** (press one to watch it in Shorts), **From
  channels you follow** when you are looking at Local, Global or For you, and
  **Continue watching** once there is something you started. **Upload a
  video** next to the chips picks the file first and then opens the post
  around it, with the video's title and category. The arrow keys move from
  card to card.
- **Watching a video.** A video's page plays it in a player of its own. It
  starts where you stopped last time, unless you had nearly finished it, and
  remembers where you are as you watch, so **Continue watching** offers it
  back. Under the picture are play and pause, the sound and its volume, the
  time, and on the right **Subtitles** (when the video has them, in your own
  language first), the **speed** (half to double; this browser remembers
  your choice), **Quality** (Auto, or one size, when the video comes in
  several), **Play in a floating window** where your browser can, and **Full
  screen**. The keys are the ones video sites use — see **Keyboard
  shortcuts** below. A view is counted once you have watched five seconds of
  a video posted here, once a day per person; nothing about who watched is
  kept past the day.
- **The small player.** Leave a video's page while it plays — open the
  timeline, a profile, anything in the app — and it goes on in a small
  player in the bottom corner, with play and pause, **Back to the video** and
  **Close the player**. Back to the video goes on from the same moment on its
  page; closing it stops the video. It only ever holds a video you were
  watching: nothing starts in it on its own.
- **Shorts** — short videos watched one at a time, full height, each
  playing as it comes up and pausing as you scroll past. A short is kept on
  its poster's profile like any other post, or lasts **24 hours** and is seen
  only by its poster's followers (see **Shorts that last 24 hours** below).
  The 24-hour shorts of the people you follow come first, grouped by person
  and the ones you have not seen before the rest, each marked **24h** with the
  hours it has left; then come the kept ones. **What counts as a short:** a
  post with a single video of **at most 3 minutes** that is **upright or
  square** — a landscape video, a longer one, or a post with several videos
  stays on the Videos page instead. A video from another server counts once
  this server knows how long it is and how it is shaped, which it learns
  from the other server or by measuring the file when it keeps a copy. Where
  there are no shorts yet, Shorts says so.
  On a phone the player fills the screen between Nextcloud's header and the
  bar at the bottom: the switch of whose videos floats over the top of the
  video beside the **+** for a new short, the favorite, sound and next buttons
  stand in a column on the right, and the caption keeps to two lines —
  **Show more** opens the whole of it in a sheet from the bottom, with
  **Open the post** under it; **Close** or Escape puts it away. Swipe up or
  down to move, tap to pause.
  The switch in the top corner picks whose videos (**My Feed**, **For you**,
  **Local** or **Global**); it opens on For you once your reading has taught
  it something, and on My Feed before that. It plays
  with sound; opened from a link, the browser may hold the sound back until
  you tap the speaker, which a "Tap for sound" hint points at. Once you have
  tapped it, the videos after it keep their sound as you scroll, and if you
  mute one they stay muted until you close the tab. Tap to pause,
  arrow keys to move, space to pause, `m` for sound, `l` to favorite. The **+**
  opens **New short**, which first asks how long it should last: **Keep it on
  my profile**, or **Only for 24 hours, for my followers**. A kept short is a
  video; a 24-hour one can also be a picture or a few words on a card.
  - **Upload a video**, drop one on the dialog, or **Record** one with your
    camera. Recording counts down 3-2-1 first, can switch between the front
    and back camera, and stops by itself at the limit you pick (15 s, 60 s or
    3 min). Browsers only lend a page the camera over https, so on a server
    reached by plain http the Record button says so instead.
  - **Trim** it by dragging the two handles on the strip under the preview,
    or focus a handle and use the arrow keys (Shift for bigger steps, Home and
    End for the ends). The preview loops over just the part you kept.
  - **Cover**: slide to the frame people see before the short plays.
  - Write a **caption**; the popular hashtags underneath add themselves with
    one press. For a kept short, choose **Everyone**, **Unlisted** or
    **Followers**, and switch on **Sensitive content** to hide it until
    somebody chooses to watch; a 24-hour short always goes to your followers.
  - **Post** shows how far it has got: cutting (as long as the trimmed short
    lasts, since the browser plays it through once), uploading, posting.
    Closing the dialog with a video in it asks before throwing it away.
- **Activities** — what happened to you: mentions, favorites, boosts, new
  followers and follow requests, poll results, edits of posts you boosted,
  reactions and replies to your shorts, photos you were tagged in, and what a
  moderator decided about your account. The **Mentions** filter also keeps
  short replies and photo tags, and **Favorites** keeps short reactions.
  It is in the sidebar, between Shorts and Direct messages. The badge
  beside it counts what arrived since you last looked, plus the people
  [waiting for your review](#who-may-reach-you-and-requests); the same
  events reach the Nextcloud bell and its mail digest; a follow request can be
  accepted or declined from the bell itself. While anybody is waiting, the
  first line of the page says so — *3 people are waiting — Review* — and
  opens the list of them in place. The page says how many new activities there are at
  the top — *3 new activities*, with a **Mark all as read** button that clears
  the badge whichever filter you are looking at — and marks the activities
  themselves: each new one carries a **New** tag beside its age and a bar
  down its edge, and a **New** heading is over them where the page also holds
  older ones. The rest are under the day they arrived: **Today**, **This
  week** and **Earlier**. Several favorites or boosts of one post, and several new
  followers, are one row — *Anna, Bob and 4 others favorited your post* — with
  their faces side by side. Each activity is a row like a post in My Feed: who did
  what and how long ago (*3h*, *2w*), with the post or account it is about
  underneath. People are named by their display name, and a small coloured
  disc on their picture says what happened (a heart for a favorite, arrows for a
  boost). When the post is your own, it shows as a short, dimmed excerpt
  without your name above it. A private message is not laid out there beside the public
  mentions: its row says *sent you a private message* with a lock, shows its
  first words (or its content warning), and **Open the conversation** takes
  you to Direct messages.
  Otherwise the page marks itself read after a couple of seconds in front of
  you, and that position is the one every other Fediverse client shares: a
  badge cleared on your phone is cleared here too.
- **Direct messages** — private conversations, one chat per person: every
  message between you and the same people is in that one chat, however it
  was started (other apps may list such messages as separate
  conversations). **New
  message** first offers people from your existing chats and the accounts you
  follow. Search by name, `@handle` or profile link to find somebody else:
  the people you know — accounts you follow and people from your chats — are
  listed first under **People you know**, and every other account the search
  finds follows under **Other accounts**. A full handle or profile link that
  is not known here yet is offered with **Look up** (or press **Enter**), which
  asks that person's own server. A search failure is shown separately
  from a genuine empty result. Selecting somebody with an
  existing conversation opens that chat instead of creating another one.
  The new chat uses the same person header and message field as an existing
  conversation. Messages are sent privately to that person, so there is no
  public, follower-only or other audience to choose and no repeated mention to
  type. A message you have started is kept per chat, and one for a new chat,
  in this browser for a week: switch to another chat or leave the page, and it
  is back when you return; sending it clears it. The inbox lists conversations the way the feed lists posts — the
  person's face and name, a line of the last message and how long ago it was
  (*3h*, *2w*) — with **All** and **Unread** in the same switcher as My Feed
  and Local. A search box joins them once there are more than a handful of
  conversations, and **Remove conversation** is in a row's **…** menu, which
  appears when you point at the row. Opening a chat marks it read, and the
  sidebar badge comes down with it; new messages appear in the inbox and the
  open chat on their own. Your
  messages are drawn in your own colour, the other person's in grey; a run of
  messages carries its time under the last one, and you see the others' by
  pointing at them. The message field is the feed composer's rounded line with
  your face beside it, and the send button appears once you have written
  something; **Ctrl+Enter** (**⌘+Enter** on a Mac) sends, Enter starts a new
  line. A conversation keeps to the feed's reading width. On a phone, the
  conversation list and chat open as separate screens, with a back arrow.
- **Explore** — one collapsible entry holding everything there is to look at
  besides your own feed: the hashtags you follow, your **lists**, and the tags
  this server is busy with right now, in that order. Each list is a timeline of
  its own; a Nextcloud group you belong to (up to 500 members) is a list too
  when your administrator has chosen that group for it — none are, until they
  do — kept in step with the group, and your own are made in
  **Manage lists** in the Explore menu of the sidebar. Explore shows as much as the sidebar has room for and
  no more — make the window taller and more appears. What you follow is never
  pushed out by what happens to be trending: the trending tags take only the
  room the rest leave, and a tag you already follow is not offered twice.
- **Your profile** — besides your posts, your own profile has three tabs only
  you see: **Saved** (your **Favorites**, the posts you favorited, and your
  **Bookmarks**, saved with the bookmark button under a post; bookmarks are
  private and never leave this server), **Drafts** (drafts, scheduled posts,
  posts waiting for review and archived posts) and **Statistics**.
- **Statistics** (on your profile) — what you have posted here and what came back: favorites,
  boosts, replies and quotes per post, your best posts, when your posts do
  best, which of your hashtags work, which servers your followers and the
  people who answer you are on, and where else your posts went out.

Open a post (its timestamp, `o` or `Enter`) for its own page: the thread, a
reply box, who boosted and favorited it, and the details a card leaves out —
exact time, audience, language, whether it was edited, and a link to the
original on its home server. **Favorite**, **Boost** and **Reply** sit under every
post; a post's `…` menu adds **Bookmark**, **Open on original instance** and
**Report**.

A public or unlisted post that links somewhere gets a preview card, read by
this server rather than by your browser. Followers-only posts and direct
messages never get one, so a private link in them is never opened. With the `notify_push` app installed, new posts arrive
live; without it the page checks every 30 seconds.

### The Photos page

**Photos** can be read two ways, with the buttons at its top: as a **media
feed**, or as **tiles**, the grid you pick a picture from. The page remembers
which one you chose. The media feed is one post after another, each picture the
full width of the column (from edge to edge on a phone). Above the posts are the
faces of the people you follow whose 24-hour shorts are up, as on My Feed. A
post reads from the top:

- **Who posted it**, how long ago, where it was taken if they said, and the
  **…** menu with everything a post's menu offers anywhere else.
- **The picture.** Pictures are shown between upright 4:5 and wide 1.91:1;
  anything taller or wider is cropped around the point the poster marked as the
  subject, or around the middle. A small picture is shown at its own size rather
  than stretched into a blur. Several pictures are one swipe (or the arrows, or
  the arrow keys) apart, with dots underneath. **Double-tap** (or double-click)
  the picture to add the post to your favorites; a heart says so. Doing it again
  never takes it back: the heart under the picture does that. A picture with a
  description carries an **ALT** badge that shows it. A sensitive picture, or one
  under a content warning, is covered until you ask for it, unless your settings
  hide sensitive media altogether.
- **Favorite, comment, boost, share**, and **bookmark** at the far end.
- **How many favorites** (*23 favorites*), unless you hide counts.
- **The caption**, after the poster's name, cut at two lines with **more** to
  read the rest.
- **View all 12 comments** opens the comments, beside the feed on a wide screen
  and as a sheet from the bottom on a phone, with the post's caption first, the
  replies under it and a reply box at the bottom. With counts hidden it is **View
  comments**, on every post. Your place in the feed stays where it was; Escape,
  the close button or a tap on the feed outside the sheet puts them away.
- **Add a comment…** answers the post straight from the feed; what you sent is
  shown under the caption.

To open a post on its own page, press the time it was written.

A picture from another server that has not arrived here yet is fetched when you
scroll to it. If that server is slow, the post says "Still on its way from the
other server" and the picture appears by itself once it is here. A video shows
the same until it has been fetched; reload the page after a few minutes.

If you have asked your browser to save data, Photos does not fetch the pictures
of the next posts ahead of you; they arrive as they come into view.

### For you

**For You** is a personalised feed beside My Feed and the local and global
timelines. The administrator decides whether it is offered, and whether its
newer ranked recommendations are switched on (they are off until then). It
combines relevant posts already known to this server with bounded discovery;
available candidates can include posts from other servers and networks. Photos,
Videos and Shorts can use the same ranking with the relevant media filter. A
sparse candidate pool may include fallback discovery, so this feed is not a
complete or guaranteed index of anything.

**Tune For you** in a post's menu offers feedback: more or less like this, more
from this author, more of this kind of post, or hiding the post. These actions influence recommendations; they
do not follow, mute or block anyone. The feed may show a short explanation for a
post while it is in For You. The explanation is tied to that feed and does not
appear in ordinary timelines.

#### Learning from your reading

**Learning is off until you turn it on**, under **Settings → Reading → For you
→ Learn from my reading** (an administrator can make it the default for everyone who
has not chosen). Without it, For You ranks posts by the hashtags you follow,
the people you follow, freshness and local discovery.

With it on, For You learns which **hashtags** interest you from:

- posts you open, pictures you open and links you follow;
- posts you favorite, boost, reply to or save, from the web or from any app;
- in Shorts, how much of a video you watched;
- a little *against* a post's hashtags when you scroll quickly past it, or
  mute its author.

Simply leaving a post on screen does not count. It learns only from posts you
are allowed to see, and what it learns stays on this server: it is not
federated and nobody else sees it. You cannot choose its topics. **Paused**
stops it for a while; **Off** stops it until you turn it on again and **keeps** what was already learned, which
For You goes on using; **Clear what was learned** forgets it.

When learning is on, a one-time note above the timeline says what it learns
from, with a way to turn it off.

The ranked recommendations have a second, separate **activity learning** switch
(favorites, saves, replies, qualified views, video watching and profile visits),
which is also off until you turn it on. For details about signals, consent, data
export and operational limits, see [For-You.md](For-You.md).

### Announcements from your administrators

When the administrators of this Nextcloud post a notice — a maintenance
window, a move, a new rule — it appears at the top of the timeline, above the
composer, on every page except a single post's own. It is there because you
have not read it yet.

**Got it** marks it read. It does not disappear under you: it stays where it
was, greyed, with a **Read** mark, so you can finish the sentence you were on.
It is gone the next time you open the app, and gone on your phone too — being
read is remembered by the server for your account, not by this browser.

Announcements you have already read are not shown. While the card is up —
that is, while something in it is still unread — a line at its foot, **Show 2
announcements you have read**, brings them back; once everything is read the
card is gone entirely and so are they. An announcement with an end says when
it runs out ("Until 21 September"), and one that has not started yet, or has
run out, is never shown at all.

The emoji buttons under an announcement are the one thing you can say back to
one. Press one to add yours or to take it back, or press the smiley with a
plus on it to choose another; you may put up to eight different emoji on the
same announcement.

Administrators post and remove announcements in **Administration → Aloha Social**.

### Time for a break?

After a long stretch of reading without a break — half an hour unless you chose
another length — a quiet screen covers the timeline and asks **Time for a
break?** It says how long you have been scrolling and suggests stretching,
looking away from the screen for a moment or coming back later. Nothing else
happens: no sound, no notification.

It is only a suggestion. **Keep scrolling**, or Escape, closes it and you carry
on where you were; the next one comes only after another full stretch. Only
time with Aloha Social on screen counts, and being away for ten minutes or more
starts the count again, as does a break taken by closing the tab: reopening it
within ten minutes carries on with the same count. It never appears while you
are being shown around for the first time, and it waits while a dialog such as
the composer is open or while you are in the middle of typing something, so
nothing you were writing is covered or lost.

You choose how long the stretch is under **Settings → Reading → Break
reminder**: Off, 15, 30 or 45 minutes, 1 hour, 1.5 hours or 2 hours. The choice
applies at once and is kept with your account, so the Aloha Social apps for
phones and computers use the same length.

### How a post reads

A feed is a column of posts separated by thin lines, not a stack of boxes,
narrow enough that a line of text is easy to follow back to its start (the
photo and video grids keep the wider page). Each post has its author's face
beside their name, how old it is in a word — *now*, *5m*, *3h*, *2d*, *2w*,
then the date — and the full date when you point at it. A post shows who can
see it only when that is not everybody: a mark for unlisted, followers-only or
direct posts, nothing for public ones.

The reply, boost and favorite buttons stay out of sight until you point at a post
or reach it with the keyboard, so a page of posts is a page of words; a favorite
or boost you have given shows as a small heart or arrows beside the post's age.
With the numbers turned on, a post that has replies, boosts or favorites keeps
them in a row under its words, each beside a faint icon, and your own favorite or
boost is shown there instead. On a phone they are always there. The
three are on every post in the same place; one that cannot be used — a boost
of a followers-only post, a reply the author does not take — is greyed out and
says why. To react with an emoji, hold the heart (or right-click it), or choose
**Add a reaction** in the post's menu; the reactions people left are shown under
the post.

### Shorts that last 24 hours

A short you post for **24 hours** is one picture, video or card of words that
the people who follow you can see for a day, and then it is gone. It is not on
your profile and nobody else can open it.

Above your own feed is the **Shorts** bar. Your own tile, **Your shorts**,
comes first, with a **+** on it to make a new one. After it come the people
you follow who have a 24-hour short up, the ones holding something you have
not seen first, with a coloured ring around their face; the ring goes grey
once you have seen them all. The last tile, **All shorts**, opens the Shorts
stack. The bar is there only while somebody you follow has a 24-hour
short up, and takes no room at all while nobody does; **Shorts** in the
sidebar is always there.

Tap a face and that person's shorts play one after another in the same
player as every other short: a picture or a card for the seconds its poster
gave it, a video for as long as it runs. Hold the picture to pause it, tap
the left or right of it to go back or forward, and use the arrows at the
sides to move to the next person. A video plays with its sound on; the
speaker at the top turns it off (or `m`), and when the browser holds the
sound back a "Tap for sound" hint points at the speaker.

To post one, press the camera at the end of the box you write posts in
(**New short**) — it opens on 24 hours — or the **+** (on your tile or in the
Shorts stack) and choose
**Only for 24 hours, for my followers**, and either record or upload a video
as for any short, or choose a picture or words. A picture goes on to an
editor: add a caption if you like, and say how many seconds it should show
for. On a picture you can add
**stickers** — eight emoji, or a line of your own words — drag them where you
want them, move a selected one with the arrow keys and remove it with Delete;
they are drawn into the picture before it goes up. Or write a few words, pick
one of six backgrounds (the first is your own colour), and the short is a
card with those words on it, sent with the words as its description so
somebody who cannot see it is told what it says. Either way the picture goes
up the way every attachment does — stripped of the camera's metadata — and
your short is up for a day, to your followers and nobody else. While it is
up, **Who has seen it** in the player lists the people who watched it, and
**Delete this short** takes it down early.

Somebody watching a 24-hour short can answer it: a row of emoji under it for
a reaction, and a box beside them for a line of text. Either one goes to the
person who posted it and to nobody else — a reply to a 24-hour short is a
message, not a comment on a page — and only somebody who follows them can
send one, which is the same condition as being able to see the short at all.
Five answers to one short is the limit, because without one what it hands
somebody is a private channel to its poster that the poster cannot close.
What was said shows under your own short while it is up, and goes with it
when it expires: a reply is not a post, and nothing keeps it after the thing
it was about has gone.

24-hour shorts travel. Yours go to the people who follow you on Pixelfed,
and Pixelfed shows them in its stories bar. Pixelfed's own come the other way
only to servers it recognises as Pixelfed, and that is Pixelfed's decision
rather than this server's. Taking yours down early takes it down there too.
What another server does with its copy after the day is up is that server's
business, which is why one that arrives here is kept for a day at the most,
whatever the sender says, and one that has already expired is not kept at
all. Watching one from another server sends a receipt to its author so that
their own server can count it, and reactions and replies travel the same way
in both directions, in the shape Pixelfed's own inbox reads.

### Collections

A profile has a **Collections** tab beside Posts, Photos, Videos and Tagged: the
account's albums. Each is a page of the posts the owner gathered into it, drawn
as the same grid of squares the Photos tab uses, with a lock on the ones that
are for followers only.

Your own shelf has a **New collection** field at the top. To put a post into
one, open the post's menu (**…**) and choose **Add to a collection**; only your
own posts with a picture or a video in them offer it, because that is all a
collection may hold. On a collection's page you can **Edit** its title,
description and audience, **Remove posts** from their own squares, or
**Delete** it — the posts stay where they are.

### Posting as a team

If an administrator has given one of your Nextcloud groups an account, a small
picker appears in the composer beside the language and the audience: **As
myself**, or the team. Choose the team and the post goes out from the team's
account — its name, its picture, its followers — rather than from yours.

Everybody in the group can post as it, and the list is checked at the moment
you press post: leaving the group takes the account away with it, with nothing
to remember to undo.

Who actually wrote each post is recorded. The team can see it, and so can a
moderator looking at a report; nobody else can. Outside the team, the team
speaks with one voice, which is the point of having a team account.

An administrator makes one with `occ social:team <group> <username>`.

### Who is in the photo

Open one of your own posts with a picture in it, choose **Tag people** from its
menu (**…**), and type the handles of the people in it, separated by commas.
Their names appear under the post, linked to their profiles, and each of them is
told — including somebody on another server, because the name is written onto
the post as a mention and the post is sent out again.

The field holds the whole list rather than only what you are adding, so taking
somebody out of the photo is deleting their handle. Only the person who posted a
photo can name anybody in it: if anybody could, writing your own name onto
somebody else's picture would put their post in front of an audience that never
asked for it.

Naming somebody does **not** change who may see the post. A followers-only
photograph stays followers-only.

Each profile has a **Tagged** tab: the photographs that account is named in,
whoever took them. If you are named in one and would rather not be, **Remove me**
under the post takes your name off, and needs nobody's permission.

### Who may reach you, and requests

**Settings → Account and privacy → Who can contact you** is one place for
who may reach you at all: **Approve who follows you**, who may send you
**Direct messages**, and under **Mentions, favorites and follows** five rows, each
answered **Allow** or **Hold for review**:

- People you don't follow
- People who don't follow you
- New accounts (less than 30 days old, counted from the account's creation
  date, on any server)
- Private mentions you didn't ask for
- Accounts this server limited

Held people can still write to you. Their posts, favorites and follows wait in
Activities until you look; they do not ring, push or mail. Everything a held
person does waits together — mentions, replies, direct messages, favorites,
boosts, follows. A choice is saved the moment you make it; if the server
refuses it, the row goes back and says why.

**Who may send you direct messages** — in Settings → Account and privacy → Who can contact you —
is the private-mentions row seen from the other side: *Everybody*, *People
you follow* (a message from anybody else waits with the rest), or *Nobody*
(every direct message waits, except from people you allowed). People on
Bluesky go by the same choice. With *People you follow*, a stranger's message
is still in **Direct messages**; only its notification waits under Requests.
With *Nobody*, a conversation somebody else starts is not listed in **Direct
messages**, in Mastodon apps either, until you accept them under Requests; a
conversation you started, or have written in, is always listed.

A new account starts calm: people you don't follow, new accounts, private
mentions you didn't ask for and accounts this server limited are held, and
everybody else is allowed. An account that existed before this setting keeps
accepting everybody until you choose, and sees one notice at the top of
Activities pointing here; it goes away when you close it or save a choice.
Mastodon apps can also set a row to discard instead of hold. The web app does
not offer that: such a row shows as **Hold for review** with the note *An app
set this to discard; choosing here replaces it*, and choosing either answer
here replaces it.

**Requests.** The people being held wait at the top of **Activities**: a line
says how many — *2 people are waiting — Review* — and **Review** opens the
list there, one row per person with how many notifications they sent and the
first words of their most recent post. The count is part of the Activities
badge in the sidebar; a request never rings the bell. If a digest is due while
somebody waits, it ends with *2 people are waiting to reach you*; nobody
waiting never raises a digest of its own. (**Filtered activities** under
**Settings → Blocked and muted** links to the same list.)

You decide about the **person**, not about each notification. **Show these**
accepts them: what they sent moves into Activities — counted as unread, without
ringing now — and they are always allowed from then on. Accepting does not
follow them. **Dismiss** discards what they sent; whatever they do next is
judged by your rows again. There are buttons for the whole list too.

Under the rows, **Always allowed** lists everybody you accepted, each with
**Stop allowing**, which hands that person back to your rows. Nobody is on it
until you accept somebody.

**New followers.** The bell says who somebody is when they follow you, as far
as this server knows: their handle, whether you follow them too, how many
followers and posts they have, and the start of their bio. **Follow back**
follows them from there. When more than 20 people follow you within an hour, as
when you move an account here, the rest of them, for a day, share one entry
that keeps count and opens your list of followers.

**Digests and quiet hours.** Who may reach you is about *whether* you are
told; **Settings → Activities → When to tell you** is about *when* the Nextcloud
bell — and with it the mobile app and the notification mail — rings for what
happens in Aloha Social. Left at **As they arrive**, it rings the moment
somebody mentions, favorites, boosts or follows you, as it always did. Set to
**Once a day, in a summary**, it stays quiet and rings once at each time of
day you choose, up to four, with a count of what came in since the last one: "14 new
notifications in Aloha Social — 3 mentions, 6 favorites, 4 boosts, 1 new
follower". Two kinds of news can still reach you at once, each on its own
switch: a direct message, and a mention from somebody you follow. **Quiet
hours** work in either mode — between the two times you set, nothing but those
pass-throughs rings, and one digest of what arrived is raised when the window
ends. The times are read in the time zone of your Nextcloud account. None of
this changes the notifications page itself: everything is listed there the
moment it happens, read or unread, and the digest only counts what you have
not read yet. Switching a digest on does not deliver a backlog, and switching
it off raises one last digest of what it was still holding.

### Muting a conversation

**Mute conversation** stops the notifications one thread would give you
without muting anybody. It is in every post's menu, and in the menu of a
mention or reply card in Activities. The mute covers the whole thread,
replies that arrive later included: nothing from it rings the bell, pushes or
mails, and nothing from it is listed in Activities. The posts stay on every
timeline. The post menu reads **Unmute conversation** on any post of a muted
thread; unmuting lists what arrived meanwhile without ringing for it. A mute
lasts until you unmute it. Neither entry is offered to somebody not signed in
or on a public page.

### Hiding a whole server

**Settings → Blocked and muted** has a third list: the servers you
have hidden. Hiding one hides every account on it and everything they post, and
takes your follows in both directions with it, within a few minutes. Somebody on
that server who tries to follow you afterwards is refused. It is the answer to
being bothered by a server rather than by one person — the alternative was
blocking accounts one at a time as they appeared.

The server gets no message saying you have hidden it, but it can work that out:
it is told that the follows ended, and that new ones are refused. If you show the
server again, its posts come back; the follows do not, so follow people again.

### Posts made with AI

**Settings → Blocked and muted** has a switch, **Hide posts made with AI**, off until
you turn it on. On, a post that says it was made with AI is kept out of
everything you read — your feed, the public timelines, hashtags, threads,
profiles, lists and your notifications alike — the same way a filtered word
takes a post out, and nothing of it reaches this app. Off, such a post arrives
as usual and carries a quiet **Made with AI** mark, so you can tell without being told.

"Says it was made with AI" is meant literally. A post counts when it carries
one of the specific hashtags people and tools use for it. Built-in labels include
`#AIgenerated`, `#midjourney` and `#stablediffusion`; your administrator can add
others, such as `#aiart`, to the list. It also counts when its author marked it in the composer (which adds
`#AIgenerated`), or when one of its pictures states in its own metadata that a
model produced it, as the generators that label their output write. Nothing
here looks at the picture itself or guesses from the words: a generated post
that carries no label is not recognised. The generic topic tag `#AI` by itself
is never treated as a generated-content label, so a real photograph tagged
`#ai` is not mistaken for one. Like your filters, the switch is yours alone — nothing is
sent to another server and nobody is told.

### What a post used to say

A post that has been edited says so under it. That line is a button now: it
opens every version, oldest first, with the content warning and the pictures
each one carried. A reader who has been quoted or replied to can see what
changed rather than being told only that something did.

## Filtering out words

Some words are not worth reading. **Settings → Blocked and muted → Filtered words** is where you say
so — with the accounts you have blocked and muted and the servers you have hidden,
because it is the same decision aimed at a word rather than at a person. It is the
same list a Mastodon app on your phone writes to: a filter you made there has been
applying here all along, and this is the first page that shows it.

A filter is four things:

- **A name.** Whatever reminds you later what it was for.
- **The words.** One or more; a post matches if *any* of them appears in its text,
  its content warning, the description of one of its pictures, or an option of a
  poll. Upper and lower case never matter, and a boost is read as the post it
  boosts, so nothing escapes a filter by being boosted. Each word can be marked
  **whole word only**, which is the difference between filtering "cat" and also
  filtering every "catalogue".
- **Where it applies.** **My Feed**, **Activities** (your notifications), the
  **Local, Global and hashtag** timelines, **Conversations** (the replies above and
  below an opened post), and **Profiles**. Somewhere you did not tick, a matching
  post arrives as usual. Ticking nothing is refused: a filter with no place applies
  nowhere. Two exceptions worth knowing: **list timelines are never filtered**, even
  with My Feed ticked, and in **Activities** only taking a post out has an effect —
  a notification is never folded.
- **What happens to a matching post.** Either it is folded away (**Fold it away,
  with a way to read it anyway**) — the post keeps
  its place in the timeline, with the name of the filter where its text would be and
  a **Show anyway** button; nothing of the post is on the page until you press it, so
  the words you filtered cannot be read on the way past. In the Photos feed the cover
  takes the picture's place, and among the Photos tiles and on Videos the same post
  shows a covered tile with no picture. Or it is taken out
  (**Take it out of the timeline**), and never reaches this app at all. Either way nothing is deleted
  and nobody is told; lift the filter and the post is back as it was.

  A post that carries a content warning of its own is still warned about after you
  press Show anyway: the author's cover is not yours to lift.

A filter can also be given an expiry — thirty minutes up to a week — after which it
simply stops applying. It stays in the list, marked **Expired**, and saving it again
starts it over. Editing a filter that is still counting down leaves its expiry alone
unless you change it.

Because a filter that removes posts is easy to forget and looks exactly like a
conversation with a hole in it, the page says at the top which of your filters are
taking posts away right now, and where.

Filters are private: they are never sent to another server, and they change nothing
for anybody else reading the same post.

## Managing your account

**Settings** (in the account menu at the foot of the sidebar) has these groups:
**Account and privacy**, **Blocked and muted**, **Reading**, **Activities**,
**Apps**, **Bluesky** (where the server offers it) and **Moving your
account**. Pick a group on the left (at the top on a phone) to
see its settings, or type into **Find a setting** to search all of them at once.
Every change is saved as you make it; there is no Save button to forget, except
in a form you fill in, such as a word filter.

**About this server.** The account menu also has **About this server**: the
server's rules, who to contact about it (an address, an account or both), the
*Use it in an app* card, and links to its privacy policy and legal notice, where
the administrators have set them.

**Pronouns and a support link.** Two of the four profile fields on **Edit
profile** have boxes of their own, because this app draws them differently: the
pronouns appear beside your name rather than in the table at the bottom, and a
support address (`https://…`) becomes a button on your profile. They are still
ordinary profile fields underneath, so Mastodon and the rest show them in their
table as they always did — and if you already wrote a row called "Pronouns" by
hand, it is picked up as one.


- **Favorites and followers.** You are not shown how many favorites, dislikes, boosts
  or replies anything has, or how many times a video was watched — not on your
  posts, not on anybody else's — and
  other people's profiles show **Followers** without a number. A number next
  to a post is a score, and a score is pressure.
  **Settings → Reading → Favorites and followers → Show the numbers** brings them back. It
  belongs to your account, so your phone apps follow it too: they are sent
  zero for each of a post's numbers while they are hidden. Who favorited or boosted a
  post is still there to look at, and so is every reply; your own follower
  count, following and post counts are not hidden — your profile, Statistics
  and your phone apps all tell you how many people follow you.
- **Sound and touch.** A tick on a favorite, a breath of air when a post goes
  out, a chime when a direct message arrives, and on a phone a short tap in the
  hand (not when your system asks for less motion). Shorts start with their
  sound on where the browser allows it; muting one keeps the rest muted until
  you close the tab. When your system asks for less motion each short waits
  for you to press Play.
- **Profile.** **My profile** (behind your portrait at the bottom of the
  sidebar) → **Edit profile**: a banner (upload one or give the address of
  one), a bio, and up to four name/value fields shown under it — your website,
  your pronouns, where you work. All of it is shared with other servers. The
  pronouns and the support link are two of those four, and the editor shows
  how many are used ("2 of 4 fields used"): **Add field** goes away when
  there is no room left, and a fifth field is refused with a message rather
  than dropped. A row with only one half filled in is dropped;
  emptying the table and saving removes it from your profile everywhere.
- **Your Nextcloud profile page.** The native `/u/username` page shows your
  custom Aloha Social banner across the profile header, behind your profile picture,
  and your posts below. The banner starts at the top of the native profile
  content and meets the profile details without an extra coloured strip.
  Without a native profile header, the banner appears at
  the top of the Aloha Social section. Its **Posts**, **My Feed**, **Local** and
  **Global** tabs read Aloha Social's feeds; **My Feed** is available only on your
  own profile. This page is for reading. To publish, open the Aloha Social app.
- **Missing pictures on older remote posts.** If a federated post shows its text
  but none of its pictures, an administrator can run
  `occ social:media:recover --dry-run` to list posts whose stored ActivityPub
  original still names attachments. Run `occ social:media:recover` to fetch
  those attachments and restore the post's media and Photos index. The command
  only examines remote posts with an empty attachment list; posts with no
  attachment in their original are left alone. `--limit=N` bounds how many
  posts are examined in one run. A failed download is reported and can be
  retried by running the command again.
- **Verified links.** A field whose value is a full web address — written out,
  starting with `http://` or `https://` — can carry a **verified tick**, and
  the editor shows where each of yours stands: verified and when it was
  proved, not verified yet, or, for a bare `example.org`, that nothing written
  that way can be verified at all.

  To earn one, put a link back to your profile on that page:
  `<a rel="me" href="https://your-server/@you">…</a>` anywhere in its HTML, or
  `<link rel="me" href="…">` in its `<head>`. `me` only has to be one of the
  `rel` words, and a trailing slash or a `#fragment` on the address makes no
  difference. The editor shows the exact line to paste, with a copy button, as
  soon as a value looks like an address.

  This server fetches the page itself, in the background, at most once a day
  per account and only over http or https, and marks the field when it finds
  the link back. A page it cannot reach is left unverified and asked again
  later; a page that stops linking back loses the tick. Editing a field's value
  drops that field's tick straight away — the tick belongs to the address, not
  to the row — and it returns once the page at the new address has been
  checked. Your other fields keep theirs.
- **Featured hashtags.** **Edit featured hashtags** on your own profile decides which tags sit under
  your bio — up to ten, and anybody reading your profile can click one to see what you
  posted under it. It opens with the hashtags you post with most and have not featured
  yet, so you pick from your own writing rather than guessing; anything else goes in
  the box beside them, with or without the `#`. The **×** on a row stops featuring that
  tag and does nothing else — your posts keep their hashtags. Your own profile links
  here from where the tags are shown, whether you feature any or not.
- **Blocking and muting.** Both are in the menu on an account's profile.
  **Block** severs the relationship in both directions, hides the account
  everywhere, and tells the other server (unless the administrator turned
  that off). **Mute** hides the account from your timelines and notifications
  without it ever knowing. **Settings → Blocked and muted** lists both with
  unblock and unmute inline.
- **Follow requests.** When your account is locked, people asking to follow
  you appear at the top of **Activities** — **Accept** or
  **Reject** — and on the Nextcloud bell. Locking the account itself is the
  **Approve who follows you** switch under **Settings → Account and privacy → Who can contact you**, which
  is `locked` on `PATCH /api/v1/accounts/update_credentials` underneath.
- **Hiding your followers and following.** **Hide my followers and following**,
  under **Settings → Account and privacy → Who can find you**, keeps
  the two lists to yourself: anybody else, here or on another server, sees how
  many followers you have and how many accounts you follow, but not who they
  are, and your profile shows the numbers without links. You are not named
  among the "followed by" people on other profiles either. You still see your
  own lists. It is Mastodon's `hide_collections`, so a Mastodon app can switch
  it too. People who follow you on Bluesky can still be seen there: Bluesky
  publishes follows openly.
- **Reporting.** **Report** in a post's menu reports that post; **Report** in
  the menu on a profile reports the account itself. You say what is wrong —
  spam, breaking this server's rules (and which ones; offered when the server
  has rules), illegal, or something else — and can add a note for the
  moderators. The account is not told who reported it. For an account on
  another server, on the fediverse or on Bluesky alike, **Also send to the
  moderators of their server** (ticked by default) passes the report on, since
  only that server can act on the account everywhere: this server sends it in
  its own name, never yours, with your note as you wrote it. When the
  moderators have dealt with your report, a Nextcloud notification tells you
  whether they took action or decided none was needed — not which moderator
  decided.
- **Your year.** `GET /api/v1/annual_reports` serves what Mastodon calls
  `#Wrapstodon`: one report per year you wrote anything in, with twelve months
  of what you posted and who arrived, the hashtags you used most, your three
  posts that travelled furthest, and a word for how you use the account. It is
  worked out from the posts already here whenever it is asked for, so there is
  nothing to wait for and nothing to go stale. The web client has no page for
  it yet; a phone client that has the feature shows it.
- **Who may quote your post.** A post's menu has **Quotes of this post** on
  your own posts. The top half is who may quote it from now on — anybody, the
  people who follow you, or nobody but you — and the bottom half is who already
  has, with a button that detaches one. The two are separate on purpose:
  changing the setting does not take back a quote somebody has already posted
  and other people have read. Detaching tells the other server, which then
  shows the quote as withdrawn; the post itself is theirs and stays where it is.
- **Authorized apps.** **Settings → Apps → Authorized apps** lists every app you have
  signed in to with this account — a phone client, a cross-poster, anything
  that asked — with what it may do, when you granted it and when it was last
  used. An app you have not opened for 90 days is signed out by itself.
  **Sign this app out** takes the key back, and the app asks you to sign in
  again the next time you open it. It is the page to open after losing a
  phone, and the only page where signing an app out does not depend on still
  having the app. While nothing is signed in, it shows the *Use it in an app*
  card instead. Changing or resetting your Nextcloud password signs every app
  out at once — Mastodon apps and Bluesky apps that signed in through the
  browser — and stops their push notifications; each asks you to sign in
  again. Your Nextcloud sessions and app passwords, and your Bluesky app
  passwords, are not affected by this. An app that asks to administer the
  server — a moderation tool asking for an `admin` permission — is told yes
  only after you enter your password on the sign-in page, which says so
  before you agree.
- **Export and migration.** The whole move, in order, is one page:
  [Moving.md](Moving.md). **Settings → Moving your account** opens with three choices, and each shows
  only its own steps: **Bring an account here**, **Keep a copy** and **Leave
  this server**. The longer explanations of each step are behind **How this
  works**. A link can open one choice directly: `…/apps/social/migration#bring`,
  `#copy` or `#leave`. Without one, the page opens on the choice whose work is
  under way — a running archive restore under Keep a copy, another import
  or a move still to finish under Bring, a moved account under Leave — and
  otherwise on the three choices
  alone. Choose the X, Instagram, TikTok or YouTube logo shortcut in **Moving in**
  to open the corresponding wizard directly. Anything about Bluesky is only on the page when this server has
  Bluesky switched on.
  Under **Keep a copy**, **Export** downloads a zip of your profile, follows, followers, blocks,
  mutes, lists, blocked domains, bookmarks, favorites and every post you wrote, the direct
  messages you received (Bluesky chat messages included), your filters, scheduled posts,
  notes about accounts, followed and featured hashtags, emoji reactions, albums and For You
  preferences — your private key is deliberately not in it. A large archive is written
  into the folder *Aloha Social Backup* of your Files in the background, and a notification
  tells you when it is ready. **Import an archive** reads such
  an archive (or a Nextcloud account export) back in without deleting anything; posts in it
  are listed, not published again. It runs in the background like the other imports, and
  **Your imports** in **Keep a copy** shows how far it got and, once done, what it restored. Filters, notes about accounts and hashtags come back;
  the messages you received, scheduled posts, reactions, albums and For You feedback stay in
  the archive as your copy, since they were other people's posts or name posts on the old
  server.
- **What the export leaves out, and why.** Your private key and every sign-in
  (app tokens, Bluesky sessions and app passwords): a copy of them would be a
  way in nobody could revoke. Moderation records and reports: they are the
  server's, and its administrators answer for them. Other people's posts and
  pictures, beyond the messages they sent you. And what only means something
  on this server: which conversations and announcements you have read, which
  posts, shorts and videos you saw and how far, the posts you hid from For
  You, and delivery and import bookkeeping. Under **Bring an account here**, **Bring your follows
  with you** imports the follows from another network's export — a
  `following_accounts.csv`, or Pixelfed's `pixelfed-following.json` — and
  **Where to find that file** says where each network keeps it.
- **One list at a time, out.** Under the Export button, **Or one list at a
  time** downloads your follows, your followers, your blocks, your mutes,
  your lists, your bookmarks or your blocked domains as a single CSV, each
  written the way Mastodon writes it. It is
  the same content as the files inside the zip, for when the other end wants
  one file rather than an archive. The followers file is a record rather than
  something an import can re-create: a follower follows you again, or their
  server is told by the move.
- **Blocks, mutes, lists, bookmarks and blocked domains, in.** **Bring your
  blocks, mutes, lists, bookmarks and blocked domains** reads the other files
  from the same export. Bookmarks are the addresses of posts: each is fetched
  from the server it lives on and marked here, for you alone — if it is a
  post you may read; the others are listed as not imported. A blocked
  domain hides a whole server from you, as it did there. Blocks and mutes are decisions
  your account makes on its own, so they apply as soon as the file is read —
  and a block federates, exactly as blocking somebody from here does. Do the
  follows first and the lists after: a list here can only hold accounts you
  follow, as on Mastodon, so anybody you have not followed again yet is counted
  as skipped rather than followed by a button that says lists. A list you
  already have is filled rather than made a second time, and a list that
  follows a Nextcloud group is left alone — its members are the group's.
- **Moving in from another server.** The quickest way in is under **Bring an
  account here** in **Settings → Moving your account**: type the handle of your old account
  (`@you@mastodon.example`) and press **Look it up**. You are shown who that
  is, how many accounts it follows and how many posts it has, and whether its
  server lets those be read — Mastodon hides them if you turned on *Hide your
  social graph*, and Pixelfed always does; the file imports below are for
  that case. Press **Move here** and this account is marked as also being
  that one, and in the background everyone the old account follows is followed
  from here and its public posts are written here as yours, dated when you
  wrote them. A large account takes hours, and the page says about how long
  before you start: the old server lets itself be read only so fast, and this
  one follows only so many accounts an hour. It waits, goes on by itself and
  picks up where it stopped after a restart, so you can close the page.
  **Your imports**, at the top of Bring an account here, shows a bar for the people you follow and one for your posts —
  light while the list is read from your old server, full as they are brought over — and what it waits for,
  says whom it could not follow, why and on which servers, and offers **Try again** where that helps
  and **Stop** while it waits — and,
  when an import fails, why, in words you can act on, with the server's own
  sentence behind *Details* — and
  once it is done, **Copy newer posts** below it runs the copy again for
  whatever you wrote on the old account since — only what is new is written.
  Nothing is sent to anybody; your followers stay where they are until the
  last step, which is done on the old server. **The last step: your followers**
  appears right under your imports once they are through. The page checks first whether
  it is safe to take — everything has arrived, other servers find this
  account, background jobs run, the old account is still named here — because
  it cannot be taken back and can be repeated only after thirty days. Then it
  offers your handle to copy and a link to the old server's own form (on
  Mastodon, *Preferences → Account → Move to a different account*).
  Afterwards **Check again** shows how many followers have come. If the old server is Aloha
  Social too, the page offers **Finish the move from here** instead: you are
  sent to your old Nextcloud to log in and agree, and your followers are moved
  without a visit to its settings. The old Nextcloud warns that this server
  may move your account there and asks for your password before you agree.
  It lets only an Aloha Social server finishing a move ask for this, never
  an ordinary app, and moves the account only to that server.
- **Naming your old account.** Your old server will not send your followers
  here until this account says it is also you. **Migration →
  Accounts you also answer to** is where you say it: type the old account's
  handle (`@you@pixelfed.social`) and press Add. Nothing is sent to anybody — it is a note this server keeps about an
  account it owns — and you can take it off again whenever you like. The
  wizard above sets it for you.
- **Moving away.** **Leave this server** in **Settings → Moving your account** moves this
  account to another server. First, on the new account, name this one as an
  account you also answer to — on Mastodon, *Preferences → Account → Moving
  from a different account* — then type the new account's handle here, type
  your own handle to confirm, and give your password when asked. Every server
  that knows you is told to follow the new account instead, and this one is
  marked as moved: it shows where you went, you cannot post or follow from it
  while it stays moved, and your posts stay where they are, because a move
  carries the followers and never the content. You can move again after
  thirty days. **Undo the move** takes the redirect off and lets you post and
  follow from here again; your followers do not come back by themselves,
  because their servers acted on the move when it arrived.
- **Bringing your posts.** **Bring your posts with you**, under Bring an account here, reads
  the export from your old server — this app's own archive, Mastodon's or
  GoToSocial's `outbox.json`, or Pixelfed's `pixelfed-statuses.json` — and
  writes the posts in it here as yours, dated when you wrote them, with their
  pictures. Nothing is sent to anybody: none of it is published again, so the
  people who follow you do not receive years of posts in one afternoon. Boosts
  and direct messages are left out, and a reply keeps the post it answers when
  the file holds both. A picture the export names only by its address is
  fetched from the old server, which has to still be running; the switch above
  the button turns that off. The import runs in the background, the whole
  archive in one run. If it is larger than the web/PHP upload limit, put the
  archive in your Nextcloud Files and use **Choose from your Files** in the
  migration settings or switch wizard. The wizard shows the queued/running
  progress and the actual final count, skips and failures. An administrator
  can also use `occ social:account:import-posts`.
- **Coming from Instagram.** The same button reads an Instagram archive. Ask
  Instagram to download your information and **choose JSON**: the HTML download
  is a set of web pages with the posts taken out, and this says so rather than
  failing quietly. JSON exports with `your_instagram_activity/media/`,
  `your_instagram_activity/content/` or the older `content/` layout are supported.
  Your posts and reels arrive with their pictures, their
  captions and the hashtags you wrote in them. Two things are worth knowing
  before you press it. An Instagram post does not record who could see it, so
  every one of them is posted here with **your own default visibility** — set
  that first, with **Who sees new posts** in **Settings → Account and privacy →
  Who can find you**, if you would rather they were not public. And **what Instagram showed for only a day, your archived posts and
  anything you deleted are not imported**: you put those away on purpose.
  The wizard can also read the following list from that zip, including one
  chosen from Files. Threads matches are suggestions by handle, not proof of
  identity; review and select each account before following it.
- **Leaving.** **Settings → Account and privacy → Delete your Aloha Social account** deletes your fediverse
  account and keeps your Nextcloud one. Everything you posted goes, your
  followers and the people you follow are let go, and every server that knew
  the account is told it is gone — a post already on somebody else's server is
  deleted by asking that server to delete it, which almost all of them do and
  none of them can be made to. You are asked to type your handle first, because
  it cannot be undone; take an archive from **Settings → Moving your account → Keep a copy → Export**
  first if you might want one. Afterwards you are back at the setup screen and
  can make a new account straight away, under a different handle: the old one
  is held for an hour so that nobody can take it the moment you let it go.
  Deleting the Nextcloud user does the same thing to the Aloha Social account along
  the way.

### Bluesky

If the administrator has switched Bluesky on, your account is a Bluesky account
too, hosted here: your handle there is `yourname.<this server>`, and anybody on
Bluesky who looks it up sees your profile and your public posts, can follow you
and favorite, reply to and quote what you wrote. Nothing is asked of you — no
Bluesky account, no password, no switch.

Every **public** post goes to Bluesky as you publish it. Bluesky posts hold 300
characters, so a longer post is cut at a word before 280 and the rest is a link
to the post here; the composer tells you so under the counter. The first four
pictures go with it, with their descriptions; a content warning becomes a
warning label and a "Content warning:" line; a poll becomes its question and
options with a link to vote here. These added words are in the language of
your post. An edit within five minutes replaces the Bluesky copy; a
later one leaves the Bluesky copy as it was, with its link leading to the
current text here. Deleting a post deletes it there too. Followers-only,
unlisted and direct posts never go to Bluesky, which the audience menu in the
composer says beside each of them, and a reply to a post that is not on
Bluesky goes out as a post with a link to what it answers.

Your profile page shows both handles under your name, each with a Copy button,
and the Bluesky one leads to your profile on bsky.app. **Settings → Bluesky → Your Bluesky account** shows the handle and the DID — the permanent identifier your Bluesky
account has — and offers a **recovery phrase**: twelve words that are a key of
your own on that identifier: on an identifier this server made, it ranks
second, after the server's; on one you brought here, your own keys rank first,
and they keep their places whatever the server changes later. They are shown once
and never stored, so write them down; "Create a new recovery phrase" replaces
them, and the old words stop working. You will not need the phrase in ordinary
use. What it can do: the key it stands for can sign a change to your identifier
at the PLC directory without this server — give it another signing key, point it
at another Bluesky server, drop this server's key. That is how you take your
Bluesky account with you if this server is ever gone. **Download the recovery
tool** keeps one HTML page that does it in your browser, step by step, from a
saved copy and without this server; open it with your words and the download
below ([Moving.md](Moving.md#if-this-server-goes-away); the `goat`
command-line tool can do the same). Anyone who has the words can do the same,
so keep them where only you can find them.

Other Bluesky tools do not read the words themselves, so the same dialog also
shows the key they stand for: the private key in the form the `goat` command-line
tool takes (`z…`) and as hex, and the public key (`did:key:…`) that your
identifier lists. Keep the words; the key lines are the same secret written
differently, and the words can be turned back into them offline
([how](Atproto-Compatibility.md)).
The server's key ranks above yours: for 72 hours the server can undo a change
made with the phrase, a move to another server included.

**Who controls your Bluesky identifier**, in the same section, lists the keys
that can change where your identifier points, as the PLC directory has them,
highest first: this server, your recovery phrase, or a key this server does not
know. For 72 hours after a change, a key ranking above the one that made it can
undo it; while that is so, the panel says until when and by which key.

**Download your Bluesky account**, in the same section, gives you the account as
files after your password: your repository (every post, favorite, follow and the
profile, in the CAR format other Bluesky servers import), the pictures and videos,
the history of your identifier from the PLC directory, and a README with the
steps to move the account with your recovery phrase, even when this server is gone;
it carries the recovery tool too. The archive from **Settings → Moving your account** holds the same files
under `social/bluesky/`.

*Details → Delivery status* in the menu of your own post shows whether a post is on Bluesky and opens
it there.

**Reading Bluesky.** Type a Bluesky handle — `alice.bsky.social`, no `@` —
into search, the follow box or the composer's mention picker: the account
appears with a butterfly badge next to its name, its profile page is
`/@alice.bsky.social`, and following it is accepted at once (Bluesky has no
follow requests). Their posts then come into your home feed within minutes,
badged but otherwise ordinary: favorite, boost, reply and quote them as you would
any post — a favorite or boost reaches Bluesky, a reply lands in their thread
there, and a quote shows their post inside yours. Pictures and standard video
embeds use the usual gallery and player. Audio is playable in the post; files
from supported third-party Bluesky embeds appear as named downloads. Such files
are streamed from the public PDS when opened, rather than fetched while the
feed loads. A post they delete on
Bluesky disappears here too, once the server's regular check reaches it. If you limit who may quote a post
of yours (followers only, or nobody), nobody on Bluesky can quote it —
Bluesky has no "followers only". *Open on Bluesky* in the post menu leads to the post on bsky.app. When
somebody on Bluesky follows you, favorites, boosts, answers or mentions you, it
shows in Activities like anything else, under your notification policy.

**Labels and reports.** Bluesky's moderation service labels posts, and its
labels always apply here: a post it hides never arrives, and adult or
upsetting pictures come with a warning. Under *Settings → Blocked and muted → Bluesky
labelers* you can add other labelers by their handle and choose, label by
label, whether it does nothing, shows a warning, or hides the post. When you
report a Bluesky account or post, *Also send to the moderators of their server*
passes the report on to Bluesky's moderation service — sent by this server, not
in your name.

**Bluesky apps.** You can use the Bluesky app, or any other Bluesky client,
with this account. *Sign in to the Bluesky app*, at the top of *Settings → Bluesky
→ Your Bluesky account*, shows the address to enter, with the app passwords
under it. There, make an
**app password** and copy it — it is shown once. In the app, choose to sign in with
a different hosting provider, give this server's address, then your Bluesky
handle and the app password. This is not your Nextcloud password; never enter
that in a Bluesky client. What you post, favorite or follow there happens
here too, as if you had done it in Aloha Social; blocks stay here and cannot
be made from the app. Revoking the app password signs the app out. App
passwords are made and revoked only here in Settings, never from an app.

**Pausing.** *Be on Bluesky* in Settings → Bluesky → Your Bluesky account switches
your presence there off, after asking: nothing new is published, Bluesky is told the
account is inactive, Bluesky apps are signed out, and what you had posted comes back
when you switch it on again — same handle, same identity. What you write while it is
off never reaches Bluesky.

## Keyboard shortcuts

Press `?` anywhere, or open the command palette's **Keyboard shortcuts**, for the list.
Shortcuts are off while you are typing in a field or the composer, while a
modifier key is held, and while a dialog such as the picture viewer is open.
The switch **Use keyboard shortcuts** at the top of that list turns them off
altogether; the choice is kept with your account. Turning keyboard shortcuts
off in Nextcloud's own **Personal settings → Accessibility** turns them off here
too.

`l`, `b`, `r` and `o` act on the post `j` or `k` moved to, and only while it is
still the one you are on: once you click somewhere else or scroll it out of
view, no post is in focus, and the next `j` starts from the post at the top of
the screen.

| Key | Does |
|---|---|
| `⌘K` or `Ctrl+K` | Jump to a page, action or account |
| `j` | Next post |
| `k` | Previous post |
| `l` or `f` | Favorite the post in focus |
| `b` | Boost the post in focus |
| `r` | Reply to the post in focus (in the Photos feed: open its comments) |
| `o` or `Enter` | Open the post in focus |
| `n` | Write a new post |
| `g` | Go to the home timeline |
| `?` | Show these shortcuts |

On a video's own page the video player has keys of its own, the ones video
sites use. They work wherever the focus is on that page, except in a text
field or behind a dialog; in the small player they work while it has the
focus. `j`, `k`, `l` and `f` are the player's there, not the timeline's, and
the up and down arrows change the volume only while the player has the focus,
so they still scroll the page otherwise. The same switches turn them off.

| Key | Does |
|---|---|
| `k` or `Space` | Play or pause |
| `j` / `l` | Back / forward 10 seconds |
| `←` / `→` | Back / forward 5 seconds |
| `↑` / `↓` | Louder / quieter, while the player has the focus |
| `m` | Sound off or on |
| `f` | Full screen |
| `c` | Subtitles on or off |
| `<` / `>` | Slower / faster |
| `0` … `9` | Jump to the start, or to 10% … 90% of the video |

`⌘K` (`Ctrl+K` on Windows and Linux) opens a field that finds any page of the
app, a few Settings sections, **New post** and, from two letters on, accounts by
name: type a few letters (`bkm` finds Bookmarks), move with the arrow keys and
press `Enter`. `Escape` or the same keys again close it. It is a shortcut like
the others, so it is off in a text field and when shortcuts are turned off.

Pressing the sidebar entry, or the button in the bar at the bottom of a phone
screen, of the page you are already on takes you back to the top of it.

`Enter` on a focused button or link still presses it — the shortcut only
applies where nothing else claims the key. Nextcloud's own **Skip to main
content**, the first Tab stop on every page and visible only while it has the
focus, jumps past the sidebar into the page; each page carries one top-level
heading to jump to.

## What the web client does not do yet

Mastodon apps on a phone or desktop can connect only if the app answers `/api`
and `/oauth` at the domain root. Some versions of Nextcloud allow that by
themselves; for the others, the web server needs the rules in
`contrib/webserver/` and [Admin.md](Admin.md#mastodon-apps-cannot-connect). Ask
your administrator whether apps can connect. The web app uses Nextcloud's
own update channels and refresh behavior. Mastodon-compatible clients can also
use the optional streaming daemon when the administrator runs it and proxies
its WebSocket/SSE routes; see [Mastodon-Compatibility.md](Mastodon-Compatibility.md#streaming).
