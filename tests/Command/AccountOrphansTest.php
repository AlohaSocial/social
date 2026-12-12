<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Command;

use OCA\Social\Command\AccountOrphans;
use OCA\Social\Service\DeletedUserService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/** Lists by default; deletes only what Nextcloud deleted, and only once asked to. */
#[AllowMockObjectsWithoutExpectations]
class AccountOrphansTest extends TestCase {
	private DeletedUserService&MockObject $service;

	private function tester(): CommandTester {
		$this->service = $this->createMock(DeletedUserService::class);
		$this->service->method('findAll')->willReturn([
			['userId' => 'gone', 'handle' => 'gone', 'status' => DeletedUserService::ORPHANED],
			['userId' => 'ldap-user', 'handle' => 'ldapper', 'status' => DeletedUserService::UNCONFIRMED],
		]);

		$application = new Application();
		$application->addCommand(new AccountOrphans($this->service));

		return new CommandTester($application->find('social:account:orphans'));
	}

	public function testWithoutOptionsItOnlyLists(): void {
		$tester = $this->tester();
		$this->service->expects($this->never())->method('cleanUp');

		$this->assertSame(0, $tester->execute([]));
		$display = $tester->getDisplay();
		$this->assertStringContainsString('gone', $display);
		$this->assertStringContainsString('ldapper', $display);
		$this->assertStringContainsString('never deleted automatically', $display);
	}

	public function testTheListIsAvailableAsJson(): void {
		$tester = $this->tester();

		$this->assertSame(0, $tester->execute(['--output' => 'json']));
		$this->assertCount(2, json_decode($tester->getDisplay(), true));
	}

	public function testDeleteRemovesOnlyTheOrphans(): void {
		$tester = $this->tester();
		$this->service->expects($this->once())->method('cleanUp')->with('gone');

		$this->assertSame(0, $tester->execute(['--delete' => true, '--force' => true]));
		$this->assertStringContainsString('@gone deleted', $tester->getDisplay());
		$this->assertStringNotContainsString('@ldapper deleted', $tester->getDisplay());
	}

	public function testDeleteAsksFirst(): void {
		$tester = $this->tester();
		$this->service->expects($this->never())->method('cleanUp');
		$tester->setInputs(['n']);

		$this->assertSame(0, $tester->execute(['--delete' => true], ['interactive' => true]));
		$this->assertStringContainsString('cancelled', $tester->getDisplay());
	}

	public function testDeleteRefusesWithNobodyToAsk(): void {
		$tester = $this->tester();
		$this->service->expects($this->never())->method('cleanUp');

		$this->assertSame(1, $tester->execute(['--delete' => true], ['interactive' => false]));
	}
}
