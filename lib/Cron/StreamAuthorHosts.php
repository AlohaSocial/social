<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Cron;

use OCA\Social\Db\CoreRequestBuilder;
use OCA\Social\Db\DomainBlocksRequestBuilder;
use OCA\Social\Service\ConfigService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Fills in `social_stream.author_host` for older posts. Queued by
 * `Version1000Date20261008000503` so the upgrade does not walk the largest
 * table in maintenance mode. A `RowBackfill` over `social_stream` by `nid`;
 * at the end it sets `stream_author_hosts_filled`, which lets the domain
 * filters stop also matching by actor id.
 */
class StreamAuthorHosts extends RowBackfill {
	/** Rows read per page. */
	public const BATCH = 1000;

	public function __construct(
		ITimeFactory $time,
		private IDBConnection $connection,
		private ConfigService $configService,
		IJobList $jobList,
		LoggerInterface $logger,
	) {
		parent::__construct($time, $jobList, $logger);
	}

	/**
	 * Fills in one page of rows after a nid; a row written twice is written
	 * with the same host.
	 */
	#[\Override]
	public function page(string $after, int $limit = self::BATCH): ?string {
		$rows = $this->read($after, $limit);

		// one statement per host rather than per row: a page is mostly a
		// few instances. An id with no host is written as '' rather than
		// left NULL, which the filters read as not reached yet
		$byHost = [];
		foreach ($rows as $row) {
			$after = (string)$row['nid'];
			if ($row['author_host'] !== null) {
				continue;
			}
			$byHost[DomainBlocksRequestBuilder::authorHostOf((string)($row['attributed_to'] ?? ''))][] = $after;
		}

		foreach ($byHost as $host => $nids) {
			$this->connection->executeStatement(
				'UPDATE `*PREFIX*' . CoreRequestBuilder::TABLE_STREAM . '` SET `author_host` = ?'
				. ' WHERE `author_host` IS NULL AND `nid` IN (' . implode(', ', array_fill(0, count($nids), '?')) . ')',
				array_merge([strval($host)], $nids)
			);
		}

		return (count($rows) < $limit) ? null : $after;
	}

	#[\Override]
	protected function keyAfter(string $after): ?string {
		$rows = $this->read($after, 1);

		return ($rows === []) ? null : (string)$rows[0]['nid'];
	}

	#[\Override]
	protected function finish(): void {
		$this->configService->setAppValue(ConfigService::SOCIAL_STREAM_AUTHOR_HOSTS_FILLED, '1');
	}

	/** @return list<array<string, mixed>> up to `$limit` rows after the nid */
	private function read(string $after, int $limit): array {
		// `*PREFIX*` is what the connection rewrites; there is no public API
		// that hands the prefix over as a string. A plain range on the primary
		// key: asking for `author_host IS NULL` here as well would invite the
		// planner to read the host index instead and sort every NULL row of
		// the table for one page
		return $this->connection->executeQuery(
			'SELECT `nid`, `attributed_to`, `author_host` FROM `*PREFIX*' . CoreRequestBuilder::TABLE_STREAM . '`'
			. ' WHERE `nid` > ?'
			. ' ORDER BY `nid` ASC LIMIT ' . $limit,
			[$after]
		)->fetchAll();
	}
}
