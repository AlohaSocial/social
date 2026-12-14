<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Cron;

use OCA\Social\Db\CoreRequestBuilder;
use OCA\Social\Model\ActivityPub\Internal\SocialAppNotification;
use OCA\Social\Model\Details;
use OCA\Social\Tools\Model\Cache;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Removes from older rows the copies nothing reads back: the decoded `object`
 * beside `content` in `cache`, and the whole post or actor in a notification's
 * `details`. Newer rows are written without them (`CacheItem::jsonSerialize()`,
 * `TDetails::setDetailItem()`). Queued by `Version1000Date20261012000100`, it
 * walks `social_stream` by `nid` as a `RowBackfill`.
 */
class CompactStoredCopies extends RowBackfill {
	/** Rows read per page; the columns read are the two large ones. */
	public const BATCH = 500;

	public function __construct(
		ITimeFactory $time,
		private IDBConnection $connection,
		IJobList $jobList,
		LoggerInterface $logger,
	) {
		parent::__construct($time, $jobList, $logger);
	}

	/**
	 * Compacts one page of rows after a nid; a row compacted twice is written
	 * the same the second time.
	 */
	#[\Override]
	public function page(string $after, int $limit = self::BATCH): ?string {
		$rows = $this->read($after, $limit);

		foreach ($rows as $row) {
			$after = (string)$row['nid'];
			$cache = self::compactCache((string)($row['cache'] ?? ''));
			$details = ($row['type'] === SocialAppNotification::TYPE)
				? self::compactNotificationDetails((string)($row['details'] ?? ''))
				: null;
			if ($cache === null && $details === null) {
				continue;
			}

			$set = [];
			$params = [];
			if ($cache !== null) {
				$set[] = '`cache` = ?';
				$params[] = $cache;
			}
			if ($details !== null) {
				$set[] = '`details` = ?';
				$params[] = $details;
			}
			$params[] = $after;
			$this->connection->executeStatement(
				'UPDATE `*PREFIX*' . CoreRequestBuilder::TABLE_STREAM . '` SET ' . implode(', ', $set) . ' WHERE `nid` = ?',
				$params
			);
		}

		return (count($rows) < $limit) ? null : $after;
	}

	#[\Override]
	protected function keyAfter(string $after): ?string {
		$rows = $this->read($after, 1);

		return ($rows === []) ? null : (string)$rows[0]['nid'];
	}

	/** @return list<array<string, mixed>> up to `$limit` rows after the nid */
	private function read(string $after, int $limit): array {
		// `*PREFIX*` is what the connection rewrites; there is no public API
		// that hands the prefix over as a string
		return $this->connection->executeQuery(
			'SELECT `nid`, `type`, `cache`, `details` FROM `*PREFIX*' . CoreRequestBuilder::TABLE_STREAM . '`'
			. ' WHERE `nid` > ?'
			. ' ORDER BY `nid` ASC LIMIT ' . $limit,
			[$after]
		)->fetchAll();
	}

	/**
	 * The cache written again as it is written now, or null when it holds no
	 * decoded copy to drop.
	 */
	public static function compactCache(string $stored): ?string {
		if (!str_contains($stored, '"object"')) {
			return null;
		}
		$data = json_decode($stored, true);
		if (!is_array($data)) {
			return null;
		}

		$cache = new Cache();
		$cache->import($data);

		$compact = json_encode($cache, JSON_UNESCAPED_SLASHES);

		return is_string($compact) ? $compact : null;
	}

	/**
	 * A notification's details without the post or actor copied into them,
	 * or null when there is neither.
	 */
	public static function compactNotificationDetails(string $stored): ?string {
		$data = json_decode($stored, true);
		if (!is_array($data)
			|| (!array_key_exists(Details::POST, $data) && !array_key_exists(Details::ACTOR, $data))) {
			return null;
		}
		unset($data[Details::POST], $data[Details::ACTOR]);
		$compact = json_encode($data);

		return is_string($compact) ? $compact : null;
	}
}
