<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Db;

use OCA\Social\Db\StreamQueueRequest;
use OCA\Social\Model\StreamQueue;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\MiscService;
use OCP\DB\QueryBuilder\IFunctionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\QueryBuilder\IQueryFunction;
use OCP\IDBConnection;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * An item whose processing takes the process down never reaches
 * `setAsFailure()`. Recovery counts the attempt and starts its retry delay.
 */
#[AllowMockObjectsWithoutExpectations]
class StreamQueueStaleRunningTest extends TestCase {
	public function testFailedAttemptUpdatesThePassedQueueObject(): void {
		$where = [];
		$queryBuilder = $this->createMock(IQueryBuilder::class);
		$queryBuilder->method('expr')->willReturn(new class extends FakeExpressions {
			public function literal($input, $type = null): string {
				return (string)$input;
			}
		});
		$queryBuilder->method('func')->willReturn(new class {
			public function add($left, $right): string {
				return $left . ' + ' . $right;
			}
		});
		$queryBuilder->method('createNamedParameter')->willReturnCallback(static fn ($value): mixed => $value);
		$queryBuilder->method('getColumnName')->willReturnCallback(
			static fn (string $column, string $alias = ''): string => ($alias === '') ? $column : $alias . '.' . $column
		);
		$queryBuilder->method('update')->willReturn($queryBuilder);
		$queryBuilder->method('set')->willReturn($queryBuilder);
		foreach (['where', 'andWhere'] as $method) {
			$queryBuilder->method($method)->willReturnCallback(function (...$predicates) use (&$where, $queryBuilder): IQueryBuilder {
				foreach ($predicates as $predicate) {
					$where[] = (string)$predicate;
				}

				return $queryBuilder;
			});
		}
		$queryBuilder->method('executeStatement')->willReturn(1);
		$connection = $this->createMock(IDBConnection::class);
		$connection->method('getQueryBuilder')->willReturn($queryBuilder);
		$request = new StreamQueueRequest(
			$connection,
			new NullLogger(),
			$this->createStub(IURLGenerator::class),
			$this->createStub(ConfigService::class),
			$this->createStub(MiscService::class)
		);
		$queue = (new StreamQueue('token', StreamQueue::TYPE_CACHE, 'https://remote.example/note/1'))
			->setId(7)
			->setTries(2)
			->setStatus(StreamQueue::STATUS_RUNNING);

		$request->setAsFailure($queue);

		$this->assertSame(3, $queue->getTries());
		$this->assertSame(StreamQueue::STATUS_STANDBY, $queue->getStatus());
		$this->assertContains('tries = 2', $where);
	}

	public function testExhaustedCleanupOnlyDeletesStandbyItems(): void {
		$where = [];
		$queryBuilder = $this->createMock(IQueryBuilder::class);
		$queryBuilder->method('expr')->willReturn(new FakeExpressions());
		$queryBuilder->method('createNamedParameter')->willReturnCallback(static fn ($value): mixed => $value);
		$queryBuilder->method('getColumnName')->willReturnCallback(
			static fn (string $column, string $alias = ''): string => ($alias === '') ? $column : $alias . '.' . $column
		);
		$queryBuilder->method('delete')->willReturn($queryBuilder);
		$queryBuilder->method('andWhere')->willReturnCallback(function (...$predicates) use (&$where, $queryBuilder): IQueryBuilder {
			foreach ($predicates as $predicate) {
				$where[] = (string)$predicate;
			}

			return $queryBuilder;
		});
		$queryBuilder->method('executeStatement')->willReturn(1);
		$connection = $this->createMock(IDBConnection::class);
		$connection->method('getQueryBuilder')->willReturn($queryBuilder);
		$request = new StreamQueueRequest(
			$connection,
			new NullLogger(),
			$this->createStub(IURLGenerator::class),
			$this->createStub(ConfigService::class),
			$this->createStub(MiscService::class)
		);

		$request->deleteExhausted(8);

		$this->assertContains('status = 0', $where);
		$this->assertContains('tries >= 8', $where);
	}

	public function testSuccessfulCompletionIsFencedByAttemptCount(): void {
		$where = [];
		$queryBuilder = $this->createMock(IQueryBuilder::class);
		$queryBuilder->method('expr')->willReturn(new FakeExpressions());
		$queryBuilder->method('createNamedParameter')->willReturnCallback(static fn ($value): mixed => $value);
		$queryBuilder->method('delete')->willReturn($queryBuilder);
		foreach (['where', 'andWhere'] as $method) {
			$queryBuilder->method($method)->willReturnCallback(function (...$predicates) use (&$where, $queryBuilder): IQueryBuilder {
				foreach ($predicates as $predicate) {
					$where[] = (string)$predicate;
				}

				return $queryBuilder;
			});
		}
		$queryBuilder->method('executeStatement')->willReturn(1);
		$connection = $this->createMock(IDBConnection::class);
		$connection->method('getQueryBuilder')->willReturn($queryBuilder);
		$request = new StreamQueueRequest(
			$connection,
			new NullLogger(),
			$this->createStub(IURLGenerator::class),
			$this->createStub(ConfigService::class),
			$this->createStub(MiscService::class)
		);
		$queue = (new StreamQueue('token', StreamQueue::TYPE_CACHE, 'https://remote.example/note/1'))
			->setId(7)
			->setTries(4)
			->setStatus(StreamQueue::STATUS_RUNNING);

		$request->setAsSuccess($queue);

		$this->assertContains('tries = 4', $where, 'an old worker cannot delete a replacement attempt');
		$where = [];
		$queue->setStatus(StreamQueue::STATUS_RUNNING);
		$request->delete($queue);

		$this->assertContains('tries = 4', $where, 'a stale cleanup cannot delete a replacement attempt');
	}

	public function testAStaleRunningItemStartsItsBackoffWhenItIsReaped(): void {
		$before = time();
		$set = [];
		$queryBuilder = $this->createMock(IQueryBuilder::class);
		$queryBuilder->method('expr')->willReturn(new class extends FakeExpressions {
			public function literal($input, $type = null): string {
				return (string)$input;
			}
		});
		$queryBuilder->method('createNamedParameter')->willReturnCallback(
			static fn ($value): mixed => $value instanceof \DateTime ? $value->format('c') : $value
		);
		$increment = $this->createStub(IQueryFunction::class);
		$functions = $this->createMock(IFunctionBuilder::class);
		$functions->expects($this->once())->method('add')->with('tries', $this->anything())
			->willReturn($increment);
		$queryBuilder->method('func')->willReturn($functions);
		$queryBuilder->method('set')->willReturnCallback(
			function (string $column, $value) use (&$set, &$queryBuilder): IQueryBuilder {
				$set[$column] = $value;

				return $queryBuilder;
			}
		);
		$queryBuilder->method('executeStatement')->willReturn(2);

		$connection = $this->createMock(IDBConnection::class);
		$connection->method('getQueryBuilder')->willReturn($queryBuilder);

		$request = new StreamQueueRequest(
			$connection,
			new NullLogger(),
			$this->createStub(IURLGenerator::class),
			$this->createStub(ConfigService::class),
			$this->createStub(MiscService::class)
		);

		$this->assertSame(2, $request->resetStaleRunning(time() - 3600));
		$this->assertSame(StreamQueue::STATUS_STANDBY, $set['status']);
		$this->assertSame($increment, $set['tries']);
		$reapedAt = strtotime((string)$set['last']);
		$this->assertIsInt($reapedAt);
		$this->assertGreaterThanOrEqual($before, $reapedAt);
		$this->assertLessThanOrEqual(time(), $reapedAt);
	}
}
