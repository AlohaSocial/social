<!--
  - SPDX-FileCopyrightText: 2027 Aloha Social contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Direct-message browser screenshots

Captured on January 1, 2027 with real Chromium 156 against a disposable
Nextcloud 35.0.4.3 SQLite instance, running the rebuilt frontend and the
integrated explicit-recipient edits and conversation improvements from PR #3431
(`js/social-direct-messages.js` SHA-256
`48f9d42c7c70ac678b1383abb33c807296b41914ea58aa464a64c50d106c57b7`). All names,
accounts, posts and messages are synthetic local test fixtures. The domain
`127.0.0.1` is the isolated test server. No production data or live
ActivityPub/Bluesky message was involved.

The browser flow sent a private message from a public post, mentioning a
third local account in the text without addressing it. The intended recipient
could read the status (HTTP 200); the mentioned bystander could not (HTTP 404)
both before and after the edit. The pre-correction candidate had returned 200
to the bystander after editing. The delayed-recipient screenshot shows the
manual selection and unsent draft after resolving an older profile link.
The screenshots do not prove delivery to an external peer or read receipts.

| View | Screenshot |
| --- | --- |
| New direct message from a public post | [Public-post action](3431-public-post-dm-action.png) |
| The selected private conversation before send | [Composer](3431-private-composer.png) |
| Locally accepted synthetic conversation | [Desktop thread](3431-private-conversation.png) |
| The same synthetic conversation at a 430×932 viewport | [Mobile thread](3431-mobile-conversation.png) |
| Manually selected recipient retained after a delayed deep-link response | [Manual selection and unsent draft](3431-manual-recipient-retained.png) |

![Public-post action](3431-public-post-dm-action.png)
![Private composer](3431-private-composer.png)
![Desktop conversation](3431-private-conversation.png)
![Mobile conversation](3431-mobile-conversation.png)
![Manual recipient retained](3431-manual-recipient-retained.png)
