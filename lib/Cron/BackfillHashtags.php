<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Cron;

use OCA\Social\AppInfo\Application;
use OCA\Social\Db\CoreRequestBuilder;
use OCA\Social\Db\FollowedTagsRequest;
use OCA\Social\Db\StreamRequest;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\IAppConfig;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Brings the `social_stream_tag.hashtag` rows written before tags were stored
 * normalised into the one form a hashtag is compared in
 * (`FollowedTagsRequest::normalise()`; `Version1000Date20260925000001`).
 * Until it reaches a row, that post is missing from the timeline and the
 * followed-tags join of a tag it spelled another way.
 *
 * Keyset-paged on the primary key. MySQL and PostgreSQL read only the rows
 * that are not lowercase; SQLite's `LOWER()` folds ASCII only, so every row is
 * read and compared here. A row that would collide with another tag of the
 * same post under the unique (stream_id, hashtag) index is deleted instead.
 * When it is done it drops the trends' bucket mark, so the next trends pass
 * counts the window again from the rewritten rows.
 */
class BackfillHashtags extends RowBackfill {
	/**
	 * Rows per page. The rewrite binds three parameters a row — `WHEN`,
	 * `THEN` and the `IN` — so 5,000 stays inside SQLite's 32,766.
	 */
	public const BATCH = 5000;

	public function __construct(
		ITimeFactory $time,
		IJobList $jobList,
		LoggerInterface $logger,
		private IDBConnection $connection,
		private IAppConfig $appConfig,
	) {
		parent::__construct($time, $jobList, $logger);
	}

	#[\Override]
	public function page(string $after, int $limit = self::BATCH): ?string {
		// `*PREFIX*` is what the connection rewrites; there is no public API
		// that hands the prefix over as a string
		$table = '`*PREFIX*' . CoreRequestBuilder::TABLE_STREAM_TAGS . '`';

		$page = $this->read($after, $limit);
		if ($page === []) {
			return null;
		}

		$changing = array_values(array_filter(
			$page,
			static fn (array $row): bool => FollowedTagsRequest::normalise((string)$row['hashtag']) !== (string)$row['hashtag']
		));
		if ($changing !== []) {
			$streams = array_values(array_unique(array_map(
				static fn (array $row): string => (string)$row['stream_id'], $changing
			)));
			$siblings = $this->connection->executeQuery(
				'SELECT `stream_id`, `hashtag` FROM ' . $table
				. ' WHERE `stream_id` IN (' . implode(', ', array_fill(0, count($streams), '?')) . ')',
				$streams
			)->fetchAll();

			$plan = self::plan($changing, $siblings);
			$this->apply($table, $plan['update'], $plan['delete']);
		}

		return (count($page) < $limit) ? null : (string)$page[count($page) - 1]['id'];
	}

	#[\Override]
	protected function keyAfter(string $after): ?string {
		$page = $this->read($after, 1);

		return ($page === []) ? null : (string)$page[0]['id'];
	}

	/** @return list<array<string, mixed>> up to `$limit` rows after the id */
	private function read(string $after, int $limit): array {
		$folds = ($this->connection->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE)
			? ' AND `hashtag` <> LOWER(`hashtag`)'
			: '';

		return $this->connection->executeQuery(
			'SELECT `id`, `stream_id`, `hashtag` FROM `*PREFIX*' . CoreRequestBuilder::TABLE_STREAM_TAGS . '`'
			. ' WHERE `id` > ?' . $folds . ' ORDER BY `id` ASC LIMIT ' . $limit,
			[$after]
		)->fetchAll();
	}

	#[\Override]
	protected function finish(): void {
		$this->appConfig->deleteKey(Application::APP_ID, StreamRequest::TREND_BUCKETS_MARK);
	}

	/**
	 * What to do with the rows of one page whose tag is not normalised: each
	 * becomes its normalised tag unless another row of the same post already
	 * holds it (or will, earlier in this page), and is deleted then. A tag
	 * that normalises to nothing is deleted too.
	 *
	 * @param list<array{id: int|string, stream_id: string, hashtag: string}> $changing in id order
	 * @param list<array{stream_id: string, hashtag: string}> $siblings every tag row of those posts
	 *
	 * @return array{update: array<int, string>, delete: list<int>}
	 */
	public static function plan(array $changing, array $siblings): array {
		$taken = [];
		foreach ($siblings as $row) {
			$tag = (string)$row['hashtag'];
			if (FollowedTagsRequest::normalise($tag) === $tag) {
				$taken[$row['stream_id'] . "\0" . $tag] = true;
			}
		}

		$update = [];
		$delete = [];
		foreach ($changing as $row) {
			$tag = FollowedTagsRequest::normalise((string)$row['hashtag']);
			$key = $row['stream_id'] . "\0" . $tag;
			if ($tag === '' || isset($taken[$key])) {
				$delete[] = (int)$row['id'];
				continue;
			}

			$taken[$key] = true;
			$update[(int)$row['id']] = $tag;
		}

		return ['update' => $update, 'delete' => $delete];
	}

	/**
	 * @param array<int, string> $update id => tag
	 * @param list<int> $delete
	 */
	private function apply(string $table, array $update, array $delete): void {
		if ($delete !== []) {
			$this->connection->executeStatement(
				'DELETE FROM ' . $table . ' WHERE `id` IN (' . implode(', ', array_fill(0, count($delete), '?')) . ')',
				$delete
			);
		}

		if ($update === []) {
			return;
		}

		$cases = '';
		$values = [];
		foreach ($update as $id => $tag) {
			$cases .= ' WHEN ? THEN ?';
			$values[] = $id;
			$values[] = $tag;
		}

		$this->connection->executeStatement(
			'UPDATE ' . $table . ' SET `hashtag` = CASE `id`' . $cases . ' END'
			. ' WHERE `id` IN (' . implode(', ', array_fill(0, count($update), '?')) . ')',
			array_merge($values, array_keys($update))
		);
	}
}
