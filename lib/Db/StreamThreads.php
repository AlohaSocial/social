<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Db;

use OCA\Social\Exceptions\StreamNotFoundException;
use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Internal\SocialAppNotification;
use OCA\Social\Model\ActivityPub\Object\Announce;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Tools\Exceptions\DateTimeException;
use OCA\Social\Tools\Nid;

/**
 * The replies to a post and the conversation under it.
 *
 * A trait used by `StreamRequest` for the reason `StreamTimelines` gives: it
 * separates the file, not the object.
 */
trait StreamThreads {
	/**
	 * @param string $id
	 * @param int $since
	 * @param int $limit
	 * @param bool $asViewer
	 *
	 * @return Stream[]
	 * @throws StreamNotFoundException
	 * @throws DateTimeException
	 */
	public function getRepliesByParentId(string $id, int $since = 0, int $limit = 5, bool $asViewer = false,
	): array {
		if ($id === '') {
			throw new StreamNotFoundException();
		};

		if ($asViewer) {
			// a reply matches several of the viewer's recipient rows, so the
			// page is chosen by nid first and its rows are read afterwards;
			// the order column is selected for the DISTINCT to sort on
			$page = $this->getStreamNidsSelectSql();
			$page->addSelect('s.published_time');
			$page->limitToInReplyTo($id);
			$page->limitPaginate($since, $limit);
			$page->joinCacheActors('ca', 's.attributed_to_prim');
			$page->limitToViewer('sd', 'f', true);

			return $this->streamsInPageOrder($this->getNidsFromRequest($page), ACore::FORMAT_ACTIVITYPUB, true);
		}

		$qb = $this->getStreamSelectSql();
		$qb->limitToInReplyTo($id);
		$qb->limitPaginate($since, $limit);
		$qb->linkToCacheActors('ca', 's.attributed_to_prim');

		return $this->getStreamsFromRequest($qb);
	}

	/**
	 * The public replies to a post, oldest first, for the `replies` collection
	 * a peer walks to discover a thread. Public only, as the collection is
	 * served to anybody and an id is enough to fetch the reply. Oldest first so
	 * pages stay stable as replies arrive, on the nid so a page starts after
	 * the last one's final reply (`$after`).
	 *
	 * @param string $after the nid the page starts after, '' for none
	 *
	 * @return Stream[]
	 */
	public function getPublicRepliesTo(string $id, int $limit, int $offset = 0, string $after = ''): array {
		if ($id === '' || $limit < 1) {
			return [];
		}

		$qb = $this->getStreamSelectSql();
		$qb->limitToInReplyTo($id, true);
		$qb->limitToStatusTypes();

		$qb->selectDestFollowing('sd', '');
		$qb->innerJoinStreamDest('recipient', 'id_prim', 'sd', 's');
		$qb->limitToDest(ACore::CONTEXT_PUBLIC, 'recipient', '', 'sd');

		$qb->linkToCacheActors('ca', 's.attributed_to_prim');

		if ($after !== '') {
			$qb->andWhere($qb->expr()->gt('s.nid', $qb->createNamedParameter(Nid::normalize($after))));
		}

		$qb->orderBy('s.nid', 'asc');
		$qb->setMaxResults($limit);
		$qb->setFirstResult($offset);

		return $this->getStreamsFromRequest($qb);
	}

	/**
	 * How many replies {@see self::getPublicRepliesTo()} would return: the
	 * `totalItems` of the collection, counted over the same audience so the
	 * number and the pages cannot disagree.
	 */
	public function countPublicRepliesTo(string $id): int {
		if ($id === '') {
			return 0;
		}

		$qb = $this->countNotesSelectSql();
		$qb->limitToInReplyTo($id, true);
		$qb->limitToStatusTypes();

		$qb->selectDestFollowing('sd', '');
		$qb->innerJoinStreamDest('recipient', 'id_prim', 'sd', 's');
		$qb->limitToDest(ACore::CONTEXT_PUBLIC, 'recipient', '', 'sd');

		$cursor = $qb->executeQuery();
		$data = $cursor->fetch();
		$cursor->closeCursor();

		return $this->getInt('count', $data, 0);
	}

	/**
	 * @param string $id
	 *
	 * @return int
	 */
	public function countRepliesTo(string $id): int {
		$qb = $this->countNotesSelectSql();
		$qb->limitToInReplyTo($id, true);

		$cursor = $qb->executeQuery();
		$data = $cursor->fetch();
		$cursor->closeCursor();

		return $this->getInt('count', $data, 0);
	}

	/** How much of a thread one context request returns. */
	public const MAX_DESCENDANTS = 200;

	/** How many levels below a post one context request walks. */
	public const MAX_DESCENDANT_DEPTH = 20;

	/**
	 * The whole conversation under a post, what `/statuses/{id}/context` calls
	 * the descendants: bounded in depth and count as in Mastodon, filtered for
	 * the viewer at every level, and returned depth first with siblings oldest
	 * first, so each reply follows what it answers.
	 *
	 * @return Stream[]
	 */
	public function getDescendants(string $id, string $sort = 'oldest'): array {
		$byParent = [];
		$parents = [$id];
		$count = 0;
		for ($depth = 0; $depth < self::MAX_DESCENDANT_DEPTH && $parents !== []; $depth++) {
			$remaining = self::MAX_DESCENDANTS - $count;
			if ($remaining <= 0) {
				break;
			}

			$level = $this->getRepliesTo($parents, $remaining, $sort);
			$parents = [];
			foreach ($level as $reply) {
				$byParent[$reply->getInReplyTo()][] = $reply;
				$parents[] = $reply->getId();
			}
			$count += count($level);
		}
		foreach ($byParent as &$siblings) {
			$this->sortReplies($siblings, $sort);
		}
		unset($siblings);

		$thread = [];
		$this->flattenThread($id, $byParent, $thread);
		// a row was only ever selected as the child of a row above it, so this is
		// empty unless a stored in_reply_to differs from its parent's id in spelling
		foreach ($byParent as $unplaced) {
			array_push($thread, ...$unplaced);
		}

		return $thread;
	}

	/** How many levels of a reply chain one statement walks up. */
	private const ANCESTOR_LEVELS = 10;

	/**
	 * The post named and the chain above it, nearest first, as far as the
	 * viewer may read it: like a walk with `getStreamById()`, it ends at the
	 * first post that is missing or hidden from them, whatever is above.
	 *
	 * @return Stream[]
	 */
	public function getAncestors(string $id, int $limit): array {
		$ids = [];
		while ($id !== '' && !isset($ids[$id]) && count($ids) < $limit) {
			$ids[$id] = $id;
			$chain = $this->parentIdsAbove($id);
			$id = (count($chain) === self::ANCESTOR_LEVELS) ? (string)array_pop($chain) : '';
			foreach ($chain as $parent) {
				$ids[$parent] = $parent;
			}
		}
		$ids = array_slice(array_values($ids), 0, $limit);

		$visible = $this->getVisibleByIds($ids);
		$ancestors = [];
		foreach ($ids as $ancestor) {
			if (!isset($visible[$ancestor])) {
				break;
			}
			$ancestors[] = $visible[$ancestor];
		}

		return $ancestors;
	}

	/**
	 * What a post answers, what that one answers, and so on, for
	 * `ANCESTOR_LEVELS` levels in one self-joining statement.
	 *
	 * @return string[]
	 */
	private function parentIdsAbove(string $id): array {
		$qb = $this->getQueryBuilder();
		$expr = $qb->expr();
		$qb->selectAlias('a0.in_reply_to', 'parent_0')
			->from(self::TABLE_STREAM, 'a0')
			->where($expr->eq('a0.id_prim', $qb->createNamedParameter($qb->prim($id))));
		for ($level = 1; $level < self::ANCESTOR_LEVELS; $level++) {
			$child = 'a' . ($level - 1);
			$alias = 'a' . $level;
			$qb->leftJoin($child, self::TABLE_STREAM, $alias, $expr->andX(
				$expr->eq($alias . '.id_prim', $child . '.in_reply_to_prim'),
				$expr->neq($child . '.in_reply_to_prim', $qb->createNamedParameter(''))
			));
			$qb->selectAlias($alias . '.in_reply_to', 'parent_' . $level);
		}

		$cursor = $qb->executeQuery();
		$row = $cursor->fetch();
		$cursor->closeCursor();

		$ids = [];
		for ($level = 0; is_array($row) && $level < self::ANCESTOR_LEVELS; $level++) {
			$parent = (string)($row['parent_' . $level] ?? '');
			if ($parent === '') {
				break;
			}
			$ids[] = $parent;
		}

		return $ids;
	}

	/** Keep a conversation's tree intact while ordering each set of siblings. */
	private function sortReplies(array &$replies, string $sort): void {
		if ($sort === 'random') {
			shuffle($replies);

			return;
		}

		$likesById = [];
		if ($sort === 'most-likes') {
			foreach ($replies as $reply) {
				$likesById[$reply->getId()] = (int)($reply->jsonSerialize()['favourites_count'] ?? 0);
			}
		}

		usort($replies, static function (Stream $left, Stream $right) use ($sort, $likesById): int {
			if ($sort === 'most-likes') {
				$likes = ($likesById[$right->getId()] ?? 0) <=> ($likesById[$left->getId()] ?? 0);
				if ($likes !== 0) {
					return $likes;
				}
			}

			$time = $left->getPublishedTime() <=> $right->getPublishedTime();

			return $sort === 'newest' ? -$time : $time;
		});
	}

	/**
	 * @param array<string, Stream[]> $byParent
	 * @param Stream[] $thread
	 */
	private function flattenThread(string $parent, array &$byParent, array &$thread): void {
		foreach ($byParent[$parent] ?? [] as $reply) {
			$thread[] = $reply;
			$this->flattenThread($reply->getId(), $byParent, $thread);
		}
		unset($byParent[$parent]);
	}

	/**
	 * One level of a thread: the direct replies to a set of posts, as the
	 * viewer may see them, oldest first.
	 *
	 * @param string[] $ids
	 *
	 * @return Stream[]
	 */
	protected function getRepliesTo(array $ids, int $limit, string $sort = 'oldest'): array {
		// a reply matches several of the viewer's recipient rows, so the page
		// is chosen by nid first, with the order column selected for the
		// DISTINCT to sort on, and its rows are read afterwards
		$page = $this->getStreamNidsSelectSql();
		$page->addSelect('s.published_time');

		$page->filterType(SocialAppNotification::TYPE);
		// direct messages included, as in `getStreamById()` and the ancestor
		// walk: a DM's recipient row is keyed on the viewer's own id
		$page->limitToViewer('sd', 'f', true, true);
		$page->limitToDBFieldArray(
			'in_reply_to_prim',
			array_map(static fn (string $id): string => $page->prim($id), $ids)
		);
		// a thread is read by anyone, logged in or not, and every row comes
		// back fully hydrated: the context of a post that thousands replied to
		// is not something to hand to PHP whole
		$page->setMaxResults($limit);
		$page->orderBy('s.published_time', $sort === 'newest' ? 'desc' : 'asc');

		$page->joinCacheActors('ca', 's.attributed_to_prim');

		return $this->streamsInPageOrder($this->getNidsFromRequest($page), ACore::FORMAT_LOCAL, false);
	}

	/**
	 * The boosts of a post and the replies to it, each with its author joined
	 * in: the actors a Delete of the post has to reach beyond the author's own
	 * followers, because each of them carried the post to followers of theirs.
	 *
	 * @return Stream[]
	 */
	public function getAnnouncesAndRepliesTo(string $id, int $limit = 500): array {
		$qb = $this->getStreamSelectSql();
		$prim = $qb->prim($id);
		if ($prim === '') {
			return [];
		}

		$expr = $qb->expr();
		$qb->andWhere(
			$expr->orX(
				$expr->andX(
					$qb->exprLimitToDBField('type', Announce::TYPE),
					$qb->exprLimitToDBField('object_id_prim', $prim)
				),
				$qb->exprLimitToDBField('in_reply_to_prim', $prim)
			)
		);
		$qb->setMaxResults($limit);
		$qb->linkToCacheActors('ca', 's.attributed_to_prim');

		return $this->getStreamsFromRequest($qb);
	}
}
