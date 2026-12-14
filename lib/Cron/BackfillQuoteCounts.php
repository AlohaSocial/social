<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Cron;

use OCA\Social\Db\CoreRequestBuilder;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\Details;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Recounts `count_quotes` (`Version1000Date20261009004200`) on every post
 * held here that a stored post quotes, as a new quote does
 * (`StreamRequest::recount()`), once `BackfillQuotePrims` has given every
 * stored quote its hash. Until then a post quoted before the upgrade shows
 * only the quotes since. Walks the quoted hashes through their index.
 */
class BackfillQuoteCounts extends RowBackfill {
	/** Quoted posts per page. */
	public const BATCH = 500;

	public const START = '';

	public function __construct(
		ITimeFactory $time,
		IJobList $jobList,
		LoggerInterface $logger,
		private IDBConnection $connection,
		private StreamRequest $streamRequest,
	) {
		parent::__construct($time, $jobList, $logger);
	}

	#[\Override]
	public function page(string $after, int $limit = self::BATCH): ?string {
		// `*PREFIX*` is what the connection rewrites; there is no public API
		// that hands the prefix over as a string
		$table = '*PREFIX*' . CoreRequestBuilder::TABLE_STREAM;

		$prims = $this->read($after, $limit);
		if ($prims === []) {
			return null;
		}

		$quoted = $this->connection->executeQuery(
			'SELECT `id`, `details` FROM `' . $table . '`'
			. ' WHERE `id_prim` IN (' . implode(', ', array_fill(0, count($prims), '?')) . ')',
			$prims
		)->fetchAll();
		foreach ($quoted as $row) {
			$details = json_decode((string)($row['details'] ?? ''), true);
			$post = new Stream();
			$post->setId((string)$row['id']);
			$post->setDetailsAll(is_array($details) ? $details : []);
			$this->streamRequest->recount($post, Details::QUOTES);
		}

		return (count($prims) < $limit) ? null : $prims[count($prims) - 1];
	}

	#[\Override]
	protected function keyAfter(string $after): ?string {
		return $this->read($after, 1)[0] ?? null;
	}

	/** @return list<string> up to `$limit` quoted hashes after the key */
	private function read(string $after, int $limit): array {
		return array_map(
			static fn (array $row): string => (string)$row['quote_prim'],
			$this->connection->executeQuery(
				'SELECT DISTINCT `quote_prim` FROM `*PREFIX*' . CoreRequestBuilder::TABLE_STREAM . '` WHERE `quote_prim` > ?'
				. ' ORDER BY `quote_prim` ASC LIMIT ' . $limit,
				[$after]
			)->fetchAll()
		);
	}
}
