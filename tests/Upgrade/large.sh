#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 Aloha Social contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Fills a MariaDB instance running 0.10.0 with what makes an upgrade slow: the
# posts and accounts of a server that has federated for a while, and the
# tables of many other apps. Prints SQL (MariaDB's sequence tables count the
# rows), for the client:
#
#   bash tests/Upgrade/large.sh | mysql … nextcloud

set -euo pipefail

POSTS=${POSTS:-100000}
ACCOUNTS=${ACCOUNTS:-30000}
TABLES=${TABLES:-300}

cat <<SQL
SET @source = '{"id":"https://far.example/x","type":"Note","content":"Some words","tag":[],"attachment":[]}';

INSERT INTO oc_social_stream (nid, id, id_prim, type, subtype, visibility, \`to\`, to_array, cc, bcc, content, summary, published, published_time, attributed_to, attributed_to_prim, in_reply_to, in_reply_to_prim, hashtags, details, source, attachments, cache, creation, local)
SELECT 100000000000000 + seq * 1000, CONCAT('https://far.example/statuses/', seq), MD5(CONCAT('https://far.example/statuses/', seq)), IF(seq % 50 = 0, 'Question', 'Note'), '', 'public',
	'https://www.w3.org/ns/activitystreams#Public', '[]', '[]', '[]', REPEAT('Some words that people write to each other. ', 4), '', '2026-01-01T00:00:00Z', '2026-01-01' + INTERVAL seq SECOND,
	CONCAT('https://far.example/users/u', seq % $ACCOUNTS), MD5(CONCAT('https://far.example/users/u', seq % $ACCOUNTS)), '', '', '["aloha"]', '{}', @source,
	IF(seq % 4 = 0, CONCAT('[{"id":', seq, ',"type":"Image","mediaType":"image/jpeg","mimeType":"image/jpeg","url":"https://far.example/a.jpg"}]'), '[]'), '{}', '2026-01-01' + INTERVAL seq SECOND, 0
FROM seq_1_to_$POSTS;

INSERT INTO oc_social_cache_actor (nid, id, id_prim, type, account, local, following, followers, inbox, shared_inbox, outbox, featured, url, preferred_username, name, summary, public_key, source, details, creation)
SELECT seq, CONCAT('https://far.example/users/u', seq), MD5(CONCAT('https://far.example/users/u', seq)), 'Person', CONCAT('User', seq, '@far.example'), 0, '', '', 'https://far.example/inbox', '', '', '', '',
	CONCAT('User', seq), CONCAT('User ', seq), REPEAT('about me ', 10), REPEAT('k', 450), CONCAT(@source, REPEAT('x', 1500)), '{}', '2026-01-01'
FROM seq_1_to_$ACCOUNTS;

INSERT INTO oc_social_stream_dest (stream_id, actor_id, type, subtype)
SELECT MD5(CONCAT('https://far.example/statuses/', seq)), MD5('https://www.w3.org/ns/activitystreams#Public'), 'recipient', 'to' FROM seq_1_to_$POSTS;
INSERT INTO oc_social_stream_dest (stream_id, actor_id, type, subtype)
SELECT MD5(CONCAT('https://far.example/statuses/', seq)), MD5(CONCAT('followers', seq % $ACCOUNTS)), 'recipient', 'cc' FROM seq_1_to_$POSTS;

INSERT INTO oc_social_cache_doc (nid, id, id_prim, type, parent_id, parent_id_prim, media_type, mime_type, url, local_copy, resized_copy, account, public, creation, caching)
SELECT seq, CONCAT('https://far.example/media/', seq), MD5(CONCAT('media', seq)), 'Image', CONCAT('https://far.example/users/u', seq), MD5(seq), 'image/jpeg', 'image/jpeg', 'https://far.example/a.jpg',
	IF(seq % 2, MD5(CONCAT('local', seq)), ''), IF(seq % 2, MD5(CONCAT('resized', seq)), ''), '', 1, '2026-01-01', '2026-01-01'
FROM seq_1_to_$ACCOUNTS;
SQL

for i in $(seq 1 "$TABLES"); do
	echo "CREATE TABLE oc_other_app_$i (id BIGINT PRIMARY KEY, one LONGTEXT, two LONGTEXT);"
done
