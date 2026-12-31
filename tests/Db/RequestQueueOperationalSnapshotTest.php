<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Db;

use OCA\Social\Db\CoreRequestBuilder;
use OCA\Social\Db\RequestQueueRequest;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\MiscService;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IFunctionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class RequestQueueOperationalSnapshotTest extends TestCase {
	private function query(array $rows, int $failed): RequestQueueRequest {
		$groups = $this->createMock(IResult::class);
		$groups->expects($this->once())->method('closeCursor');
		$groups->method('fetch')->willReturnCallback(static function () use (&$rows): array|false {
			return array_shift($rows) ?? false;
		});
		$failures = $this->createMock(IResult::class);
		$failures->expects($this->once())->method('closeCursor');
		$failures->method('fetchOne')->willReturn((string)$failed);

		$builders = [];
		foreach ([$groups, $failures] as $i => $cursor) {
			$qb = $this->createMock(IQueryBuilder::class);
			$qb->method('expr')->willReturn(new FakeExpressions());
			$functions = $this->createStub(IFunctionBuilder::class);
			$qb->method('func')->willReturn($functions);
			$qb->method('createNamedParameter')->willReturnCallback(
				static fn ($value): string => is_array($value) ? implode(',', $value) : (string)$value
			);
			$qb->expects($this->once())->method('from')->with(CoreRequestBuilder::TABLE_REQUEST_QUEUE);
			$qb->expects($this->once())->method('where')->with($i === 0 ? 'status IN (0,1,8)' : 'status = 0');
			$qb->expects($i === 0 ? $this->once() : $this->never())->method('select')->with('status');
			$qb->expects($i === 0 ? $this->exactly(2) : $this->once())->method('selectAlias');
			$qb->expects($i === 0 ? $this->once() : $this->never())->method('groupBy')->with('status');
			$qb->expects($i === 0 ? $this->never() : $this->once())->method('andWhere')->with('tries > 0');
			$qb->expects($this->never())->method('executeStatement');
			$qb->expects($this->once())->method('executeQuery')->willReturn($cursor);
			$builders[] = $qb;
		}
		$connection = $this->createMock(IDBConnection::class);
		$connection->expects($this->exactly(2))->method('getQueryBuilder')->willReturn(...$builders);

		return new RequestQueueRequest($connection, new NullLogger(), $this->createStub(IURLGenerator::class), $this->createStub(ConfigService::class), $this->createStub(MiscService::class));
	}

	public function testCountsAreExactAndOldestPendingIgnoresAbandoned(): void {
		$request = $this->query([
			['status' => '0', 'total' => '1000', 'oldest' => '2026-12-30 20:00:00'],
			['status' => '1', 'total' => '4', 'oldest' => '2026-12-30 18:00:00'],
			['status' => '8', 'total' => '700', 'oldest' => '2026-12-29 18:00:00'],
		], 501);

		$this->assertSame([
			'waiting' => 1000, 'running' => 4, 'failing' => 501, 'abandoned' => 700,
			'oldestPending' => strtotime('2026-12-30 18:00:00 UTC'),
		], $request->operationalSnapshot());
	}

	public function testNothingPendingHasZeroTimestampAndCounts(): void {
		$this->assertSame([
			'waiting' => 0, 'running' => 0, 'failing' => 0, 'abandoned' => 0, 'oldestPending' => 0,
		], $this->query([], 0)->operationalSnapshot());
	}
}
