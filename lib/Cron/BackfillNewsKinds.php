<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Cron;

use OCA\Social\Db\CoreRequestBuilder;
use OCA\Social\Model\ActivityPub\Stream;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Works out `social_stream.news_kind` for the posts stored before it existed
 * (`Version1000Date20260917000005`), in PHP, as finding a link that is not a
 * mention or a hashtag is no question for SQL. A post not reached yet is
 * `null` and left out of the News timeline; a post with a kind is skipped.
 */
class BackfillNewsKinds extends RowBackfill {
	/**
	 * Posts per page: one placeholder a row plus the kind stays well inside
	 * SQLite's limit of 32,766 bound parameters.
	 */
	public const BATCH = 5000;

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
		$stream = '*PREFIX*' . CoreRequestBuilder::TABLE_STREAM;

		$page = $this->read($after, $limit);

		// one statement per kind per page rather than one per row
		$byKind = [];
		foreach ($page as $row) {
			$after = (string)$row['nid'];
			$kind = Stream::newsKindOf((string)($row['content'] ?? ''), (string)($row['subtype'] ?? ''));
			$byKind[$kind][] = $after;
		}

		foreach ($byKind as $kind => $nids) {
			$this->connection->executeStatement(
				'UPDATE `' . $stream . '` SET `news_kind` = ?'
				. ' WHERE `news_kind` IS NULL AND `nid` IN (' . implode(', ', array_fill(0, count($nids), '?')) . ')',
				array_merge([$kind], $nids)
			);
		}

		return (count($page) < $limit) ? null : $after;
	}

	#[\Override]
	protected function keyAfter(string $after): ?string {
		$page = $this->read($after, 1);

		return ($page === []) ? null : (string)$page[0]['nid'];
	}

	/** @return list<array<string, mixed>> up to `$limit` posts without a kind after the nid */
	private function read(string $after, int $limit): array {
		return $this->connection->executeQuery(
			'SELECT `nid`, `content`, `subtype` FROM `*PREFIX*' . CoreRequestBuilder::TABLE_STREAM . '`'
			. ' WHERE `nid` > ? AND `news_kind` IS NULL ORDER BY `nid` ASC LIMIT ' . $limit,
			[$after]
		)->fetchAll();
	}
}
