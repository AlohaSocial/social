<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Cron;

use OCA\Social\Db\ActionsRequest;
use OCA\Social\Db\CoreRequestBuilder;
use OCA\Social\Db\FileCommentsRequest;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Gives the poll votes stored before `social_action.poll_prim` existed
 * (`Version1000Date20261008000500`) the key of their poll. Until it reaches a
 * vote, the closed-poll sweep does not count its voter among those told the
 * poll has closed. Keyset on `id_prim`, so a vote left at `''` cannot bring
 * the same page back.
 */
class BackfillPollVotes extends RowBackfill {
	/** Rows per page and per update: three placeholders a row, inside SQLite's ceiling. */
	public const BATCH = 2000;

	public const START = '';

	public function __construct(
		ITimeFactory $time,
		IJobList $jobList,
		LoggerInterface $logger,
		private IDBConnection $connection,
	) {
		parent::__construct($time, $jobList, $logger);
	}

	#[\Override]
	public function page(string $after, int $limit = self::BATCH): ?string {
		// `*PREFIX*` is what the connection rewrites; there is no public API
		// that hands the prefix over as a string
		$table = '*PREFIX*' . CoreRequestBuilder::TABLE_ACTIONS;

		$page = $this->read($after, $limit);

		$prims = [];
		$cases = '';
		$values = [];
		foreach ($page as $row) {
			$after = (string)$row['id_prim'];
			$poll = FileCommentsRequest::primOf(ActionsRequest::pollOfVote('Vote', (string)$row['object_id']));
			if ($poll === '') {
				continue;
			}

			$prims[] = $after;
			$cases .= ' WHEN ? THEN ?';
			$values[] = $after;
			$values[] = $poll;
		}

		if ($prims !== []) {
			$this->connection->executeStatement(
				'UPDATE `' . $table . '` SET `poll_prim` = CASE `id_prim`' . $cases . ' END'
				. ' WHERE `id_prim` IN (' . implode(', ', array_fill(0, count($prims), '?')) . ')',
				array_merge($values, $prims)
			);
		}

		return (count($page) < $limit) ? null : $after;
	}

	#[\Override]
	protected function keyAfter(string $after): ?string {
		$page = $this->read($after, 1);

		return ($page === []) ? null : (string)$page[0]['id_prim'];
	}

	/** @return list<array<string, mixed>> up to `$limit` votes without a poll after the key */
	private function read(string $after, int $limit): array {
		return $this->connection->executeQuery(
			'SELECT `id_prim`, `object_id` FROM `*PREFIX*' . CoreRequestBuilder::TABLE_ACTIONS . '`'
			. ' WHERE `type` = ? AND (`poll_prim` = \'\' OR `poll_prim` IS NULL) AND `id_prim` > ?'
			. ' ORDER BY `id_prim` ASC LIMIT ' . $limit,
			['Vote', $after]
		)->fetchAll();
	}
}
