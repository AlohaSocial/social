<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Integration\Db;

use OCA\Social\Db\DurableCacheRequest;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * `social_durable_cache` against the real table: the statements the unit
 * suite can only stand in for. A read ignores an expired row, a write
 * replaces, an insert skips a key already present without raising — which on
 * PostgreSQL is the difference between a counter and an aborted transaction —
 * and the purge takes only what has expired.
 */
class DurableCacheTableTest extends TestCase {
	private const KEY = 'integration-test-durable-cache-000000000000000000000000000000001';
	private const OTHER = 'integration-test-durable-cache-000000000000000000000000000000002';
	private const NOW = 1_760_000_000;

	private DurableCacheRequest $request;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->request = Server::get(DurableCacheRequest::class);
		$this->cleanup();
	}

	#[\Override]
	protected function tearDown(): void {
		$this->cleanup();
		parent::tearDown();
	}

	private function cleanup(): void {
		$this->request->delete(self::KEY);
		$this->request->delete(self::OTHER);
	}

	public function testAWrittenValueIsReadUntilItExpires(): void {
		$this->request->write(self::KEY, '"value"', self::NOW + 60);

		$this->assertSame('"value"', $this->request->read(self::KEY, self::NOW));
		$this->assertNull($this->request->read(self::KEY, self::NOW + 60));
	}

	public function testBatchReadsOnlyLiveRequestedKeysInOneStatement(): void {
		$this->request->write(self::KEY, 'true', self::NOW + 60);
		$this->request->write(self::OTHER, 'false', self::NOW);

		$run = \OCA\Social\Tests\Integration\QueryCounter::record(
			fn (): array => $this->request->readMany([self::KEY, self::OTHER, 'missing', self::KEY], self::NOW)
		);
		$this->assertSame([self::KEY => 'true'], $run->result());
		$this->assertSame(1, $run->count(), $run->summary());
		$this->assertSame([], $this->request->readMany([], self::NOW));
		$this->assertSame([], $this->request->readMany([self::KEY, self::OTHER], self::NOW + 60));
	}

	public function testFailureMarkerBatchAvoidsAPageOfIndividualReadsAndBoundsParameters(): void {
		$this->request->write(self::KEY, 'true', self::NOW + 60);
		$keys = [self::KEY, ...array_map(static fn (int $n): string => 'synthetic-missing-' . $n, range(1, 199))];
		$before = \OCA\Social\Tests\Integration\QueryCounter::record(function () use ($keys): array {
			$found = [];
			foreach ($keys as $key) {
				$value = $this->request->read($key, self::NOW);
				if ($value !== null) {
					$found[$key] = $value;
				}
			}

			return $found;
		});
		$after = \OCA\Social\Tests\Integration\QueryCounter::record(fn (): array => $this->request->readMany($keys, self::NOW));
		$this->assertSame($before->result(), $after->result());
		$this->assertSame(200, $before->count(), $before->summary());
		$this->assertSame(1, $after->count(), $after->summary());

		$over = \OCA\Social\Tests\Integration\QueryCounter::record(
			fn (): array => $this->request->readMany([...$keys, 'synthetic-over-limit', self::KEY], self::NOW)
		);
		$this->assertSame($after->result(), $over->result());
		$this->assertSame(2, $over->count(), $over->summary());
	}

	public function testASecondWriteReplacesTheFirst(): void {
		$this->request->write(self::KEY, '1', self::NOW + 60);
		$this->request->write(self::KEY, '2', self::NOW + 120);

		$this->assertSame('2', $this->request->read(self::KEY, self::NOW + 90));
	}

	public function testAnInsertOverAnExistingKeyIsSkippedRatherThanRaised(): void {
		$this->assertTrue($this->request->insertIfAbsent(self::KEY, '1', self::NOW + 60));
		$this->assertFalse($this->request->insertIfAbsent(self::KEY, '5', self::NOW + 60));

		$this->assertSame('1', $this->request->read(self::KEY, self::NOW));
	}

	public function testReplacingAValueLeavesItsExpiryAndSkipsAnExpiredRow(): void {
		$this->request->write(self::KEY, '1', self::NOW + 60);

		$this->assertTrue($this->request->replaceValue(self::KEY, '2', self::NOW));
		$this->assertNull($this->request->read(self::KEY, self::NOW + 60));
		$this->assertFalse($this->request->replaceValue(self::KEY, '3', self::NOW + 60));
	}

	public function testDeletingAnExpiredSlotDoesNotDeleteALiveConcurrentClaim(): void {
		$this->request->write(self::KEY, 'expired', self::NOW);
		$this->request->write(self::OTHER, 'live', self::NOW + 60);

		$this->request->deleteExpired(self::KEY, self::NOW);
		$this->request->deleteExpired(self::OTHER, self::NOW);

		$this->assertNull($this->request->read(self::KEY, self::NOW));
		$this->assertSame('live', $this->request->read(self::OTHER, self::NOW));
	}

	public function testThePurgeTakesOnlyWhatHasExpired(): void {
		$this->request->write(self::KEY, '1', self::NOW + 10);
		$this->request->write(self::OTHER, '1', self::NOW + 100);

		$this->assertGreaterThanOrEqual(1, $this->request->purge(self::NOW + 50));
		$this->assertTrue($this->request->insertIfAbsent(self::KEY, '1', self::NOW + 100));
		$this->assertSame('1', $this->request->read(self::OTHER, self::NOW + 50));
	}
}
