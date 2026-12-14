<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Db;

use DateTime;
use OCA\Social\Db\RequestQueueRequest;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\MiscService;
use OCA\Social\Service\RequestQueueService;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\QueryBuilder\IQueryFunction;
use OCP\IDBConnection;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Which queued deliveries a drain takes, and which it gives up on.
 *
 * A row whose host the circuit breaker holds back is postponed without
 * spending a try. Ordered by the try count, those rows sorted ahead of every
 * retry to a healthy host; given up on by the try count alone, the rows of an
 * instance that had gone away were kept for ever.
 */
#[AllowMockObjectsWithoutExpectations]
class RequestQueueStandbyTest extends TestCase {
	/** @var list<array{string, string}> one entry per orderBy()/addOrderBy() of the statement being built */
	private array $order = [];
	/** @var list<array{where: list<string>, order: list<array{string, string}>, limit: ?int}> every SELECT, in the order they ran */
	private array $selects = [];
	private ?int $limit = null;
	/** @var list<int> how many rows each SELECT answers, in turn; none once empty */
	private array $answers = [];
	/** @var list<list<string>> the predicates of each statement, in the order they ran */
	private array $statements = [];
	/** @var list<string> the predicates of the statement being built */
	private array $where = [];
	private RequestQueueRequest $request;

	protected function setUp(): void {
		$connection = $this->createMock(IDBConnection::class);
		$connection->method('getQueryBuilder')->willReturnCallback(fn (): IQueryBuilder => $this->builder());

		$this->request = new RequestQueueRequest(
			$connection,
			new NullLogger(),
			$this->createStub(IURLGenerator::class),
			$this->createStub(ConfigService::class),
			$this->createStub(MiscService::class)
		);
	}

	private function builder(): IQueryBuilder {
		$this->where = [];
		$this->order = [];
		$this->limit = null;
		$qb = $this->createMock(IQueryBuilder::class);
		$qb->method('expr')->willReturn(new FakeExpressions());
		$qb->method('createNamedParameter')->willReturnCallback(
			static fn ($value): string => $value instanceof DateTime ? '@' . $value->getTimestamp() : (is_array($value) ? implode(',', $value) : (string)$value)
		);
		$qb->method('getColumnName')->willReturnCallback(
			static fn (string $column, string $alias = ''): string => ($alias === '' ? '' : $alias . '.') . $column
		);
		$qb->method('createFunction')->willReturnCallback(function (string $call): IQueryFunction {
			$function = $this->createStub(IQueryFunction::class);
			$function->method('__toString')->willReturn($call);

			return $function;
		});
		foreach (['where', 'andWhere'] as $method) {
			$qb->method($method)->willReturnCallback(function (...$predicates) use ($qb): IQueryBuilder {
				foreach ($predicates as $predicate) {
					$this->where[] = (string)$predicate;
				}

				return $qb;
			});
		}
		foreach (['orderBy', 'addOrderBy'] as $method) {
			$qb->method($method)->willReturnCallback(function ($sort, $order = null) use ($qb): IQueryBuilder {
				$this->order[] = [(string)$sort, (string)$order];

				return $qb;
			});
		}
		$qb->method('executeStatement')->willReturnCallback(function (): int {
			$this->statements[] = $this->where;

			return 0;
		});
		$qb->method('setMaxResults')->willReturnCallback(function ($limit) use ($qb): IQueryBuilder {
			$this->limit = $limit;

			return $qb;
		});
		$qb->method('executeQuery')->willReturnCallback(function (): IResult {
			$this->statements[] = $this->where;
			$this->selects[] = ['where' => $this->where, 'order' => $this->order, 'limit' => $this->limit];
			$count = (int)array_shift($this->answers);
			$rows = ($count > 0) ? array_map(static fn (int $id): array => ['id' => $id], range(1, $count)) : [];
			$result = $this->createStub(IResult::class);
			$result->method('fetch')->willReturnCallback(static function () use (&$rows): array|false {
				return array_shift($rows) ?? false;
			});
			$result->method('fetchOne')->willReturn(false);

			return $result;
		});
		foreach (['select', 'from', 'update', 'set', 'selectAlias', 'addSelect'] as $method) {
			$qb->method($method)->willReturn($qb);
		}

		return $qb;
	}

	/**
	 * Most urgent first, then never attempted, then whatever has waited
	 * longest. Each priority is read on its own and its rows without a `last`
	 * apart from the others: one ORDER BY over everything mixes directions,
	 * and NULL sorts first on MySQL and last on PostgreSQL, so no index could
	 * give the order and every drain sorted all the due rows.
	 */
	public function testTheDrainTakesTheRowThatHasWaitedLongestNotTheOneTriedLeast(): void {
		$this->request->getStandby();

		$this->assertCount(10, $this->selects, 'five priorities, two reads each');
		$priorities = [4, 4, 3, 3, 2, 2, 1, 1, 0, 0];
		foreach ($this->selects as $i => $select) {
			$this->assertContains('rq.priority = ' . $priorities[$i], $select['where']);
			if ($i % 2 === 0) {
				$this->assertContains('rq.last IS NULL', $select['where']);
				$this->assertSame([['rq.id', 'asc']], $select['order']);
			} else {
				$this->assertNotContains('rq.last IS NULL', $select['where']);
				$this->assertSame([['rq.last', 'asc'], ['rq.id', 'asc']], $select['order']);
			}
			$this->assertSame(RequestQueueRequest::STANDBY_BATCH, $select['limit']);
		}
	}

	/**
	 * The rows that have a `last` are read up to now: a postponed row sorts
	 * after them and is not due, so the index walk ends before it.
	 */
	public function testTheRowsWithALastAreReadUpToNow(): void {
		$this->request->getStandby();

		$bound = null;
		foreach ($this->selects[1]['where'] as $predicate) {
			if (preg_match('/^rq\.last <= @(\d+)$/', $predicate, $m) === 1) {
				$bound = (int)$m[1];
			}
		}
		$this->assertNotNull($bound);
		$this->assertEqualsWithDelta(time(), $bound, 2);
	}

	/** Each read asks for what the batch still lacks, and the reads stop once it is full. */
	public function testTheReadsStopOnceTheBatchIsFull(): void {
		$this->answers = [150, 0, 30, RequestQueueRequest::STANDBY_BATCH - 180];

		$this->assertCount(RequestQueueRequest::STANDBY_BATCH, $this->request->getStandby());

		$this->assertSame(
			[RequestQueueRequest::STANDBY_BATCH, 50, 50, 20],
			array_column($this->selects, 'limit')
		);
	}

	/**
	 * A row older than MAX_AGE is abandoned whatever its try count: the
	 * breaker lets one row of a dead host through per hold, and the rest
	 * would never spend their tries.
	 */
	public function testARowOlderThanTheWholeScheduleIsGivenUpOn(): void {
		$this->request->getStandby();

		$byAge = array_values(array_filter(
			$this->statements,
			static fn (array $where): bool => in_array('creation IS NOT NULL', $where, true)
		));
		$this->assertCount(1, $byAge, 'one statement gives up on rows by their age');
		$cutoff = null;
		foreach ($byAge[0] as $predicate) {
			if (preg_match('/^creation < @(\d+)$/', $predicate, $m) === 1) {
				$cutoff = (int)$m[1];
			}
		}
		$this->assertNotNull($cutoff);
		$this->assertEqualsWithDelta(time() - RequestQueueService::MAX_AGE, $cutoff, 2);
	}

	public function testWithoutAnAgeOnlyTheTriesDecide(): void {
		$this->request->abandonExhausted(RequestQueueService::MAX_TRIES);

		$this->assertCount(1, $this->statements);
	}

	/**
	 * The age has to leave every attempt a reachable peer is owed: the whole
	 * schedule, plus a cron interval (twelve minutes) per attempt.
	 */
	public function testTheAgeLimitLeavesTheWholeScheduleItsTime(): void {
		$schedule = 0;
		for ($tries = 1; $tries < RequestQueueService::MAX_TRIES; $tries++) {
			$schedule += RequestQueueService::retryDelay($tries);
		}

		$this->assertGreaterThan($schedule + RequestQueueService::MAX_TRIES * 12 * 60, RequestQueueService::MAX_AGE);
	}

	/**
	 * Whether anything is left under a token is a one-row read, not the
	 * fan-out hydrated with every signed body.
	 */
	public function testWhetherAnythingIsLeftUnderATokenReadsOneRow(): void {
		$this->assertFalse($this->request->hasToken('tok', 0));
		$this->assertSame(['token = tok', 'status = 0'], $this->statements[0]);
	}
}
