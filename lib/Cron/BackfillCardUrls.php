<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Cron;

use OCA\Social\Db\CoreRequestBuilder;
use OCA\Social\Service\ConfigService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Gives the link previews stored before `social_stream_card.url_prim` existed
 * (`Version1000Date20261223020001`) the hash of their address, in PHP, as
 * SQLite has no md5(). At the end it sets `stream_card_urls_filled`, which
 * lets the reads by address go by the hash alone.
 */
class BackfillCardUrls extends RowBackfill {
	/** Cards read, and written, per page. */
	public const BATCH = 500;

	public function __construct(
		ITimeFactory $time,
		IJobList $jobList,
		LoggerInterface $logger,
		private IDBConnection $connection,
		private ConfigService $configService,
	) {
		parent::__construct($time, $jobList, $logger);
	}

	#[\Override]
	public function page(string $after, int $limit = self::BATCH): ?string {
		$page = $this->read($after, $limit);

		$cases = '';
		$values = [];
		$prims = [];
		foreach ($page as $row) {
			$after = (string)$row['stream_id_prim'];
			if ($row['url_prim'] !== null) {
				continue;
			}
			$cases .= ' WHEN ? THEN ?';
			$values[] = $after;
			$values[] = md5((string)$row['url']);
			$prims[] = $after;
		}

		if ($prims !== []) {
			// a card replaced meanwhile has written its own hash
			$this->connection->executeStatement(
				'UPDATE `*PREFIX*' . CoreRequestBuilder::TABLE_STREAM_CARDS . '` SET `url_prim` = CASE `stream_id_prim`' . $cases . ' END'
				. ' WHERE `url_prim` IS NULL AND `stream_id_prim` IN (' . implode(', ', array_fill(0, count($prims), '?')) . ')',
				array_merge($values, $prims)
			);
		}

		return (count($page) < $limit) ? null : $after;
	}

	#[\Override]
	protected function keyAfter(string $after): ?string {
		$page = $this->read($after, 1);

		return ($page === []) ? null : (string)$page[0]['stream_id_prim'];
	}

	#[\Override]
	protected function finish(): void {
		$this->configService->setAppValue(ConfigService::SOCIAL_STREAM_CARD_URLS_FILLED, '1');
	}

	/** @return list<array<string, mixed>> up to `$limit` cards after the key */
	private function read(string $after, int $limit): array {
		return $this->connection->executeQuery(
			'SELECT `stream_id_prim`, `url`, `url_prim` FROM `*PREFIX*' . CoreRequestBuilder::TABLE_STREAM_CARDS . '`'
			. ' WHERE `stream_id_prim` > ? ORDER BY `stream_id_prim` ASC LIMIT ' . $limit,
			[$after]
		)->fetchAll();
	}
}
