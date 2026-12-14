<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Cron;

use OCA\Social\Db\CoreRequestBuilder;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Gives the favourites and bookmarks stored before `social_stream_act` had
 * `liked_nid` and `bookmarked_nid` (`Version1000Date20261013100200`) the nid
 * of their post. Until it reaches a mark, the mark sorts last in its list,
 * after every mark set since the upgrade. A mark set again in the meantime
 * has an id of its own by then and is not touched.
 */
class BackfillMarkNids extends RowBackfill {
	/** Mark rows per page. */
	public const BATCH = 1000;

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
		$actions = '*PREFIX*' . CoreRequestBuilder::TABLE_STREAM_ACTIONS;

		$page = $this->read($after, $limit);
		if ($page === []) {
			return null;
		}

		// ids and nids are inlined as integers: bound, PostgreSQL reads the
		// CASE as text, which a BIGINT column does not take
		$cases = '';
		$ids = [];
		foreach ($page as $row) {
			$cases .= ' WHEN ' . (int)$row['id'] . ' THEN ' . (int)$row['nid'];
			$ids[] = (int)$row['id'];
		}

		// each mark only where it is set and still has no id, checked again
		// in the statement, so one set or cleared since the read keeps its own
		foreach (['liked', 'bookmarked'] as $mark) {
			$this->connection->executeStatement(
				'UPDATE `' . $actions . '` SET `' . $mark . '_nid` = CASE `id`' . $cases . ' END'
				. ' WHERE `' . $mark . '` = ? AND `' . $mark . '_nid` = 0 AND `id` IN (' . implode(', ', $ids) . ')',
				['1']
			);
		}

		return (count($page) < $limit) ? null : (string)$page[count($page) - 1]['id'];
	}

	#[\Override]
	protected function keyAfter(string $after): ?string {
		$page = $this->read($after, 1);

		return ($page === []) ? null : (string)$page[0]['id'];
	}

	/** @return list<array<string, mixed>> up to `$limit` marks after the id, with the nid of their post */
	private function read(string $after, int $limit): array {
		return $this->connection->executeQuery(
			'SELECT `sa`.`id`, `s`.`nid` FROM `*PREFIX*' . CoreRequestBuilder::TABLE_STREAM_ACTIONS . '` `sa`'
			. ' INNER JOIN `*PREFIX*' . CoreRequestBuilder::TABLE_STREAM . '` `s` ON `s`.`id_prim` = `sa`.`stream_id_prim`'
			. ' WHERE `sa`.`id` > ? AND ((`sa`.`liked` = ? AND `sa`.`liked_nid` = 0)'
			. ' OR (`sa`.`bookmarked` = ? AND `sa`.`bookmarked_nid` = 0))'
			. ' ORDER BY `sa`.`id` ASC LIMIT ' . $limit,
			[$after, '1', '1']
		)->fetchAll();
	}
}
