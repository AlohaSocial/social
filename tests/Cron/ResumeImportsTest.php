<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Cron;

use OCA\Social\Cron\ResumeImports;
use OCA\Social\Service\ImportQueueService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\TestCase;

class ResumeImportsTest extends TestCase {
	public function testItLooksForInterruptedImports(): void {
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(1_800_000_000);
		$queue = $this->createMock(ImportQueueService::class);
		$queue->expects($this->once())->method('resumeInterrupted');

		(new ResumeImports($time, $queue))->start($this->createStub(IJobList::class));
	}
}
