<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Atproto\Client;

use InvalidArgumentException;
use OCA\Social\Atproto\Chat\ChatDeclaration;
use OCA\Social\Atproto\Identity\IdentityService;
use OCA\Social\Atproto\Lexicon\Lexicon;
use OCA\Social\Atproto\Model\StoredRecord;
use OCA\Social\Atproto\Profile\ProfileLinks;
use OCA\Social\Atproto\Protocol\Cid;
use OCA\Social\Atproto\Protocol\DagCbor;
use OCA\Social\Atproto\Protocol\Mst;
use OCA\Social\Atproto\Protocol\Syntax;
use OCA\Social\Atproto\Protocol\Tid;
use OCA\Social\Atproto\Publisher\BlueskyBlocks;
use OCA\Social\Atproto\Publisher\BlueskyLists;
use OCA\Social\Atproto\Publisher\InteractionPublisher;
use OCA\Social\Atproto\Publisher\PictureService;
use OCA\Social\Atproto\Publisher\Publisher;
use OCA\Social\Atproto\Publisher\RecordMapper;
use OCA\Social\Atproto\Reader\BlueskyIds;
use OCA\Social\Atproto\Reader\BlueskyListImport;
use OCA\Social\Atproto\Reader\BlueskyModerationLists;
use OCA\Social\Atproto\Reader\LocalRecordResolver;
use OCA\Social\Atproto\Reader\PostMapper;
use OCA\Social\Atproto\Reader\PostStore;
use OCA\Social\Atproto\Repository\BlobNotFoundException;
use OCA\Social\Atproto\Repository\InvalidSwapException;
use OCA\Social\Atproto\Repository\RepositoryService;
use OCA\Social\Atproto\Repository\RepoWrite;
use OCA\Social\Atproto\Xrpc\XrpcException;
use OCA\Social\Db\AtprotoBlobRequest;
use OCA\Social\Exceptions\AtprotoException;
use OCA\Social\Exceptions\InvalidActionException;
use OCA\Social\Exceptions\PostHeldException;
use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Document;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\ActorRelation;
use OCA\Social\Model\Post;
use OCA\Social\Model\Report;
use OCA\Social\Model\StreamAction;
use OCA\Social\Service\AccountService;
use OCA\Social\Service\ActivityService;
use OCA\Social\Service\AvatarService;
use OCA\Social\Service\BannerService;
use OCA\Social\Service\BoostService;
use OCA\Social\Service\CacheActorService;
use OCA\Social\Service\DocumentService;
use OCA\Social\Service\FollowService;
use OCA\Social\Service\IRecommendationSignalRecorder;
use OCA\Social\Service\LikeService;
use OCA\Social\Service\ModerationList\ModerationListService;
use OCA\Social\Service\PostService;
use OCA\Social\Service\RelationshipService;
use OCA\Social\Service\ReportService;
use OCA\Social\Service\StreamActionService;
use OCA\Social\Service\StreamService;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * What a Bluesky app writes, as the Social action it stands for (§16.5).
 *
 * Records Social has a counterpart for (posts, likes, reposts, follows, the
 * profile) become Social actions and reach the repository only through
 * `RecordMapper`, so the answer is the record the publisher wrote, which may
 * differ from what the app sent. Lists, starter packs, feed generators,
 * gates and unknown collections are kept as written. Blocks are account
 * relationships and list blocks subscriptions to a shared block list, both
 * kept as public records as Bluesky keeps them, and posts can only be public
 * (D8).
 */
class WriteService {
	/**
	 * Records an app writes that are kept as the app wrote them. Known Lexicons
	 * are schema-checked; unknown ones are bounded DAG-CBOR data. Counted
	 * together against a cap of their own (`OpaqueRecordQuota`).
	 */
	public const KEPT_AS_WRITTEN = [
		ProfileLinks::COLLECTION,
		'app.bsky.graph.list', 'app.bsky.graph.listitem', 'app.bsky.graph.starterpack',
		'app.bsky.feed.generator', 'app.bsky.feed.threadgate', RecordMapper::POSTGATE,
	];

	/** Records an app writes that are the Social action they stand for. */
	private const PROJECTED = [
		RecordMapper::POST, RecordMapper::LIKE, RecordMapper::REPOST, RecordMapper::FOLLOW,
		RecordMapper::PROFILE, ChatDeclaration::COLLECTION, BlueskyBlocks::COLLECTION,
		BlueskyModerationLists::LISTBLOCK,
	];

	/** Whether a collection is retained in the repository without a Social projection. */
	public static function keepsAsWritten(string $collection): bool {
		if (in_array($collection, self::KEPT_AS_WRITTEN, true)) {
			return true;
		}

		return Syntax::isNsid($collection) && !in_array($collection, self::PROJECTED, true);
	}

	/**
	 * Whether a collection is one Social has no role for at all: its records
	 * are stored and published as they came, and count against the
	 * account's cap (`OpaqueRecordQuota`).
	 */
	public static function isOpaque(string $collection): bool {
		return self::keepsAsWritten($collection) && !in_array($collection, self::KEPT_AS_WRITTEN, true);
	}

	/**
	 * The collections Social has a role for: every record outside them is opaque.
	 *
	 * @return non-empty-list<string>
	 */
	public static function roleCollections(): array {
		return [...self::PROJECTED, ...self::KEPT_AS_WRITTEN];
	}
	/** the records whose key is the key of the post they gate */
	private const GATES = ['app.bsky.feed.threadgate', RecordMapper::POSTGATE];
	/** the start of the error a post kept for a moderator answers with */
	private const HELD = 'This post is waiting for a moderator';

	public function __construct(
		private AccountService $accounts,
		private PostService $posts,
		private StreamService $streams,
		private LikeService $likes,
		private BoostService $boosts,
		private FollowService $follows,
		private CacheActorService $cacheActors,
		private ReportService $reports,
		private DocumentService $documents,
		private Publisher $publisher,
		private PictureService $pictures,
		private InteractionPublisher $interactions,
		private RepositoryService $repositories,
		private LocalRecordResolver $local,
		private PostStore $postStore,
		private AtprotoBlobRequest $blobs,
		private IURLGenerator $urlGenerator,
		private LoggerInterface $logger,
		private AvatarService $avatars,
		private BannerService $banners,
		private IdentityService $identities,
		private RelationshipService $relationships,
		private BlueskyBlocks $blocks,
		private ChatDeclaration $declaration,
		private BlueskyListImport $listImport,
		private ActivityService $activities,
		private StreamActionService $streamActions,
		private IRecommendationSignalRecorder $recommendationSignals,
		private Lexicon $lexicon,
		private BlobUploadService $uploads,
		private OpaqueRecordQuota $quota,
		private ModerationListService $moderationLists,
		private BlueskyModerationLists $listBlocks,
	) {
	}

	/**
	 * `com.atproto.repo.createRecord`.
	 *
	 * @throws XrpcException
	 */
	public function create(ClientSession $session, array $body): array {
		$this->assertOwnRepo($session, $body);
		$collection = (string)($body['collection'] ?? '');
		if (self::keepsAsWritten($collection)) {
			return $this->createInBatch($session, $body);
		}
		$swapCommit = $body['swapCommit'] ?? null;
		if (array_key_exists('swapCommit', $body) && (!is_string($swapCommit) || !Cid::isValid($swapCommit))) {
			throw XrpcException::invalidRequest('swapCommit must be a valid commit CID');
		}
		$ownsBatch = !$this->repositories->batchActive();
		if (!$ownsBatch && $swapCommit !== null) {
			throw XrpcException::invalidRequest('Conditional createRecord checks cannot be nested inside another repository batch');
		}
		if ($ownsBatch) {
			$this->fetchNamedPosts($collection, $body['record'] ?? null);
		}
		try {
			if ($ownsBatch) {
				$this->repositories->beginBatch($session->identity->did, $this->identities->signingKey($session->identity), $swapCommit);
				$this->activities->beginDeferredDeliveries();
			}
			$rkey = $body['rkey'] ?? null;
			if (is_string($rkey) && $rkey !== '' && $this->repositories->getRecord($session->identity->did, $collection, $rkey) !== null) {
				throw XrpcException::invalidRequest('A record already exists at this record key');
			}
			unset($body['swapCommit']);
			$result = $this->createInBatch($session, $body);
			if ($ownsBatch) {
				$this->repositories->commitBatch();
				$result['commit'] = $this->commit($session);
				$this->activities->releaseDeferredDeliveries();
			}
			return $result;
		} catch (Throwable $e) {
			if ($ownsBatch) {
				$this->activities->discardDeferredDeliveries();
			}
			if ($ownsBatch && $this->repositories->batchActive()) {
				if (self::isHeld($e)) {
					$this->repositories->commitBatch();
				} else {
					$this->repositories->rollbackBatch();
				}
			}
			if ($e instanceof InvalidSwapException) {
				throw new XrpcException(400, 'InvalidSwap', $e->getMessage());
			}
			if ($e instanceof BlobNotFoundException) {
				throw new XrpcException(400, 'BlobNotFound', $e->getMessage());
			}
			throw $e;
		}
	}

	/** The create after the projected Social action and repository have entered one write scope. */
	private function createInBatch(ClientSession $session, array $body): array {
		$this->assertOwnRepo($session, $body);
		$collection = (string)($body['collection'] ?? '');
		$record = is_array($body['record'] ?? null) ? $body['record'] : [];
		$swapCommit = $body['swapCommit'] ?? null;
		if (array_key_exists('swapCommit', $body) && (!is_string($swapCommit) || !Cid::isValid($swapCommit))) {
			throw XrpcException::invalidRequest('swapCommit must be a valid commit CID');
		}
		$postRkey = null;
		if ($collection === RecordMapper::POST && array_key_exists('rkey', $body)) {
			if (!is_string($body['rkey']) || !Tid::isValid($body['rkey']) || !Mst::isValidKey($collection . '/' . $body['rkey'])) {
				throw XrpcException::invalidRequest('A post record key must be a valid TID');
			}
			$postRkey = $body['rkey'];
		}
		if ($collection === ChatDeclaration::COLLECTION) {
			return $this->created($session, $this->declared($session, (string)($body['rkey'] ?? ''), $record));
		}
		$actor = $this->actor($session);
		$written = match ($collection) {
			RecordMapper::POST => $this->post($session, $actor, $record, $postRkey),
			RecordMapper::LIKE => $this->like($actor, $record),
			RecordMapper::REPOST => $this->repost($actor, $record),
			RecordMapper::FOLLOW => $this->follow($session, $actor, $record),
			BlueskyBlocks::COLLECTION => $this->block($actor, $record),
			BlueskyModerationLists::LISTBLOCK => $this->blockList($actor, $record),
			default => self::keepsAsWritten($collection)
				? $this->keep($session, $collection, (string)($body['rkey'] ?? ''), $record, false, $swapCommit, $body['validate'] ?? null)
				: throw $this->unsupported($collection),
		};

		return $this->created($session, $written, self::keepsAsWritten($collection) ? ($body['validate'] ?? null) : null);
	}

	/**
	 * `com.atproto.repo.putRecord`: replace supported records, including the
	 * text and labels of an existing post under its original AT URI.
	 *
	 * @throws XrpcException
	 */
	public function put(ClientSession $session, array $body): array {
		$this->assertOwnRepo($session, $body);
		$collection = $body['collection'] ?? null;
		$rkey = $body['rkey'] ?? null;
		if (!is_string($collection) || !is_string($rkey) || !Mst::isValidKey($collection . '/' . $rkey)) {
			throw XrpcException::invalidRequest('putRecord needs a valid collection and record key');
		}
		if ($collection === RecordMapper::POST && !Tid::isValid($rkey)) {
			throw XrpcException::invalidRequest('A post record key must be a valid TID');
		}
		$swapCommit = $body['swapCommit'] ?? null;
		if (array_key_exists('swapCommit', $body) && (!is_string($swapCommit) || !Cid::isValid($swapCommit))) {
			throw XrpcException::invalidRequest('swapCommit must be a valid commit CID');
		}
		$swapRecords = [];
		if (array_key_exists('swapRecord', $body)) {
			$swapRecord = $body['swapRecord'];
			if ($swapRecord !== null && (!is_string($swapRecord) || !Cid::isValid($swapRecord))) {
				throw XrpcException::invalidRequest('swapRecord must be null or a valid record CID');
			}
			$swapRecords[$collection . '/' . $rkey] = $swapRecord;
		}
		$hasConditionalWrite = $swapCommit !== null || array_key_exists('swapRecord', $body);
		// Social-side state and the repository change in one transaction even
		// without compare-and-swap: the CAS fields are optional, atomicity is not.
		$ownsBatch = !$this->repositories->batchActive();
		if ($this->repositories->batchActive() && $hasConditionalWrite) {
			throw XrpcException::invalidRequest('Conditional putRecord checks cannot be nested inside another repository batch');
		}
		if ($ownsBatch) {
			$this->fetchNamedPosts($collection, $body['record'] ?? null);
			try {
				$this->repositories->beginBatch(
					$session->identity->did,
					$this->identities->signingKey($session->identity),
					$swapCommit,
					$swapRecords,
				);
			} catch (InvalidSwapException $e) {
				throw new XrpcException(400, 'InvalidSwap', $e->getMessage());
			}
			$this->activities->beginDeferredDeliveries();
		}
		try {
			$current = $this->repositories->getRecord($session->identity->did, $collection, $rkey);
			$action = $current === null ? 'create' : 'update';
			if (!$session->permissions()->mayWrite($collection, $action)) {
				throw new XrpcException(403, 'InsufficientScope', 'This app was not allowed to ' . $action . ' records of ' . $collection);
			}
			$result = $this->putInBatch($session, $body);
			if ($ownsBatch) {
				$this->repositories->commitBatch();
				$result['commit'] = $this->commit($session);
				$this->activities->releaseDeferredDeliveries();
			}

			return $result;
		} catch (Throwable $e) {
			if ($ownsBatch) {
				$this->activities->discardDeferredDeliveries();
				// Commit the moderation queue entry of a held post even though no record
				// is written and XRPC returns an error.
				if (self::isHeld($e)) {
					$this->repositories->commitBatch();
				} else {
					$this->repositories->rollbackBatch();
				}
			}
			if ($e instanceof XrpcException) {
				throw $e;
			}
			if ($e instanceof InvalidSwapException) {
				throw new XrpcException(400, 'InvalidSwap', $e->getMessage());
			}
			if ($e instanceof BlobNotFoundException) {
				throw new XrpcException(400, 'BlobNotFound', $e->getMessage());
			}
			throw $e;
		}
	}

	/** The operation after putRecord's CAS guards have been checked under the repository lock. */
	private function putInBatch(ClientSession $session, array $body): array {
		$this->assertOwnRepo($session, $body);
		$collection = (string)($body['collection'] ?? '');
		if ($collection === RecordMapper::POST) {
			return $this->updatePostRecord($session, $body);
		}
		if (self::keepsAsWritten($collection)) {
			$record = is_array($body['record'] ?? null) ? $body['record'] : [];

			return $this->created($session, $this->keep($session, $collection, (string)($body['rkey'] ?? ''), $record, true, null, $body['validate'] ?? null), $body['validate'] ?? null);
		}
		if ($collection === ChatDeclaration::COLLECTION) {
			return $this->created($session, $this->declared($session, (string)($body['rkey'] ?? ''), is_array($body['record'] ?? null) ? $body['record'] : []));
		}
		if ($collection !== RecordMapper::PROFILE || ($body['rkey'] ?? '') !== RecordMapper::PROFILE_RKEY) {
			throw $this->unsupported($collection);
		}
		$record = is_array($body['record'] ?? null) ? $body['record'] : [];
		$this->assertProfileWebsite($record);
		$profileLinks = ProfileLinks::references($session->identity->did, $record['links'] ?? []);
		$actor = $this->actor($session);
		$current = $this->repositories->getRecord($session->identity->did, RecordMapper::PROFILE, RecordMapper::PROFILE_RKEY);
		$was = $current === null ? [] : DagCbor::decode($current->bytes);
		$was = is_array($was) ? $was : [];
		$this->accounts->changingProfile($session->userId, function () use ($session, $record, $was): void {
			if (is_string($record['displayName'] ?? null)) {
				$this->accounts->setDisplayName($session->userId, mb_substr(trim($record['displayName']), 0, 64));
			}
			if (is_string($record['description'] ?? null)) {
				$this->accounts->setSummary($session->userId, mb_substr($record['description'], 0, 2560));
			}
			$this->profilePicture($session, 'avatar', $record, $was);
			$this->profilePicture($session, 'banner', $record, $was);
			$this->profileRows($session, $record, $was);
		});
		// the actor as the changes left it: a new avatar is a new icon
		try {
			$actor = $this->cacheActors->getFromId($actor->getId());
		} catch (Throwable $e) {
			$this->logger->info('Changed actor not read back; the profile goes out as it was', ['exception' => $e]);
		}
		$this->publisher->publishProfile($actor);
		$stored = $this->repositories->getRecord($session->identity->did, RecordMapper::PROFILE, RecordMapper::PROFILE_RKEY);
		if ($stored === null) {
			throw new XrpcException(500, 'InternalServerError', 'The profile was not written');
		}
		$replacement = $stored->value();
		unset($replacement['links']);
		if ($profileLinks !== []) {
			$replacement['links'] = $profileLinks;
		}
		if (DagCbor::encode($replacement) !== $stored->bytes) {
			$this->writeRaw($session, RepoWrite::update(RecordMapper::PROFILE, RecordMapper::PROFILE_RKEY, $replacement, $stored->localId));
			$stored = $this->repositories->getRecord($session->identity->did, RecordMapper::PROFILE, RecordMapper::PROFILE_RKEY)
				?? throw new XrpcException(500, 'InternalServerError', 'The profile links were not written');
		}

		return $this->created($session, $stored);
	}

	/**
	 * Replace the text, labels and supported picture/video embeds of a post
	 * without changing its AT URI, including replacing or removing its reply target.
	 *
	 * @throws XrpcException
	 */
	private function updatePostRecord(ClientSession $session, array $body): array {
		$rkey = (string)($body['rkey'] ?? '');
		$record = is_array($body['record'] ?? null) ? $body['record'] : [];
		if ($rkey === '' || ($record['$type'] ?? '') !== RecordMapper::POST || !is_string($record['text'] ?? null)) {
			throw XrpcException::invalidRequest('A post update needs its record key, type and text');
		}
		$stored = $this->repositories->getRecord($session->identity->did, RecordMapper::POST, $rkey);
		if ($stored === null) {
			$created = $this->post($session, $this->actor($session), $record, $rkey);

			return $this->created($session, $created);
		}
		$currentRecord = $stored->value();
		try {
			$currentReply = DagCbor::encode($currentRecord['reply'] ?? null);
			$replacementReply = DagCbor::encode(DagCbor::fromLexJson($record['reply'] ?? null));
		} catch (Throwable) {
			throw XrpcException::invalidRequest('The post update contains an invalid reply');
		}
		$replyTo = null;
		if ($currentReply !== $replacementReply) {
			$replyTo = '';
			if (isset($record['reply'])) {
				foreach (['root', 'parent'] as $part) {
					$reference = $record['reply'][$part] ?? null;
					$parsed = is_array($reference) && is_string($reference['uri'] ?? null)
						? Syntax::parseAtUri($reference['uri']) : null;
					if ($parsed === null || $parsed['collection'] !== RecordMapper::POST || $parsed['rkey'] === ''
						|| !is_string($reference['cid'] ?? null) || !Cid::isValid($reference['cid'])) {
						throw XrpcException::invalidRequest('Reply root and parent must be valid post references');
					}
				}
				$replyTo = $this->knownPost($record['reply']['parent']['uri']);
			}
		}

		$currentEmbed = is_array($currentRecord['embed'] ?? null) ? $currentRecord['embed'] : [];
		if (array_key_exists('embed', $record) && $record['embed'] !== null
			&& (!is_array($record['embed']) || !is_string($record['embed']['$type'] ?? null))) {
			throw XrpcException::invalidRequest('The post update contains an invalid embed');
		}
		try {
			$replacementEmbed = is_array($record['embed'] ?? null) ? DagCbor::fromLexJson($record['embed']) : [];
			$embedChanged = DagCbor::encode($currentEmbed) !== DagCbor::encode($replacementEmbed);
		} catch (Throwable) {
			throw XrpcException::invalidRequest('The post update contains an invalid embed');
		}
		if (!is_array($replacementEmbed)) {
			throw XrpcException::invalidRequest('The post update contains an invalid embed');
		}
		$mediaIds = null;
		$linkCard = null;
		$linkCardProvided = false;
		$atprotoEmbedProvided = false;
		$quotedId = '';
		$atprotoRecordEmbed = null;
		if ($embedChanged) {
			$currentReference = self::recordReference($currentEmbed);
			$replacementReference = self::recordReference($replacementEmbed);
			if ($currentReference !== $replacementReference) {
				$atprotoEmbedProvided = true;
				$linkCardProvided = true;
				if ($replacementReference !== null) {
					$parsedReference = Syntax::parseAtUri($replacementReference['uri']);
					if ($parsedReference === null || $parsedReference['rkey'] === '' || !Cid::isValid($replacementReference['cid'])) {
						throw XrpcException::invalidRequest('The embedded record must have a valid AT URI and CID');
					}
					if ($parsedReference['collection'] === RecordMapper::POST) {
						$quotedId = $this->knownPost($replacementReference['uri']);
					} else {
						$atprotoRecordEmbed = $replacementReference;
						$linkCard = self::recordEmbedCard($parsedReference);
					}
				}
			}
			if (self::hasExternalCard($currentEmbed) || self::hasExternalCard($replacementEmbed)) {
				$linkCardProvided = true;
				$linkCard = PostMapper::cardOf($replacementEmbed, $session->identity->did);
			}
			$mediaIds = $this->mediaIdsFromEmbed($session, $replacementEmbed);
		}

		try {
			$post = $this->streams->getStreamById($stored->localId);
		} catch (Throwable) {
			throw new XrpcException(404, 'RecordNotFound', 'The post for that record key is no longer available');
		}
		$actor = $this->actor($session);
		if ($post->getAttributedTo() !== $actor->getId()) {
			throw new XrpcException(403, 'InvalidRequest', 'You cannot update another account post');
		}

		$langs = $record['langs'] ?? [];
		if (!is_array($langs) || !array_is_list($langs)) {
			throw XrpcException::invalidRequest('Post languages must be a list');
		}
		$language = '';
		foreach ($langs as $candidate) {
			if (!is_string($candidate) || !Syntax::isLanguage($candidate)) {
				throw XrpcException::invalidRequest('Post language is invalid');
			}
		}
		if (is_string($langs[0] ?? null)) {
			$language = $langs[0];
		}

		$selfLabels = self::selfLabels($record);
		$warning = in_array('!warn', $selfLabels, true);
		$text = self::fullText($record['text'], $record['facets'] ?? []);
		$spoilerText = '';
		if ($warning) {
			$parts = preg_split('/\R\R/', $text, 2);
			if (is_array($parts) && count($parts) === 2
				&& preg_match('/^(?:content warning|inhaltswarnung|inhaltshinweis|cw):\s*(.*)$/iu', $parts[0], $match) === 1) {
				$spoilerText = trim($match[1]);
				$text = $parts[1];
			} else {
				$spoilerText = $post->getSpoilerText();
			}
		}
		$spoilerText = PostMapper::warning(
			$selfLabels,
			$warning ? ($spoilerText !== '' ? $spoilerText : $post->getSpoilerText()) : ''
		);
		$sensitive = $spoilerText !== '';

		try {
			$updated = $this->posts->editPost(
				$post->getNid(), $actor, $text, $spoilerText, $sensitive, $language,
				[], null, false, $mediaIds, $linkCard, $linkCardProvided,
				$atprotoEmbedProvided, $quotedId, $atprotoRecordEmbed, $selfLabels, $replyTo, self::langs($record)
			);
			$this->publisher->editPost($updated);
		} catch (\OCA\Social\Exceptions\InvalidActionException|\OCA\Social\Exceptions\StreamNotFoundException $e) {
			throw XrpcException::invalidRequest($e->getMessage());
		} catch (Throwable $e) {
			$this->logger->warning('AT Protocol post replacement failed', ['rkey' => $rkey, 'exception' => $e]);
			throw new XrpcException(500, 'InternalServerError', 'The post update could not be committed');
		}
		$replacement = $this->repositories->getRecord($session->identity->did, RecordMapper::POST, $rkey);
		if ($replacement === null) {
			throw new XrpcException(500, 'InternalServerError', 'The updated post record is unavailable');
		}

		return $this->created($session, $replacement);
	}

	/**
	 * Resolve picture or video blobs in an edited post to this author's uploads.
	 *
	 * @return list<int>
	 * @throws XrpcException
	 */
	private function mediaIdsFromEmbed(ClientSession $session, array $embed): array {
		$type = (string)($embed['$type'] ?? '');
		$media = $type === 'app.bsky.embed.recordWithMedia'
			? (is_array($embed['media'] ?? null) ? $embed['media'] : [])
			: $embed;
		$mediaType = (string)($media['$type'] ?? '');
		if ($mediaType === '' || $mediaType === 'app.bsky.embed.record') {
			return [];
		}
		if ($mediaType === 'app.bsky.embed.external') {
			return [];
		}

		if (in_array($mediaType, ['app.bsky.embed.images', 'app.bsky.embed.gallery'], true)) {
			$images = self::imagesFromEmbed($embed);
		} else {
			$video = self::videoEmbedOf($embed);
			if ($video === null) {
				throw XrpcException::invalidRequest('This post embed cannot be edited yet');
			}
			$document = $this->uploaded($session, self::blobCid($video['video'] ?? []), (string)($video['alt'] ?? ''));

			return [(int)$document->getNid()];
		}

		$documents = $images === [] ? [] : $this->pictures($session, $images);

		return array_map(static fn (Document $document): int => (int)$document->getNid(), $documents);
	}

	/** The strong reference is separate from media in `recordWithMedia`. */
	private static function recordReference(array $embed): ?array {
		$record = is_array($embed['record'] ?? null) ? $embed['record'] : [];
		$reference = is_array($record['record'] ?? null) ? $record['record'] : $record;
		$uri = $reference['uri'] ?? null;
		$cid = $reference['cid'] ?? null;
		if (!is_string($uri) || $uri === '') {
			return null;
		}
		if ($cid instanceof Cid) {
			$cid = $cid->toString();
		} elseif (is_array($cid) && is_string($cid['$link'] ?? null)) {
			$cid = $cid['$link'];
		}

		return is_string($cid) ? ['uri' => $uri, 'cid' => $cid] : ['uri' => $uri];
	}

	private static function hasExternalCard(array $embed): bool {
		if (($embed['$type'] ?? '') === 'app.bsky.embed.external') {
			return true;
		}
		if (($embed['$type'] ?? '') !== 'app.bsky.embed.recordWithMedia') {
			return false;
		}

		$media = is_array($embed['media'] ?? null) ? $embed['media'] : [];

		return ($media['$type'] ?? '') === 'app.bsky.embed.external';
	}

	/**
	 * The pronouns and the website of a profile an app saves, where they
	 * changed: written into the account's profile rows (`Person`), the ones
	 * every other network reads them from. An app sends the whole profile,
	 * so one left out that was there is taken away.
	 */
	private function profileRows(ClientSession $session, array $record, array $was): void {
		$changed = static function (string $key) use ($record, $was): ?string {
			$now = is_string($record[$key] ?? null) ? trim($record[$key]) : '';
			$before = is_string($was[$key] ?? null) ? trim($was[$key]) : '';

			return $now === $before ? null : $now;
		};
		$pronouns = $changed('pronouns');
		if ($pronouns !== null) {
			$pronouns = RecordMapper::clipPronouns($pronouns);
		}
		$website = $changed('website');
		if ($pronouns === null && $website === null) {
			return;
		}
		$actor = $this->accounts->getActorFromUserId($session->userId);
		$this->accounts->setFields($session->userId, Person::withProfileRows($actor->getFields(), $pronouns, $website));
	}

	/** Refuse a bad website before changing any part of the local profile. */
	private function assertProfileWebsite(array $record): void {
		if (!array_key_exists('website', $record)) {
			return;
		}
		$website = $record['website'];
		if (!is_string($website)) {
			throw XrpcException::invalidRequest('The profile website must be a valid HTTP or HTTPS URL');
		}
		if (trim($website) === '') {
			return;
		}

		$website = trim($website);
		$scheme = strtolower((string)parse_url($website, PHP_URL_SCHEME));
		if (!in_array($scheme, ['http', 'https'], true) || filter_var($website, FILTER_VALIDATE_URL) === false) {
			throw XrpcException::invalidRequest('The profile website must be a valid HTTP or HTTPS URL');
		}
	}

	/**
	 * The avatar or the banner of a profile an app saves, when it is not the
	 * one the profile had: the picture the app uploaded becomes the
	 * account's, one left out is taken away. An app sends the whole profile
	 * every time, so an unchanged picture is left alone.
	 *
	 * @param 'avatar'|'banner' $field
	 * @throws XrpcException
	 */
	private function profilePicture(ClientSession $session, string $field, array $record, array $was): void {
		$cid = self::blobCid($record[$field] ?? null);
		if ($cid === self::blobCid($was[$field] ?? null)) {
			return;
		}
		try {
			if ($cid === '') {
				$field === 'avatar' ? $this->avatars->remove($session->userId) : $this->banners->remove($session->userId);

				return;
			}
			$blob = $this->blobs->get($session->identity->did, $cid);
			if ($blob === null) {
				throw self::blobNotFound($cid);
			}
			$path = (string)tempnam(sys_get_temp_dir(), 'social-atproto-profile-');
			try {
				file_put_contents($path, $this->pictures->read($blob));
				$field === 'avatar' ? $this->avatars->setFromFile($session->userId, $path) : $this->banners->setFromTempFile($session->userId, $path);
			} finally {
				@unlink($path);
			}
		} catch (XrpcException $e) {
			throw $e;
		} catch (Throwable $e) {
			throw XrpcException::invalidRequest('The ' . $field . ' was not taken: ' . $e->getMessage());
		}
	}

	/** What the reference PDS answers for a record naming a blob the account does not hold. */
	private static function blobNotFound(string $cid): XrpcException {
		return new XrpcException(400, 'BlobNotFound', 'Could not find blob: ' . $cid);
	}

	/**
	 * The CID a blob value names, as an app sends it (`{$link}`) or as the
	 * repository holds it; '' for none.
	 */
	private static function blobCid(mixed $blob): string {
		$ref = is_array($blob) && ($blob['$type'] ?? 'blob') === 'blob' ? ($blob['ref'] ?? null) : null;
		if ($ref instanceof Cid) {
			return $ref->toString();
		}

		return is_array($ref) && is_string($ref['$link'] ?? null) && Cid::isValid($ref['$link']) ? $ref['$link'] : '';
	}

	/**
	 * `com.atproto.repo.deleteRecord`: the Social action the record stands
	 * for is undone, and its record goes with it.
	 *
	 * @throws XrpcException
	 */
	public function delete(ClientSession $session, array $body): array {
		$this->assertOwnRepo($session, $body);
		$collection = (string)($body['collection'] ?? '');
		$rkey = (string)($body['rkey'] ?? '');
		if (!Syntax::isNsid($collection) || !Mst::isValidKey($collection . '/' . $rkey)) {
			throw XrpcException::invalidRequest('deleteRecord needs a valid collection and record key');
		}
		$swapCommit = $body['swapCommit'] ?? null;
		if (array_key_exists('swapCommit', $body) && (!is_string($swapCommit) || !Cid::isValid($swapCommit))) {
			throw XrpcException::invalidRequest('swapCommit must be a valid commit CID');
		}
		$swapRecords = [];
		if (array_key_exists('swapRecord', $body)) {
			$swapRecord = $body['swapRecord'];
			if (!is_string($swapRecord) || !Cid::isValid($swapRecord)) {
				throw XrpcException::invalidRequest('swapRecord must be a valid record CID');
			}
			$swapRecords[$collection . '/' . $rkey] = $swapRecord;
		}
		$hasConditionalWrite = $swapCommit !== null || $swapRecords !== [];
		$ownsBatch = !$this->repositories->batchActive();
		if (!$ownsBatch && $hasConditionalWrite) {
			throw XrpcException::invalidRequest('Conditional deleteRecord checks cannot be nested inside another repository batch');
		}
		if ($ownsBatch) {
			try {
				$this->repositories->beginBatch(
					$session->identity->did,
					$this->identities->signingKey($session->identity),
					$swapCommit,
					$swapRecords,
				);
			} catch (InvalidSwapException $e) {
				throw new XrpcException(400, 'InvalidSwap', $e->getMessage());
			}
			$this->activities->beginDeferredDeliveries();
		}
		try {
			$result = $this->deleteInBatch($session, $collection, $rkey);
			if ($ownsBatch) {
				$this->repositories->commitBatch();
				$result['commit'] = $this->commit($session);
				$this->activities->releaseDeferredDeliveries();
			}

			return $result;
		} catch (Throwable $e) {
			if ($ownsBatch) {
				$this->activities->discardDeferredDeliveries();
				$this->repositories->rollbackBatch();
			}
			if ($e instanceof XrpcException) {
				throw $e;
			}
			if ($e instanceof InvalidSwapException) {
				throw new XrpcException(400, 'InvalidSwap', $e->getMessage());
			}
			if ($e instanceof BlobNotFoundException) {
				throw new XrpcException(400, 'BlobNotFound', $e->getMessage());
			}
			throw $e;
		}
	}

	/** @return array{commit: array} */
	private function deleteInBatch(ClientSession $session, string $collection, string $rkey): array {
		$record = $this->repositories->getRecord($session->identity->did, $collection, $rkey);
		if ($record === null) {
			// already gone: what the app asked for is the case
			return ['commit' => $this->commit($session)];
		}
		if (self::keepsAsWritten($collection)) {
			$this->writeRaw($session, RepoWrite::delete($collection, $rkey));
			$this->listChanged($session, $record, true);

			return ['commit' => $this->commit($session)];
		}
		$actor = $this->actor($session);
		match ($collection) {
			RecordMapper::POST => $this->deletePost($actor, $record),
			RecordMapper::LIKE => $this->undo($actor, $record, true),
			RecordMapper::REPOST => $this->undo($actor, $record, false),
			RecordMapper::FOLLOW => $this->unfollow($actor, $record),
			BlueskyBlocks::COLLECTION => $this->unblock($session, $actor, $record),
			BlueskyModerationLists::LISTBLOCK => $this->unblockList($session, $actor, $record),
			default => throw $this->unsupported($collection),
		};

		return ['commit' => $this->commit($session)];
	}

	/**
	 * `com.atproto.repo.applyWrites`: Social actions and their repository
	 * records share one transaction and one repository commit.
	 *
	 * A post the review rules hold ends the batch: the writes before it are
	 * committed with the queue entry, and the held post and every write after it
	 * are not applied, which the error tells the app.
	 *
	 * @throws XrpcException
	 */
	public function apply(ClientSession $session, array $body): array {
		$this->assertOwnRepo($session, $body);
		$writes = $body['writes'] ?? null;
		if (!is_array($writes) || !array_is_list($writes) || count($writes) > RepositoryService::MAX_WRITES) {
			throw XrpcException::invalidRequest('writes must be a list of at most ' . RepositoryService::MAX_WRITES);
		}
		$swapCommit = $body['swapCommit'] ?? null;
		if (array_key_exists('swapCommit', $body) && (!is_string($swapCommit) || !Cid::isValid($swapCommit))) {
			throw XrpcException::invalidRequest('swapCommit must be a valid commit CID');
		}
		if ($writes !== [] && count(array_filter($writes, static fn (mixed $write): bool => is_array($write)
			&& self::keepsAsWritten((string)($write['collection'] ?? '')))) === count($writes)) {
			return $this->applyKept($session, $writes, $swapCommit, $body['validate'] ?? null);
		}
		foreach ($writes as $write) {
			if (!is_array($write) || !in_array(($write['$type'] ?? null), [
				'com.atproto.repo.applyWrites#create',
				'com.atproto.repo.applyWrites#delete',
				'com.atproto.repo.applyWrites#update',
			], true) || !is_string($write['collection'] ?? null) || $write['collection'] === '') {
				throw XrpcException::invalidRequest('Every write needs a supported type and collection');
			}
		}
		foreach ($writes as $write) {
			if ($write['$type'] !== 'com.atproto.repo.applyWrites#delete') {
				$this->fetchNamedPosts($write['collection'], $write['value'] ?? null);
			}
		}
		$results = [];
		$position = 0;
		try {
			$this->repositories->beginBatch($session->identity->did, $this->identities->signingKey($session->identity), $swapCommit);
			$this->activities->beginDeferredDeliveries();
			foreach ($writes as $position => $write) {
				$type = $write['$type'];
				$one = ['repo' => $session->identity->did, 'collection' => $write['collection'], 'record' => $write['value'] ?? []]
					+ array_intersect_key($write, ['rkey' => true]) + array_intersect_key($body, ['validate' => true]);
				if ($type === 'com.atproto.repo.applyWrites#create') {
					$results[] = ['$type' => 'com.atproto.repo.applyWrites#createResult'] + array_intersect_key($this->create($session, $one), ['uri' => 1, 'cid' => 1, 'validationStatus' => 1]);
				} elseif ($type === 'com.atproto.repo.applyWrites#delete') {
					$this->delete($session, $one);
					$results[] = ['$type' => 'com.atproto.repo.applyWrites#deleteResult'];
				} else {
					$results[] = ['$type' => 'com.atproto.repo.applyWrites#updateResult'] + array_intersect_key($this->put($session, $one), ['uri' => 1, 'cid' => 1, 'validationStatus' => 1]);
				}
			}
			$commit = $this->repositories->commitBatch();
		} catch (Throwable $e) {
			if ($e instanceof XrpcException && self::isHeld($e) && $this->repositories->batchActive()) {
				$this->keepHeld($e, count($writes) - $position - 1);
			}
			$this->activities->discardDeferredDeliveries();
			$this->repositories->rollbackBatch();
			if ($e instanceof XrpcException) {
				throw $e;
			}
			if ($e instanceof InvalidSwapException) {
				throw new XrpcException(400, 'InvalidSwap', $e->getMessage());
			}
			if ($e instanceof BlobNotFoundException) {
				throw new XrpcException(400, 'BlobNotFound', $e->getMessage());
			}
			if ($e instanceof AtprotoException) {
				throw XrpcException::invalidRequest($e->getMessage());
			}
			throw $e;
		}
		$this->activities->releaseDeferredDeliveries();

		return ['commit' => $commit === null ? $this->commit($session) : ['cid' => $commit->commitCid->toString(), 'rev' => $commit->rev], 'results' => $results];
	}

	/**
	 * Commits what a batch did before the post the review rules held, with
	 * the queue entry, and answers with the moderator error.
	 *
	 * @param int $skipped the writes after the held post, not applied
	 * @throws XrpcException
	 */
	private function keepHeld(XrpcException $held, int $skipped): never {
		try {
			$this->repositories->commitBatch();
		} catch (InvalidSwapException $e) {
			$this->activities->discardDeferredDeliveries();
			throw new XrpcException(400, 'InvalidSwap', $e->getMessage());
		} catch (Throwable $e) {
			$this->activities->discardDeferredDeliveries();
			throw XrpcException::invalidRequest($e->getMessage());
		}
		$this->activities->releaseDeferredDeliveries();
		if ($skipped === 0) {
			throw $held;
		}

		throw XrpcException::invalidRequest($held->getMessage() . ($skipped === 1
			? ' The write after it in this request was not applied.'
			: ' The ' . $skipped . ' writes after it in this request were not applied.'));
	}

	/**
	 * Keeps app-owned records in one repository commit, using the repository's
	 * transaction directly since they have no ActivityPub action.
	 *
	 * @param array<array<string, mixed>> $writes
	 * @throws XrpcException
	 */
	private function applyKept(ClientSession $session, array $writes, ?string $swapCommit, ?bool $validate = null): array {
		$repoWrites = [];
		$results = [];
		/** @var list<array{record: ?StoredRecord, collection: string, rkey: string, deleted: bool, resultIndex: ?int}> $sync */
		$sync = [];
		$paths = [];
		$opaque = $kept = ['records' => 0, 'bytes' => 0];
		foreach ($writes as $write) {
			$type = (string)($write['$type'] ?? '');
			$collection = (string)($write['collection'] ?? '');
			$rkey = (string)($write['rkey'] ?? '');
			$record = is_array($write['value'] ?? null) ? self::lexRecord($write['value']) : [];
			if (!in_array($type, ['com.atproto.repo.applyWrites#create', 'com.atproto.repo.applyWrites#update', 'com.atproto.repo.applyWrites#delete'], true)) {
				throw XrpcException::invalidRequest('Unknown write ' . $type);
			}
			if ($type !== 'com.atproto.repo.applyWrites#delete' && ($record['$type'] ?? $collection) !== $collection) {
				throw XrpcException::invalidRequest('The record is not of its collection');
			}
			$record['$type'] = $collection;
			if (in_array($collection, self::GATES, true) && $type !== 'com.atproto.repo.applyWrites#delete') {
				$gated = Syntax::parseAtUri((string)($record['post'] ?? ''));
				if ($gated === null || $gated['authority'] !== $session->identity->did || $gated['collection'] !== RecordMapper::POST || ($rkey !== '' && $rkey !== $gated['rkey'])) {
					throw XrpcException::invalidRequest('A gate is kept under the key of one of the account\'s own posts');
				}
				$rkey = $gated['rkey'];
			}
			$rkey = $rkey !== '' ? $rkey : Tid::next();
			if ($collection === ProfileLinks::COLLECTION && !Tid::isValid($rkey)) {
				throw XrpcException::invalidRequest('A profile link record key must be a TID');
			}
			$path = $collection . '/' . $rkey;
			if (isset($paths[$path])) {
				throw XrpcException::invalidRequest('A batch may change a record only once');
			}
			$paths[$path] = true;
			$previous = $this->repositories->getRecord($session->identity->did, $collection, $rkey);
			$added = [
				'records' => match (true) {
					$type === 'com.atproto.repo.applyWrites#delete' => $previous === null ? 0 : -1,
					$type === 'com.atproto.repo.applyWrites#create' => 1,
					default => 0,
				},
				'bytes' => ($type === 'com.atproto.repo.applyWrites#delete' ? 0 : strlen(DagCbor::encode($record))) - strlen($previous?->bytes ?? ''),
			];
			foreach ($added as $figure => $by) {
				if (self::isOpaque($collection)) {
					$opaque[$figure] += $by;
				} else {
					$kept[$figure] += $by;
				}
			}
			if ($type === 'com.atproto.repo.applyWrites#delete') {
				if ($previous !== null) {
					$repoWrites[] = RepoWrite::delete($collection, $rkey);
					$sync[] = ['record' => $previous, 'collection' => $collection, 'rkey' => $rkey, 'deleted' => true, 'resultIndex' => null];
				}
				$results[] = ['$type' => 'com.atproto.repo.applyWrites#deleteResult'];
				continue;
			}
			if ($type === 'com.atproto.repo.applyWrites#create') {
				if ($previous !== null) {
					throw XrpcException::invalidRequest('A record already exists at ' . $path);
				}
				$repoWrites[] = RepoWrite::create($collection, $record, '', $rkey);
			} else {
				if ($previous === null) {
					throw XrpcException::invalidRequest('No record at ' . $path . ' to update');
				}
				$repoWrites[] = RepoWrite::update($collection, $rkey, $record, $previous->localId);
			}
			$resultIndex = count($results);
			$results[] = ['uri' => 'at://' . $session->identity->did . '/' . $path, '$type' => $type . 'Result'];
			$sync[] = ['record' => null, 'collection' => $collection, 'rkey' => $rkey, 'deleted' => false, 'resultIndex' => $resultIndex];
		}
		$committed = null;
		if ($opaque['records'] > 0 || $opaque['bytes'] > 0) {
			$this->quota->assertRoom($session->identity->did, $opaque['records'], $opaque['bytes']);
		}
		if ($kept['records'] > 0 || $kept['bytes'] > 0) {
			$this->quota->assertRoomForKept($session->identity->did, $kept['records'], $kept['bytes']);
		}
		if ($repoWrites !== []) {
			try {
				$commit = $this->repositories->write($session->identity->did, $this->identities->signingKey($session->identity), array_map(static fn (RepoWrite $write): RepoWrite => $write->withValidation(self::validationFor($write->collection, $validate)), $repoWrites), $swapCommit);
				if ($commit !== null) {
					$committed = ['cid' => $commit->commitCid->toString(), 'rev' => $commit->rev];
				}
			} catch (InvalidSwapException $e) {
				throw new XrpcException(400, 'InvalidSwap', $e->getMessage());
			} catch (BlobNotFoundException $e) {
				throw new XrpcException(400, 'BlobNotFound', $e->getMessage());
			} catch (AtprotoException $e) {
				throw XrpcException::invalidRequest($e->getMessage());
			}
		} elseif ($swapCommit !== null && $this->repositories->getHead($session->identity->did)?->commitCid !== $swapCommit) {
			throw new XrpcException(400, 'InvalidSwap', 'The repository commit changed before the batch could be applied');
		}
		foreach ($sync as $entry) {
			$stored = $entry['deleted'] ? $entry['record'] : $this->repositories->getRecord($session->identity->did, $entry['collection'], $entry['rkey']);
			if ($stored instanceof StoredRecord) {
				if ($entry['deleted']) {
					$this->listChanged($session, $stored, true);
				} elseif ($entry['resultIndex'] !== null) {
					$results[$entry['resultIndex']]['cid'] = $stored->cid->toString();
					$results[$entry['resultIndex']]['validationStatus'] = $this->validationStatus($stored, $validate);
					$this->listChanged($session, $stored, false);
				}
			}
		}

		return ['commit' => $committed ?? $this->commit($session), 'results' => $results];
	}

	/**
	 * `com.atproto.repo.uploadBlob`, from the file the body was copied to: kept
	 * byte for byte and named by its original CID, without the metadata removal
	 * and conversions of composer uploads.
	 *
	 * @param string $mime what the app said it is; what is stored is sniffed
	 * @throws XrpcException
	 */
	public function upload(ClientSession $session, string $path, string $mime): array {
		if ((int)filesize($path) === 0) {
			throw XrpcException::invalidRequest('Empty blob');
		}
		$actor = $this->actor($session);
		try {
			$blob = $this->uploads->store($session->identity, $actor, $path);
		} catch (Throwable $e) {
			$this->logger->notice('Blob from a Bluesky app refused', ['mime' => $mime, 'exception' => $e]);

			throw XrpcException::invalidRequest('This file is not accepted by this server');
		}
		return ['blob' => [
			'$type' => 'blob',
			'ref' => ['$link' => $blob->cid->toString()],
			'mimeType' => $blob->mime,
			'size' => $blob->size,
		]];
	}

	/**
	 * `com.atproto.moderation.createReport` from an app: a report here, passed
	 * on to Bluesky's moderation service in this server's name.
	 *
	 * @throws XrpcException
	 */
	public function report(ClientSession $session, array $body): array {
		$subject = is_array($body['subject'] ?? null) ? $body['subject'] : [];
		$statusIds = [];
		if (is_string($subject['uri'] ?? null)) {
			$postId = $this->knownPost($subject['uri']);
			$statusIds[] = $postId;
			$did = BlueskyIds::didOf($postId);
		} else {
			$did = (string)($subject['did'] ?? '');
		}
		if (!Syntax::isDid($did)) {
			throw XrpcException::invalidRequest('Nothing to report');
		}
		try {
			$target = $this->cacheActors->getFromId(BlueskyIds::actorId($did));
		} catch (Throwable) {
			throw XrpcException::invalidRequest('Unknown account');
		}
		$category = match ((string)($body['reasonType'] ?? '')) {
			'com.atproto.moderation.defs#reasonSpam' => Report::CATEGORY_SPAM,
			'com.atproto.moderation.defs#reasonViolation' => Report::CATEGORY_VIOLATION,
			default => Report::CATEGORY_OTHER,
		};
		$report = $this->reports->reportFromLocal($this->actor($session), $target, $statusIds, mb_substr((string)($body['reason'] ?? ''), 0, 2000), $category, true);

		return [
			'id' => $report->getId(),
			'reasonType' => (string)($body['reasonType'] ?? 'com.atproto.moderation.defs#reasonOther'),
			'subject' => $subject,
			'reportedBy' => $session->identity->did,
			'createdAt' => Syntax::datetime(time()),
		];
	}

	/**
	 * @throws XrpcException
	 */
	private function post(ClientSession $session, Person $actor, array $record, ?string $rkey = null): StoredRecord {
		$text = self::fullText((string)($record['text'] ?? ''), $record['facets'] ?? []);
		$post = new Post($actor);
		$card = null;
		$post->setAtprotoSelfLabels(self::selfLabels($record));
		$post->setContent($text);
		$post->setType(Stream::TYPE_PUBLIC);
		$langs = $record['langs'] ?? [];
		if (is_array($langs) && is_string($langs[0] ?? null) && Syntax::isLanguage($langs[0])) {
			$post->setLanguage($langs[0]);
		}
		$post->setAtprotoLangs(self::langs($record));
		$parent = (string)($record['reply']['parent']['uri'] ?? '');
		if ($parent !== '') {
			$post->setReplyTo($this->knownPost($parent));
		}
		$embed = is_array($record['embed'] ?? null) ? $record['embed'] : [];
		$card = PostMapper::cardOf($embed, $session->identity->did);
		$reference = is_array($embed['record']['record'] ?? null)
			? $embed['record']['record']
			: (is_array($embed['record'] ?? null) ? $embed['record'] : []);
		$referenceUri = (string)($reference['uri'] ?? '');
		if ($referenceUri !== '') {
			$parsed = Syntax::parseAtUri($referenceUri);
			$referenceCid = $reference['cid'] ?? null;
			$cid = $referenceCid instanceof Cid
				? $referenceCid->toString()
				: (is_string($referenceCid) ? $referenceCid : '');
			if ($parsed === null || $parsed['rkey'] === '' || !Cid::isValid($cid)) {
				throw XrpcException::invalidRequest('The embedded record must have a valid AT URI and CID');
			}
			if ($parsed['collection'] === RecordMapper::POST) {
				$post->setQuotedId($this->knownPost($referenceUri));
			} else {
				$post->setAtprotoRecordEmbed(['uri' => $referenceUri, 'cid' => $cid]);
				$card ??= self::recordEmbedCard($parsed);
			}
		}
		$post->setLinkCard($card);
		$images = self::imagesFromEmbed($embed);
		$documents = $images !== [] ? $this->pictures($session, $images) : [];
		$video = self::videoEmbedOf($embed);
		if ($video !== null && $documents === []) {
			$documents = [$this->uploaded($session, self::blobCid($video['video'] ?? []), (string)($video['alt'] ?? ''))];
		}
		$post->setMedias(array_map(
			fn (Document $document) => $document->convertToMediaAttachment($this->urlGenerator, ACore::FORMAT_ACTIVITYPUB),
			$documents
		));
		$spoilerText = PostMapper::warning(self::selfLabels($record));
		if ($spoilerText !== '') {
			$post->setSpoilerText($spoilerText);
			$post->setSensitive(true);
		}
		try {
			$activity = $this->posts->createPost($post);
			$note = $activity === null ? null : $this->streams->getStreamById($activity->getObjectId());
		} catch (XrpcException $e) {
			throw $e;
		} catch (PostHeldException) {
			// kept for a moderator, as one from the composer is
			throw XrpcException::invalidRequest(self::HELD . ' to look at it. It has been kept, there is no need to write it again.');
		} catch (Throwable $e) {
			throw XrpcException::invalidRequest($e->getMessage());
		}
		if (!$note instanceof Stream) {
			throw new XrpcException(500, 'InternalServerError', 'The post was not made');
		}
		if ($rkey === null) {
			$this->publisher->publishPost($note);
		} else {
			$this->publisher->publishPost($note, $rkey);
		}

		return $this->recordOf($note->getId(), RecordMapper::POST);
	}

	/** @param array{authority: string, collection: string, rkey: string} $reference @return array{url: string, title: string, description: string, image: string, provider: string}|null */
	private static function recordEmbedCard(array $reference): ?array {
		$owner = $reference['authority'];
		$rkey = rawurlencode($reference['rkey']);
		[$url, $title] = match ($reference['collection']) {
			'app.bsky.feed.generator' => ['https://bsky.app/profile/' . $owner . '/feed/' . $rkey, 'Bluesky feed'],
			'app.bsky.graph.list' => ['https://bsky.app/profile/' . $owner . '/lists/' . $rkey, 'Bluesky list'],
			'app.bsky.graph.starterpack' => ['https://bsky.app/starter-pack/' . $owner . '/' . $rkey, 'Bluesky starter pack'],
			default => ['', ''],
		};
		if ($url === '') {
			return null;
		}

		return ['url' => $url, 'title' => $title, 'description' => '', 'image' => '', 'provider' => 'Bluesky'];
	}

	/**
	 * @throws XrpcException
	 */
	private function like(Person $actor, array $record): StoredRecord {
		$postId = $this->knownPost((string)($record['subject']['uri'] ?? ''));
		try {
			$post = $this->streams->getStreamById($postId);
			$wasLiked = $this->streamActions->getActionBool($actor->getId(), $postId, StreamAction::LIKED);
			$like = $this->likes->create($actor, $postId);
			$this->interactions->like($actor, $post, $like->getId());
			if (!$wasLiked) {
				$this->recommendationSignals->recordAction($actor, $post, 'like');
			}
		} catch (Throwable $e) {
			throw XrpcException::invalidRequest('Could not like: ' . $e->getMessage());
		}

		return $this->recordOf($like->getId(), RecordMapper::LIKE);
	}

	/**
	 * @throws XrpcException
	 */
	private function repost(Person $actor, array $record): StoredRecord {
		$postId = $this->knownPost((string)($record['subject']['uri'] ?? ''));
		try {
			$post = $this->streams->getStreamById($postId);
			$wasBoosted = $this->streamActions->getActionBool($actor->getId(), $postId, StreamAction::BOOSTED);
			$announce = $this->boosts->create($actor, $postId);
			$this->interactions->repost($actor, $post, $announce->getId());
			if (!$wasBoosted) {
				$this->recommendationSignals->recordAction($actor, $post, 'boost');
			}
		} catch (Throwable $e) {
			throw XrpcException::invalidRequest('Could not repost: ' . $e->getMessage());
		}

		return $this->recordOf($announce->getId(), RecordMapper::REPOST);
	}

	/**
	 * @throws XrpcException
	 */
	private function follow(ClientSession $session, Person $actor, array $record): StoredRecord {
		$did = (string)($record['subject'] ?? '');
		if (!Syntax::isDid($did)) {
			throw XrpcException::invalidRequest('A follow names a DID');
		}
		try {
			$localId = $this->local->actorId($did);
			$target = $this->cacheActors->getFromId($localId !== '' ? $localId : BlueskyIds::actorId($did));
			$this->follows->followActor($actor, $target);
			$follow = $this->follows->getFollow($actor, $target);
		} catch (Throwable $e) {
			throw XrpcException::invalidRequest('Could not follow: ' . $e->getMessage());
		}
		// the record stands for the follow, made now or long ago
		foreach ($follow === null ? [] : $this->repositories->getRecordsByLocalId($follow->getId()) as $stored) {
			if ($stored->collection === RecordMapper::FOLLOW && $stored->did === $session->identity->did) {
				return $stored;
			}
		}

		throw new XrpcException(400, 'InvalidRequest', 'Following that account writes no Bluesky record');
	}

	private function deletePost(Person $actor, StoredRecord $record): void {
		try {
			$post = $this->streams->getStreamById($record->localId);
		} catch (Throwable) {
			$this->publisher->deletePost($record->localId);

			return;
		}
		if ($post->getAttributedTo() !== $actor->getId()) {
			throw XrpcException::invalidRequest('Not your post');
		}
		$this->streams->deleteLocalItem($post, $post->getType());
		$this->publisher->deletePost($record->localId);
	}

	private function undo(Person $actor, StoredRecord $record, bool $like): void {
		$postId = $this->knownPost((string)($record->value()['subject']['uri'] ?? ''), false);
		if ($postId !== '') {
			try {
				$post = $this->streams->getStreamById($postId);
				$wasActive = $this->streamActions->getActionBool(
					$actor->getId(), $postId, $like ? StreamAction::LIKED : StreamAction::BOOSTED
				);
				$like ? $this->likes->delete($actor, $postId) : $this->boosts->delete($actor, $postId);
				if ($wasActive) {
					$this->recommendationSignals->recordAction($actor, $post, $like ? 'unlike' : 'unboost');
				}
			} catch (Throwable $e) {
				$this->logger->notice('Undo from a Bluesky app failed', ['exception' => $e]);
			}
		}
		$like ? $this->interactions->unlike($record->localId) : $this->interactions->unrepost($record->localId);
	}

	/**
	 * A block an app makes: a block here, and a public record as on
	 * Bluesky, whether or not the person publishes the blocks they make here.
	 *
	 * @throws XrpcException
	 */
	private function block(Person $actor, array $record): StoredRecord {
		$did = (string)($record['subject'] ?? '');
		if (!Syntax::isDid($did)) {
			throw XrpcException::invalidRequest('A block names a DID');
		}
		try {
			$localId = $this->local->actorId($did);
			$target = $this->cacheActors->getFromId($localId !== '' ? $localId : BlueskyIds::actorId($did));
			$this->relationships->block($actor, $target);
		} catch (Throwable $e) {
			throw XrpcException::invalidRequest('Could not block: ' . $e->getMessage());
		}
		$this->blocks->published($actor, $target, $did);

		return $this->recordOf(BlueskyBlocks::localId($actor->getId(), $target->getId()), BlueskyBlocks::COLLECTION, 'Blocking that account writes no Bluesky record');
	}

	/**
	 * A list block an app makes: a subscription to the shared block list
	 * here, which blocks every account on it as the AppView lists them
	 * (`ModerationListService`), and its record kept as on Bluesky.
	 *
	 * @throws XrpcException
	 */
	private function blockList(Person $actor, array $record): StoredRecord {
		$uri = (string)($record['subject'] ?? '');
		$list = Syntax::parseAtUri($uri);
		if ($list === null || $list['collection'] !== BlueskyLists::LIST || $list['rkey'] === '') {
			throw XrpcException::invalidRequest('A list block names a list');
		}
		if ($this->subscribedKind($actor, $uri) !== ActorRelation::TYPE_BLOCK) {
			try {
				$this->moderationLists->subscribe($actor, $uri, ActorRelation::TYPE_BLOCK);
			} catch (InvalidActionException $e) {
				throw XrpcException::invalidRequest('Could not block that list: ' . $e->getMessage());
			}
		}
		try {
			$this->listBlocks->published($actor, $uri);
		} catch (AtprotoException $e) {
			throw XrpcException::invalidRequest('Could not block that list: ' . $e->getMessage());
		}

		return $this->recordOf(BlueskyModerationLists::localId($actor, $uri), BlueskyModerationLists::LISTBLOCK, 'Blocking that list writes no Bluesky record');
	}

	/**
	 * A list block an app takes back: the subscription here ends, which
	 * withdraws the record; a record this server did not write is only deleted.
	 */
	private function unblockList(ClientSession $session, Person $actor, StoredRecord $record): void {
		$uri = (string)($record->value()['subject'] ?? '');
		if ($uri !== '' && $this->subscribedKind($actor, $uri) === ActorRelation::TYPE_BLOCK) {
			$this->moderationLists->unsubscribe($actor, $uri);
		}
		if ($this->repositories->getRecord($session->identity->did, $record->collection, $record->rkey) !== null) {
			$this->writeRaw($session, RepoWrite::delete($record->collection, $record->rkey));
		}
	}

	/** How the person subscribes to a shared list: mute, block, or '' for not. */
	private function subscribedKind(Person $actor, string $uri): string {
		foreach ($this->moderationLists->list($actor->getUserId()) as $list) {
			if ($list['uri'] === $uri) {
				return $list['kind'];
			}
		}

		return '';
	}

	/**
	 * A published block an app takes back: unblocked here, which withdraws
	 * the record; a record this server did not write is only deleted.
	 */
	private function unblock(ClientSession $session, Person $actor, StoredRecord $record): void {
		$did = (string)($record->value()['subject'] ?? '');
		try {
			$localId = $this->local->actorId($did);
			$this->relationships->unblock($actor, $this->cacheActors->getFromId($localId !== '' ? $localId : BlueskyIds::actorId($did)));
		} catch (Throwable $e) {
			$this->logger->notice('Unblock from a Bluesky app failed', ['exception' => $e]);
		}
		if ($this->repositories->getRecord($session->identity->did, $record->collection, $record->rkey) !== null) {
			$this->writeRaw($session, RepoWrite::delete($record->collection, $record->rkey));
		}
	}

	private function unfollow(Person $actor, StoredRecord $record): void {
		$did = (string)($record->value()['subject'] ?? '');
		try {
			$localId = $this->local->actorId($did);
			$target = $this->cacheActors->getFromId($localId !== '' ? $localId : BlueskyIds::actorId($did));
			$this->follows->unfollowAccount($actor, $target->getAccount());
		} catch (Throwable $e) {
			$this->logger->notice('Unfollow from a Bluesky app failed', ['exception' => $e]);
		}
		$this->publisher->removeRecord(RecordMapper::FOLLOW, $record->localId);
	}

	/**
	 * The Social post an `at://` URI names, stored first when it is a
	 * Bluesky post not read here yet.
	 *
	 * @throws XrpcException
	 */
	private function knownPost(string $uri, bool $fetch = true): string {
		$postId = $this->local->postId($uri);
		if ($postId === '') {
			throw XrpcException::invalidRequest('Not a post: ' . $uri);
		}
		if (BlueskyIds::isPostId($postId) && $fetch && !$this->postStore->isKnown($postId)) {
			$this->postStore->storeByUri($uri);
			if (!$this->postStore->isKnown($postId)) {
				throw XrpcException::invalidRequest('That post cannot be read here');
			}
		}

		return $postId;
	}

	/**
	 * Stores the Bluesky posts a record refers to before the repository lock is
	 * taken, so the batch does not wait on the AppView. What cannot be read is
	 * refused by the write itself.
	 */
	private function fetchNamedPosts(string $collection, mixed $record): void {
		if (!is_array($record)) {
			return;
		}
		$embed = is_array($record['embed'] ?? null) ? $record['embed'] : [];
		$uris = match ($collection) {
			RecordMapper::POST => [
				$record['reply']['parent']['uri'] ?? null,
				$embed['record']['record']['uri'] ?? $embed['record']['uri'] ?? null,
			],
			RecordMapper::LIKE, RecordMapper::REPOST => [$record['subject']['uri'] ?? null],
			default => [],
		};
		foreach ($uris as $uri) {
			if (!is_string($uri) || (Syntax::parseAtUri($uri)['collection'] ?? '') !== RecordMapper::POST) {
				continue;
			}
			try {
				$this->knownPost($uri);
			} catch (Throwable $e) {
				$this->logger->debug('A post a Bluesky app named was not read ahead of its write', ['uri' => $uri, 'exception' => $e]);
			}
		}
	}

	/** Whether a write failed because its post was kept for a moderator. */
	private static function isHeld(Throwable $e): bool {
		return $e instanceof XrpcException && str_starts_with($e->getMessage(), self::HELD);
	}

	/** @return list<string> */
	/**
	 * The languages a post record names, as the post's own language is kept
	 * (`Stream::normalizeLanguage()`), so that one is found among them.
	 *
	 * @return list<string>
	 */
	private static function langs(array $record): array {
		$langs = [];
		foreach (is_array($record['langs'] ?? null) ? $record['langs'] : [] as $lang) {
			$normalized = is_string($lang) ? Stream::normalizeLanguage($lang) : '';
			if ($normalized !== '' && !in_array($normalized, $langs, true)) {
				$langs[] = $normalized;
			}
		}

		return array_slice($langs, 0, RecordMapper::MAX_LANGS);
	}

	private static function selfLabels(array $record): array {
		$container = $record['labels'] ?? null;
		if ($container === null) {
			return [];
		}
		if (!is_array($container)
			|| ($container['$type'] ?? '') !== 'com.atproto.label.defs#selfLabels'
			|| !is_array($container['values'] ?? null)
			|| !array_is_list($container['values'])) {
			throw XrpcException::invalidRequest('Post labels must be a list');
		}
		$result = [];
		foreach ($container['values'] as $label) {
			if (!is_array($label) || !is_string($label['val'] ?? null)) {
				throw XrpcException::invalidRequest('A post self-label must have a string value');
			}
			$value = trim($label['val']);
			if ($value === '' || mb_strlen($value) > 128) {
				throw XrpcException::invalidRequest('A post self-label must contain 1 to 128 characters');
			}
			$result[] = $value;
		}

		return array_values(array_unique($result));
	}

	/** Images and galleries share the same owned-blob import for creates and edits. */
	private static function imagesFromEmbed(array $embed): array {
		$media = ($embed['$type'] ?? '') === 'app.bsky.embed.recordWithMedia'
			? (is_array($embed['media'] ?? null) ? $embed['media'] : [])
			: $embed;
		$type = $media['$type'] ?? '';
		if (!in_array($type, ['app.bsky.embed.images', 'app.bsky.embed.gallery'], true)) {
			return [];
		}
		$gallery = $type === 'app.bsky.embed.gallery';
		$images = $media[$gallery ? 'items' : 'images'] ?? null;
		$limit = $gallery ? PictureService::MAX_PER_POST : PictureService::MAX_PER_IMAGES_EMBED;
		if (!is_array($images) || !array_is_list($images) || count($images) > $limit) {
			throw XrpcException::invalidRequest('This image embed must be a list of at most ' . $limit . ' images');
		}
		foreach ($images as $image) {
			if (!is_array($image) || !is_array($image['image'] ?? null) || !is_string($image['alt'] ?? null)) {
				throw XrpcException::invalidRequest('Each image must name an uploaded blob and its alt text');
			}
			if ($gallery && ($image['$type'] ?? 'app.bsky.embed.gallery#image') !== 'app.bsky.embed.gallery#image') {
				throw XrpcException::invalidRequest('Unsupported gallery item');
			}
			if ($gallery) {
				$ratio = $image['aspectRatio'] ?? null;
				if (!is_array($ratio) || !is_int($ratio['width'] ?? null) || !is_int($ratio['height'] ?? null)
					|| $ratio['width'] < 1 || $ratio['height'] < 1) {
					throw XrpcException::invalidRequest('A gallery image must have a positive aspect ratio');
				}
			}
		}

		return $images;
	}

	/**
	 * The uploads a post's pictures name, in order, with their alt text.
	 *
	 * @return Document[]
	 * @throws XrpcException
	 */
	private function pictures(ClientSession $session, array $images): array {
		$documents = [];
		foreach ($images as $image) {
			$documents[] = $this->uploaded($session, self::blobCid(is_array($image['image'] ?? null) ? $image['image'] : []), (string)($image['alt'] ?? ''));
		}

		return $documents;
	}

	/**
	 * The stored upload a blob reference names, with its alt text.
	 *
	 * @throws XrpcException
	 */
	private function uploaded(ClientSession $session, string $cid, string $alt): Document {
		$blob = $cid === '' ? null : $this->blobs->get($session->identity->did, $cid);
		if ($blob === null) {
			throw self::blobNotFound($cid);
		}
		try {
			$document = $this->documents->getDocumentById($blob->documentId);
		} catch (Throwable) {
			throw XrpcException::invalidRequest('A file is gone: ' . $cid);
		}
		if ($document->getAccount() !== $this->actor($session)->getPreferredUsername()) {
			throw XrpcException::invalidRequest('A post can only use the signed-in account\'s own uploads');
		}
		$alt = mb_substr(trim($alt), 0, 1500);
		if ($document->getDescription() !== $alt) {
			$document->setDescription($alt);
			$this->documents->updateDescription($document);
		}

		return $document;
	}

	/**
	 * The video of a post's embed, alone or beside a quote, or null.
	 */
	private static function videoEmbedOf(array $embed): ?array {
		$type = (string)($embed['$type'] ?? '');
		if ($type === 'app.bsky.embed.recordWithMedia') {
			$embed = is_array($embed['media'] ?? null) ? $embed['media'] : [];
			$type = (string)($embed['$type'] ?? '');
		}

		return $type === 'app.bsky.embed.video' && is_array($embed['video'] ?? null) ? $embed : null;
	}

	/**
	 * The text with every link as its whole address: an app shortens a link
	 * it shows (`example.com/a-long-pa…`) and keeps the address in the facet,
	 * and Social links what the text says.
	 */
	public static function fullText(string $text, mixed $facets): string {
		$links = [];
		foreach (is_array($facets) ? $facets : [] as $facet) {
			foreach (is_array($facet['features'] ?? null) ? $facet['features'] : [] as $feature) {
				if (($feature['$type'] ?? '') === 'app.bsky.richtext.facet#link' && is_string($feature['uri'] ?? null) && preg_match('#^https?://#i', $feature['uri']) === 1) {
					$start = (int)($facet['index']['byteStart'] ?? -1);
					$end = (int)($facet['index']['byteEnd'] ?? -1);
					if ($start >= 0 && $end > $start && $end <= strlen($text)) {
						$links[] = [$start, $end, $feature['uri']];
					}
				}
			}
		}
		usort($links, static fn (array $a, array $b): int => $b[0] <=> $a[0]);
		$last = PHP_INT_MAX;
		foreach ($links as [$start, $end, $uri]) {
			if ($end > $last) {
				continue;
			}
			$text = substr($text, 0, $start) . $uri . substr($text, $end);
			$last = $start;
		}

		return $text;
	}

	/**
	 * @throws XrpcException $missing when there is no such record
	 */
	private function recordOf(string $localId, string $collection, string $missing = 'That is not something that goes to Bluesky'): StoredRecord {
		foreach ($this->repositories->getRecordsByLocalId($localId) as $record) {
			if ($record->collection === $collection) {
				return $record;
			}
		}

		throw new XrpcException(400, 'InvalidRequest', $missing);
	}

	/**
	 * A record from an app as the repository models it (links, bytes, empty
	 * maps), refused when it holds what a repository cannot: a float, a bad
	 * link or bytes, text that is not UTF-8, nesting too deep.
	 *
	 * @throws XrpcException
	 */
	private static function lexRecord(array $value): array {
		try {
			$record = DagCbor::fromLexJson($value);
			DagCbor::encode($record);
		} catch (InvalidArgumentException $e) {
			throw XrpcException::invalidRequest('The record cannot be stored: ' . $e->getMessage());
		}

		return is_array($record) ? $record : get_object_vars($record);
	}

	/**
	 * A record kept as the app wrote it: made, or replaced under its key.
	 *
	 * @throws XrpcException
	 */
	private function keep(ClientSession $session, string $collection, string $rkey, array $record, bool $replace = true, ?string $swapCommit = null, ?bool $validate = null): StoredRecord {
		$record = self::lexRecord($record);
		$did = $session->identity->did;
		if (in_array($collection, self::GATES, true)) {
			$gated = Syntax::parseAtUri((string)($record['post'] ?? ''));
			if ($gated === null || $gated['authority'] !== $did || $gated['collection'] !== RecordMapper::POST || ($rkey !== '' && $rkey !== $gated['rkey'])) {
				throw XrpcException::invalidRequest('A gate is kept under the key of one of the account\'s own posts');
			}
			$rkey = $gated['rkey'];
		}
		$rkey = $rkey !== '' ? $rkey : Tid::next();
		if (!Mst::isValidKey($collection . '/' . $rkey)) {
			throw XrpcException::invalidRequest('The record path is not valid');
		}
		if ($collection === ProfileLinks::COLLECTION && !Tid::isValid($rkey)) {
			throw XrpcException::invalidRequest('A profile link record key must be a TID');
		}
		if (($record['$type'] ?? $collection) !== $collection) {
			throw XrpcException::invalidRequest('The record is not of its collection');
		}
		$record['$type'] = $collection;
		$was = $this->repositories->getRecord($did, $collection, $rkey);
		if (!$replace && $was !== null) {
			throw XrpcException::invalidRequest('A record already exists at ' . $collection . '/' . $rkey);
		}
		$adds = [$was === null ? 1 : 0, strlen(DagCbor::encode($record)) - strlen($was?->bytes ?? '')];
		if (self::isOpaque($collection)) {
			$this->quota->assertRoom($did, ...$adds);
		} else {
			$this->quota->assertRoomForKept($did, ...$adds);
		}
		// a record replaced stands for what it stood for before
		$write = !$replace || $was === null
			? RepoWrite::create($collection, $record, '', $rkey)
			: RepoWrite::update($collection, $rkey, $record, $was->localId);
		$this->writeRaw($session, $write->withValidation(self::validationFor($collection, $validate)), $swapCommit);

		$kept = $this->repositories->getRecord($did, $collection, $rkey)
			?? throw new XrpcException(500, 'InternalServerError', 'The record was not written');
		$this->listChanged($session, $kept, false);

		return $kept;
	}

	/**
	 * A list or a list item the app wrote or deleted, followed in the
	 * person's lists here. The record is the app's either way, so a failure
	 * here is logged and not the app's.
	 */
	private function listChanged(ClientSession $session, StoredRecord $record, bool $deleted): void {
		if (!in_array($record->collection, [BlueskyLists::LIST, BlueskyLists::ITEM], true)) {
			return;
		}
		try {
			$owner = $this->actor($session);
			match (true) {
				$deleted => $this->listImport->deleted($owner, $record),
				$record->collection === BlueskyLists::LIST => $this->listImport->listWritten($owner, $record),
				default => $this->listImport->itemWritten($owner, $record),
			};
		} catch (Throwable $e) {
			$this->logger->warning('A list from a Bluesky app not followed here', ['record' => $record->uri(), 'exception' => $e]);
		}
	}

	/**
	 * Who may send direct messages, as an app chose it: the setting here,
	 * and the record it wrote.
	 *
	 * @throws XrpcException
	 */
	private function declared(ClientSession $session, string $rkey, array $record): StoredRecord {
		$this->declaration->fromApp($session, $rkey, $record);

		return $this->repositories->getRecord($session->identity->did, ChatDeclaration::COLLECTION, RecordMapper::PROFILE_RKEY)
			?? throw new XrpcException(500, 'InternalServerError', 'The record was not written');
	}

	/**
	 * @throws XrpcException
	 */
	private function writeRaw(ClientSession $session, RepoWrite $write, ?string $swapCommit = null): void {
		if ($swapCommit !== null && $this->repositories->batchActive()) {
			throw XrpcException::invalidRequest('Conditional record creation cannot be nested inside another repository batch');
		}
		try {
			$this->repositories->write($session->identity->did, $this->identities->signingKey($session->identity), [$write], $swapCommit);
		} catch (InvalidSwapException $e) {
			throw new XrpcException(400, 'InvalidSwap', $e->getMessage());
		} catch (BlobNotFoundException $e) {
			throw new XrpcException(400, 'BlobNotFound', $e->getMessage());
		} catch (AtprotoException $e) {
			throw XrpcException::invalidRequest($e->getMessage());
		}
	}

	private function created(ClientSession $session, StoredRecord $record, ?bool $validate = null): array {
		return ['uri' => $record->uri(), 'cid' => $record->cid->toString(), 'commit' => $this->commit($session), 'validationStatus' => $this->validationStatus($record, $validate)];
	}

	/**
	 * The validation a write gets. Records Social reads (lists, starter packs,
	 * gates, profile links) are always schema-checked; an app's `validate: false`
	 * applies only to opaque collections, which the opaque quota bounds.
	 */
	private static function validationFor(string $collection, ?bool $validate): ?bool {
		return $validate === false && in_array($collection, self::KEPT_AS_WRITTEN, true) ? null : $validate;
	}

	private function validationStatus(StoredRecord $record, ?bool $validate): string {
		$validate = self::validationFor($record->collection, $validate);

		return $validate !== false && $this->lexicon->hasRecordSchema($record->collection) ? 'valid' : 'unknown';
	}

	private function commit(ClientSession $session): array {
		$head = $this->repositories->getHead($session->identity->did);

		return $head === null ? [] : ['cid' => $head->commitCid, 'rev' => $head->rev];
	}

	/**
	 * @throws XrpcException
	 */
	private function assertOwnRepo(ClientSession $session, array $body): void {
		$repo = strtolower((string)($body['repo'] ?? ''));
		if ($repo !== $session->identity->did && $repo !== $session->identity->handle) {
			throw new XrpcException(403, 'InvalidRequest', 'You can only write to your own repository');
		}
		if (array_key_exists('validate', $body) && !is_bool($body['validate'])) {
			throw XrpcException::invalidRequest('validate must be a boolean');
		}
	}

	private function actor(ClientSession $session): Person {
		return $this->accounts->getActorFromUserId($session->userId);
	}

	private function unsupported(string $collection): XrpcException {
		return XrpcException::invalidRequest('This server does not write ' . $collection . ' records');
	}
}
