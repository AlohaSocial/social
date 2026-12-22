<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Integration\Db;

use OCA\Social\Db\ScheduledStatusesRequest;
use OCA\Social\Exceptions\ItemNotFoundException;
use OCA\Social\Model\Client\ScheduledStatus;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * Who gets to publish a due post, against the real database: one claim at a
 * time, given up by its holder or lost once it lapses.
 *
 * The rows are due in 2001, long before any post an instance with data on it
 * has waiting, and every read here is on that day.
 */
class ScheduledStatusClaimTest extends TestCase {
	private const ACTOR = 'https://cloud.example.org/sched-claim/users/author';
	private const DUE = 1000000000;
	private const POST_ID = 'https://cloud.example.org/sched-claim/@author/1';

	private ScheduledStatusesRequest $request;

	protected function setUp(): void {
		parent::setUp();
		$this->request = Server::get(ScheduledStatusesRequest::class);
		$this->request->deleteRelatedId(self::ACTOR);
	}

	protected function tearDown(): void {
		$this->request->deleteRelatedId(self::ACTOR);
		parent::tearDown();
	}

	private function waiting(): int {
		return $this->request->save(
			(new ScheduledStatus())->setActorId(self::ACTOR)->setScheduledAt(self::DUE)->setParams(['text' => 'later'])
		);
	}

	private function row(int $id): ScheduledStatus {
		return $this->request->getById($id, self::ACTOR);
	}

	/** @return int[] */
	private function due(int $now): array {
		return array_map(static fn (ScheduledStatus $one): int => $one->getId(), $this->request->getDue($now));
	}

	public function testOnlyOneOfTwoWorkersThatReadTheSameRowGetsIt(): void {
		$id = $this->waiting();
		$this->assertSame([$id], $this->due(self::DUE));

		$this->assertTrue($this->request->claim($id, self::POST_ID, 0, self::DUE, self::DUE + 900));
		$this->assertFalse($this->request->claim($id, self::POST_ID . '2', 0, self::DUE, self::DUE + 900));

		$this->assertSame(self::POST_ID, $this->row($id)->getPostId());
		$this->assertSame(1, $this->row($id)->getAttempts());
		$this->assertSame([], $this->due(self::DUE + 899), 'the claim holds');
	}

	public function testALapsedClaimIsDueAgainAndKeepsThePostId(): void {
		$id = $this->waiting();
		$this->request->claim($id, self::POST_ID, 0, self::DUE, self::DUE + 900);

		$this->assertSame([$id], $this->due(self::DUE + 900));
		$this->assertSame(self::POST_ID, $this->row($id)->getPostId());
		$this->assertTrue($this->request->claim($id, self::POST_ID, 1, self::DUE + 900, self::DUE + 1800));

		// the first holder, alive after all, no longer decides anything
		$this->assertFalse($this->request->fail($id, 1));
		$this->request->release($id, 1, self::DUE + 901);
		$this->assertSame(ScheduledStatus::STATE_PUBLISHING, $this->row($id)->getState());
	}

	public function testAReleasedRowWaitsForItsNextAttempt(): void {
		$id = $this->waiting();
		$this->request->claim($id, self::POST_ID, 0, self::DUE, self::DUE + 900);
		$this->request->release($id, 1, self::DUE + 300);

		$this->assertSame([], $this->due(self::DUE + 299));
		$this->assertSame([$id], $this->due(self::DUE + 300));
	}

	public function testAFailedRowIsNeverDueUntilItsAuthorActs(): void {
		$id = $this->waiting();
		$this->request->claim($id, self::POST_ID, 0, self::DUE, self::DUE + 900);

		$this->assertTrue($this->request->fail($id, 1));
		$this->assertFalse($this->request->fail($id, 1), 'given up once');
		$this->assertTrue($this->row($id)->isFailed());
		$this->assertSame([], $this->due(self::DUE + 86400));
		$this->assertFalse($this->request->claim($id, self::POST_ID, 1, self::DUE + 900, self::DUE + 1800));

		$this->assertTrue($this->request->claimFailed($id, self::POST_ID, self::DUE + 900));
		$this->assertFalse($this->request->claimFailed($id, self::POST_ID, self::DUE + 900));
		$this->request->fail($id, 1);

		$this->request->reschedule($id, self::ACTOR, self::DUE + 600);
		$this->assertSame(ScheduledStatus::STATE_SCHEDULED, $this->row($id)->getState());
		$this->assertSame(0, $this->row($id)->getAttempts());
		$this->assertSame([$id], $this->due(self::DUE + 600));
	}

	/** Neither would keep the post from going out, whatever the answer said. */
	public function testAPostBeingPublishedCannotBeMovedOrCancelled(): void {
		$id = $this->waiting();
		$this->request->claim($id, self::POST_ID, 0, self::DUE, self::DUE + 900);

		$this->assertFalse($this->request->delete($id, self::ACTOR));
		try {
			$this->request->reschedule($id, self::ACTOR, self::DUE + 86400);
			$this->fail('a post on its way out was moved');
		} catch (ItemNotFoundException) {
		}

		$this->request->finish($id);
		$this->expectException(ItemNotFoundException::class);
		$this->row($id);
	}

	public function testARowMovedAfterItWasReadIsNotClaimed(): void {
		$id = $this->waiting();
		$this->request->reschedule($id, self::ACTOR, self::DUE + 86400);

		$this->assertFalse($this->request->claim($id, self::POST_ID, 0, self::DUE, self::DUE + 900));
	}
}
