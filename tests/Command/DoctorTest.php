<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Command;

use OCA\Social\Command\Doctor;
use OCA\Social\Service\DoctorService;
use OCA\Social\Service\SupportReportService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class DoctorTest extends TestCase {
	/** @return array<string, array{array<string, bool>, string, list<string>, int}> */
	public static function runs(): array {
		return [
			'all is well' => [[], 'success', [], 0],
			'a check found an error' => [[], 'error', [], 1],
			'a report of an error' => [['--report' => true], 'error', [], 1],
			'a report of a warning' => [['--report' => true], 'warning', [], 0],
			'a repair failed' => [['--fix' => true], 'success', ['no'], 1],
			'a repair worked' => [['--fix' => true], 'success', [], 0],
		];
	}

	/**
	 * @param array<string, bool> $options
	 * @param list<string> $failed
	 */
	#[DataProvider('runs')]
	public function testItExitsWithOneWhenSomethingIsWrong(array $options, string $severity, array $failed, int $expected): void {
		$doctor = $this->createMock(DoctorService::class);
		$doctor->expects($this->once())->method('checks')->willReturn([['id' => 'A', 'name' => 'A', 'severity' => $severity, 'description' => '', 'link' => null]]);
		$doctor->method('repair')->willReturn(['repaired' => ['done'], 'failed' => $failed]);
		$report = $this->createStub(SupportReportService::class);
		$report->method('create')->willReturn('the report');

		$tester = new CommandTester(new Doctor($doctor, $report));
		$this->assertSame($expected, $tester->execute($options));
		if ($options === ['--fix' => true]) {
			$this->assertStringContainsString('Repaired: done', $tester->getDisplay());
			$this->assertSame($failed !== [], str_contains($tester->getDisplay(), 'Not repaired: no'));
		}
	}
}
