<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Cron;

use OCA\Social\Db\CoreRequestBuilder;
use OCA\Social\Db\FileCommentsRequest;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Gives the quotes stored before `social_stream.quote_prim` existed
 * (`Version1000Date20261009004200`) the hash of the post they quote, in PHP,
 * as SQLite has no md5(). Then queues `BackfillQuoteCounts`, which counts
 * them on what they quote: a count needs every hash in place first.
 */
class BackfillQuotePrims extends RowBackfill {
	/** Quotes read, and written, per page. */
	public const BATCH = 500;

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

		$page = $this->read($after, $limit);

		$cases = '';
		$values = [];
		$nids = [];
		foreach ($page as $row) {
			$after = (string)$row['nid'];
			$prim = FileCommentsRequest::primOf((string)$row['quote']);
			if ($prim === '' || $prim === (string)($row['quote_prim'] ?? '')) {
				continue;
			}
			$cases .= ' WHEN ? THEN ?';
			$values[] = $after;
			$values[] = $prim;
			$nids[] = $after;
		}

		if ($nids !== []) {
			$this->connection->executeStatement(
				'UPDATE `' . $table . '` SET `quote_prim` = CASE `nid`' . $cases . ' END'
				. ' WHERE `nid` IN (' . implode(', ', array_fill(0, count($nids), '?')) . ')',
				array_merge($values, $nids)
			);
		}

		return (count($page) < $limit) ? null : $after;
	}

	#[\Override]
	protected function keyAfter(string $after): ?string {
		$page = $this->read($after, 1);

		return ($page === []) ? null : (string)$page[0]['nid'];
	}

	/** @return list<array<string, mixed>> up to `$limit` quoting posts after the nid */
	private function read(string $after, int $limit): array {
		return $this->connection->executeQuery(
			'SELECT `nid`, `quote`, `quote_prim` FROM `*PREFIX*' . CoreRequestBuilder::TABLE_STREAM . '` WHERE `nid` > ?'
			. ' AND `quote` IS NOT NULL AND `quote` <> \'\' ORDER BY `nid` ASC LIMIT ' . $limit,
			[$after]
		)->fetchAll();
	}

	#[\Override]
	protected function finish(): void {
		BackfillQuoteCounts::queue($this->jobList);
	}
}
