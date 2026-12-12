<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Cron;

use OCA\Social\Cron\BackfillCounters;
use OCA\Social\Migration\Version1000Date20261008000600;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The background pass that copies the counters of the posts stored before
 * the counter columns out of their `details`.
 */
#[RequiresPhpExtension('pdo_sqlite')]
class BackfillCountersTest extends TestCase {
	private const COLUMNS = ['count_replies', 'count_likes', 'count_boosts', 'count_dislikes'];

	private SqliteConnection $connection;

	protected function setUp(): void {
		parent::setUp();
		$this->connection = new SqliteConnection(
			'CREATE TABLE social_stream (nid INTEGER PRIMARY KEY, details TEXT,'
			. ' count_replies INTEGER NOT NULL DEFAULT 0, count_likes INTEGER NOT NULL DEFAULT 0,'
			. ' count_boosts INTEGER NOT NULL DEFAULT 0, count_dislikes INTEGER NOT NULL DEFAULT 0)'
		);
	}

	private function row(int $nid, mixed $details): void {
		$this->connection->insert('social_stream', [
			'nid' => $nid, 'details' => is_string($details) || $details === null ? $details : json_encode($details),
		]);
	}

	/** @return array<string, int> */
	private function counts(int $nid): array {
		$rows = $this->connection->rows('SELECT ' . implode(', ', self::COLUMNS) . ' FROM social_stream WHERE nid = ' . $nid);

		return array_map('intval', $rows[0]);
	}

	private function backfill(): void {
		$job = new BackfillCounters(
			$this->createStub(ITimeFactory::class), $this->createStub(IJobList::class),
			$this->createStub(LoggerInterface::class), $this->connection,
		);
		$after = BackfillCounters::START;
		while (($after = $job->page($after)) !== null) {
			if (count($this->connection->reads) > 20) {
				$this->fail('the backfill keeps asking for pages: it does not advance');
			}
		}
	}

	public function testTheCountersMoveOutOfTheJson(): void {
		$this->row(1, ['replies' => 2, 'likes' => 5, 'boosts' => 1, 'remote_likes' => 4]);
		$this->row(2, ['dislikes' => '3', 'mentions' => []]);
		$this->row(3, []);

		$this->backfill();

		$this->assertSame(['count_replies' => 2, 'count_likes' => 5, 'count_boosts' => 1, 'count_dislikes' => 0], $this->counts(1));
		$this->assertSame(['count_replies' => 0, 'count_likes' => 0, 'count_boosts' => 0, 'count_dislikes' => 3], $this->counts(2));
		$this->assertSame(['count_replies' => 0, 'count_likes' => 0, 'count_boosts' => 0, 'count_dislikes' => 0], $this->counts(3));
	}

	/**
	 * Whatever the JSON holds, what reaches a column is a non-negative int a
	 * signed 32-bit INTEGER can take.
	 */
	public function testOnlyBelievableNumbersAreWritten(): void {
		$this->row(1, ['likes' => -4, 'boosts' => 'many', 'replies' => [3], 'dislikes' => 1e12]);
		$this->row(2, 'not json');
		$this->row(3, null);

		$this->backfill();

		$this->assertSame(
			['count_replies' => 0, 'count_likes' => 0, 'count_boosts' => 0, 'count_dislikes' => Version1000Date20261008000600::MAX],
			$this->counts(1)
		);
		$this->assertSame(0, array_sum($this->counts(2)));
		$this->assertSame(0, array_sum($this->counts(3)));
	}

	public function testEveryPageIsReached(): void {
		$total = BackfillCounters::BATCH * 2 + 7;
		for ($nid = 1; $nid <= $total; $nid++) {
			// most rows carry nothing to move, so a page can write nothing
			// and the walk still has to go on to the next one
			$this->row($nid, ($nid % 500 === 0 || $nid === $total) ? ['likes' => $nid] : []);
		}

		$this->backfill();

		$this->assertSame(500, $this->counts(500)['count_likes']);
		$this->assertSame($total, $this->counts($total)['count_likes']);
		$this->assertCount(3, $this->connection->reads);
	}

	/**
	 * The app runs while the job works its way through: a like on an old post
	 * recounts its likes, which is newer than the JSON and kept, and its
	 * other counters, still at zero, are copied all the same.
	 */
	public function testACounterRecountedBeforeTheJobReachesThePostIsKept(): void {
		$this->row(1, ['likes' => 5, 'replies' => 3, 'boosts' => 2]);
		$this->connection->pdo->exec('UPDATE social_stream SET count_likes = 6 WHERE nid = 1');

		$this->backfill();

		$this->assertSame(['count_replies' => 3, 'count_likes' => 6, 'count_boosts' => 2, 'count_dislikes' => 0], $this->counts(1));
	}

	/** Run again, it leaves what it filled, and anything recounted since, alone. */
	public function testARowAlreadyFilledIsNotOverwrittenWithTheStaleJson(): void {
		$this->row(1, ['likes' => 5]);
		$this->backfill();
		$this->connection->pdo->exec('UPDATE social_stream SET count_likes = 9 WHERE nid = 1');

		$this->backfill();

		$this->assertSame(9, $this->counts(1)['count_likes']);
	}
}
