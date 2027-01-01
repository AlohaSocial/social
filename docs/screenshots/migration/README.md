<!--
  SPDX-FileCopyrightText: 2027 Aloha Social contributors
  SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Instagram migration regression

Real browser screenshots from a disposable Nextcloud 35.0.4.3 instance with
PHP 8.4.29 and a synthetic account. No real Instagram account, personal
archive or remote federation was involved.

- [Queued](queued.png): selected an archive from Nextcloud Files, received
  HTTP 202 and displayed the queued state rather than a zero-post success.
- [Duplicate import](duplicate.png): the same 524,293,765-byte (500 MiB)
  synthetic ZIP was uploaded via Nextcloud WebDAV in 21 chunks with
  `upload_max_filesize` and `post_max_size` set to 100 MiB. It contained
  two real PNGs and two numbered post lists under
  `your_instagram_activity/media/`, plus unrelated padding and an archived
  post. Its first run wrote two posts and two media files; the second run
  wrote none and skipped the two already imported posts. The follow lookup
  read the same ZIP and returned only the one following handle.
- [HTML export](wrong-format.png): a real background job refused
  `your_instagram_activity/media/posts_1.html` with
  `export-instagram-html`, shown as an actionable explanation.
- [Size limit](upload-limit.png): a direct 101 MiB multipart request with
  production-style PHP error display disabled returned HTTP 413 and
  `file-too-large`, with an explanation and the Files alternative.
- [Success](success.png): a separate small synthetic JSON ZIP with the
  same media directory layout wrote two posts and two media files. The
  final UI displays genuine completion, skips and error counts.

The original user's archive was not available; these fixtures verify the
specific layout, limit and queue contract, not every possible Instagram
export format.

## Migration interface (German)

The revised workflow was opened on the same real Nextcloud version with a
synthetic user. The images use the instance's actual Nextcloud theme, not a
mockup. The settings choices and explanatory text are now fully localized
in both German catalogs; brand shortcuts use local Simple Icons artwork,
and the source links open the corresponding wizard without another choice.

- [Settings before](migration-settings-before.png): mixed English/German
  labels on the earlier import candidate.
- [Settings after](migration-settings-after.png): localized choices,
  source links and consistent cards.
- [Settings on a phone](migration-mobile-lead.png): stacked choices and
  wrapped controls.
- [Source chooser](networks-after.png) and [Instagram on desktop](instagram-after.png).
- [Instagram on a phone](instagram-mobile.png): native page heading stays
  below the navigation toggle; all content fits the viewport.
- [Actual German import result](instagram-success-de.png): a fresh,
  separate synthetic account imported two posts and two media files, with no
  skips or errors, after receiving its HTTP 202 receipt and running the real
  background job.

The layout was checked at 390, 768 and 1400 pixels; no horizontal overflow in
the wizard or the 390-pixel settings card. The source shortcut and mobile
header clearance also passed the real Chromium end-to-end regression in
`tests/e2e/mobile.spec.mjs`.

## Keep a copy and Leave this server

- [Copy before the second pass](copy-before-second-pass.png) and
  [copy after](copy-cards-de.png): the export, scheduled backup, individual
  CSV lists and archive restoration now have separately labelled cards.
- [Copy on a phone](copy-mobile-de.png) and [copy in English](copy-cards-en.png).
- [Real completed archive restoration](copy-restore-result-de.png): a
  synthetic account exported its own archive in the browser, uploaded it
  through the archive restore input (HTTP 202), and ran the real background
  job. The completed archive is visible in Keep a copy rather than Bring.
  Detailed server diagnostics remain accessible behind Details in their
  original language.
- [Leave before the second pass](leave-before-second-pass.png) and
  [leave after](leave-desktop-de.png): numbered preparation steps, explicit
  irreversible-move warning and full-width confirmation fields.
- [Leave on a phone](leave-mobile-de.png) and [leave card](leave-card-de.png).
- [Bluesky departure form in English](leave-bluesky-en-fixture.png) and
  [Bluesky on a phone](leave-bluesky-mobile-en-fixture.png): real browser
  rendering with a synthetic Bluesky availability/identity response; no
  account or follower move was requested. The destructive controls remained
  disabled until their required fields were filled.

Actual Chromium mobile regression tests for branded shortcuts, copy and
leave layouts passed. Separate browser checks at 390 px found no horizontal
overflow in either settings panel, including the conditional Bluesky form.

## Language coverage

The SHA-pinned Nextcloud translation tool and GNU gettext extracted all 463
audited source keys after the summary-message extraction correction.
Both German catalogs contain 463/463 keys (171/171 copy/leave and shared
handler keys, 106/106 structured error keys); JSON and JavaScript agree.
At this snapshot (2027-01-01), French, Spanish, Italian and European
Portuguese are each 331/463 and 95/171 respectively. The new l10n workflow
audit reports the actual coverage of all 98 shipped locales and fails on
missing source extraction, rather than silently losing text.

Non-German catalogs are managed by Transifex, not hand-edited in this PR.
Review-ready draft PO translations for the four above languages are separate
contributor materials, not shipped translations. Missing catalog entries
still fall back to English until normal translation review and synchronization.
