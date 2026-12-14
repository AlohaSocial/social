<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Interfaces\Activity;

use Exception;
use OCA\Social\AP;
use OCA\Social\Db\ActionsRequest;
use OCA\Social\Db\CacheActorsRequest;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Exceptions\ActionDoesNotExistException;
use OCA\Social\Exceptions\CacheActorDoesNotExistException;
use OCA\Social\Exceptions\InvalidOriginException;
use OCA\Social\Exceptions\StreamNotFoundException;
use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Like;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\CurlService;
use OCA\Social\Service\PinService;
use OCA\Social\Service\SignatureService;
use OCA\Social\Service\StreamQueueService;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * A remote account pinning and unpinning its own posts: `Add`/`Remove` with
 * the actor's `featured` collection as `target` (Mastodon sends `object` as a
 * bare URI). Stored as a `Pin` row like a local pin, so `PinService` reads
 * both alike.
 */
class FeaturedCollection {
	/**
	 * A remote may pin whatever it likes in its own collection, and each pin is
	 * a row we write on its say-so. Mastodon's own ceiling is five; this leaves
	 * room for peers that are more generous without letting the table be filled
	 * from outside.
	 */
	public const MAX_REMOTE_PINS = 20;

	/**
	 * How many pinned posts one refresh fetches from the actor's server, for
	 * a collection that lists them by id only (GoToSocial). The rest are
	 * fetched by the next refreshes.
	 */
	public const MAX_FETCHED_PER_REFRESH = 5;

	/** How long one of those fetches may take, in seconds. */
	private const FETCH_TIMEOUT = 10;

	/** What the running refresh may still fetch. */
	private int $fetchBudget = 0;

	public function __construct(
		private CacheActorsRequest $cacheActorsRequest,
		private StreamRequest $streamRequest,
		private ActionsRequest $actionsRequest,
		private LoggerInterface $logger,
		private ?CurlService $curlService = null,
		private ?ContainerInterface $container = null,
	) {
	}

	/**
	 * Resolved when first needed, not injected: StreamQueueService needs
	 * CacheActorService, which reaches back here through the interfaces.
	 */
	private function streamQueue(): ?StreamQueueService {
		$service = $this->container?->get(StreamQueueService::class);

		return ($service instanceof StreamQueueService) ? $service : null;
	}

	/**
	 * Reads the actor's current `featured` collection and makes our pins
	 * match, so pins made before this instance saw the account show too.
	 * Posts not held yet are stored from embedded objects the actor wrote,
	 * or fetched from the actor's server where the collection names them by
	 * id only: up to `MAX_FETCHED_PER_REFRESH` a refresh, and none while that
	 * server is behind the fetch breaker. Runs in the background, from the
	 * actor detail refresh.
	 *
	 * @return int how many pins stand afterwards
	 */
	public function refresh(Person $actor): int {
		if ($actor->getFeatured() === '' || $this->curlService === null) {
			return 0;
		}
		$this->fetchBudget = self::MAX_FETCHED_PER_REFRESH;

		try {
			$collection = CurlService::servedAsActivityPub(
				$this->curlService->retrieveObject($actor->getFeatured()), $actor->getFeatured()
			);
			$items = $collection['orderedItems'] ?? $collection['items'] ?? null;
			if (!is_array($items) && is_string($collection['first'] ?? null)) {
				// a paged collection: the first page is the newest pins
				$page = CurlService::servedAsActivityPub(
					$this->curlService->retrieveObject($collection['first']), $collection['first']
				);
				$items = $page['orderedItems'] ?? $page['items'] ?? [];
			}
		} catch (Exception $e) {
			$this->logger->debug('could not read a featured collection', ['actor' => $actor->getId(), 'exception' => $e->getMessage()]);

			return -1;
		}
		if (!is_array($items)) {
			return -1;
		}

		$wanted = [];
		foreach (array_slice($items, 0, self::MAX_REMOTE_PINS) as $item) {
			$id = is_string($item) ? $item : (string)($item['id'] ?? '');
			if ($id === '') {
				continue;
			}
			if ($this->holdOrStore($actor, $id, is_array($item) ? $item : null)) {
				$wanted[$id] = true;
			}
		}

		return $this->match($actor, array_keys($wanted));
	}

	/**
	 * Makes a remote account's pins these posts, which are here: the pins
	 * that are not among them come down. What a Bluesky profile's
	 * `pinnedPost` names is kept the same way.
	 *
	 * @param string[] $postIds
	 * @return int how many pins stand afterwards
	 */
	public function match(Person $actor, array $postIds): int {
		$wanted = array_fill_keys($postIds, true);
		foreach ($this->actionsRequest->getActionsByActor($actor->getId(), PinService::TYPE) as $pin) {
			if (!isset($wanted[$pin->getObjectId()])) {
				$this->actionsRequest->deleteAction($actor->getId(), $pin->getObjectId(), PinService::TYPE);
			}
		}
		foreach (array_keys($wanted) as $postId) {
			$this->pin($actor, (string)$postId);
		}

		return count($wanted);
	}

	/**
	 * Whether the post is one this instance holds -- storing it first from the
	 * embedded object when the actor wrote it and it is not here yet, or
	 * fetching it when the collection only named it.
	 */
	private function holdOrStore(Person $actor, string $postId, ?array $embedded): bool {
		try {
			$post = $this->streamRequest->getStreamById($postId);

			return $post->getAttributedTo() === $actor->getId();
		} catch (StreamNotFoundException $e) {
		}

		if ($embedded === null) {
			return $this->fetch($actor, $postId);
		}

		if (($embedded['type'] ?? '') !== Note::TYPE
			|| (string)($embedded['attributedTo'] ?? '') !== $actor->getId()) {
			return false;
		}
		// an embedded post claims the actor's host as its origin, and the
		// origin check every stored object goes through holds it to that
		if (parse_url($postId, PHP_URL_HOST) !== parse_url($actor->getId(), PHP_URL_HOST)) {
			return false;
		}

		try {
			$object = AP::instance()->getItemFromData($embedded);
			$object->setOrigin(ConfigService::authorityOf($postId), SignatureService::ORIGIN_REQUEST, time());
			if ($object->getId() !== $postId || $object->getType() !== Note::TYPE) {
				return false;
			}
			AP::instance()->getInterfaceForItem($object)->save($object);

			return true;
		} catch (Exception $e) {
			$this->logger->debug('could not store a pinned post', ['post' => $postId, 'exception' => $e->getMessage()]);

			return false;
		}
	}

	/**
	 * Fetches a pinned post the collection names by id only, from the actor's
	 * own server, through the same fetch a thread's missing posts take
	 * (`StreamQueueService::fetchNow()`): only what that server answers, as a
	 * post, is stored. A fetch that fails spends the rest of the budget, as
	 * the remaining posts are on the same server.
	 */
	private function fetch(Person $actor, string $postId): bool {
		$streamQueue = ($this->fetchBudget > 0) ? $this->streamQueue() : null;
		if ($streamQueue === null
			|| parse_url($postId, PHP_URL_HOST) !== parse_url($actor->getId(), PHP_URL_HOST)) {
			return false;
		}
		$this->fetchBudget--;

		try {
			$streamQueue->fetchNow($postId, self::FETCH_TIMEOUT);
		} catch (Throwable $e) {
			$this->fetchBudget = 0;
			$this->logger->debug('could not fetch a pinned post', ['post' => $postId, 'exception' => $e->getMessage()]);

			return false;
		}

		try {
			return $this->streamRequest->getStreamById($postId)->getAttributedTo() === $actor->getId();
		} catch (StreamNotFoundException $e) {
			return false;
		}
	}

	/**
	 * @throws InvalidOriginException
	 */
	public function toggle(ACore $activity, bool $pinned): void {
		$activity->checkOrigin($activity->getActorId());

		$target = $activity->getTarget();
		if ($target === '') {
			// AS2 allows target to be absent; without one there is no way to
			// tell a pin from any other collection membership
			$this->logger->debug('a collection activity carries no target', [
				'type' => $activity->getType(), 'activity' => $activity->getId(),
			]);

			return;
		}

		try {
			$actor = $this->cacheActorsRequest->getFromId($activity->getActorId());
		} catch (CacheActorDoesNotExistException $e) {
			return;
		}

		// Add/Remove is also how featured hashtags and, on other
		// implementations, arbitrary collections are maintained. Only the
		// pinned-posts collection of the actor who sent it is ours to act on.
		if ($actor->getFeatured() === '' || $actor->getFeatured() !== $target) {
			$this->logger->debug('a collection activity targets a collection we do not track', [
				'type' => $activity->getType(), 'target' => $target, 'actor' => $actor->getId(),
			]);

			return;
		}

		$objectId = $activity->hasObject() ? $activity->getObject()->getId() : $activity->getObjectId();
		if ($objectId === '') {
			return;
		}

		try {
			$post = $this->streamRequest->getStreamById($objectId);
		} catch (StreamNotFoundException $e) {
			// nothing to show as pinned; the post will be pinned again the next
			// time the profile is read from `featured`
			$this->logger->notice('a pinned post is not known here', [
				'post' => $objectId, 'actor' => $actor->getId(),
			]);

			return;
		}

		if ($post->getAttributedTo() !== $actor->getId()) {
			$this->logger->notice('refusing to pin a post to an account that did not write it', [
				'post' => $post->getId(),
				'author' => $post->getAttributedTo(),
				'actor' => $actor->getId(),
			]);

			return;
		}

		if (!$pinned) {
			$this->actionsRequest->deleteAction($actor->getId(), $post->getId(), PinService::TYPE);

			return;
		}

		$this->pin($actor, $post->getId());
	}

	private function pin(Person $actor, string $postId): void {
		try {
			$this->actionsRequest->getAction($actor->getId(), $postId, PinService::TYPE);

			return; // already pinned
		} catch (ActionDoesNotExistException $e) {
		}

		$known = $this->actionsRequest->getActionsByActor($actor->getId(), PinService::TYPE);
		if (count($known) >= self::MAX_REMOTE_PINS) {
			$this->logger->notice('an account pins more posts than we keep', [
				'actor' => $actor->getId(), 'limit' => self::MAX_REMOTE_PINS,
			]);

			return;
		}

		$pin = new Like();
		$pin->setType(PinService::TYPE);
		// same shape as a local pin (PinService::pin): the row id has to name
		// the actor too, or two actors pinning the same post would collide
		$pin->setId($postId . '#pin/' . md5($actor->getId()));
		$pin->setActorId($actor->getId());
		$pin->setObjectId($postId);

		try {
			$this->actionsRequest->save($pin);
		} catch (Exception $e) {
			// a concurrent delivery of the same Add got there first
			$this->logger->debug('pin already stored', ['post' => $postId, 'exception' => $e]);
		}
	}
}
