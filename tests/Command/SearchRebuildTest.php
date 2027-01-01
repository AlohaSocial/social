<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Command;

use OCA\Social\Command\SearchRebuild;
use OCA\Social\Db\SearchTermsRequest;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\IndexService;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class SearchRebuildTest extends TestCase {
	public function testItForgetsHowFarTheIndexIsAndQueuesTheJobAgain(): void {
		$deleted = [];
		$config = $this->createStub(ConfigService::class);
		$config->method('deleteAppValue')->willReturnCallback(function (string $key) use (&$deleted): void {
			$deleted[] = $key;
		});
		$jobs = $this->createMock(IJobList::class);
		$jobs->expects($this->atLeastOnce())->method('add');

		$tester = new CommandTester(new SearchRebuild($config, $jobs));

		$this->assertSame(0, $tester->execute([]));
		$this->assertEqualsCanonicalizing([
			SearchTermsRequest::READY, SearchTermsRequest::CURSOR, SearchTermsRequest::FAILING,
			SearchTermsRequest::SKIPPED, IndexService::SKIPPED_KEY,
		], $deleted);
	}
}
