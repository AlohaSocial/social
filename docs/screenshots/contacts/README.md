<!--
  - SPDX-FileCopyrightText: 2027 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Contacts menu browser screenshots

Captured on January 1, 2027 in real Chromium against a disposable Nextcloud
35.0.4.3 SQLite instance running the personally reviewed original PR #3432
head `15c7a01887d892d52e9a240bf4c0895ee7bcf1fd`, before the profile URL
preservation correction. The stored contact and its Fediverse identifier are
synthetic, using a reserved `.invalid` domain. No production contact, external
profile lookup, follow or message was used.

The image shows the Aloha action icon in Nextcloud's global Contacts menu
for the synthetic address-book contact; the second image is a crop of the
same capture for readability. It does not show a real remote profile or
demonstrate remote resolution. The backend correction changes the reference
and label for URL entries, not the menu layout; the corrected URL label and
remote resolution are not shown here.

![Contacts menu action](3432-contact-social-action.png)

![Detail of Contacts menu action](3432-contact-social-action-detail.png)
