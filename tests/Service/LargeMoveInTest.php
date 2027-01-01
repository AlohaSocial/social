<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Atproto\Move\FollowFrom;
use OCA\Social\Exceptions\FollowLimitException;
use OCA\Social\Exceptions\UnauthorizedFediverseException;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ImportJob;
use OCA\Social\Service\AccountService;
use OCA\Social\Service\CacheActorService;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\CurlService;
use OCA\Social\Service\FollowService;
use OCA\Social\Service\ImportedFollows;
use OCA\Social\Service\ImportQueueService;
use OCA\Social\Service\ImportRun;
use OCA\Social\Service\MigrationArchiveService;
use OCA\Social\Service\MigrationService;
use OCA\Social\Service\MoveFinishService;
use OCA\Social\Service\MoveInService;
use OCA\Social\Service\PersonalFiles;
use OCA\Social\Service\PostImportService;
use OCA\Social\Tools\Exceptions\RequestContentException;
use OCA\Social\Tools\Exceptions\RequestNetworkException;
use OCP\Files\IAppData;
use OCP\ITempManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A large account moving here, from a server that answers as mastodon.social
 * does: 12 follows and 20 posts to a page, boosts between them, 300 pages in
 * fifteen minutes and then a 429 that names no time to wait. This server
 * follows a thousand accounts an hour. The clock jumps from job to job, so
 * days of waiting take a moment.
 */
#[AllowMockObjectsWithoutExpectations]
class LargeMoveInTest extends TestCase {
	use InMemoryImports;

	private const OLD = 'https://old.example/users/alice';
	private const WINDOW = 900;
	private const PAGES_PER_WINDOW = 300;
	private const FOLLOWS_PER_HOUR = 1000;

	private int $follows = 0;
	private int $posts = 0;
	/** @var array<int, int> pages answered, by window */
	private array $asked = [];
	private int $refused = 0;
	/** @var array<string, int> when each account was followed */
	private array $followed = [];
	/** @var string[] the ids of the posts, in the order they were written */
	private array $written = [];
	/** @var array<string, int> accounts whose server answers from this time on */
	private array $downUntil = [];
	/** @var string[] accounts on a server this one blocks */
	private array $blocked = [];
	/** @var (callable(string): void)|null called with each page asked for and each post written */
	private $onWork = null;
	private ImportQueueService $queue;

	protected function setUp(): void {
		parent::setUp();
		$curl = $this->createStub(CurlService::class);
		$curl->method('retrieveObject')->willReturnCallback($this->mastodon(...));
		$actors = $this->createStub(CacheActorService::class);
		$actors->method('getFromId')->willReturnCallback($this->actor(...));
		$followService = $this->createStub(FollowService::class);
		$followService->method('isFollowing')->willReturnCallback(fn (Person $actor, string $id): bool => isset($this->followed[$id]));
		$followService->method('followActor')->willReturnCallback($this->followAsHere(...));
		$postImport = $this->createStub(PostImportService::class);
		$postImport->method('importItems')->willReturnCallback($this->importAsHere(...));
		$accounts = $this->createStub(AccountService::class);
		$accounts->method('getActorFromUserId')->willReturn((new Person())->setId('https://cloud.example/@alice')->setAccount('alice@cloud.example'));
		$appData = $this->createStub(IAppData::class);
		$appData->method('getFolder')->willReturn($this->folder());

		$moveIn = new MoveInService(
			$actors, $curl, new ImportedFollows($followService, new NullLogger()), $postImport,
			$this->createStub(MigrationService::class), $this->createStub(MoveFinishService::class), $this->createStub(ConfigService::class), new NullLogger(),
		);
		$this->queue = new ImportQueueService(
			$this->importsRequest(), $appData, $this->jobList(), $this->createStub(ITempManager::class),
			$this->createStub(MigrationService::class), $postImport, $moveIn, $accounts, new NullLogger(),
			$this->createStub(FollowFrom::class), $this->createStub(MigrationArchiveService::class), $this->time(),
			$this->createStub(PersonalFiles::class),
		);
	}

	private function mastodon(string $url): array {
		if ($this->onWork !== null) {
			($this->onWork)($url);
		}
		parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
		$following = str_contains($url, '/following');
		$total = $following ? $this->follows : $this->posts;
		$base = self::OLD . ($following ? '/following' : '/outbox');
		if (!isset($query['page'])) {
			return ['type' => 'OrderedCollection', 'totalItems' => $total, 'first' => $base . '?page=1'];
		}

		// paged answers are what mastodon.social counts
		$this->clock += 1;
		$window = intdiv($this->clock, self::WINDOW);
		if (($this->asked[$window] ?? 0) >= self::PAGES_PER_WINDOW) {
			$this->refused++;
			throw new RequestContentException($url, 429);
		}
		$this->asked[$window] = ($this->asked[$window] ?? 0) + 1;

		$size = $following ? 12 : 20;
		$from = ((int)$query['page'] - 1) * $size;
		$items = [];
		for ($i = $from; $i < min($total, $from + $size); $i++) {
			$items[] = match (true) {
				$following => 'https://remote.example/users/u' . $i,
				$i % 2 === 1 => ['type' => 'Announce', 'object' => 'https://elsewhere.example/' . $i],
				// the newest first
				default => ['type' => 'Create', 'object' => ['type' => 'Note', 'id' => self::OLD . '/statuses/' . ($total - $i)]],
			};
		}

		return ['type' => 'OrderedCollectionPage', 'orderedItems' => $items]
			+ ($from + $size < $total ? ['next' => $base . '?page=' . ((int)$query['page'] + 1)] : []);
	}

	private function actor(string $id): Person {
		if ($id === self::OLD) {
			return (new Person())->setId($id)->setAccount('alice@old.example')
				->setFollowing(self::OLD . '/following')->setOutbox(self::OLD . '/outbox');
		}
		if (in_array($id, $this->blocked, true)) {
			throw (new UnauthorizedFediverseException('Unauthorized Fediverse'))->setHost('actors.example');
		}
		if (($this->downUntil[$id] ?? 0) > $this->clock) {
			throw new RequestNetworkException('no answer from ' . $id);
		}

		return (new Person())->setId($id);
	}

	private function followAsHere(Person $actor, Person $target, string $limit): bool {
		$this->assertSame(FollowService::LIMIT_IMPORT, $limit);
		if ($this->dead) {
			throw new \RuntimeException('killed');
		}
		$recent = array_filter($this->followed, fn (int $at): bool => $at > $this->clock - 3600);
		if (count($recent) >= self::FOLLOWS_PER_HOUR) {
			throw new FollowLimitException('as many as this server allows');
		}
		$this->clock += 1;
		$this->followed[$target->getId()] = $this->clock;

		return true;
	}

	private function importAsHere(Person $actor, array $items, bool $fetchMedia, ImportRun $run): array {
		$tally = ['imported' => 0, 'skipped' => 0, 'already' => 0, 'media' => 0, 'failed' => 0, 'failures' => [], 'total' => count($items), 'capped' => false];
		foreach (array_reverse($items) as $i => $item) {
			$id = $item['object']['id'];
			if (in_array($id, $this->written, true)) {
				$tally['already']++;
				continue;
			}
			$run($i, count($items));
			if ($this->onWork !== null) {
				($this->onWork)($id);
			}
			$this->written[] = $id;
			$tally['imported']++;
		}

		return $tally;
	}

	/** Lets cron run until nothing is left to do, and answers the row. */
	private function cron(): ImportJob {
		for ($runs = 0; $this->scheduled !== []; $runs++) {
			$this->assertLessThan(5000, $runs, 'the import never ends');
			asort($this->scheduled);
			$id = array_key_first($this->scheduled);
			$this->clock = max($this->clock, $this->scheduled[$id]);
			unset($this->scheduled[$id]);
			$this->queue->run($id);
		}

		return $this->rows[1];
	}

	private function moveIn(): void {
		$this->queue->queue('alice', ImportJob::KIND_MOVE_IN, null, ['source' => self::OLD, 'follows' => true, 'posts' => true]);
	}

	private function assertEverythingArrived(ImportJob $job): void {
		$report = $job->getReport();
		$this->assertSame(ImportJob::STATUS_DONE, $job->getStatus());
		$this->assertCount($this->follows, $this->followed);
		$this->assertSame(0, $job->getFailed(), json_encode($report));
		$this->assertTrue($report['following_complete']);
		$this->assertTrue($report['posts_complete']);

		$own = [];
		for ($i = $this->posts - 1; $i >= 0; $i--) {
			if ($i % 2 === 0) {
				$own[] = self::OLD . '/statuses/' . ($this->posts - $i);
			}
		}
		$this->assertSame($own, $this->written, 'every own post once, the oldest first');
		$this->assertSame([], $this->files, 'nothing it kept is left behind');
		$this->assertSame([], $job->getState());
	}

	public function testEverythingArrivesFromALargeAccountInSpiteOfBothLimits(): void {
		$this->follows = 4500;
		$this->posts = 24000;
		$this->moveIn();

		$job = $this->cron();

		$this->assertEverythingArrived($job);
		$this->assertSame([4500, 12000], [$job->getReport()['followed'], $job->getReport()['imported']]);
		$this->assertGreaterThan(0, $this->refused, 'the old server did refuse');
		$this->assertLessThan(30, $this->refused, 'and was then left alone until it answers again');
	}

	/** A deploy, a reboot or the memory limit ends a process without a word, wherever it is. */
	public function testARunKilledAgainAndAgainGoesOnFromWhereItWas(): void {
		$this->follows = 600;
		$this->posts = 9000;
		$this->moveIn();
		$work = 0;
		$kills = 0;
		$this->onWork = function () use (&$work, &$kills): void {
			if (++$work % 700 === 0) {
				$kills++;
				$this->dead = true;
			}
			if ($this->dead) {
				throw new \RuntimeException('killed');
			}
		};

		do {
			$job = $this->cron();
			if ($this->dead) {
				$this->assertSame(ImportJob::STATUS_RUNNING, $job->getStatus());
				$this->dead = false;
				$this->clock += ImportQueueService::STALE_SECONDS + 1;
				$this->queue->resumeInterrupted();
			}
		} while ($job->isActive() || $this->scheduled !== []);

		$this->assertGreaterThan(5, $kills);
		$this->assertEverythingArrived($job);
	}

	/** A server that is down for a moment is asked again once the others are through; one that stays down is named. */
	public function testAnAccountWhoseServerIsDownIsTriedAgain(): void {
		$this->follows = 30;
		$this->downUntil = [
			'https://remote.example/users/u3' => $this->clock + 300,
			'https://remote.example/users/u4' => PHP_INT_MAX,
		];
		$this->moveIn();

		$job = $this->cron();

		$this->assertArrayHasKey('https://remote.example/users/u3', $this->followed);
		$this->assertSame(['https://remote.example/users/u4'], array_keys($job->getReport()['failures']));
		$this->assertSame([29, 1], [$job->getReport()['followed'], $job->getReport()['failed']]);
		$this->assertSame(['unreachable' => ['remote.example' => 1]], $job->getReport()['reasons']);
	}

	/** The report names 50 accounts, and still counts every one by why and by server. */
	public function testWhoeverIsOnABlockedServerIsCountedByServer(): void {
		$this->follows = 200;
		$this->blocked = array_map(static fn (int $i): string => 'https://remote.example/users/u' . $i, range(0, 79));
		$this->moveIn();

		$report = $this->cron()->getReport();

		$this->assertSame([120, 80], [$report['followed'], $report['failed']]);
		$this->assertCount(50, $report['failures']);
		$this->assertSame(['blocked' => ['actors.example' => 80]], $report['reasons'], 'the server that is refused, not the one the address names');
	}

	/** A run that was paused before the reasons were counted keeps those it knows by name. */
	public function testARunFromBeforeTheReasonsKeepsWhatItNamed(): void {
		$this->follows = 2;
		$this->blocked = ['https://remote.example/users/u1'];
		$this->moveIn();
		$id = array_key_first($this->rows);
		$this->rows[$id]->setState(['followed' => [
			'at' => 1, 'waits' => 0, 'again' => [], 'again_at' => 0, 'followed' => 0, 'skipped' => 0,
			'failed' => ['https://old.example/users/b' => 'Unauthorized Fediverse'], 'failed_count' => 1,
		]]);

		$this->assertSame(['blocked' => ['old.example' => 1, 'actors.example' => 1]], $this->cron()->getReport()['reasons']);
	}

	/** While it waits, the row says for what, and the posts do not wait for the follows. */
	public function testThePostsGoAheadWhileTheFollowsWait(): void {
		$this->follows = 1200;
		$this->posts = 200;
		$this->moveIn();
		$id = array_key_first($this->scheduled);
		while (($waiting = $this->rows[$id]->jsonSerialize()['waiting']) === null) {
			$this->clock = max($this->clock, $this->scheduled[$id]);
			unset($this->scheduled[$id]);
			$this->queue->run($id);
		}

		$this->assertSame('follow-limit', $waiting['reason']);
		$this->assertCount(1000, $this->followed);
		$this->assertCount(100, $this->written);

		$this->assertEverythingArrived($this->cron());
	}

	/** The page draws a bar for each half, which is read, then worked through, and never runs backwards. */
	public function testEachHalfOnlyEverMovesForward(): void {
		$this->follows = 1200;
		$this->posts = 9000;
		$this->downUntil = ['https://remote.example/users/u3' => $this->clock + 300];
		$order = ['waiting', 'reading', 'working', 'done'];
		$last = ['following' => [0, 0, 0], 'posts' => [0, 0, 0]];
		$seen = [];
		$this->onRow = function (ImportJob $job) use ($order, &$last, &$seen): void {
			foreach ($job->jsonSerialize()['parts'] as $part) {
				$now = [array_search($part['phase'], $order, true), $part['read_percent'], $part['done']];
				foreach ($now as $i => $value) {
					$this->assertGreaterThanOrEqual($last[$part['name']][$i], $value, json_encode($part));
				}
				$last[$part['name']] = $now;
				$seen[$part['name']][$part['phase']][] = $part;
			}
		};
		$this->moveIn();
		$this->assertSame(['waiting', 'waiting'], array_column($this->rows[1]->jsonSerialize()['parts'], 'phase'));

		$this->assertEverythingArrived($this->cron());

		$this->assertSame([2, 100, 1199], $last['following'], 'whoever did not answer is asked last, and is not done before');
		$this->assertSame([3, 100, 4500], $last['posts']);
		$this->assertSame(4500, $seen['posts']['working'][0]['total'], 'the boosts do not count');
		$halfway = array_filter($seen['posts']['reading'], static fn (array $part): bool => $part['read_percent'] >= 50);
		$this->assertEqualsWithDelta(2250, reset($halfway)['read'], 250, 'though they do for how much is read');
		$this->assertGreaterThan(100, count($seen['posts']['working']), 'the posts are counted as they are written');
		$this->assertSame([], $this->rows[1]->jsonSerialize()['parts'], 'a finished import has a report instead');
	}

	/** A server that never comes back is not waited for for ever, and the report says what is missing. */
	public function testAServerThatStaysDownEndsTheRunWithWhatWasRead(): void {
		$this->follows = 100;
		$this->onWork = static function (string $url): void {
			if (str_contains($url, '/following?page=3')) {
				throw new RequestNetworkException('gone');
			}
		};
		$this->moveIn();

		$report = $this->cron()->getReport();

		$this->assertSame([24, 100, false, 'unreachable'], [
			$report['followed'], $report['following_total'], $report['following_complete'], $report['following_incomplete'],
		]);
		$this->assertTrue($report['posts_complete']);
	}
}
