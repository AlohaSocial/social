<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Controller;

use OCA\Social\Controller\BackupController;
use OCA\Social\Exceptions\InvalidResourceException;
use OCA\Social\Service\BackupService;
use OCP\AppFramework\Http;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** The three backup routes: who may call them, and what each answers. */
#[AllowMockObjectsWithoutExpectations]
class BackupControllerTest extends TestCase {
	use ClientApiCallers;

	private const STATE = ['enabled' => true, 'running' => false];

	private BackupService&MockObject $backupService;

	protected function setUp(): void {
		parent::setUp();
		$this->setUpCallers();
		$this->request->method('getParams')->willReturnCallback(fn (): array => $this->params);
		$this->backupService = $this->createMock(BackupService::class);
	}

	private function controller(): BackupController {
		return new BackupController(
			$this->request,
			$this->userSession,
			new NullLogger(),
			$this->accountService,
			$this->clientService,
			$this->backupService,
		);
	}

	public function testTheStateIsReadWithReadAccounts(): void {
		$this->asToken(['read:accounts']);
		$this->backupService->expects($this->once())->method('of')->with('alice')->willReturn(self::STATE);

		$response = $this->controller()->show();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(self::STATE, $response->getData());
	}

	public function testTheWebPageReadsTheStateWithItsSession(): void {
		$this->asSession('bob');
		$this->backupService->expects($this->once())->method('of')->with('bob')->willReturn(self::STATE);

		$this->assertSame(Http::STATUS_OK, $this->controller()->show()->getStatus());
	}

	public function testNobodyIsRefused(): void {
		$this->asNobody();
		$this->backupService->expects($this->never())->method('of');

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller()->show()->getStatus());
	}

	public function testAReadOnlyTokenMayNotChangeOrStartIt(): void {
		$this->asToken(['read']);
		$this->backupService->expects($this->never())->method('save');
		$this->backupService->expects($this->never())->method('start');

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller()->update()->getStatus());
		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller()->run()->getStatus());
	}

	public function testAChangeIsHandedOnAndAnswersTheWholeState(): void {
		$this->asToken(['write:accounts']);
		$this->params = ['enabled' => false];
		$this->backupService->expects($this->once())->method('save')
			->with('alice', ['enabled' => false])->willReturn(self::STATE);

		$response = $this->controller()->update();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(self::STATE, $response->getData());
	}

	public function testAnInvalidValueIsA422NamingIt(): void {
		$this->asToken(['write']);
		$this->backupService->method('save')->willThrowException(new InvalidResourceException('frequency must be daily or weekly'));

		$response = $this->controller()->update();

		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		$this->assertSame(['error' => 'frequency must be daily or weekly'], $response->getData());
	}

	public function testStartingOneIsAccepted(): void {
		$this->asToken(['write:accounts']);
		$this->backupService->expects($this->once())->method('start')->with('alice')
			->willReturn(['running' => true] + self::STATE);

		$response = $this->controller()->run();

		$this->assertSame(Http::STATUS_ACCEPTED, $response->getStatus());
		$this->assertTrue($response->getData()['running']);
	}
}
