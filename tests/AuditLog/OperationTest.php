<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\AuditLog;

use OCA\Social\AuditLog\Operation;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class OperationTest extends TestCase {
	public static function dataOperations(): array {
		return array_map(static fn (Operation $operation): array => [$operation], Operation::cases());
	}

	#[DataProvider('dataOperations')]
	public function testOperationIdFormat(Operation $operation): void {
		$this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $operation->value);
	}

	public function testEventCarriesMessageParametersAndOperation(): void {
		$event = Operation::PostTakenDown->event('Thing %s was changed by %s', ['id' => 'abc', 'count' => 3]);

		$this->assertSame('Thing %s was changed by %s', $event->getLogMessage());
		$this->assertSame(['id' => 'abc', 'count' => 3], $event->getParameters());
		$this->assertFalse($event->getObfuscateParameters());
		self::assertOperation(Operation::PostTakenDown, $event);
	}

	public function testNullParameterBecomesEmptyString(): void {
		$event = Operation::PostTakenDown->event('Thing %s', ['id' => null]);

		$this->assertSame(['id' => ''], $event->getParameters());
	}

	public static function assertOperation(Operation $operation, CriticalActionPerformedEvent $event): void {
		if (method_exists($event, 'getOperation')) {
			self::assertSame($operation->value, $event->getOperation());
		}
	}
}
