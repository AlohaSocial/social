<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Db;

use OCA\Social\Exceptions\InvalidResourceException;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Follow;
use OCA\Social\Model\Details;
use OCA\Social\Model\StreamAction;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\MiscService;
use OCA\Social\Tools\IExtendedQueryBuilder;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;

/**
 * Class CoreRequestBuilder
 *
 * @package OCA\Social\Db
 */
class CoreRequestBuilder {
	/** The namespace every background job of the app lives in. */
	public const JOB_CLASS_PREFIX = 'OCA\\Social\\';

	public const TABLE_ACTIONS = 'social_action';
	public const TABLE_ACTORS = 'social_actor';
	public const TABLE_ACTOR_RELATION = 'social_actor_relation';
	public const TABLE_CACHE_ACTORS = 'social_cache_actor';
	public const TABLE_CACHE_DOCUMENTS = 'social_cache_doc';
	public const TABLE_CLIENT = 'social_client';
	public const TABLE_CLIENT_AUTH = 'social_client_auth';
	public const TABLE_CLIENT_REFRESH_SPENT = 'social_client_refresh_spent';
	public const TABLE_EMOJI = 'social_emoji';
	public const TABLE_EMOJI_REMOTE = 'social_emoji_remote';
	public const TABLE_GIFS = 'social_gif';
	public const TABLE_FOLLOWED_TAGS = 'social_followed_tag';
	public const TABLE_FOLLOWS = 'social_follow';
	public const TABLE_HASHTAGS = 'social_hashtag';
	public const TABLE_INTERESTS = 'social_interest';
	public const TABLE_INTEREST_HIDES = 'social_interest_hide';
	public const TABLE_FILTERS = 'social_filter';
	public const TABLE_FILTER_KEYWORDS = 'social_filter_kw';
	public const TABLE_FILTER_STATUSES = 'social_filter_st';
	public const TABLE_ANNOUNCEMENTS = 'social_announcement';
	public const TABLE_ANNOUNCEMENT_READS = 'social_announce_read';
	public const TABLE_ANNOUNCEMENT_REACTIONS = 'social_announce_react';
	public const TABLE_ACCESS_BLOCKS = 'social_access_block';
	public const TABLE_ACCOUNT_NOTES = 'social_account_note';
	public const TABLE_CONVERSATION_STATE = 'social_convo_state';
	public const TABLE_DOMAIN_BLOCKS = 'social_domain_block';
	public const TABLE_DURABLE_CACHE = 'social_durable_cache';
	public const TABLE_MUTE_EXPIRY = 'social_mute_expiry';
	public const TABLE_FEATURED_TAGS = 'social_featured_tag';
	public const TABLE_STATUS_REVISIONS = 'social_stream_rev';
	public const TABLE_STATUS_DELETIONS = 'social_stream_del';
	public const TABLE_LISTS = 'social_list';
	public const TABLE_LIST_MEMBERS = 'social_list_member';
	public const TABLE_COLLECTIONS = 'social_collection';
	public const TABLE_COLLECTION_ITEMS = 'social_collection_item';
	public const TABLE_IMPORTED_POSTS = 'social_import_post';
	public const TABLE_INSTANCE = 'social_instance';
	public const TABLE_DISCOVER_CATS = 'social_discover_cat';
	public const TABLE_MEDIA_BLOCKS = 'social_media_block';
	public const TABLE_MODERATION = 'social_moderation';
	public const TABLE_REPORTS = 'social_report';
	public const TABLE_REACTIONS = 'social_reaction';
	public const TABLE_REQUEST_QUEUE = 'social_req_queue';
	public const TABLE_SEARCH_TERMS = 'social_search_term';
	public const TABLE_SERVER_BLOCKS = 'social_server_block';
	public const TABLE_HOST_BREAKER = 'social_host_breaker';
	public const TABLE_POST_HOLD = 'social_post_hold';
	public const TABLE_RECOMMENDATION_DISCOVERY = 'social_rec_discovery';
	public const TABLE_RECOMMENDATION_EPOCH = 'social_rec_epoch';
	public const TABLE_RECOMMENDATION_EVENTS = 'social_rec_event';
	public const TABLE_RECOMMENDATION_FEEDBACK = 'social_rec_feedback';
	public const TABLE_RECOMMENDATION_PREFERENCES = 'social_rec_pref';
	public const TABLE_RECOMMENDATION_PROFILES = 'social_rec_profile';
	public const TABLE_RECOMMENDATION_SEEN = 'social_rec_seen';
	public const TABLE_RECOMMENDATION_SIGNALS = 'social_rec_signal';
	public const TABLE_SCHEDULED = 'social_scheduled';
	public const TABLE_PLACES = 'social_place';
	public const TABLE_STARTER_PACKS = 'social_starter_pack';
	public const TABLE_STORIES = 'social_story';
	public const TABLE_STORY_VIEWS = 'social_story_view';
	public const TABLE_STORY_REACTS = 'social_story_react';
	public const TABLE_MEDIA_TAGS = 'social_media_tag';
	public const TABLE_FILE_POSTS = 'social_file_post';
	public const TABLE_FILE_COMMENTS = 'social_file_comment';
	public const TABLE_TEAMS = 'social_team';
	public const TABLE_TEAM_POSTS = 'social_team_post';
	public const TABLE_TREND_REVIEW = 'social_trend_review';
	public const TABLE_TAG_HOURS = 'social_tag_hour';
	public const TABLE_TAG_HOURS_DIRTY = 'social_tag_dirty';
	public const TABLE_RELAYS = 'social_relay';
	public const TABLE_QUOTE_GRANTS = 'social_quote_grant';
	public const TABLE_CHANNELS = 'social_channel';
	public const TABLE_WATCH = 'social_watch';
	public const TABLE_RENDITIONS = 'social_video_rendition';
	public const TABLE_VIDEO_VIEWS = 'social_video_views';
	public const TABLE_VIDEO_SEEN = 'social_video_seen';
	public const TABLE_DEVICE_AUTH = 'social_device_auth';
	public const TABLE_STREAM = 'social_stream';
	public const TABLE_STREAM_ACTIONS = 'social_stream_act';
	public const TABLE_STREAM_VIEWS = 'social_stream_view';
	public const TABLE_STREAM_CARDS = 'social_stream_card';
	public const TABLE_STREAM_DEST = 'social_stream_dest';
	public const TABLE_STRIKES = 'social_strike';
	public const TABLE_STREAM_QUEUE = 'social_stream_queue';
	public const TABLE_STREAM_TAGS = 'social_stream_tag';
	public const TABLE_STREAM_MEDIA = 'social_stream_media';
	public const TABLE_EXTERNAL_USERS = 'social_ext_user';
	public const TABLE_EXTERNAL_SIGNUPS = 'social_ext_signup';
	public const TABLE_EXTERNAL_INVITES = 'social_ext_invite';
	public const TABLE_IMPORTS = 'social_import';
	public const TABLE_ATPROTO_IDENTITY = 'social_atproto_identity';
	public const TABLE_ATPROTO_INSTANCE_KEY = 'social_atproto_instance_key';
	public const TABLE_ATPROTO_REPO = 'social_atproto_repo';
	public const TABLE_ATPROTO_RECORD = 'social_atproto_record';
	public const TABLE_ATPROTO_BLOCK = 'social_atproto_block';
	public const TABLE_ATPROTO_BLOB = 'social_atproto_blob';
	public const TABLE_ATPROTO_BLOB_REF = 'social_atproto_blob_ref';
	public const TABLE_ATPROTO_EVENT = 'social_atproto_event';
	public const TABLE_ATPROTO_PLC_LOG = 'social_atproto_plc_log';
	public const TABLE_ATPROTO_WATCH = 'social_atproto_watch';
	public const TABLE_ATPROTO_NOTIFY_CURSOR = 'social_atproto_notify_cursor';
	public const TABLE_ATPROTO_CHAT_CURSOR = 'social_atproto_chat_cursor';
	public const TABLE_ATPROTO_CHAT_MESSAGE = 'social_atp_chat_message';
	public const TABLE_ATPROTO_BLOCKLIST = 'social_atproto_blocklist';
	public const TABLE_ATPROTO_LABELER = 'social_atproto_labeler';
	public const TABLE_ATPROTO_APP_PASSWORD = 'social_atproto_app_password';
	public const TABLE_ATPROTO_SESSION = 'social_atproto_session';
	public const TABLE_ATPROTO_VIDEO = 'social_atproto_video';
	public const TABLE_ATPROTO_OAUTH_REQUEST = 'social_atproto_oauth_request';
	public const TABLE_ATPROTO_OAUTH_SESSION = 'social_atproto_oauth_session';
	public const TABLE_ATPROTO_OAUTH_REPLAY = 'social_atproto_oauth_replay';
	public const TABLE_ATPROTO_MOVE = 'social_atproto_move';
	public const TABLE_VERIFICATIONS = 'social_verification';

	public static array $tables = [
		self::TABLE_ATPROTO_CHAT_MESSAGE => ['stream_id_prim', 'did', 'convo_id', 'message_id', 'message_prim'],
		self::TABLE_ATPROTO_IDENTITY => [
			'id', 'actor_id', 'actor_id_prim', 'did', 'handle', 'signing_key', 'signing_public', 'recovery_public',
			'state', 'moved_from_pds', 'creation', 'updated', 'custom_handle', 'custom_handle_checked', 'custom_handle_failures',
		],
		self::TABLE_ATPROTO_INSTANCE_KEY => ['id', 'kind', 'private_key', 'public_key', 'creation', 'retired'],
		self::TABLE_ATPROTO_REPO => ['id', 'did', 'commit_cid', 'rev', 'record_count', 'blob_bytes', 'updated'],
		self::TABLE_ATPROTO_RECORD => ['id', 'did', 'collection', 'rkey', 'path_prim', 'cid', 'bytes', 'local_id', 'local_id_prim', 'creation', 'rev'],
		self::TABLE_ATPROTO_BLOCK => ['id', 'did', 'cid', 'kind', 'bytes', 'rev'],
		self::TABLE_ATPROTO_BLOB => ['id', 'did', 'cid', 'document_id', 'document_id_prim', 'mime', 'size', 'creation', 'temp_since'],
		self::TABLE_ATPROTO_BLOB_REF => ['id', 'did', 'cid', 'path_prim'],
		self::TABLE_ATPROTO_EVENT => ['seq', 'did', 'kind', 'bytes', 'time'],
		self::TABLE_ATPROTO_PLC_LOG => ['id', 'did', 'cid', 'operation', 'creation', 'sent', 'confirmed', 'dead', 'reason'],
		self::TABLE_ATPROTO_WATCH => ['id', 'did', 'handle', 'cursor', 'last_sync', 'next_sync', 'failures', 'last_error', 'creation'],
		self::TABLE_ATPROTO_NOTIFY_CURSOR => ['id', 'did', 'handle', 'cursor', 'last_sync', 'next_sync', 'failures', 'last_error', 'creation'],
		self::TABLE_ATPROTO_CHAT_CURSOR => ['id', 'did', 'handle', 'cursor', 'last_sync', 'next_sync', 'failures', 'last_error', 'creation'],
		self::TABLE_ATPROTO_BLOCKLIST => ['id', 'kind', 'value', 'reason', 'creation'],
		self::TABLE_ATPROTO_LABELER => ['id', 'user_id', 'did', 'settings', 'creation'],
		self::TABLE_ATPROTO_APP_PASSWORD => ['id', 'user_id', 'name', 'hash', 'creation', 'last_used', 'privileged'],
		self::TABLE_ATPROTO_SESSION => ['id', 'jti', 'user_id', 'did', 'app_password_id', 'expires', 'creation'],
		self::TABLE_ATPROTO_VIDEO => ['id', 'post_id', 'post_id_prim', 'did', 'document_id', 'state', 'job_id', 'blob_cid', 'attempts', 'error', 'creation', 'updated'],
		self::TABLE_ATPROTO_OAUTH_REQUEST => ['id', 'request_id', 'client_id', 'client_auth', 'params', 'dpop_jkt', 'code_challenge', 'user_id', 'did', 'code_hash', 'session_id', 'expires', 'creation'],
		self::TABLE_ATPROTO_OAUTH_SESSION => ['id', 'session_id', 'user_id', 'did', 'client_id', 'client_auth', 'scope', 'dpop_jkt', 'refresh_hash', 'previous_hash', 'refresh_expires', 'expires', 'creation', 'last_used'],
		self::TABLE_ATPROTO_OAUTH_REPLAY => ['id', 'hash', 'expires'],
		self::TABLE_ATPROTO_MOVE => ['id', 'did', 'user_id', 'direction', 'pds', 'pds_did', 'handle', 'step', 'state', 'session', 'progress', 'error', 'creation', 'updated'],
		self::TABLE_VERIFICATIONS => ['id', 'actor_id', 'actor_id_prim', 'did', 'handle', 'display_name', 'verified_by', 'creation'],
		self::TABLE_ACTIONS => [
			'id_prim',
			'id',
			'type',
			'actor_id',
			'actor_id_prim',
			'object_id',
			'object_id_prim',
			'poll_prim',
			'creation'
		],
		self::TABLE_GIFS => [
			'id',
			'slug',
			'title',
			'filename',
			'media_type',
			'creation'
		],
		self::TABLE_REACTIONS => [
			'id_prim',
			'id',
			'actor_id',
			'actor_id_prim',
			'object_id',
			'object_id_prim',
			'emoji',
			'creation'
		],
		self::TABLE_ACTOR_RELATION => [
			'id',
			'actor_id_prim',
			'object_id',
			'object_id_prim',
			'type',
			'notifications',
			'creation',
			'activity_id_prim'
		],
		self::TABLE_ACTORS => [
			'id_prim',
			'id',
			'actor_type',
			'user_id',
			'preferred_username',
			'name',
			'summary',
			'public_key',
			'private_key',
			'avatar_version',
			'creation',
			'locked',
			'fields',
			'discoverable',
			'indexable',
			'bot',
			'also_known_as',
			'moved_to'
		],
		self::TABLE_CACHE_ACTORS => [
			'id_prim',
			'id',
			'type',
			'account',
			'account_lower',
			'host',
			'local',
			'following',
			'followers',
			'inbox',
			'outbox',
			'featured',
			'url',
			'preferred_username',
			'name',
			'icon_id',
			'summary',
			'description',
			'sanitized',
			'public_key',
			'source',
			'details',
			'details_update',
			'sync_attempt',
			'sync_failures',
			'creation',
			'count_followers',
			'count_following',
			'count_posts'
		],
		self::TABLE_CACHE_DOCUMENTS => [
			'nid',
			'id_prim',
			'id',
			'type',
			'account',
			'parent_id',
			'media_type',
			'mime_type',
			'url',
			'local_copy',
			'resized_copy',
			'meta',
			'blurhash',
			'description',
			'size',
			'public',
			'error',
			'transcoded',
			'laddered',
			'ai_source',
			'creation',
			'caching',
			'cached'
		],
		self::TABLE_CLIENT => [
			'id',
			'app_name',
			'app_website',
			'app_redirect_uris',
			'app_client_id',
			'app_client_secret',
			'app_scopes',
			'auth_scopes',
			'auth_account',
			'auth_user_id',
			'auth_code',
			'token',
			'last_update',
			'creation'
		],
		self::TABLE_FOLLOWED_TAGS => [
			'id',
			'actor_id_prim',
			'hashtag',
			'creation',
			'filled'
		],
		self::TABLE_INTERESTS => [
			'id',
			'actor_id_prim',
			'hashtag',
			'score',
			'scored_at',
			'manual',
			'position',
			'score_week'
		],
		self::TABLE_INTEREST_HIDES => [
			'id',
			'actor_id_prim',
			'stream_nid',
			'creation'
		],
		self::TABLE_FILTERS => [
			'id',
			'actor_id_prim',
			'title',
			'contexts',
			'action',
			'expires_at',
			'creation'
		],
		self::TABLE_FILTER_KEYWORDS => [
			'id',
			'filter_id',
			'keyword',
			'whole_word',
			'creation'
		],
		self::TABLE_FILTER_STATUSES => [
			'id',
			'filter_id',
			'status_id',
			'creation'
		],
		self::TABLE_LISTS => [
			'id',
			'actor_id',
			'actor_id_prim',
			'title',
			'replies_policy',
			'exclusive',
			'group_id',
			'visibility',
			'creation'
		],
		self::TABLE_LIST_MEMBERS => [
			'id',
			'list_id',
			'actor_id',
			'actor_id_prim',
			'creation'
		],
		self::TABLE_COLLECTIONS => [
			'id',
			'actor_id',
			'actor_id_prim',
			'title',
			'description',
			'visibility',
			'creation',
			'updated'
		],
		self::TABLE_COLLECTION_ITEMS => [
			'id',
			'collection_id',
			'stream_id_prim',
			'position',
			'creation'
		],
		self::TABLE_PLACES => [
			'id',
			'name',
			'name_prim',
			'country',
			'lat',
			'lon',
			'creation'
		],
		self::TABLE_IMPORTED_POSTS => [
			'id',
			'actor_id_prim',
			'source_id',
			'source_id_prim',
			'stream_id_prim',
			'creation'
		],
		self::TABLE_STORIES => [
			'id',
			'actor_id',
			'actor_id_prim',
			'document_id',
			'document_id_prim',
			'caption',
			'duration',
			'creation',
			'expires_at',
			'source_id',
			'source_id_prim',
			'local'
		],
		self::TABLE_STORY_VIEWS => [
			'id',
			'story_id',
			'actor_id_prim',
			'creation'
		],
		self::TABLE_STORY_REACTS => [
			'id',
			'story_id',
			'actor_id',
			'actor_id_prim',
			'type',
			'content',
			'source_id',
			'source_id_prim',
			'creation'
		],
		self::TABLE_MEDIA_TAGS => [
			'id',
			'stream_id',
			'stream_id_prim',
			'actor_id',
			'actor_id_prim',
			'tagger_id_prim',
			'creation'
		],
		self::TABLE_FILE_POSTS => [
			'id',
			'file_id',
			'user_id',
			'doc_nid',
			'post_id',
			'post_id_prim',
			'creation'
		],
		self::TABLE_FILE_COMMENTS => [
			'id',
			'file_id',
			'user_id',
			'comment_id',
			'post_id_prim',
			'reply_id',
			'reply_id_prim',
			'outbound',
			'creation'
		],
		self::TABLE_TEAMS => [
			'id',
			'actor_id',
			'actor_id_prim',
			'group_id',
			'creation'
		],
		self::TABLE_TEAM_POSTS => [
			'id',
			'stream_id_prim',
			'author_id',
			'author_id_prim',
			'creation'
		],
		self::TABLE_TREND_REVIEW => [
			'id',
			'kind',
			'ref',
			'ref_prim',
			'approved',
			'moderator',
			'creation'
		],
		self::TABLE_TAG_HOURS => ['hashtag', 'hour_start', 'uses'],
		self::TABLE_TAG_HOURS_DIRTY => ['hour_start'],
		self::TABLE_RELAYS => [
			'id',
			'actor_id',
			'actor_id_prim',
			'inbox',
			'status',
			'follow_id',
			'error',
			'creation',
			'last_update'
		],
		self::TABLE_WATCH => [
			'id',
			'stream_id_prim',
			'actor_id_prim',
			'position',
			'duration',
			'last_update'
		],
		self::TABLE_VIDEO_VIEWS => [
			'id',
			'stream_id_prim',
			'views'
		],
		self::TABLE_VIDEO_SEEN => [
			'id',
			'stream_id_prim',
			'viewer_hash',
			'day'
		],
		self::TABLE_DEVICE_AUTH => [
			'id', 'device_hash', 'user_code', 'client_id', 'scopes', 'status',
			'user_id', 'poll_interval', 'last_poll', 'expires', 'created'
		],
		self::TABLE_RENDITIONS => [
			'id',
			'doc_nid',
			'height',
			'bandwidth',
			'size',
			'local_copy',
			'playlist',
			'creation'
		],
		self::TABLE_CHANNELS => [
			'id',
			'actor_id',
			'actor_id_prim',
			'owner_id',
			'owner_id_prim',
			'name',
			'description',
			'is_default',
			'creation'
		],
		self::TABLE_IMPORTS => [
			'id',
			'user_id',
			'kind',
			'status',
			'total',
			'done',
			'skipped',
			'failed',
			'report',
			'options',
			'file',
			'creation',
			'updated'
		],
		self::TABLE_QUOTE_GRANTS => [
			'id',
			'target_id',
			'target_id_prim',
			'quoting_id',
			'quoting_id_prim',
			'actor_id',
			'request_id',
			'authorization',
			'creation'
		],
		self::TABLE_CONVERSATION_STATE => [
			'id',
			'actor_id',
			'actor_id_prim',
			'root_id',
			'root_id_prim',
			'read_nid',
			'hidden_nid',
			'muted',
			'creation'
		],
		self::TABLE_ANNOUNCEMENTS => [
			'id',
			'content',
			'starts_at',
			'ends_at',
			'all_day',
			'creation',
			'last_update'
		],
		self::TABLE_ANNOUNCEMENT_READS => [
			'id',
			'announcement_id',
			'actor_id_prim',
			'creation'
		],
		self::TABLE_DOMAIN_BLOCKS => [
			'id',
			'actor_id_prim',
			'domain',
			'creation'
		],
		self::TABLE_ACCOUNT_NOTES => [
			'id',
			'actor_id_prim',
			'object_id',
			'object_id_prim',
			'note',
			'creation'
		],
		self::TABLE_MUTE_EXPIRY => [
			'id',
			'actor_id_prim',
			'object_id_prim',
			'expires_at',
			'creation'
		],
		self::TABLE_STATUS_REVISIONS => [
			'id',
			'stream_id_prim',
			'content',
			'spoiler_text',
			'sensitive',
			'published',
			'media',
			'creation'
		],
		self::TABLE_STATUS_DELETIONS => [
			'id',
			'status_nid',
			'hashtags',
			'local',
			'media',
			'visibility',
			'recipients',
			'audience_prim'
		],
		self::TABLE_FEATURED_TAGS => [
			'id',
			'actor_id',
			'actor_id_prim',
			'hashtag',
			'creation'
		],
		self::TABLE_FOLLOWS => [
			'id_prim',
			'id',
			'type',
			'actor_id',
			'actor_id_prim',
			'object_id',
			'object_id_prim',
			'follow_id',
			'follow_id_prim',
			'accepted',
			'creation'
		],
		self::TABLE_HASHTAGS => [
			'hashtag',
			'trend',
			'trend_1h',
			'trend_12h',
			'trend_1d',
			'trend_3d',
			'trend_10d'
		],
		self::TABLE_INSTANCE => [
			'uri',
			'local',
			'title',
			'version',
			'short_description',
			'description',
			'email',
			'urls',
			'stats',
			'usage',
			'image',
			'languages',
			'contact',
			'account_prim',
			'creation'
		],
		self::TABLE_DISCOVER_CATS => [
			'id',
			'name',
			'hashtags',
			'position',
			'creation'
		],
		self::TABLE_SERVER_BLOCKS => [
			'id',
			'domain',
			'private_comment',
			'public_comment',
			'creation'
		],
		self::TABLE_MEDIA_BLOCKS => [
			'id',
			'hash',
			'reason',
			'moderator',
			'blocked',
			'creation'
		],
		self::TABLE_MODERATION => [
			'actor_id_prim',
			'actor_id',
			'level',
			'comment',
			'force_sensitive',
			'creation'
		],
		self::TABLE_CLIENT_AUTH => [
			'id',
			'client_id',
			'user_id',
			'account',
			'scopes',
			'code',
			'token',
			'refresh_token',
			'token_creation',
			'refresh_count',
			'creation',
			'last_update'
		],
		self::TABLE_CLIENT_REFRESH_SPENT => [
			'id',
			'auth_id',
			'token',
			'creation'
		],
		self::TABLE_ACCESS_BLOCKS => [
			'id',
			'type',
			'value',
			'severity',
			'comment',
			'expires',
			'creation'
		],
		self::TABLE_ANNOUNCEMENT_REACTIONS => [
			'id',
			'announcement_id',
			'actor_id_prim',
			'name',
			'creation'
		],
		self::TABLE_EMOJI => [
			'id',
			'shortcode',
			'category',
			'filename',
			'media_type',
			'visible',
			'creation'
		],
		self::TABLE_EMOJI_REMOTE => [
			'id',
			'domain',
			'shortcode',
			'uri',
			'image_url',
			'doc_id_prim',
			'disabled',
			'created_at',
			'updated_at'
		],
		self::TABLE_STRIKES => [
			'id',
			'actor_id_prim',
			'actor_id',
			'action',
			'text',
			'moderator',
			'report_id',
			'creation'
		],
		self::TABLE_REQUEST_QUEUE => [
			'id',
			'token',
			'author',
			'activity',
			'object_id_prim',
			'instance',
			'priority',
			'status',
			'tries',
			'last'
		],
		self::TABLE_POST_HOLD => [
			'id',
			'actor_id',
			'actor_id_prim',
			'params',
			'reason',
			'digest',
			'creation'
		],
		self::TABLE_SCHEDULED => [
			'id',
			'actor_id',
			'actor_id_prim',
			'scheduled_at',
			'params',
			'creation',
			'state',
			'attempts',
			'retry_at',
			'post_id'
		],
		self::TABLE_DURABLE_CACHE => [
			'cache_key',
			'cache_value',
			'expires'
		],
		self::TABLE_HOST_BREAKER => [
			'host_prim',
			'host',
			'strikes',
			'open_until',
			'last_failure'
		],
		self::TABLE_RECOMMENDATION_DISCOVERY => [
			'provider',
			'hour_bucket',
			'calls',
			'requests',
			'failed_requests',
			'rate_limited',
			'posts_seen',
			'posts_stored',
			'duration_ms',
			'last_attempt',
			'last_success'
		],
		self::TABLE_RECOMMENDATION_EPOCH => ['id', 'epoch'],
		self::TABLE_RECOMMENDATION_EVENTS => ['actor_key', 'event_id', 'generation', 'kind', 'created_at'],
		self::TABLE_RECOMMENDATION_FEEDBACK => [
			'feedback_id',
			'actor_key',
			'event_id',
			'scope',
			'scope_key',
			'operation',
			'revision',
			'created_at',
			'undo_until',
			'active'
		],
		self::TABLE_RECOMMENDATION_PREFERENCES => ['actor_key', 'topic_id', 'mode', 'updated_at', 'generation'],
		self::TABLE_RECOMMENDATION_PROFILES => [
			'actor_key',
			'profile_ver',
			'generation',
			'learning_mode',
			'updated_at',
			'content_balance',
			'onboarding_step',
			'onboarding_complete',
			'feedback_ver'
		],
		self::TABLE_RECOMMENDATION_SEEN => ['actor_key', 'post_key', 'session_key', 'generation', 'impressions', 'updated_at'],
		self::TABLE_RECOMMENDATION_SIGNALS => [
			'actor_key',
			'dimension',
			'entity_key',
			'fast_score',
			'slow_score',
			'updated_at',
			'evidence_count'
		],
		self::TABLE_STREAM => [
			'nid',
			'id',
			'id_prim',
			'visibility',
			'sensitive',
			'archived',
			'type',
			'subtype',
			'to',
			'to_array',
			'cc',
			'bcc',
			'content',
			'sanitized',
			'summary',
			'published',
			'published_time',
			'attributed_to',
			'attributed_to_prim',
			'in_reply_to',
			'in_reply_to_prim',
			'activity_id',
			'object_id',
			'object_id_prim',
			'hashtags',
			'details',
			'source',
			'source_digest',
			'instances',
			'attachments',
			'media_kind',
			'news_kind',
			'cache',
			'creation',
			'counts_at',
			'count_replies',
			'count_likes',
			'count_boosts',
			'count_dislikes',
			'count_quotes',
			'quote_prim',
			'local',
			'filter_duplicate',
			'tags',
			'language',
			'updated',
			'quote',
			'quote_authorization',
			'quote_policy',
			'place_id'
		],
		self::TABLE_STREAM_VIEWS => [
			'id',
			'stream_id_prim',
			'actor_id_prim',
			'creation'
		],
		self::TABLE_STREAM_ACTIONS => [
			'id',
			'actor_id',
			'actor_id_prim',
			'stream_id',
			'stream_id_prim',
			'liked',
			'boosted',
			'replied',
			'bookmarked',
			'disliked',
			'liked_nid',
			'bookmarked_nid',
			'values'
		],
		self::TABLE_STREAM_DEST => [
			'stream_id',
			'actor_id',
			'type',
			'subtype',
			'nid'
		],
		self::TABLE_STREAM_QUEUE => [
			'id',
			'token',
			'stream_id',
			'type',
			'status',
			'tries',
			'last'
		],
		self::TABLE_SEARCH_TERMS => [
			'id',
			'term',
			'head',
			'nid',
			'stream_id_prim'
		],
		self::TABLE_STARTER_PACKS => [
			'id',
			'uri',
			'uri_prim',
			'slug',
			'origin',
			'curator',
			'curator_acct',
			'name',
			'summary',
			'topic',
			'language',
			'url',
			'members',
			'member_count',
			'fetched'
		],
		self::TABLE_STREAM_TAGS => [
			'stream_id',
			'hashtag'
		],
		self::TABLE_STREAM_MEDIA => [
			'stream_id_prim',
			'doc_nid'
		],
		self::TABLE_EXTERNAL_USERS => [
			'uid',
			'uid_lower',
			'password',
			'displayname',
			'origin',
			'creation',
			'email_verified'
		],
		self::TABLE_EXTERNAL_SIGNUPS => [
			'id',
			'handle',
			'email',
			'password',
			'token',
			'verified',
			'approval',
			'invite_id',
			'ip_hash',
			'creation',
			'email_verified',
			'notice_version',
			'notice_accepted',
			'notice_snapshot'
		],
		self::TABLE_EXTERNAL_INVITES => [
			'id',
			'token',
			'creator',
			'note',
			'max_uses',
			'uses',
			'expires',
			'creation'
		],
		self::TABLE_REPORTS => [
			'id',
			'actor_id',
			'account_id',
			'status_ids',
			'comment',
			'category',
			'local',
			'resolved',
			'creation',
			'assigned_to',
			'action_taken_by',
			'action_taken_at'
		],
		self::TABLE_STREAM_CARDS => [
			'stream_id_prim',
			'url',
			'url_prim',
			'title',
			'description',
			'image',
			'provider_name',
			'creation'
		],
	];

	protected IDBConnection $dbConnection;
	protected ?Person $viewer = null;
	protected ?string $defaultSelectAlias = null;

	public function __construct(
		IDBConnection $connection,
		protected LoggerInterface $logger,
		protected IURLGenerator $urlGenerator,
		protected ConfigService $configService,
		protected MiscService $miscService,
	) {
		$this->dbConnection = $connection;
	}

	/**
	 * How many blocked instances a read filter will carry.
	 *
	 * Each one becomes four `LIKE` patterns on the timeline query — two
	 * schemes, the author and the boosted author — so this is the point past
	 * which filtering in SQL stops being the cheaper answer.
	 */
	public const BLOCKED_DOMAINS_IN_A_QUERY = 100;

	/**
	 * The instances each viewer has blocked, read once per request: the
	 * domain-block filter compares them as constants
	 * (`DomainBlocksRequestBuilder::filterDomainBlocked()`), and this process
	 * clears the memo when it changes them.
	 *
	 * @var array<string, string[]> viewer id_prim => domains
	 */
	private static array $blockedDomains = [];

	private ?bool $authorHostsFilled = null;

	/** Whether every stream row carries a value in `archived`; asked once per request builder. */
	private ?bool $archivedFilled = null;

	/** Whether every stream row carries a `media_kind`; asked once per request builder. */
	private ?bool $mediaKindFilled = null;

	/** Blocking or unblocking an instance makes the memo wrong; drop it. */
	public static function forgetBlockedDomains(): void {
		self::$blockedDomains = [];
	}

	/**
	 * @return SocialQueryBuilder
	 */
	public function getQueryBuilder(): SocialQueryBuilder {
		$qb = new SocialQueryBuilder(
			$this->dbConnection->getQueryBuilder(),
			$this->urlGenerator
		);

		if ($this->viewer !== null) {
			$qb->setViewer($this->viewer);
			$domains = $this->blockedDomainsOf($qb->prim($this->viewer->getId()));
			$qb->setBlockedDomains($domains);
			if ($domains !== []) {
				$qb->setAuthorHostsFilled($this->authorHostsAreFilled());
			}
		}
		$qb->setMediaKindFilled($this->mediaKindIsFilled());

		return $qb;
	}

	/**
	 * Whether every `social_stream` row has its author's host: a flag
	 * `Cron\StreamAuthorHosts` sets at the end of its backfill. Until then the
	 * `author_host` filters also match by actor id.
	 */
	protected function authorHostsAreFilled(): bool {
		$this->authorHostsFilled ??= $this->configService->getAppValueBool(
			ConfigService::SOCIAL_STREAM_AUTHOR_HOSTS_FILLED
		);

		return $this->authorHostsFilled;
	}

	/**
	 * Whether no `social_stream` row is left with NULL in `archived`.
	 *
	 * A flag `Version1000Date20261013100500` sets when its backfill ends,
	 * for the reason `authorHostsAreFilled()` gives: until it is set the
	 * lists keep admitting a NULL beside a 0.
	 */
	protected function archivedIsFilled(): bool {
		$this->archivedFilled ??= $this->configService->getAppValueBool(
			ConfigService::SOCIAL_STREAM_ARCHIVED_FILLED
		);

		return $this->archivedFilled;
	}

	/**
	 * Whether no `social_stream` row is left with NULL in `media_kind`: the
	 * same flag, for the media filters' fallback over the attachments.
	 */
	protected function mediaKindIsFilled(): bool {
		$this->mediaKindFilled ??= $this->configService->getAppValueBool(
			ConfigService::SOCIAL_STREAM_MEDIA_KIND_FILLED
		);

		return $this->mediaKindFilled;
	}

	/**
	 * @param string $viewerPrim the viewer, as the block rows key them
	 * @return string[] the domains that viewer has blocked
	 */
	private function blockedDomainsOf(string $viewerPrim): array {
		if ($viewerPrim === '') {
			return [];
		}

		if (array_key_exists($viewerPrim, self::$blockedDomains)) {
			return self::$blockedDomains[$viewerPrim];
		}

		$domains = [];
		try {
			$qb = $this->dbConnection->getQueryBuilder();
			$qb->select('domain')
				->from(self::TABLE_DOMAIN_BLOCKS)
				->where($qb->expr()->eq('actor_id_prim', $qb->createNamedParameter($viewerPrim)))
				// a read filter, not the block list itself: a viewer with more
				// blocks than this has a timeline query with more LIKEs than
				// is worth running, and the full list is still what
				// `/api/v1/domain_blocks` serves
				->setMaxResults(self::BLOCKED_DOMAINS_IN_A_QUERY);

			$cursor = $qb->executeQuery();
			while ($row = $cursor->fetch()) {
				$domain = (string)($row['domain'] ?? '');
				if ($domain !== '') {
					$domains[] = $domain;
				}
			}
			$cursor->closeCursor();
		} catch (Exception $e) {
			// a read that cannot see the block table must not fail the timeline;
			// the filter then adds nothing
			$this->miscService->log('could not read the blocked instances: ' . $e->getMessage(), 1);
		}

		self::$blockedDomains[$viewerPrim] = $domains;

		return $domains;
	}

	/**
	 * @return IDBConnection
	 */
	public function getConnection(): IDBConnection {
		return $this->dbConnection;
	}

	/**
	 * Runs an INSERT that a unique index may refuse.
	 *
	 * Inside an open transaction the INSERT runs in a savepoint: PostgreSQL
	 * aborts the whole transaction at a failed statement, and rolling back to
	 * the savepoint keeps it usable for what follows a refused row. Outside a
	 * transaction the statement runs on its own.
	 *
	 * @return bool whether the row was inserted; false when the unique index refused it
	 * @throws Exception any other database error
	 */
	protected function insertUnlessDuplicate(IQueryBuilder $insert): bool {
		$savepoint = $this->dbConnection->inTransaction();
		if ($savepoint) {
			$this->dbConnection->beginTransaction();
		}
		try {
			$insert->executeStatement();
		} catch (\Throwable $e) {
			if ($savepoint) {
				$this->dbConnection->rollBack();
			}
			if ($e instanceof Exception && $e->getReason() === Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				return false;
			}
			throw $e;
		}
		if ($savepoint) {
			$this->dbConnection->commit();
		}

		return true;
	}

	/**
	 * Rows per statement of `insertIgnoringConflicts()`: a recipient row binds
	 * five parameters, so a chunk stays far inside SQLite's 32,766.
	 */
	public const INSERT_IGNORE_CHUNK = 500;

	/**
	 * Inserts rows that may already be there, one statement per chunk, in the
	 * multi-row form of what `IDBConnection::insertIgnoreConflict()` issues for
	 * one row; other databases fall back to it row by row. Every row must
	 * carry the same columns, in the same order.
	 *
	 * @param string $table without the prefix
	 * @param list<array<string, int|string>> $rows column => value
	 *
	 * @throws Exception
	 */
	protected function insertIgnoringConflicts(string $table, array $rows): void {
		if ($rows === []) {
			return;
		}

		$platform = $this->dbConnection->getDatabaseProvider();
		[$head, $tail] = match ($platform) {
			IDBConnection::PLATFORM_MYSQL, IDBConnection::PLATFORM_MARIADB => ['INSERT IGNORE INTO', ''],
			IDBConnection::PLATFORM_POSTGRES => ['INSERT INTO', ' ON CONFLICT DO NOTHING'],
			IDBConnection::PLATFORM_SQLITE => ['INSERT OR IGNORE INTO', ''],
			default => ['', ''],
		};
		if ($head === '') {
			foreach ($rows as $row) {
				$this->dbConnection->insertIgnoreConflict($table, $row);
			}

			return;
		}

		$columns = array_keys($rows[0]);
		$tuple = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
		// `*PREFIX*` and the backticks are what the connection rewrites for
		// the platform; there is no public API that hands the prefix over
		$into = ' `*PREFIX*' . $table . '` (`' . implode('`, `', $columns) . '`) VALUES ';

		foreach (array_chunk($rows, self::INSERT_IGNORE_CHUNK) as $chunk) {
			$params = [];
			foreach ($chunk as $row) {
				foreach ($columns as $column) {
					$params[] = $row[$column];
				}
			}

			$this->dbConnection->executeStatement(
				$head . $into . implode(', ', array_fill(0, count($chunk), $tuple)) . $tail,
				$params
			);
		}
	}

	/**
	 * @param Person $viewer
	 */
	public function setViewer(Person $viewer) {
		$this->viewer = $viewer;
	}

	/**
	 * Reads what follows for nobody in particular. The request object is a
	 * service and keeps a viewer set for an earlier query, so a read that must
	 * answer as a signed-out visitor says so.
	 */
	public function resetViewer(): void {
		$this->viewer = null;
	}

	/**
	 * Who the rows now being read are being read for, or '' for nobody.
	 *
	 * Anything that caches a row after this has filtered it has to say which
	 * reader the cached copy belongs to — see `Stream::$quotedStatuses`.
	 */
	public function getViewerId(): string {
		return ($this->viewer === null) ? '' : $this->viewer->getId();
	}

	/**
	 * Limit the request to the prim (md5) form of an id on one of the indexed
	 * `_prim` columns, matched case-sensitively — see limitToIdPrimString().
	 */
	protected function limitToPrim(
		SocialQueryBuilder $qb, string $field, string $id, string $alias = '',
	): void {
		$qb->limitToDBField($field, $qb->prim($id), true, $alias);
	}

	/**
	 * Limit the request to an id, matched on its indexed `_prim` column (the
	 * md5 of the id) without LOWER(), so the index is used. An id that is not
	 * an http(s) uri has no prim and is matched on the plain column.
	 */
	protected function limitToIdPrimString(
		SocialQueryBuilder $qb, string $id, string $field = 'id_prim', string $fallback = 'id',
	): void {
		$prim = $qb->prim($id);
		if ($prim === '') {
			$qb->limitToDBField($fallback, $id, false);

			return;
		}

		$qb->limitToDBField($field, $prim);
	}

	/**
	 * Limit a queue drain to the rows that are due, the retry backoff and the
	 * give-up threshold applied in SQL (`Backoff::limitToDue()`), so the rows of
	 * one dead instance cannot fill the window and hold up everything behind.
	 */
	protected function limitToQueueDue(IExtendedQueryBuilder $qb, Backoff $backoff): void {
		$pf = ($qb->getType() === IExtendedQueryBuilder::SELECT) ? $this->defaultSelectAlias . '.' : '';
		$backoff->limitToDue($qb, $pf, time());
	}

	//
	//

	/**
	 * The cached actor a row names, as a LEFT JOIN on the prim columns, as the
	 * id columns have no index. A prim is the md5 of the id as written, so the
	 * match is case-sensitive: two URIs that differ in case are different.
	 * Its cached icon is joined in too (`ca_cd_`), so the avatar has a local
	 * copy to name.
	 *
	 * @param string $fieldActorId the id column of the row, whose `_prim`
	 *                             sibling is what is compared
	 *
	 * @deprecated - use SocialCrossQueryBuilder:leftJoinCacheActor
	 */
	protected function leftJoinCacheActors(
		SocialQueryBuilder $qb, string $fieldActorId, string $alias = '',
	) {
		if ($qb->getType() !== IExtendedQueryBuilder::SELECT) {
			return;
		}

		$pf = ($alias === '') ? $this->defaultSelectAlias : $alias;

		// the numeric id is what a client names the account by; without it
		// every account read through this join was `"id": "0"`
		$qb->selectAlias('ca.nid', 'ca_nid')
			->selectAlias('ca.id', 'ca_id')
			->selectAlias('ca.type', 'ca_type')
			->selectAlias('ca.account', 'ca_account')
			->selectAlias('ca.following', 'ca_following')
			->selectAlias('ca.followers', 'ca_followers')
			->selectAlias('ca.inbox', 'ca_inbox')
			->selectAlias('ca.shared_inbox', 'ca_shared_inbox')
			->selectAlias('ca.outbox', 'ca_outbox')
			->selectAlias('ca.featured', 'ca_featured')
			->selectAlias('ca.url', 'ca_url')
			->selectAlias('ca.preferred_username', 'ca_preferred_username')
			->selectAlias('ca.name', 'ca_name')
			->selectAlias('ca.summary', 'ca_summary')
			->selectAlias('ca.description', 'ca_description')
			->selectAlias('ca.sanitized', 'ca_sanitized')
			->selectAlias('ca.public_key', 'ca_public_key')
			->selectAlias('ca.source', 'ca_source')
			->selectAlias('ca.creation', 'ca_creation')
			->selectAlias('ca.local', 'ca_local');

		$qb->leftJoin(
			$this->defaultSelectAlias, CoreRequestBuilder::TABLE_CACHE_ACTORS, 'ca',
			$qb->expr()->eq('ca.id_prim', $pf . '.' . $fieldActorId . '_prim')
		);
		$qb->leftJoinCacheDocuments('icon_id', 'ca', 'ca_cd_', 'cacd');
	}

	/**
	 * The local account a row names, joined on the prim columns for the reason
	 * leftJoinCacheActors() gives.
	 *
	 * @param IExtendedQueryBuilder $qb
	 * @param string $fieldActorId
	 * @param string $alias
	 */
	protected function leftJoinAccounts(IExtendedQueryBuilder $qb, string $fieldActorId, string $alias = '',
	) {
		if ($qb->getType() !== IExtendedQueryBuilder::SELECT) {
			return;
		}

		$pf = ($alias === '') ? $this->defaultSelectAlias : $alias;

		$qb->selectAlias('lja.id', 'accounts_id')
			->selectAlias('lja.user_id', 'accounts_user_id')
			->selectAlias('lja.preferred_username', 'accounts_preferred_username')
			->selectAlias('lja.name', 'accounts_name')
			->selectAlias('lja.summary', 'accounts_summary')
			->selectAlias('lja.public_key', 'accounts_public_key');

		$qb->leftJoin(
			$this->defaultSelectAlias, CoreRequestBuilder::TABLE_ACTORS, 'lja',
			$qb->expr()->eq('lja.id_prim', $pf . '.' . $fieldActorId . '_prim')
		);
	}

	/**
	 * @param array $data
	 *
	 * @return Person
	 * @throws InvalidResourceException
	 */
	protected function parseAccountsLeftJoin(array $data): Person {
		$new = [];
		foreach ($data as $k => $v) {
			if (substr($k, 0, 9) === 'accounts_') {
				$new[substr($k, 9)] = $v;
			}
		}

		$actor = new Person();
		$actor->importFromDatabase($new);

		if (!$actor->getUserId()) {
			throw new InvalidResourceException();
		}

		return $actor;
	}

	/**
	 * @param SocialQueryBuilder $qb
	 *
	 * @deprecated
	 */
	protected function leftJoinStreamAction(SocialQueryBuilder &$qb) {
		if ($qb->getType() !== IExtendedQueryBuilder::SELECT || $this->viewer === null) {
			return;
		}

		$pf = $this->defaultSelectAlias;
		$expr = $qb->expr();

		$qb->selectAlias('sa.id', 'streamaction_id')
			->selectAlias('sa.actor_id', 'streamaction_actor_id')
			->selectAlias('sa.stream_id', 'streamaction_stream_id')
			->selectAlias('sa.liked', 'streamaction_liked')
			->selectAlias('sa.boosted', 'streamaction_boosted')
			->selectAlias('sa.replied', 'streamaction_replied')
			->selectAlias('sa.bookmarked', 'streamaction_bookmarked')
			->selectAlias('sa.disliked', 'streamaction_disliked')
			->selectAlias('sa.liked_nid', 'streamaction_liked_nid')
			->selectAlias('sa.bookmarked_nid', 'streamaction_bookmarked_nid')
			->selectAlias('sa.values', 'streamaction_values');

		$orX = $expr->orX(
			$expr->eq('sa.stream_id_prim', $pf . '.id_prim'),
			$expr->eq('sa.stream_id_prim', $pf . '.object_id_prim')
		);

		$on = $expr->andX(
			$expr->eq(
				'sa.actor_id_prim', $qb->createNamedParameter($qb->prim($this->viewer->getId()))
			),
			$orX
		);

		$qb->leftJoin(
			$this->defaultSelectAlias, CoreRequestBuilder::TABLE_STREAM_ACTIONS, 'sa',
			$on
		);
	}

	/**
	 * @param array $data
	 *
	 * @return StreamAction
	 */
	protected function parseStreamActionsLeftJoin(array $data): StreamAction {
		$new = [];
		foreach ($data as $k => $v) {
			if (substr($k, 0, 13) === 'streamaction_') {
				$new[substr($k, 13)] = $v;
			}
		}

		$action = new StreamAction();
		$action->importFromDatabase($new);
		$action->setDefaultValues(
			[
				'boosted' => false
			]
		);

		return $action;
	}

	/**
	 * @param SocialQueryBuilder $qb
	 * @param string $fieldActorId
	 * @param bool $asFollower
	 * @param string $prefix
	 * @param string $pf
	 */
	protected function leftJoinFollowAsViewer(
		SocialQueryBuilder $qb, string $fieldActorId, bool $asFollower = true,
		string $prefix = 'follow', string $pf = '',
	) {
		if ($qb->getType() !== IExtendedQueryBuilder::SELECT) {
			return;
		}

		if ($this->viewer === null) {
			return;
		}

		$expr = $qb->expr();
		if ($pf === '') {
			$pf = $this->defaultSelectAlias;
		}

		// on the prims, which `social_f_oa_u` (object, actor) answers from
		// either side; see leftJoinCacheActors() for why not on the ids
		$viewer = $qb->createNamedParameter($qb->prim($this->viewer->getId()));
		$row = $pf . '.' . $fieldActorId . '_prim';
		$conditions = [];
		$conditions[] = $qb->exprLimitToDBFieldInt('accepted', 1, $prefix . '_f');

		if ($asFollower === true) {
			$conditions[] = $expr->eq($prefix . '_f.object_id_prim', $row);
			$conditions[] = $expr->eq($prefix . '_f.actor_id_prim', $viewer);
		} else {
			$conditions[] = $expr->eq($prefix . '_f.actor_id_prim', $row);
			$conditions[] = $expr->eq($prefix . '_f.object_id_prim', $viewer);
		}

		$qb->selectAlias($prefix . '_f.id', $prefix . '_id')
			->selectAlias($prefix . '_f.type', $prefix . '_type')
			->selectAlias($prefix . '_f.actor_id', $prefix . '_actor_id')
			->selectAlias($prefix . '_f.object_id', $prefix . '_object_id')
			->selectAlias($prefix . '_f.follow_id', $prefix . '_follow_id')
			->selectAlias($prefix . '_f.creation', $prefix . '_creation')
			->leftJoin(
				$this->defaultSelectAlias, CoreRequestBuilder::TABLE_FOLLOWS, $prefix . '_f',
				$expr->andX(...$conditions)
			);
	}

	/**
	 * @param array $data
	 * @param string $prefix
	 *
	 * @return Follow
	 * @throws InvalidResourceException
	 */
	protected function parseFollowLeftJoin(array $data, string $prefix): Follow {
		$new = [];

		$length = strlen($prefix) + 1;
		foreach ($data as $k => $v) {
			if (substr($k, 0, $length) === $prefix . '_') {
				$new[substr($k, $length)] = $v;
			}
		}

		$follow = new Follow();
		$follow->importFromDatabase($new);

		if ($follow->getType() !== Follow::TYPE) {
			throw new InvalidResourceException();
		}

		return $follow;
	}

	/**
	 * @param SocialQueryBuilder $qb
	 * @param string $fieldActorId
	 * @param string $pf
	 */
	protected function leftJoinDetails(SocialQueryBuilder $qb, string $fieldActorId = 'id', string $pf = '') {
		$this->leftJoinFollowAsViewer($qb, $fieldActorId, true, 'as_follower', $pf);
		$this->leftJoinFollowAsViewer($qb, $fieldActorId, false, 'as_followed', $pf);
	}

	/**
	 * @param Person $actor
	 * @param array $data
	 */
	protected function assignDetails(Person $actor, array $data) {
		if ($this->viewer === null) {
			return;
		}

		try {
			$this->parseFollowLeftJoin($data, 'as_follower');
			$actor->setDetailBool(Details::FOLLOWING, true);
		} catch (InvalidResourceException $e) {
			$actor->setDetailBool(Details::FOLLOWING, false);
		}

		try {
			$this->parseFollowLeftJoin($data, 'as_followed');
			$actor->setDetailBool(Details::FOLLOWED, true);
		} catch (InvalidResourceException $e) {
			$actor->setDetailBool(Details::FOLLOWED, false);
		}

		$actor->setCompleteDetails(true);
	}

	/**
	 * this just empty all tables from the app.
	 */
	public function emptyAll(): void {
		foreach (array_keys(self::$tables) as $table) {
			if ($this->dbConnection->tableExists($table)) {
				$qb = $this->getQueryBuilder();
				$qb->delete($table);
				$qb->executeStatement();
			}
		}
	}

	/**
	 * Drops every table of the app.
	 */
	public function uninstallSocialTables(): void {
		foreach (array_keys(self::$tables) as $table) {
			if ($this->dbConnection->tableExists($table)) {
				$this->dbConnection->dropTable($table);
			}
		}
	}

	public function uninstallFromMigrations(): void {
		$qb = $this->getQueryBuilder();
		$qb->delete('migrations');
		$qb->where($qb->exprLimitToDBField('app', 'social', true, true));

		$qb->executeStatement();
	}

	/**
	 * Removes every background job of the app, whatever its argument: the
	 * ones info.xml registers and the ones added at runtime.
	 */
	public function uninstallFromJobs(): void {
		$qb = $this->getQueryBuilder();
		$qb->delete('jobs');
		$qb->where(
			$qb->expr()->like(
				'class',
				$qb->createNamedParameter($this->dbConnection->escapeLikeParameter(self::JOB_CLASS_PREFIX) . '%')
			)
		);
		$qb->executeStatement();
	}
}
