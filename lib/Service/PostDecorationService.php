<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\Atproto\Chat\ChatStore;
use OCA\Social\Db\AtprotoChatMessageRequest;
use OCA\Social\Db\MediaTagsRequest;
use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\Details;

/**
 * What a client is shown on a post that is not part of the stored post: its
 * link preview, its place, its reaction bar, the people named in its photos
 * and, on a video posted here, how many times it was watched. Every route
 * serving posts to a client calls `decorate()`, with one query per kind for
 * the whole list; nothing federated does. Depends on nothing that depends on
 * `StreamService` or `MediaTagService`, which both call it.
 */
class PostDecorationService {
	public function __construct(
		private LinkPreviewService $linkPreviewService,
		private PlaceService $placeService,
		private ReactionSummaryService $reactionSummaryService,
		private MediaTagsRequest $mediaTagsRequest,
		private CacheActorService $cacheActorService,
		private RemoteFetchQueue $remoteFetchQueue,
		private ?VideoViewService $videoViewService = null,
		private ?RemoteEmojiService $remoteEmojiService = null,
		private ?AtprotoChatMessageRequest $chatMessages = null,
		private ?DurableCache $durableCache = null,
	) {
	}

	/**
	 * @param Stream[] $posts
	 * @param string $viewerId the reader's actor id, which marks their own
	 *                         reactions as `me`; '' for an anonymous reader
	 */
	public function decorate(array $posts, string $viewerId = ''): void {
		if ($posts === []) {
			return;
		}

		$this->linkPreviewService->attachCards($posts);
		$this->placeService->attachPlaces($posts);
		$this->reactionSummaryService->attachReactions($posts, $viewerId);
		$this->attachTaggedPeople($posts);
		$this->videoViewService?->attach($posts);
		$this->prefetchEmojis($posts);
		$this->attachNativeChatDelivery($posts, $viewerId);
		Stream::prefetchReferences($posts);
	}

	/** A native chat's delivery acknowledgement is only shown to its author. */
	private function attachNativeChatDelivery(array $posts, string $viewerId): void {
		if ($viewerId === '' || $this->chatMessages === null || $this->durableCache === null) {
			return;
		}
		$own = [];
		foreach ($posts as $post) {
			if ($post->isLocal() && $post->getVisibility() === Stream::TYPE_DIRECT
				&& $post->getAttributedTo() === $viewerId && $post->getDetailInt(Details::NATIVE_CHAT) === 1) {
				$own[$post->getId()] = $post;
			}
		}
		if ($own === []) {
			return;
		}
		$sent = array_fill_keys($this->chatMessages->sentNoteIds(array_keys($own)), true);
		$pending = array_diff_key($own, $sent);
		$failed = $pending === [] ? [] : $this->durableCache->getSharedMany(ChatStore::FAILED, array_keys($pending));
		foreach ($own as $id => $post) {
			$status = isset($sent[$id]) ? 'sent' : null;
			if ($status === null && ($failed[$id] ?? null) === true) {
				$status = 'failed';
			}
			if ($status === null && $post->getPublishedTime() > time() - ChatStore::ATTEMPT_KEPT) {
				$status = 'queued';
			}
			$post->setBlueskyChatDelivery($status);
		}
	}

	/**
	 * Reads the custom emoji of the page's remote posts, the posts they
	 * boost and their authors in one query, for the entities to take their
	 * served copies from (`ACore::servedEmojis()`).
	 *
	 * @param Stream[] $posts
	 */
	private function prefetchEmojis(array $posts): void {
		if ($this->remoteEmojiService === null) {
			return;
		}

		$objects = [];
		foreach ($posts as $post) {
			$related = [$post, $post->getActor()];
			$boosted = $post->getObject();
			if ($boosted instanceof Stream) {
				$related[] = $boosted;
				$related[] = $boosted->getActor();
			}
			foreach ($related as $object) {
				if (($object instanceof Stream || $object instanceof Person) && !$object->isLocal() && $object->getEmojis() !== []) {
					$objects[] = [$object->getId(), $object->getEmojis()];
				}
			}
		}

		$this->remoteEmojiService->prefetch($objects);
	}

	/**
	 * The people named in each post's photos, for the client (on the wire they
	 * are `Mention` tags). Read from the actor cache only, in one query;
	 * somebody not cached is left out and fetched in the background
	 * (`RemoteFetchQueue`) for the next page.
	 *
	 * @param Stream[] $posts
	 */
	private function attachTaggedPeople(array $posts): void {
		$nids = [];
		foreach ($posts as $post) {
			if ($post->getNid() > 0) {
				$nids[] = (string)$post->getNid();
			}
		}

		$tags = $this->mediaTagsRequest->forStreams($nids);
		if ($tags === []) {
			return;
		}

		$wanted = [];
		foreach ($posts as $post) {
			foreach ($tags[$post->getNid()] ?? [] as $actorId) {
				$wanted[$actorId] = $actorId;
			}
		}

		$people = $this->cacheActorService->getCachedFromIds(array_values($wanted));
		foreach ($people as $person) {
			$person->setExportFormat(ACore::FORMAT_LOCAL);
		}
		$this->remoteFetchQueue->resolveActors(array_values(array_diff_key($wanted, $people)));

		foreach ($posts as $post) {
			$named = [];
			foreach ($tags[$post->getNid()] ?? [] as $actorId) {
				if (isset($people[$actorId])) {
					$named[] = $people[$actorId];
				}
			}
			$post->setTaggedPeople($named);
		}
	}
}
