<!--
  - SPDX-FileCopyrightText: 2027 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Photo feed and Shorts browser screenshots

Captured on January 1, 2027 using real Chromium against a disposable
Nextcloud 35.0.4.3 SQLite instance. The baseline uses main at
`2a3a93364a6e6ed00459317c97384ac827868e7e`. The first before/after pair
captures the layout-only pass on identical content; the threaded-reply captures
below use the final rebuilt bundle. All posts, replies and images are synthetic
test fixtures. No production account, post or external network is involved.

## Photo feed: desktop (1400 × 1000)

Before: the heart button is 34 × 34 px and extends 8 px outside the timeline
row where paint containment clips it. The comment panel covers the last
8 px outside the app shell at both the right and bottom.

![Before: clipped photo controls and panel outside the shell](before-desktop.png)

After: the button is 44 × 44 px inside the row, the full icon is visible, the
feed and the comment column share the shell and meet at their exact edges.
The comments list scrolls vertically without horizontal overflow, even with a
long link. Closing via Escape restores focus to the opener.

![After: larger photo controls and contained comment column](after-desktop.png)

## Comments: phone (390 × 844)

At phone size the desktop column becomes a sheet inside the app shell.
The reply composer remains above the phone navigation while the discussion
scrolls independently.

![After: phone comment sheet](after-mobile.png)

## Shorts

A real portrait test clip is followed by a second clip whose media request is
intentionally aborted in the local browser. Recovery stays on the visible
second slide, not on the slide above it; the retry action remains visible.

![After: recovery on the second short](after-shorts-recovery.png)

## Nested conversations and exact reply targets

The final build was exercised with three synthetic accounts, a three-level
nested branch, a second independent branch, and a real hidden parent whose
child remains visible in the context. The missing-parent notice makes that
branch independent instead of attributing it to the photo. The parent link
focuses the exact earlier comment, even when its author occurs elsewhere.

![Nested replies on desktop](nested-desktop.png)

![Missing parent is identified without fetching hidden content](nested-missing-parent.png)

![Selected nested reply in its own composer](nested-reply-desktop.png)

![Nested replies on a phone](nested-mobile.png)

![Selected nested reply on a phone](nested-reply-mobile.png)

The local test submits an actual reply to the deepest comment and checks the
returned `in_reply_to_id`, the newly loaded row's ID and its full depth of four.
The row is scrolled into view automatically. Closing the selected composer
returns focus to the reply action, even after the composer has sent a post.
Visual indentation remains bounded at three levels, including on a phone.

![Newly posted depth-four reply](nested-posted-mobile.png)
