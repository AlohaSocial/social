<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Cron;

use OCA\Social\Cron\BackfillQuoteCounts;
use OCA\Social\Cron\BackfillQuotePrims;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\Details;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The two background passes behind `count_quotes`: every stored quote gets
 * the hash of what it quotes, then every post held here that is quoted is
 * recounted as a new quote recounts it.
 */
#[RequiresPhpExtension('pdo_sqlite')]
class BackfillQuotesTest extends TestCase {
	private const QUOTED = 'https://social.test/@alice/1';

	private SqliteConnection $connection;

	protected function setUp(): void {
		parent::setUp();
		$this->connection = new SqliteConnection(
			'CREATE TABLE social_stream (nid INTEGER PRIMARY KEY, id TEXT, id_prim TEXT, details TEXT, quote TEXT,'
			. ' quote_prim TEXT DEFAULT \'\', count_quotes INTEGER NOT NULL DEFAULT 0)'
		);
		$this->post(1, self::QUOTED, '', ['remote_quotes' => 4]);
		$this->post(2, 'https://social.test/@bob/2', self::QUOTED);
		$this->post(3, 'https://bsky.app/profile/did:plc:c/post/3k', self::QUOTED);
		$this->post(4, 'https://social.test/@dan/4', null);
		$this->post(5, 'https://social.test/@eve/5', 'https://elsewhere.test/not-held-here');
	}

	private function post(int $nid, string $id, ?string $quote, array $details = []): void {
		$this->connection->insert('social_stream', [
			'nid' => $nid, 'id' => $id, 'id_prim' => md5($id), 'quote' => $quote, 'details' => json_encode($details),
		]);
	}

	private function fillPrims(IJobList $jobList): void {
		$job = new BackfillQuotePrims(
			$this->createStub(ITimeFactory::class), $jobList, $this->createStub(LoggerInterface::class), $this->connection,
		);
		(new \ReflectionMethod($job, 'run'))->invoke($job, ['after' => BackfillQuotePrims::START]);
	}

	public function testEveryQuoteGetsTheHashOfWhatItQuotesAndTheCountIsQueuedAfter(): void {
		$jobList = $this->createMock(IJobList::class);
		$jobList->method('has')->willReturn(false);
		$jobList->expects($this->once())->method('add')->with(BackfillQuoteCounts::class, ['after' => '']);

		$this->fillPrims($jobList);

		$prims = array_column($this->connection->rows('SELECT nid, quote_prim FROM social_stream ORDER BY nid'), 'quote_prim', 'nid');
		$this->assertSame(md5(self::QUOTED), $prims[2]);
		$this->assertSame(md5(self::QUOTED), $prims[3]);
		$this->assertSame('', (string)$prims[4], 'a post that quotes nothing');
		$this->assertSame(md5('https://elsewhere.test/not-held-here'), $prims[5]);
	}

	/**
	 * Each post quoted is recounted once, with what its own network said it
	 * was quoted; a quoted post not held here has nothing to count on.
	 */
	public function testEachQuotedPostHeldHereIsRecounted(): void {
		$this->fillPrims($this->createStub(IJobList::class));
		$recounted = [];
		$streamRequest = $this->createStub(StreamRequest::class);
		$streamRequest->method('recount')->willReturnCallback(
			static function (Stream $post, string ...$counters) use (&$recounted): void {
				$recounted[] = [$post->getId(), $post->getDetailInt(Details::REMOTE_QUOTES), $counters];
			}
		);
		$job = new BackfillQuoteCounts(
			$this->createStub(ITimeFactory::class), $this->createStub(IJobList::class),
			$this->createStub(LoggerInterface::class), $this->connection, $streamRequest,
		);

		$after = BackfillQuoteCounts::START;
		while (($after = $job->page($after)) !== null) {
		}

		$this->assertSame([[self::QUOTED, 4, [Details::QUOTES]]], $recounted);
	}
}
