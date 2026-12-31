<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Db\FollowsRequest;
use OCA\Social\Db\ImportsRequest;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ImportJob;
use OCA\Social\Service\AccountService;
use OCA\Social\Service\CacheActorService;
use OCA\Social\Service\CheckService;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\CurlService;
use OCA\Social\Service\MoveFinishService;
use OCA\Social\Service\MoveReadinessService;
use OCA\Social\SetupChecks\CronRanRecently;
use OCP\SetupCheck\SetupResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Whether the step that cannot be taken back is safe to take. */
class MoveReadinessServiceTest extends TestCase {
	private const OLD = 'https://old.example/users/alice';
	private const NEW = 'https://cloud.example/@alice';

	private Person $actor;
	private Person $old;
	private bool $cron = true;
	private string $url = 'https://cloud.example/apps/social/';
	/** @var ImportJob[] */
	private array $jobs = [];

	protected function setUp(): void {
		parent::setUp();
		$this->actor = (new Person())->setId(self::NEW)->setPreferredUsername('alice');
		$this->actor->setAlsoKnownAs([self::OLD]);
		$this->old = (new Person())->setId(self::OLD)->setFollowers(self::OLD . '/followers');
		$this->jobs = [$this->job()];
	}

	private function job(array $report = [], string $status = ImportJob::STATUS_DONE, bool $follows = true, bool $posts = true): ImportJob {
		return (new ImportJob())->setKind(ImportJob::KIND_MOVE_IN)->setStatus($status)
			->setReport($report + ['following_complete' => true, 'posts_complete' => true])
			->setOptions(['source' => self::OLD, 'acct' => 'alice@old.example', 'follows' => $follows, 'posts' => $posts]);
	}

	/** @return array<string, mixed> */
	private function readiness(): array {
		$accounts = $this->createStub(AccountService::class);
		$accounts->method('getActorFromUserId')->willReturn($this->actor);
		$actors = $this->createStub(CacheActorService::class);
		$actors->method('getFromId')->willReturn($this->old);
		$check = $this->createStub(CheckService::class);
		$check->method('checkWellKnown')->willReturn(true);
		$check->method('checkAccountDomain')->willReturn(true);
		$config = $this->createStub(ConfigService::class);
		$config->method('getAppValue')->willReturn($this->url);
		$cron = $this->createStub(CronRanRecently::class);
		$cron->method('delivery')->willReturn($this->cron ? SetupResult::success() : SetupResult::warning());
		$curl = $this->createStub(CurlService::class);
		$curl->method('retrieveObject')->willReturn(['totalItems' => 4200]);
		$follows = $this->createStub(FollowsRequest::class);
		$follows->method('countFollowers')->willReturn(7);
		$imports = $this->createStub(ImportsRequest::class);
		$imports->method('getByUser')->willReturn($this->jobs);
		$finish = $this->createStub(MoveFinishService::class);
		$finish->method('moveUrl')->willReturn('https://old.example/settings/migration');

		return (new MoveReadinessService($accounts, $actors, $check, $config, $cron, $curl, $follows, $imports, $finish))->of('alice');
	}

	public function testAMoveThatArrivedOnAServerThatWorksIsReady(): void {
		$answer = $this->readiness();

		$this->assertTrue($answer['ready']);
		$this->assertSame('done', $answer['arrived']);
		$this->assertSame([7, 4200], [$answer['followers'], $answer['old_followers']]);
		$this->assertSame('https://old.example/settings/migration', $answer['source']['move_url']);
		$this->assertFalse($answer['moved']);
	}

	/** @return array<string, array{callable(self): void, string}> */
	public static function obstacles(): array {
		return [
			'jobs do not run' => [static function (self $test): void {
				$test->cron = false;
			}, 'cron'],
			'no https' => [static function (self $test): void {
				$test->url = 'http://cloud.example/';
			}, 'reachable'],
			'the alias was taken off' => [static function (self $test): void {
				$test->actor->setAlsoKnownAs([]);
			}, 'alias'],
		];
	}

	#[DataProvider('obstacles')]
	public function testWhatWouldLoseFollowersIsNamed(callable $break, string $check): void {
		$break($this);
		$answer = $this->readiness();

		$this->assertFalse($answer['ready']);
		$this->assertFalse($answer[$check]);
	}

	public function testARunStillAtWorkIsWaitedFor(): void {
		array_unshift($this->jobs, $this->job([], ImportJob::STATUS_QUEUED));

		$this->assertSame(['running', false], [$this->readiness()['arrived'], $this->readiness()['ready']]);
	}

	/** Follows cut short stay so when only the posts are copied again, and the person may move all the same. */
	public function testWhatIsMissingIsSaidButDoesNotStopTheMove(): void {
		$this->jobs = [$this->job([], ImportJob::STATUS_DONE, false), $this->job(['following_complete' => false])];

		$this->assertSame(['incomplete', true], [$this->readiness()['arrived'], $this->readiness()['ready']]);
	}

	public function testAnAccountThatMovedIsRecognised(): void {
		$this->old->setMovedTo(self::NEW);

		$this->assertTrue($this->readiness()['moved']);
	}

	public function testWithoutAMoveThereIsNothingToFinish(): void {
		$this->jobs = [];
		$answer = $this->readiness();

		$this->assertSame(['none', null, false], [$answer['arrived'], $answer['source'], $answer['ready']]);
	}
}
