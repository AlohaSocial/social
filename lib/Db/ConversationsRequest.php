<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Db;

use DateTime;
use OCP\DB\Exception as DBException;
use OCP\DB\QueryBuilder\IQueryBuilder;

/**
 * Storage for conversations. A thread is not stored: it is read by bounded
 * walks of `in_reply_to` over `social_stream`, up to find a message's root
 * and down to find a thread's messages, a statement per level (or per
 * `ANCESTOR_LEVELS` levels upwards).
 *
 * `social_convo_state` stores how far an account has read and dismissed a
 * thread, as the nid of the newest message covered, so a later message makes
 * the conversation unread and brings a dismissed one back, as on Mastodon.
 */
class ConversationsRequest extends ConversationsRequestBuilder {
	/**
	 * Normal depth of an `in_reply_to` walk, in either direction, as
	 * `StreamThreads::MAX_DESCENDANT_DEPTH` does. Historical direct roots have
	 * the separate, still bounded, conversation-width fallback.
	 */
	public const MAX_THREAD_DEPTH = 20;

	/**
	 * How many levels of `in_reply_to` one statement of a walk up reads
	 * (`getAncestorLinks()`): the twenty levels of `MAX_THREAD_DEPTH` in four.
	 */
	public const ANCESTOR_LEVELS = 5;

	/** How many posts one level of a thread walk may return. */
	public const MAX_THREAD_WIDTH = 200;

	/** Only a recipient row of type dm establishes that a stored post is direct. */
	private function directCondition(SocialQueryBuilder $qb, string $alias): string {
		return 'EXISTS (SELECT 1 FROM ' . $qb->getTableName(self::TABLE_STREAM_DEST) . ' d'
			. ' WHERE d.stream_id = ' . $alias . '.id_prim AND d.type = ' . (string)$qb->createNamedParameter('dm') . ')';
	}

	/**
	 * The posts the given ids name, as their place in a thread, keyed by
	 * ActivityPub id so a caller can tell which are missing: a parent not
	 * stored here ends the walk upwards.
	 *
	 * @param string[] $ids
	 *
	 * @return array<string, array{id: string, idPrim: string, nid: int, inReplyTo: string}>
	 */
	public function getThreadLinks(array $ids): array {
		$prims = $this->prims($ids);
		if ($prims === []) {
			return [];
		}

		$qb = $this->getThreadLinkSelectSql();
		$qb->andWhere(
			$qb->expr()->in(
				's.id_prim',
				$qb->createNamedParameter($prims, IQueryBuilder::PARAM_STR_ARRAY)
			)
		);
		$qb->setMaxResults(count($prims));

		return $this->threadLinksFromRequest($qb);
	}

	/**
	 * The posts the given ids name and up to `$levels - 1` ancestors each, in
	 * one self-joining statement, each with its stored thread root
	 * (`rootPrim`, '' where none) past which a walk need not go. With
	 * `$directOnly` a walk ends below the first post that is not direct.
	 *
	 * @param string[] $ids
	 *
	 * @return array<string, array{id: string, idPrim: string, nid: int|string, inReplyTo: string, rootPrim: string}>
	 */
	public function getAncestorLinks(array $ids, int $levels, bool $directOnly = false): array {
		$prims = $this->prims($ids);
		if ($prims === [] || $levels < 1) {
			return [];
		}

		$qb = $this->getQueryBuilder();
		$expr = $qb->expr();
		$qb->from(self::TABLE_STREAM, 'a0');
		for ($level = 0; $level < $levels; $level++) {
			$alias = 'a' . $level;
			if ($level > 0) {
				$child = 'a' . ($level - 1);
				// a parent that is no address has no prim, and must not match
				// the posts that have none either
				$qb->leftJoin(
					$child, self::TABLE_STREAM, $alias,
					$expr->andX(
						$expr->eq($alias . '.id_prim', $child . '.in_reply_to_prim'),
						$expr->neq($child . '.in_reply_to_prim', $qb->createNamedParameter(''))
					)
				);
			}
			$qb->selectAlias($alias . '.id', $alias . '_id')
				->selectAlias($alias . '.id_prim', $alias . '_id_prim')
				->selectAlias($alias . '.nid', $alias . '_nid')
				->selectAlias($alias . '.in_reply_to', $alias . '_in_reply_to')
				->selectAlias($alias . '.root_prim', $alias . '_root_prim');
			if ($directOnly && $level > 0) {
				// read as a column, never as a condition of the join: MySQL may
				// turn an EXISTS there into a semijoin that joins every parent
				$qb->selectAlias(
					$qb->createFunction('CASE WHEN ' . $this->directCondition($qb, $alias) . ' THEN 1 ELSE 0 END'),
					$alias . '_direct'
				);
			}
		}
		$qb->where(
			$expr->in('a0.id_prim', $qb->createNamedParameter($prims, IQueryBuilder::PARAM_STR_ARRAY))
		);

		if ($directOnly) {
			$qb->andWhere($this->directCondition($qb, 'a0'));
		}

		$links = [];
		$cursor = $qb->executeQuery();
		while ($data = $cursor->fetch()) {
			for ($level = 0; $level < $levels; $level++) {
				$prefix = 'a' . $level . '_';
				if (($data[$prefix . 'id'] ?? null) === null
					|| ($directOnly && $level > 0 && (int)$data[$prefix . 'direct'] !== 1)) {
					break;
				}

				$link = $this->parseThreadLinkSelectSql([
					'id' => $data[$prefix . 'id'],
					'id_prim' => $data[$prefix . 'id_prim'],
					'nid' => $data[$prefix . 'nid'],
					'in_reply_to' => $data[$prefix . 'in_reply_to'],
				]);
				$link['rootPrim'] = (string)($data[$prefix . 'root_prim'] ?? '');
				$links[$link['id']] = $link;
			}
		}
		$cursor->closeCursor();

		return $links;
	}

	/**
	 * The root of each given post's thread as it was stored with the post
	 * (`storeRoot()`), keyed by the post's id. A post whose root was never
	 * stored, or whose root is no longer here, is left out, and its caller
	 * walks up instead.
	 *
	 * @param string[] $ids
	 *
	 * @return array<string, array{id: string, idPrim: string, nid: int|string, inReplyTo: string}>
	 */
	public function getStoredRoots(array $ids, bool $directOnly = false): array {
		$prims = $this->prims($ids);
		if ($prims === []) {
			return [];
		}

		$qb = $this->getQueryBuilder();
		$expr = $qb->expr();
		$qb->selectAlias('s.id', 'post_id')
			->selectAlias('r.id', 'id')
			->selectAlias('r.id_prim', 'id_prim')
			->selectAlias('r.nid', 'nid')
			->selectAlias('r.in_reply_to', 'in_reply_to')
			->from(self::TABLE_STREAM, 's')
			->innerJoin('s', self::TABLE_STREAM, 'r', $expr->eq('r.id_prim', 's.root_prim'))
			->where($expr->in('s.id_prim', $qb->createNamedParameter($prims, IQueryBuilder::PARAM_STR_ARRAY)));

		if ($directOnly) {
			$qb->andWhere($this->directCondition($qb, 'r'));
		}

		$roots = [];
		$cursor = $qb->executeQuery();
		while ($data = $cursor->fetch()) {
			$roots[(string)$data['post_id']] = $this->parseThreadLinkSelectSql($data);
		}
		$cursor->closeCursor();

		return $roots;
	}

	/**
	 * Who wrote each of the given posts, keyed by the post's id. A post not
	 * stored here is left out.
	 *
	 * @param string[] $ids
	 *
	 * @return array<string, string> post id => author id
	 */
	public function getAuthorsOf(array $ids): array {
		$prims = $this->prims($ids);
		if ($prims === []) {
			return [];
		}

		$qb = $this->getQueryBuilder();
		$qb->select('s.id', 's.attributed_to')
			->from(self::TABLE_STREAM, 's')
			->where($qb->expr()->in('s.id_prim', $qb->createNamedParameter($prims, IQueryBuilder::PARAM_STR_ARRAY)))
			->setMaxResults(count($prims));

		$authors = [];
		$cursor = $qb->executeQuery();
		while ($data = $cursor->fetch()) {
			$authors[(string)$data['id']] = (string)($data['attributed_to'] ?? '');
		}
		$cursor->closeCursor();

		return $authors;
	}

	/**
	 * Stores the root of the thread a direct message belongs to: its parent's
	 * stored root, else the topmost post the walk up reaches, else itself.
	 * Replies that arrived earlier and became their own roots are moved under
	 * it, so a thread keeps one root whatever the arrival order.
	 */
	public function storeRoot(string $id, string $inReplyTo, int $maxDepth = 40): void {
		$prim = $this->prims([$id])[0] ?? '';
		if ($prim === '') {
			return;
		}

		$root = $this->rootAbove($inReplyTo, $maxDepth) ?? $prim;
		$this->persistRoot($prim, $root);
	}

	private function persistRoot(string $prim, string $root, bool $matchObserved = false, ?string $observed = null): bool {
		$qb = $this->getQueryBuilder();
		$qb->update(self::TABLE_STREAM)
			->set('root_prim', $qb->createNamedParameter($root))
			->where($qb->expr()->eq('id_prim', $qb->createNamedParameter($prim)));
		if ($matchObserved) {
			$qb->andWhere($observed === null
				? $qb->expr()->isNull('root_prim')
				: $qb->expr()->eq('root_prim', $qb->createNamedParameter($observed)));
		}
		$updated = $qb->executeStatement();
		if ($matchObserved && $updated === 0) {
			// A live writer already changed the root. Do not overwrite it or
			// move its descendants under an obsolete root.
			return false;
		}

		$qb = $this->getQueryBuilder();
		$qb->select('id_prim')
			->from(self::TABLE_STREAM)
			->where($qb->expr()->eq('in_reply_to_prim', $qb->createNamedParameter($prim)))
			->andWhere($qb->expr()->eq('root_prim', 'id_prim'))
			->setMaxResults(self::MAX_THREAD_WIDTH);
		$cursor = $qb->executeQuery();
		$orphans = array_map(static fn (array $row): string => (string)$row['id_prim'], $cursor->fetchAll());
		$cursor->closeCursor();
		if ($orphans === []) {
			return true;
		}

		$qb = $this->getQueryBuilder();
		$qb->update(self::TABLE_STREAM)
			->set('root_prim', $qb->createNamedParameter($root))
			->where($qb->expr()->in('root_prim', $qb->createNamedParameter($orphans, IQueryBuilder::PARAM_STR_ARRAY)));
		$qb->executeStatement();

		return true;
	}

	/**
	 * The prim of the root above `$parentId`: the first stored root on the
	 * way up, or the topmost post this instance holds; null when the parent
	 * is not here at all.
	 */
	private function rootAbove(string $parentId, int $maxDepth): ?string {
		$current = $parentId;
		$topmost = null;
		for ($depth = 0; $depth < $maxDepth;) {
			$levels = min(self::ANCESTOR_LEVELS, $maxDepth - $depth);
			$links = $this->getAncestorLinks([$current], $levels, true);
			for ($level = 0; $level < $levels; $level++, $depth++) {
				$link = $links[$current] ?? null;
				if ($link === null) {
					return $topmost;
				}
				if ($link['rootPrim'] !== '') {
					$stored = $this->getStoredRoots([$current], true)[$current] ?? null;
					if ($stored !== null) {
						return $stored['idPrim'];
					}
				}

				$topmost = $link['idPrim'];
				if ($link['inReplyTo'] === '') {
					return $topmost;
				}
				$current = $link['inReplyTo'];
			}
		}

		return $topmost;
	}

	/**
	 * Stores missing direct-message roots and repairs those pointing to a
	 * non-direct or missing post or crossing a known non-direct parent.
	 * Walks after `$after` in nid order, `$chunk` posts at a time. Oldest first,
	 * so a parent has its root before its replies ask for it. A post that fails
	 * is logged and passed over.
	 *
	 * @return array{read: int, last: string} how many posts were read, and the nid of the last
	 */
	public function backfillRoots(string $after, int $chunk): array {
		$qb = $this->getQueryBuilder();
		$expr = $qb->expr();
		$dm = $this->directCondition($qb, 's');
		$rootDirect = 'EXISTS (SELECT 1 FROM ' . $qb->getTableName(self::TABLE_STREAM) . ' r'
			. ' WHERE r.id_prim = s.root_prim AND ' . $this->directCondition($qb, 'r') . ')';
		$qb->select('s.nid', 's.id', 's.id_prim', 's.in_reply_to', 's.root_prim')
			->selectAlias('p.id_prim', 'parent_prim')
			->selectAlias('p.root_prim', 'parent_root')
			->selectAlias($qb->createFunction('CASE WHEN ' . $dm . ' THEN 1 ELSE 0 END'), 'dm')
			->selectAlias($qb->createFunction('CASE WHEN ' . $rootDirect . ' THEN 1 ELSE 0 END'), 'root_direct')
			->selectAlias($qb->createFunction('CASE WHEN ' . $this->directCondition($qb, 'p') . ' THEN 1 ELSE 0 END'), 'parent_direct')
			->from(self::TABLE_STREAM, 's')
			->leftJoin('s', self::TABLE_STREAM, 'p', $expr->andX(
				$expr->eq('p.id_prim', 's.in_reply_to_prim'),
				$expr->neq('s.in_reply_to_prim', $qb->createNamedParameter(''))
			))
			->where($expr->gt('s.nid', $qb->createNamedParameter($after)))
			->orderBy('s.nid', 'asc')
			->setMaxResults($chunk);

		$cursor = $qb->executeQuery();
		$rows = $cursor->fetchAll();
		$cursor->closeCursor();

		$last = '0';
		$changed = [];
		foreach ($rows as $row) {
			$last = (string)$row['nid'];
			$prim = (string)$row['id_prim'];
			if ((int)$row['dm'] !== 1 || $prim === '') {
				continue;
			}

			$stored = (string)($row['root_prim'] ?? '');
			$parent = (string)($row['parent_prim'] ?? '');
			// A deleted/missing parent need not split an already rooted thread.
			// A known non-direct parent is a boundary. For a direct parent use
			// its corrected root even if it changed after this chunk's read.
			$expected = (int)$row['parent_direct'] === 1
				? ($changed[$parent] ?? (string)($row['parent_root'] ?? ''))
				: ($parent === '' ? '' : $prim);
			if ((int)$row['root_direct'] === 1 && ($expected === '' || $expected === $stored)) {
				continue;
			}

			try {
				$root = $this->rootAbove((string)($row['in_reply_to'] ?? ''), self::MAX_THREAD_WIDTH) ?? $prim;
				if ($root !== $stored) {
					$observed = $row['root_prim'] === null ? null : $stored;
					if ($this->persistRoot($prim, $root, true, $observed)) {
						$changed[$prim] = $root;
					} else {
						// Use the winner's current root for children in this chunk.
						$id = (string)$row['id'];
						$current = $this->getStoredRoots([$id], true)[$id] ?? null;
						if ($current !== null) {
							$changed[$prim] = $current['idPrim'];
						}
					}
				}
			} catch (\Throwable $e) {
				$this->logger->warning('could not store the thread root of a direct message', [
					'exception' => $e, 'nid' => $last,
				]);
			}
		}

		return ['read' => count($rows), 'last' => $last];
	}

	/**
	 * Every post of the thread under `$rootId` that is a direct message of
	 * `$actorId`, the root included. Empty means no access: the conversation
	 * routes answer 404, the same as for a missing conversation.
	 *
	 * @return array<string, array{id: string, idPrim: string, nid: int, inReplyTo: string}>
	 */
	public function getThreadFor(string $actorId, string $rootId): array {
		$thread = $this->getThread($rootId, true);
		if ($thread === []) {
			return [];
		}

		return $this->getDirectPostsById($actorId, array_keys($thread));
	}

	/**
	 * The thread under `$rootId`, root included, as structure only; the caller
	 * intersects it with what the reader may see. Filtering per level would
	 * stop at the first post the reader did not receive, hiding everything
	 * below where they joined.
	 *
	 * @return array<string, array{id: string, idPrim: string, nid: int, inReplyTo: string}>
	 */
	public function getThread(string $rootId, bool $directOnly = false): array {
		$thread = $directOnly ? $this->getAncestorLinks([$rootId], 1, true) : $this->getThreadLinks([$rootId]);
		if ($directOnly && $thread === []) {
			return [];
		}
		// the posts that stored this root, newest first and however deep; the
		// walk below adds those stored before the roots were
		$rooted = $this->getRootedAt($rootId, self::MAX_THREAD_WIDTH, $directOnly);
		foreach ($rooted as $id => $link) {
			$thread[$id] ??= $link;
		}
		// A historical direct thread can still contain the former public root
		// in root_prim. Load its indexed cohort, but accept only actual direct
		// descendants of this thread, never unrelated replies to the public post.
		$storedRootPrim = $thread[$rootId]['rootPrim'] ?? '';
		$legacyRoot = $directOnly && $storedRootPrim !== '' && $storedRootPrim !== md5($rootId);
		if ($legacyRoot) {
			$cohort = $this->getRootedAtPrim($storedRootPrim, self::MAX_THREAD_WIDTH, true);
			$children = [];
			foreach ($cohort as $id => $link) {
				$children[$link['inReplyTo']][$id] = $link;
			}
			$pending = array_keys($thread);
			for ($i = 0; $i < count($pending) && count($thread) < self::MAX_THREAD_WIDTH; $i++) {
				foreach ($children[$pending[$i]] ?? [] as $id => $link) {
					if (isset($thread[$id])) {
						continue;
					}
					$thread[$id] = $link;
					$pending[] = $id;
					if (count($thread) >= self::MAX_THREAD_WIDTH) {
						break;
					}
				}
			}
		}
		// If there is room left after the rooted read, every direct message
		// with this stored root was already loaded. Do not spend the remaining
		// reply limit on them; walk only missing or differently rooted rows.
		$loadedRootPrim = ($directOnly && count($rooted) < self::MAX_THREAD_WIDTH) ? md5($rootId) : null;
		$parents = array_keys($thread);

		// A large or partially repaired legacy cohort can have gaps. Follow
		// direct links only, and use the existing width bound as the depth bound
		// for these exceptional threads.
		$depthLimit = $legacyRoot ? self::MAX_THREAD_WIDTH : self::MAX_THREAD_DEPTH;
		for ($depth = 0; $depth < $depthLimit && $parents !== []; $depth++) {
			$remaining = self::MAX_THREAD_WIDTH - count($thread);
			if ($remaining <= 0) {
				break;
			}

			$level = $this->getRepliesTo($parents, $remaining, $directOnly, $loadedRootPrim);

			$parents = [];
			foreach ($level as $id => $link) {
				if (array_key_exists($id, $thread)) {
					// a cycle in in_reply_to costs one wasted level, not a walk
					// that never ends
					continue;
				}

				$thread[$id] = $link;
				$parents[] = $id;
			}
		}

		return $thread;
	}

	/**
	 * The posts whose stored root is `$rootId`, newest first.
	 *
	 * @return array<string, array{id: string, idPrim: string, nid: int|string, inReplyTo: string}>
	 */
	protected function getRootedAt(string $rootId, int $limit, bool $directOnly = false): array {
		$prims = $this->prims([$rootId]);
		if ($prims === []) {
			return [];
		}

		return $this->getRootedAtPrim($prims[0], $limit, $directOnly);
	}

	/** @return array<string, array{id: string, idPrim: string, nid: int|string, inReplyTo: string}> */
	protected function getRootedAtPrim(string $rootPrim, int $limit, bool $directOnly): array {
		$qb = $this->getThreadLinkSelectSql();
		$qb->andWhere($qb->expr()->eq('s.root_prim', $qb->createNamedParameter($rootPrim)));
		if ($directOnly) {
			$qb->andWhere($this->directCondition($qb, 's'));
		}
		$qb->orderBy('s.nid', 'desc');
		$qb->setMaxResults($limit);

		return $this->threadLinksFromRequest($qb);
	}

	/**
	 * How far each given thread has been read and dismissed by one account,
	 * keyed by root id. Threads without a row are left out; the caller
	 * applies the default.
	 *
	 * @param string[] $rootIds
	 *
	 * @return array<string, array{rootId: string, readNid: int, hiddenNid: int}>
	 */
	public function getMarkers(string $actorId, array $rootIds): array {
		$prims = $this->prims($rootIds);
		if ($prims === []) {
			return [];
		}

		$qb = $this->getConversationStateSelectSql();
		$qb->andWhere($qb->expr()->eq('cs.actor_id_prim', $qb->createNamedParameter($qb->prim($actorId))))
			->andWhere(
				$qb->expr()->in(
					'cs.root_id_prim',
					$qb->createNamedParameter($prims, IQueryBuilder::PARAM_STR_ARRAY)
				)
			);
		$qb->setMaxResults(count($prims));

		$markers = [];
		$cursor = $qb->executeQuery();
		while ($data = $cursor->fetch()) {
			$marker = $this->parseConversationStateSelectSql($data);
			$markers[$marker['rootId']] = $marker;
		}
		$cursor->closeCursor();

		return $markers;
	}

	/** How far the account has read the thread, as the nid of a message. */
	public function markRead(string $actorId, string $rootId, int|string $nid): void {
		$this->raiseMarker('read_nid', $actorId, $rootId, $nid);
	}

	/** How far the account has dismissed the thread. */
	public function markHidden(string $actorId, string $rootId, int|string $nid): void {
		$this->raiseMarker('hidden_nid', $actorId, $rootId, $nid);
	}

	/**
	 * Whether this account wants to hear about this thread: Mastodon's
	 * conversation mute, which stops notifications but leaves the posts on
	 * timelines.
	 */
	public function setMuted(string $actorId, string $rootId, bool $muted): void {
		// the status entity's `muted` is read through a memo of these rows;
		// dropped first, because the update below returns early
		StreamRequestBuilder::forgetMutedRoots();

		if ($this->getMarkers($actorId, [$rootId]) !== []) {
			$this->updateMuted($actorId, $rootId, $muted);

			return;
		}

		$qb = $this->getConversationStateInsertSql();
		$qb->setValue('actor_id', $qb->createNamedParameter($actorId))
			->setValue('actor_id_prim', $qb->createNamedParameter($qb->prim($actorId)))
			->setValue('root_id', $qb->createNamedParameter($rootId))
			->setValue('root_id_prim', $qb->createNamedParameter($qb->prim($rootId)))
			->setValue('muted', $qb->createNamedParameter($muted, IQueryBuilder::PARAM_BOOL))
			->setValue('creation', $qb->createNamedParameter(new DateTime('now'), IQueryBuilder::PARAM_DATE));

		if (!$this->insertUnlessDuplicate($qb)) {
			// the row was written between the read above and the insert
			$this->updateMuted($actorId, $rootId, $muted);
		}
	}

	/**
	 * The threads this account has muted.
	 *
	 * @return string[] root ids
	 */
	public function getMutedRoots(string $actorId, int $limit = 200): array {
		$qb = $this->getConversationStateSelectSql();
		$qb->andWhere($qb->expr()->eq('cs.actor_id_prim', $qb->createNamedParameter($qb->prim($actorId))))
			->andWhere($qb->expr()->eq('cs.muted', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
			->setMaxResults(max(1, $limit));

		$roots = [];
		$cursor = $qb->executeQuery();
		while ($data = $cursor->fetch()) {
			$roots[] = (string)$data['root_id'];
		}
		$cursor->closeCursor();

		return $roots;
	}

	/** Whether this account has muted the thread under that root. */
	public function isMuted(string $actorId, string $rootId): bool {
		return in_array($rootId, $this->getMutedRoots($actorId), true);
	}

	protected function updateMuted(string $actorId, string $rootId, bool $muted): void {
		$qb = $this->getConversationStateUpdateSql();
		$qb->set('muted', $qb->createNamedParameter($muted, IQueryBuilder::PARAM_BOOL));
		$qb->where(
			$qb->expr()->eq('actor_id_prim', $qb->createNamedParameter($qb->prim($actorId))),
			$qb->expr()->eq('root_id_prim', $qb->createNamedParameter($qb->prim($rootId)))
		);

		$qb->executeStatement();
	}

	/**
	 * The root of the thread a post belongs to, walking `in_reply_to` up
	 * (bounded). A post whose parent is not here is its own root; a direct
	 * message's thread answers with its stored root (`storeRoot()`).
	 */
	public function rootOf(string $statusId, int $maxDepth = 40): string {
		$current = $statusId;
		for ($depth = 0; $depth < $maxDepth;) {
			$levels = min(self::ANCESTOR_LEVELS, $maxDepth - $depth);
			$links = $this->getAncestorLinks([$current], $levels);
			for ($level = 0; $level < $levels; $level++, $depth++) {
				$link = $links[$current] ?? null;
				if ($link !== null && $link['rootPrim'] !== '') {
					// a direct message's thread, whose root was stored with it
					$stored = $this->getStoredRoots([$current])[$current] ?? null;
					if ($stored !== null) {
						return $stored['id'];
					}
				}
				if ($link === null || $link['inReplyTo'] === '') {
					return $current;
				}

				$current = $link['inReplyTo'];
			}
		}

		return $current;
	}

	/**
	 * The account is gone, so what it had read and dismissed goes with it:
	 * nobody else may read these rows, and the actor id they are keyed by can
	 * be handed to another actor by a later Move.
	 */
	public function deleteRelatedId(string $actorId): void {
		$qb = $this->getConversationStateDeleteSql();
		$qb->where($qb->expr()->eq('actor_id_prim', $qb->createNamedParameter($qb->prim($actorId))));

		$qb->executeStatement();
	}

	/**
	 * Moves one marker forward only (`WHERE … < :nid`), so concurrent marks or
	 * retries never move it back over a seen message.
	 */
	private function raiseMarker(string $column, string $actorId, string $rootId, int|string $nid): void {
		if ($this->getMarkers($actorId, [$rootId]) !== []) {
			$this->updateMarker($column, $actorId, $rootId, $nid);

			return;
		}

		if (!$this->insertMarker($column, $actorId, $rootId, $nid)) {
			// the row was written between the read above and the insert
			$this->updateMarker($column, $actorId, $rootId, $nid);
		}
	}

	private function updateMarker(string $column, string $actorId, string $rootId, int|string $nid): void {
		$qb = $this->getConversationStateUpdateSql();
		$qb->set($column, $qb->createNamedParameter($nid));
		$qb->where(
			$qb->expr()->eq('actor_id_prim', $qb->createNamedParameter($qb->prim($actorId))),
			$qb->expr()->eq('root_id_prim', $qb->createNamedParameter($qb->prim($rootId))),
			$qb->expr()->lt($column, $qb->createNamedParameter($nid))
		);

		$qb->executeStatement();
	}

	/**
	 * @return bool whether the row was inserted; false when it is there already
	 * @throws DBException
	 */
	private function insertMarker(string $column, string $actorId, string $rootId, int|string $nid): bool {
		$qb = $this->getConversationStateInsertSql();
		$qb->setValue('actor_id', $qb->createNamedParameter($actorId))
			->setValue('actor_id_prim', $qb->createNamedParameter($qb->prim($actorId)))
			->setValue('root_id', $qb->createNamedParameter($rootId))
			->setValue('root_id_prim', $qb->createNamedParameter($qb->prim($rootId)))
			->setValue($column, $qb->createNamedParameter($nid))
			->setValue('creation', $qb->createNamedParameter(new DateTime('now'), IQueryBuilder::PARAM_DATE));

		return $this->insertUnlessDuplicate($qb);
	}

	/**
	 * The posts of `$ids` that are direct messages of the account.
	 *
	 * @param string[] $ids
	 *
	 * @return array<string, array{id: string, idPrim: string, nid: int, inReplyTo: string}>
	 */
	protected function getDirectPostsById(string $actorId, array $ids): array {
		$prims = $this->prims($ids);
		if ($prims === []) {
			return [];
		}

		$qb = $this->getThreadLinkForDestSql($actorId);
		$qb->andWhere(
			$qb->expr()->in(
				's.id_prim',
				$qb->createNamedParameter($prims, IQueryBuilder::PARAM_STR_ARRAY)
			)
		);
		$qb->setMaxResults(count($prims));

		return $this->threadLinksFromRequest($qb);
	}

	/**
	 * One level down a thread: the replies to a set of posts.
	 *
	 * @param string[] $ids
	 *
	 * @return array<string, array{id: string, idPrim: string, nid: int, inReplyTo: string}>
	 */
	protected function getRepliesTo(array $ids, int $limit, bool $directOnly = false, ?string $loadedRootPrim = null): array {
		$prims = $this->prims($ids);
		if ($prims === [] || $limit < 1) {
			return [];
		}

		$qb = $this->getThreadLinkSelectSql();
		$qb->andWhere(
			$qb->expr()->in(
				's.in_reply_to_prim',
				$qb->createNamedParameter($prims, IQueryBuilder::PARAM_STR_ARRAY)
			)
		);
		if ($directOnly) {
			$qb->andWhere($this->directCondition($qb, 's'));
			if ($loadedRootPrim !== null) {
				$qb->andWhere($qb->expr()->orX(
					$qb->expr()->isNull('s.root_prim'),
					$qb->expr()->neq('s.root_prim', $qb->createNamedParameter($loadedRootPrim))
				));
			}
		}
		$qb->setMaxResults($limit);

		return $this->threadLinksFromRequest($qb);
	}

	/**
	 * @return array<string, array{id: string, idPrim: string, nid: int, inReplyTo: string}>
	 */
	protected function threadLinksFromRequest(SocialQueryBuilder $qb): array {
		$links = [];
		$cursor = $qb->executeQuery();
		while ($data = $cursor->fetch()) {
			$link = $this->parseThreadLinkSelectSql($data);
			$links[$link['id']] = $link;
		}
		$cursor->closeCursor();

		return $links;
	}

	/**
	 * The md5s the id columns are indexed by, without blanks and without
	 * repeats: the walks above are fed their own output, which repeats.
	 *
	 * @param string[] $ids
	 *
	 * @return string[]
	 */
	private function prims(array $ids): array {
		$prims = [];
		foreach ($ids as $id) {
			// the same rule SocialCoreQueryBuilder::prim() applies: anything
			// that is not a URL has no prim and can match no row
			if (!is_string($id) || strpos($id, 'http') !== 0) {
				continue;
			}

			$prim = md5($id);
			$prims[$prim] = $prim;
		}

		return array_values($prims);
	}
}
