<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service\Thread;

use OCA\Social\Atproto\Reader\BlueskyIds;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Exceptions\StreamNotFoundException;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Service\CurlService;
use OCA\Social\Service\HttpUrl;
use OCA\Social\Service\StreamQueueService;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * A conversation on the fediverse, each post not held here fetched from its
 * own server (`StreamQueueService::fetchNow()`). Where the post names a
 * `context` collection — the whole conversation, which Mastodon 4.5 serves
 * (FEP-7888) — its first pages are read, which also finds replies deeper
 * than the climb below reaches. Otherwise, or when that collection cannot
 * be read, the post's `replies` collection, page by page, and the replies of
 * those a few levels deep. What a server does not list is not found.
 */
class ActivityPubThreadSource implements ThreadSource {
	private const DEPTH = 3;
	private const VISIBLE_TIMEOUT = 3;
	/** the most collection pages read for one post */
	private const PAGES = 4;
	/** Bound traversal even when every linked post is already local. */
	private const MAX_ITEMS = 150;
	private bool $readIncomplete = false;

	public function __construct(
		private StreamRequest $streams,
		private CurlService $curl,
		private StreamQueueService $queue,
		private LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function supports(Stream $post): bool {
		return !$post->isLocal() && !BlueskyIds::isPostId($post->getId())
			&& (self::repliesOf($post) !== null || self::contextOf($post) !== null);
	}

	#[\Override]
	public function fill(Stream $post, int $budget): int {
		$this->readIncomplete = false;
		return $this->fillWithin($post, $budget, self::DEPTH, null);
	}

	/** Read direct replies for an open thread within one shared network budget. */
	public function fillVisible(Stream $post, int $budget): int {
		$this->readIncomplete = false;
		return $this->fillWithin($post, min(20, $budget), 1, hrtime(true) + self::VISIBLE_TIMEOUT * 1_000_000_000);
	}

	/** A failed collection or reply fetch must not be cached as a complete read. */
	public function hasReadFailures(): bool {
		return $this->readIncomplete;
	}

	private function fillWithin(Stream $post, int $budget, int $depthLimit, ?int $deadline): int {
		if ($budget <= 0) {
			return 0;
		}

		$context = self::contextOf($post);
		$visited = [$post->getId() => true];
		$stored = 0;
		$attempts = 0;
		$level = [$post];
		// A context lookup does not consume a level of the reply tree.
		for ($depth = $context === null ? 0 : -1; $depth < $depthLimit && $level !== []; $depth++) {
			$next = [];
			foreach ($level as $parent) {
				$collection = $context ?? self::repliesOf($parent);
				$ids = $this->collectionIds($collection, $parent, $deadline, $context === null);
				foreach ($ids as $id) {
					if (isset($visited[$id])) {
						continue;
					}
					if (count($visited) > self::MAX_ITEMS) {
						return $stored;
					}
					$visited[$id] = true;
					if ($deadline !== null && self::remaining($deadline) < 1) {
						$this->readIncomplete = true;
						return $stored;
					}
					$reply = $this->known($id);
					if ($reply === null) {
						$attempts++;
						$reply = $this->fetch($id, $deadline);
						if ($reply !== null) {
							$stored++;
						}
						if ($attempts >= $budget) {
							return $stored;
						}
					}
					if ($context === null && $reply !== null) {
						$next[] = $reply;
					}
				}
				if ($context !== null) {
					if ($ids->getReturn()) {
						return $stored;
					}
					// Some servers use a non-dereferenceable conversation ID.
					$context = null;
					$next[] = $post;
				}
			}
			$level = $next;
		}

		return $stored;
	}

	/**
	 * Yield unique references on demand so the final item in the budget
	 * never triggers a request for the next page.
	 *
	 * @return \Generator<int, string, mixed, bool> false for a non-collection context
	 */
	private function collectionIds(string|array|null $collection, Stream $post, ?int $deadline, bool $required): \Generator {
		$ids = [];
		$seen = [];
		$base = $post->getId();
		for ($page = 0; $collection !== null && $page < self::PAGES;) {
			if (is_array($collection) && !array_key_exists('orderedItems', $collection) && !array_key_exists('items', $collection)) {
				$reference = $collection['first'] ?? $collection['next'] ?? $collection['id'] ?? $collection['@id'] ?? $collection['href'] ?? $collection['url'] ?? null;
				$collection = self::collectionReference($reference, $base);
				continue;
			}
			if (is_string($collection)) {
				if ($deadline !== null && self::remaining($deadline) < 1) {
					$this->readIncomplete = true;
					break;
				}
				if (isset($seen[$collection])) {
					break;
				}
				$seen[$collection] = true;
				$base = $collection;
				try {
					$collection = $deadline === null
						? $this->curl->retrieveObject($collection)
						: $this->curl->retrieveObject($collection, true, self::remaining($deadline));
				} catch (Throwable $e) {
					$this->logger->info('A collection of a conversation was not read', ['post' => $post->getId(), 'exception' => $e]);
					if ($page === 0 && !$required) {
						return false;
					}
					$this->readIncomplete = true;
					break;
				}
				if ($page === 0 && !$required && !self::isCollection($collection)) {
					return false;
				}
			}
			$items = $collection['orderedItems'] ?? $collection['items'] ?? [];
			foreach (is_array($items) ? $items : [] as $item) {
				$id = self::idOf($item, $base);
				if ($id !== '' && !isset($ids[$id])) {
					$ids[$id] = true;
					yield $id;
					if (count($ids) >= self::MAX_ITEMS) {
						return true;
					}
				}
			}
			$page++;
			$next = array_key_exists('orderedItems', $collection) || array_key_exists('items', $collection)
				? ($collection['next'] ?? null)
				: ($collection['first'] ?? $collection['next'] ?? null);
			$collection = self::collectionReference($next, $base);
		}

		return true;
	}

	/**
	 * A collection item's id: the item itself, the object a Create wraps, or an
	 * object's `id`; relative references resolve against the page they came from.
	 */
	private static function idOf(mixed $item, string $base = ''): string {
		if (is_array($item)) {
			$id = $item['id'] ?? '';
			$type = $item['type'] ?? '';
			if ($type === 'Create' || $type === 'Announce') {
				$object = $item['object'] ?? null;
				$objectId = is_array($object) ? ($object['id'] ?? $object['@id'] ?? '') : $object;
				if (is_string($objectId) && $objectId !== '') {
					$id = $objectId;
				}
			}
			$id = is_string($id) ? $id : '';
		} else {
			$id = is_string($item) ? $item : '';
		}

		return HttpUrl::resolve($id, $base);
	}

	/** A page link or an embedded collection page; malformed references are ignored. */
	private static function collectionReference(mixed $reference, string $base = ''): string|array|null {
		if (is_array($reference)) {
			if (array_key_exists('orderedItems', $reference) || array_key_exists('items', $reference)) {
				return $reference;
			}
			$reference = $reference['id'] ?? $reference['@id'] ?? $reference['href'] ?? $reference['url'] ?? null;
		}

		$url = HttpUrl::resolve(is_string($reference) ? $reference : '', $base);

		return preg_match('#^https?://#i', $url) === 1 ? $url : null;
	}

	private function known(string $id): ?Stream {
		try {
			return $this->streams->getStreamById($id);
		} catch (StreamNotFoundException) {
			return null;
		}
	}

	private function fetch(string $id, ?int $deadline = null): ?Stream {
		try {
			if ($deadline === null) {
				$this->queue->fetchNow($id);
			} else {
				$this->queue->fetchNow($id, self::remaining($deadline));
			}

			return $this->streams->getStreamById($id);
		} catch (Throwable $e) {
			$this->readIncomplete = true;
			$this->logger->info('A reply was not fetched', ['id' => $id, 'exception' => $e]);

			return null;
		}
	}

	private static function remaining(int $deadline): int {
		return (int)floor(max(0, $deadline - hrtime(true)) / 1_000_000_000);
	}

	/**
	 * Whether a fetched document is a collection or one of its pages: a
	 * `context` may name a conversation object that is not one.
	 *
	 * @param array<mixed> $document
	 */
	private static function isCollection(array $document): bool {
		$type = $document['type'] ?? '';
		$types = is_array($type) ? $type : [$type];

		return array_intersect(['Collection', 'OrderedCollection', 'CollectionPage', 'OrderedCollectionPage'], $types) !== [];
	}

	/**
	 * The post's `context` as its server described it, when it is an address
	 * that may be a collection of the conversation, or that collection
	 * inline. A tag URI or another non-http id names a conversation nothing
	 * serves.
	 */
	private static function contextOf(Stream $post): string|array|null {
		$source = json_decode($post->getSource(), true);
		$context = is_array($source) ? ($source['context'] ?? null) : null;
		if (is_array($context)) {
			if (self::isCollection($context) && (array_key_exists('first', $context)
				|| array_key_exists('items', $context) || array_key_exists('orderedItems', $context))) {
				return $context;
			}
			$context = $context['id'] ?? $context['@id'] ?? $context['href'] ?? $context['url'] ?? null;
		}

		$url = is_string($context) ? HttpUrl::resolve($context, $post->getId()) : '';

		return preg_match('#^https?://#i', $url) === 1 ? $url : null;
	}

	/**
	 * The post's `replies` collection as its own server described it: an
	 * address, or the collection inline.
	 */
	private static function repliesOf(Stream $post): string|array|null {
		$source = json_decode($post->getSource(), true);
		$replies = is_array($source) ? ($source['replies'] ?? null) : null;
		if (is_string($replies)) {
			$url = HttpUrl::resolve($replies, $post->getId());

			return preg_match('#^https?://#i', $url) === 1 ? $url : null;
		}

		return is_array($replies) ? $replies : null;
	}
}
