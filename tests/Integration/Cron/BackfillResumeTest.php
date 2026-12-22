<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Integration\Cron;

use OCA\Social\Cron\RowBackfill;
use OCA\Social\Cron\StreamAuthorHosts;
use OCA\Social\Service\ConfigService;
use OCP\BackgroundJob\IJobList;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * A killed `RowBackfill` run in Nextcloud's own job list, which takes a row
 * away before it runs it and hands out one shared object per job class.
 */
class BackfillResumeTest extends TestCase {
	private const RESUME = ['after' => '0', 'failures' => 1, 'resume' => true];

	private IJobList $jobs;

	protected function setUp(): void {
		parent::setUp();
		$this->jobs = Server::get(IJobList::class);
		$this->jobs->remove(StreamAuthorHosts::class);
	}

	protected function tearDown(): void {
		$this->jobs->remove(StreamAuthorHosts::class);
		Server::get(ConfigService::class)->setAppValue(ConfigService::SOCIAL_STREAM_AUTHOR_HOSTS_FILLED, '1');
		parent::tearDown();
	}

	/** @return list<mixed> the arguments of the rows waiting */
	private function waiting(): array {
		$arguments = [];
		foreach ($this->jobs->getJobsIterator(StreamAuthorHosts::class, null, 0) as $job) {
			$arguments[] = $job->getArgument();
		}

		return $arguments;
	}

	private function startNext(): void {
		$job = $this->jobs->getNext(false, [StreamAuthorHosts::class]);
		$this->assertInstanceOf(StreamAuthorHosts::class, $job);
		$job->start($this->jobs);
	}

	public function testTheRowAKilledRunLeftFinishesThePass(): void {
		$this->jobs->add(StreamAuthorHosts::class, self::RESUME);
		$config = Server::get(ConfigService::class);
		$config->setAppValue(ConfigService::SOCIAL_STREAM_AUTHOR_HOSTS_FILLED, '0');

		for ($runs = 0; $this->waiting() !== [] && $runs < 100; $runs++) {
			$this->startNext();
		}

		$this->assertGreaterThan(0, $runs);
		$this->assertSame([], $this->waiting());
		$this->assertSame('1', $config->getAppValue(ConfigService::SOCIAL_STREAM_AUTHOR_HOSTS_FILLED));
	}

	public function testItStepsAsideForThePassThatWentOn(): void {
		$next = ['after' => '12'];
		$this->jobs->add(StreamAuthorHosts::class, self::RESUME, time() - 10);
		$this->jobs->scheduleAfter(StreamAuthorHosts::class, time() + RowBackfill::RESUME_AFTER, $next);

		$this->startNext();

		$this->assertSame([$next], $this->waiting());
	}
}
