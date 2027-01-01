<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Integration\Db;

use JsonException;
use OCA\Social\Db\DurableCacheRequest;
use OCA\Social\Db\ScheduledStatusesRequest;
use OCA\Social\Exceptions\ScheduledIdempotencyConflictException;
use OCA\Social\Model\Client\ScheduledStatus;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ScheduledStatusIdempotencyTest extends TestCase {
	private const ACTOR = 'https://cloud.example.org/sched-idem/users/author';
	private const OTHER = 'https://cloud.example.org/sched-idem/users/other';
	private const NOW = 1760000000;
	private const KEY = 'scheduled-idempotency-integration-test';
	private const DIGEST = 'same-body';
	private ScheduledStatusesRequest $request;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->request = Server::get(ScheduledStatusesRequest::class);
		$this->cleanup();
	}

	#[\Override]
	protected function tearDown(): void {
		$this->cleanup();
		parent::tearDown();
	}

	private function cleanup(): void {
		foreach ([self::ACTOR, self::OTHER] as $actor) {
			$this->request->deleteRelatedId($actor);
			foreach ([self::KEY, self::KEY . '-other'] as $key) {
				Server::get(DurableCacheRequest::class)->delete(hash('sha256', "social.scheduled-idempotency\n" . $actor . "\0" . $key));
			}
		}
	}

	private function waiting(string $actor = self::ACTOR, string $text = 'later'): ScheduledStatus {
		return (new ScheduledStatus())->setActorId($actor)->setScheduledAt(self::NOW + 86400)->setParams(['text' => $text]);
	}

	/** Both contenders observed a miss before either stored anything. */
	public function testTheLosingInsertRollsBackItsScheduledRowAndReplaysTheWinner(): void {
		$this->assertNull($this->request->getByIdempotencyKey(self::ACTOR, self::KEY, self::DIGEST, self::NOW));
		$first = $this->waiting();
		$second = $this->waiting();
		$this->assertNull($this->request->getByIdempotencyKey(self::ACTOR, self::KEY, self::DIGEST, self::NOW));
		$winner = $this->request->saveIdempotently($first, self::KEY, self::DIGEST, self::NOW);
		$loser = $this->request->saveIdempotently($second, self::KEY, self::DIGEST, self::NOW);
		$this->assertGreaterThan(0, $winner->getId());
		$this->assertSame($winner->getId(), $loser->getId());
		$this->assertSame(1, $this->request->countByActor(self::ACTOR));
		$this->assertSame($winner->getId(), $this->request->getByIdempotencyKey(self::ACTOR, self::KEY, self::DIGEST, self::NOW + 1)?->getId());
	}

	public function testAConflictingSecondContenderChangesNoScheduledRows(): void {
		$winner = $this->request->saveIdempotently($this->waiting(), self::KEY, self::DIGEST, self::NOW);
		try {
			$this->request->saveIdempotently($this->waiting(text: 'different'), self::KEY, 'different-body', self::NOW);
			$this->fail('A conflicting body was accepted');
		} catch (ScheduledIdempotencyConflictException) {
		}
		$this->assertSame(1, $this->request->countByActor(self::ACTOR));
		$this->assertSame($winner->getId(), $this->request->getByIdempotencyKey(self::ACTOR, self::KEY, self::DIGEST, self::NOW)?->getId());
	}

	public function testTheSameKeyOfAnotherActorAndAnotherCredentialIsIndependent(): void {
		$a = $this->request->saveIdempotently($this->waiting(), self::KEY, self::DIGEST, self::NOW);
		$this->assertNull($this->request->getByIdempotencyKey(self::OTHER, self::KEY, self::DIGEST, self::NOW));
		$b = $this->request->saveIdempotently($this->waiting(self::OTHER), self::KEY, self::DIGEST, self::NOW);
		$c = $this->request->saveIdempotently($this->waiting(), self::KEY . '-other', self::DIGEST, self::NOW);
		$this->assertNotSame($a->getId(), $b->getId());
		$this->assertNotSame($a->getId(), $c->getId());
		$this->assertSame(2, $this->request->countByActor(self::ACTOR));
		$this->assertSame(1, $this->request->countByActor(self::OTHER));
	}

	public function testADeletedRowDoesNotBecomeANewPostWithinTheRetryWindow(): void {
		$row = $this->request->saveIdempotently($this->waiting(), self::KEY, self::DIGEST, self::NOW);
		$this->assertTrue($this->request->delete($row->getId(), self::ACTOR));
		try {
			$this->request->saveIdempotently($this->waiting(), self::KEY, self::DIGEST, self::NOW + 1);
			$this->fail('A removed request was recreated');
		} catch (ScheduledIdempotencyConflictException) {
		}
		$this->assertSame(0, $this->request->countByActor(self::ACTOR));
	}

	public function testAnExpiredRecordCanBeReplaced(): void {
		$first = $this->request->saveIdempotently($this->waiting(), self::KEY, self::DIGEST, self::NOW);
		$expired = self::NOW + ScheduledStatusesRequest::IDEMPOTENCY_TTL;
		$this->assertNull($this->request->getByIdempotencyKey(self::ACTOR, self::KEY, self::DIGEST, $expired));
		$next = $this->request->saveIdempotently($this->waiting(text: 'new'), self::KEY, 'new-body', $expired);
		$this->assertNotSame($first->getId(), $next->getId());
		$this->assertSame(2, $this->request->countByActor(self::ACTOR));
	}

	public function testAnErrorAfterTheScheduledInsertRollsBackTheRow(): void {
		try {
			$this->request->saveIdempotently($this->waiting(), self::KEY, "\xff", self::NOW);
			$this->fail('Invalid record encoding was accepted');
		} catch (JsonException) {
		}
		$this->assertSame(0, $this->request->countByActor(self::ACTOR));
		$this->assertNull($this->request->getByIdempotencyKey(self::ACTOR, self::KEY, self::DIGEST, self::NOW));
	}

	public function testAnExistingTransactionIsNotCommittedOrRolledBackByAScheduledRequest(): void {
		$connection = Server::get(IDBConnection::class);
		$connection->beginTransaction();
		try {
			try {
				$this->request->saveIdempotently($this->waiting(), self::KEY, self::DIGEST, self::NOW);
				$this->fail('A scheduled request used an outer transaction');
			} catch (RuntimeException) {
			}
			$this->assertTrue($connection->inTransaction());
			$this->assertSame(0, $this->request->countByActor(self::ACTOR));
		} finally {
			$connection->rollBack();
		}
	}
}
