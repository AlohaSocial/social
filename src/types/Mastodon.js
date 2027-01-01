/*!
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * @typedef Field
 * @property {string} name - Ex: "Patreon"
 * @property {string} value - Ex: "<a href=\"https://www.patreon.com/mastodon\" rel=\"me nofollow noopener noreferrer\" target=\"_blank\"><span class=\"invisible\">https://www.</span><span class=\"\">patreon.com/mastodon</span><span class=\"invisible\"></span}"
 * @property {string} [verified_at] - Ex: "2019-12-08T03:48:33.901Z"
 */

/**
 * @typedef Card
 * @property {string} url - Ex: "https://www.theguardian.com/money/2019/dec/07/i-lost-my-193000-inheritance-with-one-wrong-digit-on-my-sort-code"
 * @property {string} title - Ex: "‘I lost my £193,000 inheritance – with one wrong digit on my sort code’"
 * @property {string} description - Ex: "When Peter Teich’s money went to another Barclays customer, the bank offered £25 as a token gesture"
 * @property {string} type - Ex: "link"
 * @property {string} author_name -
 * @property {string} author_url -
 * @property {string} provider_name -
 * @property {string} provider_url -
 * @property {string} html -
 * @property {number} width - Ex: 0
 * @property {number} height - Ex: 0
 * @property {string?} [image] - Ex: "https://example.org/img/hero.png"
 * @property {string} embed_url -
 */

/**
 * @typedef Poll - https://docs.joinmastodon.org/entities/Poll/
 * @property {string} id - Ex: "34830"
 * @property {string} expires_at - Ex: "2019-12-05T04:05:08.302Z"
 * @property {boolean} expired - Ex: true
 * @property {boolean} multiple - Ex: false
 * @property {number} votes_count - Ex: 10
 * @property {number} [voters_count] - null
 * @property {boolean} voted - Ex: true
 * @property {number[]} own_votes - Ex: [1]
 * @property {PollOption[]} options - Ex: []
 * @property {CustomEmoji[]} emojis - []
 */

/**
 * @typedef PollOption
 * @property {string} title - Ex: "accept"
 * @property {number} votes_count - 6
 */

/**
 * @typedef StatusMention - https://docs.joinmastodon.org/entities/Status/#Mention
 * @property {string} id -
 * @property {string} username -
 * @property {string} url -
 * @property {string} acct -
 */

/**
 * @typedef StatusTag - https://docs.joinmastodon.org/entities/Status/#Tag
 * @property {string} name -
 * @property {string} url -
 */

/**
 * @typedef MediaAttachment - https://docs.joinmastodon.org/entities/MediaAttachment
   @property {string} id - Ex: "22345792"
   @property {string} type - Ex: "image"
   @property {string} url - Ex: "22345792"
   @property {string} preview_url - Ex: "https://files.mastodon.social/media_attachments/files/022/345/792/small/57859aede991da25.jpeg"
   @property {string} [remote_url] -
   @property {number|null} [cache_error] - Social's finite remote-cache rejection code (1=size, 2=type, 3=access, 4=decode)
   @property {boolean} [pending] - Social's own: the file is still to be fetched from its server
   @property {string} [media_type] - the stored file's MIME type
   @property {?string} [hls_url] - the adaptive stream's master playlist, null when the video has no ladder
   @property {object} meta -
   @property {string} description - Ex: "test media description"
   @property {string} blurhash - Ex: "UFBWY:8_0Jxv4mx]t8t64.%M-:IUWGWAt6M}"
   @property {boolean} [ai_generated] - whether the picture's own metadata says it was machine-generated
 */

/**
 * @typedef CustomEmoji
 * @property {string} shortcode - Ex: "blobaww"
 * @property {string} url - Ex: "https://files.mastodon.social/custom_emojis/images/000/011/739/original/blobaww.png"
 * @property {string} static_url - Ex: "static_url": "https://files.mastodon.social/custom_emojis/images/000/011/739/static/blobaww.png"
 * @property {boolean} visible_in_picker - Ex: "true"
 * @property {string} category - Ex: "Blobs"
 */

/**
 * @typedef Account - https://docs.joinmastodon.org/entities/Account
 * @property {{default_tab: string, tabs: string[]}} [profile_layout] - public profile navigation preferences
   @property {string} id - Ex: "22345792"
 * @property {string} username - Ex: "Gargron"
 * @property {string} acct - Ex: "Gargron@example.com or Gargron for local users"
 * @property {string} display_name - Ex: "Eugen"
 * @property {boolean} locked - Ex: false
 * @property {boolean} bot - Ex: false
 * @property {number} discoverable - Ex: true
 * @property {boolean} group - Ex: false
 * @property {string} created_at - Ex: "2016-03-16T14:34:26.392Z"
 * @property {string} note - Ex: "<p>Developer of Mastodon and administrator of mastodon.social. I post service announcements, development updates, and personal stuff.</p>"
 * @property {string} url - Ex: "https://mastodon.social/@Gargron"
 * @property {string} avatar - Ex: "https://files.mastodon.social/accounts/avatars/000/000/001/original/d96d39a0abb45b92.jpg"
 * @property {string} avatar_static - Ex: "https://files.mastodon.social/accounts/avatars/000/000/001/original/d96d39a0abb45b92.jpg"
 * @property {string} [avatar_small] - this app's own: the picture at most 128 px across, for drawing at 64 px and less
 * @property {string} header - Ex: "https://files.mastodon.social/accounts/headers/000/000/001/original/c91b871f294ea63e.png"
 * @property {string} header_static - Ex: "https://files.mastodon.social/accounts/headers/000/000/001/original/c91b871f294ea63e.png"
 * @property {number} followers_count - Ex: 322930
 * @property {number} following_count - Ex: 459
 * @property {number} statuses_count - Ex: 61323
 * @property {string} last_status_at - Ex: "2019-12-10T08:14:44.811Z"
 * @property {CustomEmoji[]} emojis - Ex: []
 * @property {Field[]} fields - Ex: []
 * @property {Account} [moved] - the account this one moved to, when it has
 * @property {{handle: string, did: string, url: string, native: boolean, active?: boolean, links?: Array<{url: string, title: string}>, verified?: boolean, verified_by?: string[], verified_by_bluesky?: boolean}|null} [bluesky] - the account as Bluesky knows it: `native` for a Bluesky account seen from here, otherwise a local account's identity there and whether it is `active`; for a Bluesky account, whether the verifiers Bluesky trusts verified it, and which
 * @property {boolean} [hide_collections] - whether the account shows its followers and following to nobody but itself (local accounts only)
 * @property {string|null} [nextcloud_user] - this app's own: the Nextcloud user a local account belongs to, which its username need not be; null for anybody else, and where the reader is not told it
 * @property {{by: string, issuer: string, created_at: string}|null} [verification] - this instance's verification of the account: in whose name, the DID that issued its published record ('' for none), and when; null when the instance did not verify it
 */

/**
 * @typedef Status - https://docs.joinmastodon.org/entities/Status
 * @property {string} id - Ex: "103270115826048975"
 * @property {string} created_at - Ex: "2019-12-08T03:48:33.901Z"
 * @property {string} [in_reply_to_id] - Ex: Ex: "103270115826048975"
 * @property {number} [in_reply_to_account_id] - Ex: "1"
 * @property {boolean} sensitive - Ex: false
 * @property {string} spoiler_text -
 * @property {string} visibility - Ex: "public"
 * @property {string} language - Ex: "en"
 * @property {string} uri - Ex: "https://mastodon.social/users/Gargron/statuses/103270115826048975"
 * @property {string} url - Ex: "https://mastodon.social/@Gargron/103270115826048975"
 * @property {number} replies_count - Ex: 5
 * @property {number} reblogs_count - Ex: 6
 * @property {number} [quotes_count] - how many posts quote it, here and where it lives
 * @property {number} favourites_count - Ex: 11
 * @property {boolean} [favourited] - Ex: false
 * @property {boolean} [reblogged] - Ex: false
 * @property {boolean} [muted] - Ex: false
 * @property {boolean} [bookmarked] - Ex: false
 * @property {boolean} [pinned] - Ex: false
 * @property {string} content - Ex: "<p>&quot;I lost my inheritance with one wrong digit on my sort code&quot;</p><p><a href=\"https://www.theguardian.com/money/2019/dec/07/i-lost-my-193000-inheritance-with-one-wrong-digit-on-my-sort-code\" rel=\"nofollow noopener noreferrer\" target=\"_blank\"><span class=\"invisible\">https://www.</span><span class=\"ellipsis\">theguardian.com/money/2019/dec</span><span class=\"invisible\">/07/i-lost-my-193000-inheritance-with-one-wrong-digit-on-my-sort-code</span}</p>"
 * @property {Status?} reblog - Ex: null
 * @property {object} [application] -
 * @property {string} application.name - Ex: "Web"
 * @property {string} [application.website] - Ex: null
 * @property {Account} account -
 * @property {MediaAttachment[]} media_attachments - Ex: []
 * @property {StatusMention[]} mentions - Ex: []
 * @property {?string[]} [direct_reply_participants] - exact canonical author and addressed actor URIs for a direct reply, null if unavailable
 * @property {StatusTag[]} tags - Ex: []
 * @property {CustomEmoji[]} emojis - Ex: []
 * @property {Card?} card - the link preview, null when the post links nowhere
 * @property {Reaction[]} reactions - the emoji reactions on the post, most used first; always an array, `[]` when there are none
 * @property {?{state: string, quoted_status: ?Status}} quote - the post this one quotes, null when it quotes none; `state` is pending, accepted, rejected or revoked
 * @property {Poll} [poll] - Ex: null
 * @property {?number} [view_count] - how many accounts here opened the post; only on the author's own copy, null on everybody else's
 * @property {FilterResult[]} [filtered] - one entry per filter this post matched; only `warn` filters ever arrive, a `hide` match is not sent at all. A Bluesky label the reader set to warn arrives here too, with a string id (`bluesky-label:<labeler did>:<value>`) and the label's name as the title
 * @property {?{uri: string, url: string, labels: Array<{src: string, val: string}>}} [bluesky] - the post as Bluesky knows it, and the labels on it; null for a post that is not on Bluesky
 * @property {?{tags: string[], reason: string, topics?: {id: string, labels: {en: string, de: string}}[], selection_stage?: string, explanation?: {primary: string, topic_ids: string[], also: string[], candidate_source: string, protocol: string, personalisation_used: boolean, selection_stage: string, rerank_note: string, profile_version: number, eligibility_policy_version: number, explanation_version: number, algorithm_version: number, created_at: number}}} [interest] - why the For you feed is showing this post, including a snapshot-bound explanation. Absent on every other timeline
 * @property {?{can_reply?: {always?: string[], approval_required?: boolean}, can_quote?: {always?: string[]}}} [interaction_policy] - who the author allows to reply and quote
 * @property {string} [nid] - this app's own id for the post; the same string as `id`
 * @property {boolean} [local] - written on this server
 * @property {boolean} [archived] - put away by its author; only ever on the author's own copy
 * @property {?string} [edited_at] - when it was last edited, null when never
 * @property {Account[]} [tagged_people] - who is in the picture (Pixelfed's key)
 * @property {?Place} [place] - where it was taken, null when nobody said
 * @property {?object} [quote_approval] - who may quote it; only on this server's own posts
 * @property {?('everyone'|'followers'|'following'|'mentioned'|'nobody')} [reply_policy] - who may reply to it, this app's own; only on this server's own posts
 * @property {?boolean} [hidden_by_author] - in a conversation: whether its author hid this reply; null elsewhere
 * @property {?boolean} [can_hide] - in a conversation: whether the reader is its author and may hide this reply; null elsewhere
 * @property {?object} [video] - PeerTube's metadata for a video post, null for anything else
 * @property {?{name: string, start_time: ?string, end_time: ?string, location: string, status?: string, participation_url?: string}} [event] - schedule and venue for an ActivityStreams Event; participation_url links to an external source flow and is not a federated RSVP
 * @property {?{title: string, type: ('Article'|'Page')}} [article] - the original heading and ActivityStreams type of an imported long-form post
 * @property {?VideoCard} [video_card] - the same few facts about every video post, for a grid of them; null for anything that is not a video
 * @property {?{position: number, duration: number, updated_at: ?string}} [watch_progress] - where the reader stopped in the video; only on `GET /api/v1/videos/continue`, null elsewhere
 * @property {string} [type] - set when a timeline entry is a notification about the post rather than the post itself
 * @property {string} [delivery] - `held` while a video is being converted before the post goes to other servers; only ever on the author's own copy
 * @property {boolean} [ai_generated] - made with AI, by the author's mark (`#AIgenerated`), the tag or a picture's metadata
 */

/**
 * @typedef VideoCard - what a card in a grid of videos draws; this app's own (`Stream::exportVideoCard()`). The channel is the status's `account`
 * @property {string} title - the video's own title, else the content warning, else the first line of the post as plain text; '' when it has no words; at most 120 characters
 * @property {?number} duration - how long it runs, in whole seconds; null when nobody said
 * @property {?string} thumbnail - a picture of it (the poster frame, or the origin's thumbnail); null when there is none
 * @property {?number} views - how many times it was watched, as its origin counts; null when nobody counted
 * @property {boolean} live - a live broadcast
 * @property {?string} category - its category, as its origin names it; null when it has none
 * @property {string} published - when it was published: the date its author gave it, else when the post was made
 */

/**
 * @typedef Place - where a post was taken; not a Mastodon entity
 * @property {string} id - this server's id for the place
 * @property {string} name - what the place is called
 * @property {string} country - ISO 3166-1 alpha-2, or '' when unknown
 * @property {?number} lat - latitude, null when nobody gave one
 * @property {?number} long - longitude, null when nobody gave one
 */

/**
 * @typedef Filter - https://docs.joinmastodon.org/entities/Filter (v2)
 * @property {string} id - the filter's id
 * @property {string} title - what the reader called it
 * @property {string[]} context - home, notifications, public, thread, account
 * @property {?string} expires_at - null for a filter that never expires
 * @property {string} filter_action - `warn` (cover the post) or `hide` (never send it)
 * @property {{id: string, keyword: string, whole_word: boolean}[]} [keywords] - the words it matches
 * @property {{id: string, status_id: string}[]} [statuses] - the posts it covers by name
 */

/**
 * @typedef FilterResult - https://docs.joinmastodon.org/entities/FilterResult
 * @property {Filter} filter - the filter that matched
 * @property {string[]} [keyword_matches] - the post's own text that matched, not the reader's keyword
 * @property {string[]} [status_matches] - the ids of the covered posts that matched
 */

/**
 * @typedef Reaction - one emoji under a post, and who used it
 *
 * Not a Mastodon entity: the shape Misskey-family servers use, and what this
 * app's API answers (docs/API.md).
 *
 * @property {string} name - a Unicode emoji or a custom emoji label
 * @property {number} count - how many accounts used it
 * @property {boolean} me - whether the reader is one of them; false when anonymous
 * @property {string} [url] - a locally served image, only when this instance owns the custom emoji
 */

/**
 * @typedef Context - https://docs.joinmastodon.org/entities/Context
 * @property {Status[]} ancestors - Parents in the thread.
 * @property {Status[]} descendants - Children in the thread.
 */

/**
 * @typedef Notification - https://docs.joinmastodon.org/entities/Notification
 * @property {string} id - Ex: "34975861"
 * @property {"mention"|"status"|"reblog"|"follow"|"follow_request"|"favourite"|"poll"|"update"|"moderation_warning"|"severed_relationships"|"story:react"|"story:comment"|"tagged"|"admin.sign_up"|"admin.report"|"bluesky:repost_liked"|"bluesky:repost_reposted"|"bluesky:verified"|"bluesky:unverified"|"bluesky:starterpack_joined"} type - Ex: "mention"; the `bluesky:` ones are what only Bluesky tells
 * @property {string} created_at - Ex: "2016-03-16T14:34:26.392Z"
 * @property {Account} account -
 * @property {Status} [status] -
 * @property {object} [report] - the report, on an admin.report notification
 * @property {Account[]} [accounts] - everyone a grouped card stands for, most recent first
 */

/**
 * @typedef Relationship - https://docs.joinmastodon.org/entities/Relationship
 * @property {string} id - The account ID. Ex: "https://example.com/users/@tommy""
 * @property {boolean} following - Are you following this user?
 * @property {boolean} showing_reblogs - Are you receiving this user’s boosts in your home timeline?
 * @property {boolean} notifying - Have you enabled notifications for this user?
 * @property {string[]} languages - Which languages are you following from this user?
 * @property {boolean} followed_by - Are you followed by this user?
 * @property {boolean} blocking - Are you blocking this user?
 * @property {boolean} blocked_by - Is this user blocking you?
 * @property {boolean} muting - Are you muting this user?
 * @property {boolean} muting_notifications - Are you muting notifications from this user?
 * @property {boolean} requested - Do you have a pending follow request for this user?
 * @property {boolean} domain_blocking - Are you blocking this user’s domain?
 * @property {boolean} endorsed - Are you featuring this user on your profile?
 * @property {string} note - the reader's private note about this account
 */

export default {}
