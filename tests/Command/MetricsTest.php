<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Command;

use OCA\Social\Command\Metrics;
use OCA\Social\Service\OperationalMetricsService;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class MetricsTest extends TestCase {
	public function testSnapshotIsWrittenVerbatim(): void {
		$metrics = $this->createStub(OperationalMetricsService::class);
		$snapshot = "# TYPE aloha_social_test gauge\naloha_social_test 1\n";
		$metrics->method('collect')->willReturn($snapshot);
		$tester = new CommandTester(new Metrics($metrics));

		$this->assertSame(Command::SUCCESS, $tester->execute([], ['capture_stderr_separately' => true]));
		$this->assertSame($snapshot, $tester->getDisplay());
		$this->assertSame('', $tester->getErrorOutput());
	}

	public function testCollectionFailureWritesNoDataOrSensitiveException(): void {
		$metrics = $this->createStub(OperationalMetricsService::class);
		$metrics->method('collect')->willThrowException(new RuntimeException('private connection URL and password'));
		$tester = new CommandTester(new Metrics($metrics));

		$this->assertSame(Command::FAILURE, $tester->execute([], ['capture_stderr_separately' => true]));
		$this->assertSame('', $tester->getDisplay());
		$this->assertSame("Could not collect Aloha Social metrics.\n", $tester->getErrorOutput());
	}

	public function testUnsupportedFormatFailsWithoutQuerying(): void {
		$metrics = $this->createMock(OperationalMetricsService::class);
		$metrics->expects($this->never())->method('collect');
		$tester = new CommandTester(new Metrics($metrics));

		$this->assertSame(Command::INVALID, $tester->execute(['--output' => 'json'], ['capture_stderr_separately' => true]));
		$this->assertSame('', $tester->getDisplay());
		$this->assertStringContainsString('Only plain Prometheus text output', $tester->getErrorOutput());
	}
}
