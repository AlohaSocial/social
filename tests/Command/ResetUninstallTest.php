<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Command;

use OCA\Social\Atproto\Model\Identity;
use OCA\Social\Command\Reset;
use OCA\Social\Db\CoreRequestBuilder;
use OCA\Social\Db\ExternalUsersRequest;
use OCA\Social\Service\CheckService;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\MiscService;
use OCA\Social\Service\UninstallService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Both a reset and `--uninstall` tombstone the Bluesky identities hosted here
 * before their keys are deleted; `--uninstall` then removes everything and
 * disables the app.
 */
#[AllowMockObjectsWithoutExpectations]
class ResetUninstallTest extends TestCase {
	private CoreRequestBuilder&MockObject $builder;
	private UninstallService&MockObject $uninstall;

	private function tester(): CommandTester {
		$this->builder = $this->createMock(CoreRequestBuilder::class);
		$this->uninstall = $this->createMock(UninstallService::class);

		$command = new Reset(
			$this->builder,
			$this->createStub(CheckService::class),
			$this->createStub(ConfigService::class),
			$this->createStub(MiscService::class),
			$this->createStub(ExternalUsersRequest::class),
			$this->uninstall,
		);
		$command->setHelperSet(new HelperSet([new QuestionHelper()]));

		return new CommandTester($command);
	}

	private function identity(string $did): Identity {
		return new Identity(1, 'https://social.test/@alice', $did, 'alice.social.test', 'sealed', 'did:key:z', '', Identity::STATE_ACTIVE, '', 0);
	}

	public function testItTombstonesThenUninstallsAndSaysTheAppIsDisabled(): void {
		$tester = $this->tester();
		$identities = [$this->identity('did:plc:alice')];
		$this->uninstall->method('hostedIdentities')->willReturn($identities);
		$this->uninstall->expects($this->once())->method('tombstone')->with($identities)->willReturn([]);
		$this->uninstall->expects($this->once())->method('uninstall');
		$this->builder->expects($this->never())->method('emptyAll');

		$this->assertSame(0, $tester->execute(['--force' => true, '--uninstall' => true]));
		$display = $tester->getDisplay();
		$this->assertStringContainsString('1 Bluesky identity hosted here will be tombstoned', $display);
		$this->assertStringContainsString('occ app:remove social', $display);
		$this->assertStringNotContainsString('did not confirm', $display);
	}

	public function testTheIdentitiesTheDirectoryDidNotConfirmAreListed(): void {
		$tester = $this->tester();
		$this->uninstall->method('hostedIdentities')->willReturn([$this->identity('did:plc:alice'), $this->identity('did:plc:bob')]);
		$this->uninstall->method('tombstone')->willReturn(['did:plc:bob']);
		$this->uninstall->expects($this->once())->method('uninstall');

		$this->assertSame(0, $tester->execute(['--force' => true, '--uninstall' => true]));
		$display = $tester->getDisplay();
		$this->assertStringContainsString('2 Bluesky identities hosted here', $display);
		$this->assertStringContainsString('did not confirm the tombstone of 1 identity', $display);
		$this->assertStringContainsString('  did:plc:bob', $display);
	}

	public function testWithoutBlueskyIdentitiesNothingIsTombstoned(): void {
		$tester = $this->tester();
		$this->uninstall->method('hostedIdentities')->willReturn([]);
		$this->uninstall->expects($this->never())->method('tombstone');
		$this->uninstall->expects($this->once())->method('uninstall');

		$this->assertSame(0, $tester->execute(['--force' => true, '--uninstall' => true]));
		$this->assertStringNotContainsString('Bluesky', $tester->getDisplay());
	}

	public function testDecliningRemovesNothing(): void {
		$tester = $this->tester();
		$this->uninstall->method('hostedIdentities')->willReturn([$this->identity('did:plc:alice')]);
		$this->uninstall->expects($this->never())->method('tombstone');
		$this->uninstall->expects($this->never())->method('uninstall');

		$tester->setInputs(['n']);
		$this->assertSame(0, $tester->execute(['--uninstall' => true], ['interactive' => true]));
		$this->assertStringContainsString('cancelled', $tester->getDisplay());
	}

	public function testAPlainResetTombstonesBeforeItFlushes(): void {
		$tester = $this->tester();
		$identities = [$this->identity('did:plc:alice')];
		$calls = [];
		$this->uninstall->method('hostedIdentities')->willReturn($identities);
		$this->uninstall->expects($this->once())->method('tombstone')->with($identities)
			->willReturnCallback(function () use (&$calls): array {
				$calls[] = 'tombstone';

				return [];
			});
		$this->builder->expects($this->once())->method('emptyAll')
			->willReturnCallback(function () use (&$calls): void {
				$calls[] = 'emptyAll';
			});
		$this->uninstall->expects($this->never())->method('uninstall');

		$this->assertSame(0, $tester->execute(['--force' => true], ['interactive' => false]));
		$this->assertSame(['tombstone', 'emptyAll'], $calls);
		$this->assertStringContainsString('1 Bluesky identity hosted here will be tombstoned', $tester->getDisplay());
	}

	public function testAPlainResetListsTheIdentitiesTheDirectoryDidNotConfirm(): void {
		$tester = $this->tester();
		$this->uninstall->method('hostedIdentities')->willReturn([$this->identity('did:plc:alice')]);
		$this->uninstall->method('tombstone')->willReturn(['did:plc:alice']);
		$this->builder->expects($this->once())->method('emptyAll');

		$this->assertSame(0, $tester->execute(['--force' => true], ['interactive' => false]));
		$display = $tester->getDisplay();
		$this->assertStringContainsString('did not confirm the tombstone of 1 identity', $display);
		$this->assertStringContainsString('  did:plc:alice', $display);
	}

	public function testDecliningAResetTombstonesNothing(): void {
		$tester = $this->tester();
		$this->uninstall->method('hostedIdentities')->willReturn([$this->identity('did:plc:alice')]);
		$this->uninstall->expects($this->never())->method('tombstone');
		$this->builder->expects($this->never())->method('emptyAll');

		$tester->setInputs(['n']);
		$this->assertSame(0, $tester->execute([], ['interactive' => true]));
	}

	public function testAFailedUninstallIsAnError(): void {
		$tester = $this->tester();
		$this->uninstall->method('hostedIdentities')->willReturn([]);
		$this->uninstall->method('uninstall')->willThrowException(new \Exception('disk full'));

		$this->assertSame(1, $tester->execute(['--force' => true, '--uninstall' => true]));
		$this->assertStringContainsString('disk full', $tester->getDisplay());
	}
}
