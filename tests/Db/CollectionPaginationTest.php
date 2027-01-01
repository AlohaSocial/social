<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Db;

use OCA\Social\Db\CollectionsRequest;
use OCA\Social\Db\SocialCoreQueryBuilder;
use OCA\Social\Db\SocialQueryBuilder;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Model\Client\Collection;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class CollectionPaginationTest extends TestCase {
	/** @param int[] $hidden */
	private function ids(int $total, array $hidden, int $limit, int $offset): array {
		$notes = [];
		$prims = [];
		for ($i = 1; $i <= $total; $i++) {
			$note = new Note();
			$note->setId('https://example.org/posts/' . $i);
			$prim = md5($note->getId());
			$prims[] = $prim;
			if (!in_array($i, $hidden, true)) {
				$notes[$prim] = $note;
			}
		}

		$request = $this->getMockBuilder(CollectionsRequest::class)
			->disableOriginalConstructor()
			->onlyMethods(['getItemPrims', 'getStreamSelectSql', 'getStreamsFromRequest'])
			->getMock();
		$request->method('getItemPrims')->willReturnCallback(
			static fn (Collection $collection, int $limit, int $offset): array => array_slice($prims, $offset, $limit)
		);
		$batch = [];
		$qb = $this->createMock(SocialQueryBuilder::class);
		$qb->method('expr')->willReturn(new FakeExpressions());
		$qb->method('createNamedParameter')->willReturnCallback(function ($value) use (&$batch): string {
			$batch = $value;
			return ':prims';
		});
		$qb->expects($this->atLeastOnce())->method('limitToViewer')
			->with('sd', 'f', true, true, SocialCoreQueryBuilder::HIDDEN_DIRECT);
		$request->method('getStreamSelectSql')->willReturn($qb);
		$request->method('getStreamsFromRequest')->willReturnCallback(static function () use ($notes, &$batch): array {
			return array_values(array_reverse(array_intersect_key($notes, array_flip($batch)), true));
		});

		return array_map(static fn (Note $note): int => (int)basename($note->getId()), $request->getItems(new Collection(), $limit, $offset));
	}

	public function testHiddenFirstItemDoesNotEndTheFirstPageEarly(): void {
		$this->assertSame(range(2, 41), $this->ids(60, [1], 40, 0));
	}

	public function testOffsetCountsVisibleItemsAndKeepsOwnerOrder(): void {
		$this->assertSame(range(42, 60), $this->ids(60, [1], 40, 40));
	}

	public function testRefillsAcrossFullyHiddenBatchAndRemotePlaylistBoundary(): void {
		$this->assertSame(range(251, 260), $this->ids(300, range(1, 150), 10, 100));
	}

	public function testEndAndOutOfRangeOffset(): void {
		$this->assertSame([], $this->ids(60, [1], 40, 59));
		$this->assertSame([], $this->ids(60, range(1, 60), 40, 0));
	}

	public function testUnfilteredOwnerPageRetainsOrder(): void {
		$this->assertSame(range(41, 60), $this->ids(60, [], 40, 40));
	}
}
