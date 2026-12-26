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
	/** the most posts of a `context` collection looked at for one fill */
	private const CONTEXT_ITEMS = 150;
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
		$context = self::contextOf($post);
		if ($context !== null) {
			// the conversation lists what is held here too, which costs no fetch
			$ids = $this->collectionIds($context, $post, $deadline, self::CONTEXT_ITEMS, false);
			if ($ids !== null) {
				return $this->storeAll($ids, $budget, $deadline);
			}
		}

		$stored = 0;
		$level = [$post];
		for ($depth = 0; $depth < $depthLimit && $level !== [] && $stored < $budget; $depth++) {
			$next = [];
			foreach ($level as $parent) {
				foreach ($this->replyIds($parent, $deadline, $budget - $stored) as $id) {
					if ($stored >= $budget) {
						break 3;
					}
					if ($deadline !== null && self::remaining($deadline) < 1) {
						$this->readIncomplete = true;
						break 3;
					}
					$reply = $this->known($id) ?? $this->fetch($id, $deadline);
					if ($reply === null) {
						continue;
					}
					if ($reply['new']) {
						$stored++;
					}
					$next[] = $reply['post'];
				}
			}
			$level = $next;
		}

		return $stored;
	}

	/**
	 * Stores the posts of a conversation's collection that are not held here.
	 *
	 * @param list<string> $ids
	 */
	private function storeAll(array $ids, int $budget, ?int $deadline): int {
		$stored = 0;
		foreach ($ids as $id) {
			if ($stored >= $budget) {
				break;
			}
			if ($deadline !== null && self::remaining($deadline) < 1) {
				$this->readIncomplete = true;
				break;
			}
			if ($this->known($id) !== null) {
				continue;
			}
			if ($this->fetch($id, $deadline) !== null) {
				$stored++;
			}
		}

		return $stored;
	}

	/**
	 * The ids the post's `replies` collection lists, its first pages.
	 *
	 * @return list<string>
	 */
	private function replyIds(Stream $post, ?int $deadline = null, int $limit = 150): array {
		return $this->collectionIds(self::repliesOf($post), $post, $deadline, $limit, true) ?? [];
	}

	/**
	 * The ids a collection lists, its first pages.
	 *
	 * @param bool $required whether a collection that cannot be read makes the
	 *                       read incomplete; a `context` is not always one
	 *                       (Pleroma's and older servers' name a conversation
	 *                       nothing serves), and `replies` are then read instead
	 *
	 * @return ?list<string> null when the collection could not be read
	 */
	private function collectionIds(string|array|null $collection, Stream $post, ?int $deadline, int $limit, bool $required): ?array {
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
						return null;
					}
					$this->readIncomplete = true;
					break;
				}
				if ($page === 0 && !$required && !self::isCollection($collection)) {
					return null;
				}
			}
			$items = $collection['orderedItems'] ?? $collection['items'] ?? [];
			foreach (is_array($items) ? $items : [] as $item) {
				if (count($ids) >= $limit) {
					break 2;
				}
				$id = self::idOf($item, $base);
				if ($id !== '' && preg_match('#^https?://#i', $id) === 1) {
					$ids[] = $id;
				}
			}
			$page++;
			$next = array_key_exists('orderedItems', $collection) || array_key_exists('items', $collection)
				? ($collection['next'] ?? null)
				: ($collection['first'] ?? $collection['next'] ?? null);
			$collection = self::collectionReference($next, $base);
		}

		return array_values(array_unique($ids));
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

		return self::resolveUrl($id, $base);
	}

	/** A page link or an embedded collection page; malformed references are ignored. */
	private static function collectionReference(mixed $reference, string $base = ''): string|array|null {
		if (is_array($reference)) {
			if (array_key_exists('orderedItems', $reference) || array_key_exists('items', $reference)) {
				return $reference;
			}
			$reference = $reference['id'] ?? $reference['@id'] ?? $reference['href'] ?? $reference['url'] ?? null;
		}

		$url = self::resolveUrl(is_string($reference) ? $reference : '', $base);

		return preg_match('#^https?://#i', $url) === 1 ? $url : null;
	}

	/** Resolve a relative reference against a base URL; absolute URLs pass through. */
	private static function resolveUrl(string $reference, string $base): string {
		$reference = trim($reference);
		if ($reference === '' || preg_match('#^https?://#i', $reference) === 1) {
			return $reference;
		}
		if (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $reference) === 1) {
			return '';
		}
		$parts = parse_url($base);
		if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
			return '';
		}
		if (str_starts_with($reference, '//')) {
			return $parts['scheme'] . ':' . $reference;
		}
		$origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
		if (str_starts_with($reference, '/')) {
			return $origin . $reference;
		}
		$path = $parts['path'] ?? '/';
		$dir = substr($path, 0, (int)strrpos($path, '/') + 1);

		return $origin . $dir . $reference;
	}

	/**
	 * @return array{post: Stream, new: bool}|null
	 */
	private function known(string $id): ?array {
		try {
			return ['post' => $this->streams->getStreamById($id), 'new' => false];
		} catch (StreamNotFoundException) {
			return null;
		}
	}

	/**
	 * @return array{post: Stream, new: bool}|null
	 */
	private function fetch(string $id, ?int $deadline = null): ?array {
		try {
			if ($deadline === null) {
				$this->queue->fetchNow($id);
			} else {
				$this->queue->fetchNow($id, self::remaining($deadline));
			}

			return ['post' => $this->streams->getStreamById($id), 'new' => true];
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

		$url = is_string($context) ? self::resolveUrl($context, $post->getId()) : '';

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
			$url = self::resolveUrl($replies, $post->getId());

			return preg_match('#^https?://#i', $url) === 1 ? $url : null;
		}

		return is_array($replies) ? $replies : null;
	}
}
