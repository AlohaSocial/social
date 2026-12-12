<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Cron;

use OCA\Social\Cron\BackfillMarkNids;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The background pass that gives the favourites and bookmarks stored before
 * `liked_nid` and `bookmarked_nid` the nid of their post.
 */
#[RequiresPhpExtension('pdo_sqlite')]
class BackfillMarkNidsTest extends TestCase {
	private SqliteConnection $connection;

	protected function setUp(): void {
		parent::setUp();
		$this->connection = new SqliteConnection(
			'CREATE TABLE social_stream (nid INTEGER PRIMARY KEY, id_prim TEXT)',
			'CREATE TABLE social_stream_act (id INTEGER PRIMARY KEY, stream_id_prim TEXT, liked INTEGER, bookmarked INTEGER,'
			. ' liked_nid INTEGER NOT NULL DEFAULT 0, bookmarked_nid INTEGER NOT NULL DEFAULT 0)'
		);
		$this->connection->insert('social_stream', ['nid' => 700, 'id_prim' => 'post-a']);
		$this->connection->insert('social_stream', ['nid' => 900, 'id_prim' => 'post-b']);
	}

	/** @param array<string, mixed> $values */
	private function mark(int $id, string $post, array $values): void {
		$this->connection->insert('social_stream_act', array_merge(
			['id' => $id, 'stream_id_prim' => $post, 'liked' => 0, 'bookmarked' => 0], $values
		));
	}

	private function backfill(): void {
		$job = new BackfillMarkNids(
			$this->createStub(ITimeFactory::class), $this->createStub(IJobList::class),
			$this->createStub(LoggerInterface::class), $this->connection,
		);
		$after = BackfillMarkNids::START;
		while (($after = $job->page($after)) !== null) {
			if (count($this->connection->reads) > 10) {
				$this->fail('the backfill keeps asking for pages: it does not advance');
			}
		}
	}

	/** @return array<int, array{liked_nid: int, bookmarked_nid: int}> */
	private function nids(): array {
		$nids = [];
		foreach ($this->connection->rows('SELECT id, liked_nid, bookmarked_nid FROM social_stream_act') as $row) {
			$nids[(int)$row['id']] = ['liked_nid' => (int)$row['liked_nid'], 'bookmarked_nid' => (int)$row['bookmarked_nid']];
		}

		return $nids;
	}

	public function testEachSetMarkGetsThePostsNidAndAClearedOneStaysZero(): void {
		$this->mark(1, 'post-a', ['liked' => 1]);
		$this->mark(2, 'post-b', ['liked' => 1, 'bookmarked' => 1]);
		$this->mark(3, 'post-a', ['bookmarked' => 1]);
		$this->mark(4, 'post-b', []);
		$this->mark(5, 'gone', ['liked' => 1]);

		$this->backfill();

		$this->assertSame([
			1 => ['liked_nid' => 700, 'bookmarked_nid' => 0],
			2 => ['liked_nid' => 900, 'bookmarked_nid' => 900],
			3 => ['liked_nid' => 0, 'bookmarked_nid' => 700],
			4 => ['liked_nid' => 0, 'bookmarked_nid' => 0],
			5 => ['liked_nid' => 0, 'bookmarked_nid' => 0],
		], $this->nids());
	}

	/** A mark set again since the upgrade has its own id by then, and keeps it. */
	public function testAMarkWithAnIdIsLeftAlone(): void {
		$this->mark(1, 'post-a', ['liked' => 1, 'liked_nid' => 12345, 'bookmarked' => 1]);

		$this->backfill();

		$this->assertSame([1 => ['liked_nid' => 12345, 'bookmarked_nid' => 700]], $this->nids());
	}

	public function testEveryPageIsReached(): void {
		$total = BackfillMarkNids::BATCH * 2 + 3;
		for ($id = 1; $id <= $total; $id++) {
			$this->mark($id, 'post-b', ['liked' => 1]);
		}

		$this->backfill();

		$this->assertSame([900], array_values(array_unique(array_column($this->nids(), 'liked_nid'))));
		$this->assertCount(3, $this->connection->reads);
	}
}
