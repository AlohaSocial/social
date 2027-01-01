<!--
  - SPDX-FileCopyrightText: 2027 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Discover layout before and after

Captured on January 1, 2027 with real Chromium against a disposable Nextcloud
35.0.4.3 instance, in German. Both sets use the actual `/discover` route and
built JavaScript bundles. The before captures use main at
`2a3a93364a6e6ed00459317c97384ac827868e7e`; the after captures use this change.
The browser intercepts the suggestion, saved feed, list and tag API responses
with identical synthetic fixtures and enables Bluesky in the initial page
state. No remote profiles were looked up or followed, and no production data
or credentials are included.

## Sidebar (1400 × 1000 viewport)

Before: two entries named Entdecken (Discover in German).

![Before: duplicate Discover entries](before-navigation.png)

After: one active compass link and an independent expansion control. The
followed tags and Bluesky feeds remain accessible from the same entry.

![After: single Discover entry](after-navigation.png)

## Bluesky suggestions

Before: the four adjoining cards have no measured vertical gap; the native
Bluesky accounts are mistaken for local Nextcloud users and show question
marks. Only one line of biography is visible.

![Before: cramped suggestions](before-suggestions.png)

After: 12 CSS pixels separate the cards, native Bluesky badges and local initial
fallbacks identify the accounts, and up to two lines of biography are visible.
The follow button remains separately operable and opens no third-party image.

![After: separated suggestion cards](after-suggestions.png)

At a 390 × 840 mobile viewport each card has a client and scroll width of
356 CSS pixels, with all four follow buttons entirely inside their cards.

![After: phone layout](after-suggestions-phone.png)

The browser also verifies the Discover link and expansion state independently:
collapsing the children does not change the route, clicking the Discover link
does not reopen them, and expanding restores the children. No page errors were
reported in either capture. Remote Bluesky API behavior is outside the scope
of this presentation test.

## Load more suggestions

A second fixture on the same real Discover route in a 1400 × 2000 viewport
returns eight accounts and a continuation cursor. The browser sends exactly
one request with `limit=8`; the localized **Mehr laden** button appears below
the eighth account.

![Eight initial suggestions and German load-more action](suggestions-eight.png)

Pressing the button sends one more request with `limit=8` and the opaque
cursor. The second fixture deliberately repeats the eighth account and adds
five more. The browser shows thirteen unique cards, keeps the first card's
DOM element, and removes the button because the response has no continuation.
There were no browser page errors. The service tests separately exercise
forwarding cursor and bounded limit to the AppView, empty filtered pages,
and upstream failure; the browser fixture does not contact a real AppView.

![Thirteen unique suggestions after loading the second page](suggestions-expanded.png)
