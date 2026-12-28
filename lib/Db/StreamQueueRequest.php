<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Db;

use DateTime;
use OCA\Social\Exceptions\QueueStatusException;
use OCA\Social\Model\StreamQueue;
use OCP\DB\QueryBuilder\IQueryBuilder;

/**
 * Class StreamQueueRequest
 *
 * @package OCA\Social\Db
 */
class StreamQueueRequest extends StreamQueueRequestBuilder {
	/** How many standby items a single cron pass hydrates. */
	public const STANDBY_BATCH = 200;

	/** An item is abandoned after this many failed attempts. */
	public const MAX_TRIES = Backoff::INBOUND_MAX_TRIES;

	/**
	 * create a new Queue in the database.
	 *
	 * @param StreamQueue $queue
	 */
	public function create(StreamQueue $queue) {
		$qb = $this->getStreamQueueInsertSql();
		$qb->setValue('token', $qb->createNamedParameter($queue->getToken()))
			->setValue('stream_id', $qb->createNamedParameter($queue->getStreamId()))
			->setValue('type', $qb->createNamedParameter($queue->getType()))
			->setValue('status', $qb->createNamedParameter($queue->getStatus()))
			->setValue('tries', $qb->createNamedParameter($queue->getTries()));
		$qb->executeStatement();
	}

	/**
	 * return Queue from database based on the status=0
	 *
	 * @return StreamQueue[]
	 */
	public function getStandby(): array {
		// what the drain has given up on goes first: the query below cannot
		// return those rows any more, and nothing else walks this table
		$this->deleteExhausted();

		$qb = $this->getStreamQueueSelectSql();
		$qb->limitToStatus(StreamQueue::STATUS_STANDBY);
		// the backoff and the give-up threshold belong in the query: filtering
		// them in PHP means the items of one unreachable host sit in the
		// window forever and nothing behind them is ever cached
		$this->limitToQueueDue($qb, Backoff::inbound());
		$qb->orderBy('qs.id', 'asc');
		$qb->setMaxResults(self::STANDBY_BATCH);

		$requests = [];
		$cursor = $qb->executeQuery();
		while ($data = $cursor->fetch()) {
			$requests[] = $this->parseStreamQueueSelectSql($data);
		}
		$cursor->closeCursor();

		return $requests;
	}

	/**
	 * return Queue from database based on the token
	 *
	 * @param string $token
	 *
	 * @return StreamQueue[]
	 */
	public function getFromToken(string $token): array {
		$qb = $this->getStreamQueueSelectSql();
		$qb->limitToToken($token);

		$queue = [];
		$cursor = $qb->executeQuery();
		while ($data = $cursor->fetch()) {
			$queue[] = $this->parseStreamQueueSelectSql($data);
		}
		$cursor->closeCursor();

		return $queue;
	}

	/**
	 * @param StreamQueue $queue
	 *
	 * @throws QueueStatusException
	 */
	public function setAsRunning(StreamQueue &$queue) {
		$qb = $this->getStreamQueueUpdateSql();
		$qb->set('status', $qb->createNamedParameter(StreamQueue::STATUS_RUNNING))
			->set(
				'last',
				$qb->createNamedParameter(new DateTime('now'), IQueryBuilder::PARAM_DATE)
			);
		$qb->limitToId($queue->getId());
		$qb->limitToStatus(StreamQueue::STATUS_STANDBY);

		$count = $qb->executeStatement();

		if ($count === 0) {
			throw new QueueStatusException();
		}

		$queue->setStatus(StreamQueue::STATUS_RUNNING);
	}

	/**
	 * Moves a standby item out of the due window until `$until`: `last` is what
	 * the backoff is measured from, so a future time holds the row back without
	 * spending a try, as `RequestQueueRequest::postpone()` does.
	 *
	 * @throws QueueStatusException when the item was not on standby any more
	 */
	public function postpone(StreamQueue $queue, int $until): void {
		$qb = $this->getStreamQueueUpdateSql();
		$qb->set('last', $qb->createNamedParameter(new DateTime('@' . $until), IQueryBuilder::PARAM_DATE));
		$qb->limitToId($queue->getId());
		$qb->limitToStatus(StreamQueue::STATUS_STANDBY);

		if ($qb->executeStatement() === 0) {
			throw new QueueStatusException();
		}

		$queue->setLast($until);
	}

	/**
	 * A cached item has nothing left to record, so its row is deleted rather
	 * than kept as STATUS_SUCCESS; the in-memory status is still set for the
	 * caller. Recovery increments `tries`, which fences out a worker whose
	 * attempt was reclaimed.
	 *
	 * @throws QueueStatusException
	 */
	public function setAsSuccess(StreamQueue &$queue) {
		$qb = $this->getStreamQueueDeleteSql();
		$qb->limitToId($queue->getId());
		$qb->limitToStatus(StreamQueue::STATUS_RUNNING);
		$qb->andWhere($qb->expr()->eq('tries', $qb->createNamedParameter($queue->getTries(), IQueryBuilder::PARAM_INT)));

		$count = $qb->executeStatement();

		if ($count === 0) {
			throw new QueueStatusException();
		}

		$queue->setStatus(StreamQueue::STATUS_SUCCESS);
	}

	/**
	 * @param StreamQueue $queue
	 *
	 * @throws QueueStatusException
	 */
	public function setAsFailure(StreamQueue &$queue) {
		$qb = $this->getStreamQueueUpdateSql();
		$func = $qb->func();
		$expr = $qb->expr();

		$tries = $queue->getTries() + 1;
		$qb->set('status', $qb->createNamedParameter(StreamQueue::STATUS_STANDBY))
			->set('tries', $func->add('tries', $expr->literal(1)))
			->set('last', $qb->createNamedParameter(
				new DateTime('@' . (time() + Backoff::inbound()->jitter($tries))),
				IQueryBuilder::PARAM_DATE
			));
		$qb->limitToId($queue->getId());
		$qb->limitToStatus(StreamQueue::STATUS_RUNNING);
		$qb->andWhere($expr->eq('tries', $qb->createNamedParameter($queue->getTries(), IQueryBuilder::PARAM_INT)));

		$count = $qb->executeStatement();

		if ($count === 0) {
			throw new QueueStatusException();
		}

		// the row is back on standby with one more try against it; saying
		// STATUS_SUCCESS here made the returned model contradict the table
		$queue->setTries($tries);
		$queue->setStatus(StreamQueue::STATUS_STANDBY);
	}

	/**
	 * Return every item stuck `running` since before $before to standby: a
	 * drain that died mid-item leaves it `running`, where `getStandby()` never
	 * sees it. Recovery counts the attempt and starts its retry backoff then.
	 *
	 * @return int the number of items re-queued
	 */
	public function resetStaleRunning(int $before): int {
		$qb = $this->getStreamQueueUpdateSql();
		$now = time();
		$qb->set('status', $qb->createNamedParameter(StreamQueue::STATUS_STANDBY))
			->set('tries', $qb->func()->add('tries', $qb->expr()->literal(1)))
			->set('last', $qb->createNamedParameter(new DateTime('@' . $now), IQueryBuilder::PARAM_DATE));
		$qb->limitToStatus(StreamQueue::STATUS_RUNNING);
		$qb->andWhere(
			$qb->expr()->lt('last', $qb->createNamedParameter(
				new DateTime('@' . $before), IQueryBuilder::PARAM_DATE
			))
		);

		return $qb->executeStatement();
	}

	/**
	 * Drops the items that have exhausted their retries — kept out of
	 * getStandby() by the same threshold, so nothing else would ever remove
	 * them.
	 *
	 * @return int rows removed
	 */
	public function deleteExhausted(int $maxTries = self::MAX_TRIES): int {
		$qb = $this->getStreamQueueDeleteSql();
		$qb->limitToStatus(StreamQueue::STATUS_STANDBY);
		$qb->andWhere(
			$qb->expr()->gte('tries', $qb->createNamedParameter($maxTries, IQueryBuilder::PARAM_INT))
		);

		return $qb->executeStatement();
	}

	/**
	 * Drops leftover STATUS_SUCCESS rows: they are done and nothing reads them.
	 *
	 * @return int rows removed
	 */
	public function deleteCompleted(): int {
		$qb = $this->getStreamQueueDeleteSql();
		$qb->limitToStatus(StreamQueue::STATUS_SUCCESS);

		return $qb->executeStatement();
	}

	/**
	 * @param StreamQueue $queue
	 */
	public function delete(StreamQueue $queue): bool {
		$qb = $this->getStreamQueueDeleteSql();
		$qb->limitToId($queue->getId());
		$qb->limitToStatus($queue->getStatus());
		$qb->andWhere($qb->expr()->eq('tries', $qb->createNamedParameter($queue->getTries(), IQueryBuilder::PARAM_INT)));

		return $qb->executeStatement() > 0;
	}
}
