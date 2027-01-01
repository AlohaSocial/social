<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Notification;

use Exception;
use OCA\Social\Db\CacheActorsRequest;
use OCA\Social\Db\FollowsRequest;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Follow;
use OCA\Social\Model\Details;
use OCA\Social\Reference\PostReferenceProvider;
use Psr\Log\LoggerInterface;

/**
 * Who a new follower is, for the notification about them: read when the
 * notification is shown rather than kept with it, so whether the reader
 * follows back is never out of date, and a count this server learned only
 * later is there. Only from what this server holds; nothing is fetched, and
 * nothing here throws, as one failing notification would take the others with it.
 */
class FollowerDetails {
	/** How much of a bio a notification has room for. */
	private const BIO_LENGTH = 120;

	/** @var array<string, array<string, array{person: ?Person, follow: ?Follow}>> recipient => follower => what was read */
	private array $read = [];

	public function __construct(
		private CacheActorsRequest $cacheActorsRequest,
		private FollowsRequest $followsRequest,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Reads many at once, two queries for each account that is told, and
	 * forgets what an earlier call read.
	 *
	 * @param array<string, string[]> $followers recipient => their followers, all as actor ids
	 */
	public function preload(array $followers): void {
		$this->read = [];
		foreach ($followers as $recipient => $ids) {
			$this->read[$recipient] = $this->readMany((string)$recipient, array_values(array_unique($ids)));
		}
	}

	/**
	 * What is known about a follower, or null for somebody this server holds
	 * nothing about. `follow` is `accepted` or `requested` when the reader
	 * follows them, else `''`; a count is 0 when it is not known.
	 *
	 * @return array{acct: string, bio: string, followers: int, posts: int, follow: string, nid: int|string}|null
	 */
	public function of(string $recipient, string $follower): ?array {
		if ($recipient === '' || $follower === '') {
			return null;
		}

		$read = $this->read[$recipient][$follower] ?? $this->readMany($recipient, [$follower])[$follower];
		$person = $read['person'];
		if ($person === null) {
			return null;
		}

		$count = $person->getDetails(Details::COUNT);
		$follow = $read['follow'];
		// a local bio is stored as the plain text typed, a remote one as HTML
		$bio = $person->isLocal() ? htmlspecialchars($person->getSummary()) : $person->getDescription();

		return [
			'acct' => ($person->getAccount() !== '') ? $person->getAccount() : $person->getPreferredUsername(),
			'bio' => PostReferenceProvider::excerpt($bio, self::BIO_LENGTH),
			'followers' => max(0, (int)($count['followers'] ?? 0)),
			'posts' => max(0, (int)($count['post'] ?? 0)),
			'follow' => ($follow === null) ? '' : ($follow->isAccepted() ? 'accepted' : 'requested'),
			'nid' => $person->getNid(),
		];
	}

	/** How many began to follow an account between two moments and still do; 0 when that cannot be read. */
	public function countBetween(string $recipient, int $since, int $until): int {
		try {
			return $this->followsRequest->countFollowersBetween($recipient, $since, $until);
		} catch (Exception $e) {
			$this->logger->warning('could not count new followers for a notification', ['exception' => $e]);

			return 0;
		}
	}

	/**
	 * @param string[] $ids
	 *
	 * @return array<string, array{person: ?Person, follow: ?Follow}> with an entry for every id
	 */
	private function readMany(string $recipient, array $ids): array {
		$persons = $follows = [];
		try {
			$persons = $this->cacheActorsRequest->getFromIds($ids);
			$follows = $this->followsRequest->getBetweenMany($recipient, $ids)['following'];
		} catch (Exception $e) {
			$this->logger->warning('could not read who followed, for a notification', ['exception' => $e]);
			// without the follows, a button could offer what is done already
			$persons = [];
		}

		$read = [];
		foreach ($ids as $id) {
			$read[$id] = ['person' => $persons[$id] ?? null, 'follow' => $follows[$id] ?? null];
		}

		return $read;
	}
}
