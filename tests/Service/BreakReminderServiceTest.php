<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Exceptions\InvalidResourceException;
use OCA\Social\Service\BreakReminderService;
use OCA\Social\Service\ConfigService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** After how many minutes each person's apps suggest a break. */
#[AllowMockObjectsWithoutExpectations]
class BreakReminderServiceTest extends TestCase {
	/** @var array<string, string> user id => what is stored */
	private array $stored = [];
	private BreakReminderService $service;

	protected function setUp(): void {
		$config = $this->createStub(ConfigService::class);
		$config->method('getUserValue')->willReturnCallback(function (string $key, string $uid = ''): string {
			$this->assertSame(BreakReminderService::USER_KEY, $key);

			return $this->stored[$uid] ?? '';
		});
		$config->method('setValueForUser')->willReturnCallback(function ($uid, $key, $value): void {
			$this->stored[$uid] = $value;
		});
		$this->service = new BreakReminderService($config);
	}

	public function testItIsHalfAnHourForSomebodyWhoNeverChose(): void {
		$this->assertSame(30, $this->service->minutes('alice'));
		$this->assertSame(['minutes' => 30], $this->service->export('alice'));
	}

	public function testAnAnonymousCallerGetsTheDefault(): void {
		$this->assertSame(30, $this->service->minutes(''));
	}

	public function testAChoiceIsKeptPerPerson(): void {
		$this->service->setMinutes('alice', 45);

		$this->assertSame(45, $this->service->minutes('alice'));
		$this->assertSame(30, $this->service->minutes('bob'));
	}

	/**
	 * What a stored value is read as, whoever wrote it.
	 *
	 * @return array<string, array{string, int}>
	 */
	public static function provideStoredValues(): array {
		return [
			'off' => ['0', 0],
			'a choice' => ['90', 90],
			'surrounding space' => [' 15 ', 15],
			'longer than a day' => ['5000', 1440],
			'negative' => ['-5', 0],
			'not a number' => ['soon', 30],
			'a fraction' => ['12.5', 30],
		];
	}

	#[DataProvider('provideStoredValues')]
	public function testAStoredValueIsHeldToTheRange(string $stored, int $expected): void {
		$this->stored['alice'] = $stored;

		$this->assertSame($expected, $this->service->minutes('alice'));
	}

	/** @return array<string, array{mixed}> */
	public static function provideRefusedValues(): array {
		return [
			'nothing' => [null],
			'negative' => [-1],
			'longer than a day' => [1441],
			'a fraction' => [12.5],
			'words' => ['soon'],
			'a switch' => [true],
		];
	}

	#[DataProvider('provideRefusedValues')]
	public function testAValueOutsideTheRangeIsRefusedAndNotWritten(mixed $minutes): void {
		try {
			$this->service->setMinutes('alice', $minutes);
			$this->fail('the value was taken');
		} catch (InvalidResourceException $e) {
			$this->assertStringContainsString('minutes', $e->getMessage());
			$this->assertSame([], $this->stored);
		}
	}
}
