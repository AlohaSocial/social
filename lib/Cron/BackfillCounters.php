<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Cron;

use OCA\Social\Db\CoreRequestBuilder;
use OCA\Social\Migration\Version1000Date20261008000600;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Copies the interaction counters of the posts stored before
 * `Version1000Date20261008000600` out of their `details` JSON into the
 * counter columns. Until it reaches a post, the post shows zero replies,
 * likes, boosts and dislikes.
 *
 * Only a column still at zero is written: a counter recounted since the
 * upgrade (`StreamRequest::recount()`, on a like, boost or reply) is newer
 * than the JSON and kept, while the post's other counters are still copied.
 */
class BackfillCounters extends RowBackfill {
	/** Rows read per page; `details` can run to a few kilobytes a row. */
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
		// `*PREFIX*` is what the connection rewrites; there is no public API
		// that hands the prefix over as a string
		$table = '*PREFIX*' . CoreRequestBuilder::TABLE_STREAM;
		$columns = Version1000Date20261008000600::COLUMNS;

		$page = $this->read($after, $limit);

		// the values are int-cast and clamped, so they are inlined rather than bound
		$cases = array_fill_keys($columns, '');
		$nids = [];
		foreach ($page as $row) {
			$after = (string)$row['nid'];
			$nid = (int)$row['nid'];
			$counts = self::countsOf((string)($row['details'] ?? ''));
			foreach ($counts as $key => $count) {
				$column = $columns[$key];
				if ((int)$row[$column] === 0) {
					$cases[$column] .= ' WHEN `nid` = ' . $nid . ' THEN ' . $count;
					$nids[$nid] = $nid;
				}
			}
		}

		$set = [];
		foreach (array_filter($cases) as $column => $when) {
			// a counter written between the read and this statement is kept
			$set[] = '`' . $column . '` = CASE WHEN `' . $column . '` <> 0 THEN `' . $column . '`' . $when
				. ' ELSE `' . $column . '` END';
		}
		if ($set !== []) {
			$this->connection->executeStatement(
				'UPDATE `' . $table . '` SET ' . implode(', ', $set)
				. ' WHERE `nid` IN (' . implode(', ', $nids) . ')'
			);
		}

		return (count($page) < $limit) ? null : $after;
	}

	#[\Override]
	protected function keyAfter(string $after): ?string {
		$page = $this->read($after, 1);

		return ($page === []) ? null : (string)$page[0]['nid'];
	}

	/** @return list<array<string, mixed>> up to `$limit` rows after the nid */
	private function read(string $after, int $limit): array {
		$columns = Version1000Date20261008000600::COLUMNS;

		return $this->connection->executeQuery(
			'SELECT `nid`, `details`, `' . implode('`, `', $columns) . '` FROM `*PREFIX*' . CoreRequestBuilder::TABLE_STREAM . '`'
			. ' WHERE `nid` > ? ORDER BY `nid` ASC LIMIT ' . $limit,
			[$after]
		)->fetchAll();
	}

	/**
	 * The counters a `details` blob holds, as ints from 1 to the largest an
	 * INTEGER column takes everywhere (MySQL strict mode refuses larger); empty
	 * when it holds none worth writing.
	 *
	 * @return array<string, int>
	 */
	public static function countsOf(string $details): array {
		$decoded = json_decode($details, true);
		if (!is_array($decoded)) {
			return [];
		}

		$counts = [];
		foreach (array_keys(Version1000Date20261008000600::COLUMNS) as $key) {
			$value = $decoded[$key] ?? null;
			if (is_numeric($value) && (int)$value > 0) {
				$counts[$key] = min((int)$value, Version1000Date20261008000600::MAX);
			}
		}

		return $counts;
	}
}
