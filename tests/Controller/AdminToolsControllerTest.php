<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Controller;

use OCA\Social\Controller\AdminToolsController;
use OCA\Social\Cron\RunAdminTool;
use OCA\Social\Exceptions\SettingRefusedException;
use OCA\Social\Service\AdminTools;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

class AdminToolsControllerTest extends TestCase {
	private AdminTools&Stub $tools;

	protected function setUp(): void {
		parent::setUp();
		$this->tools = $this->createStub(AdminTools::class);
	}

	private function controller(): AdminToolsController {
		return new AdminToolsController($this->createStub(IRequest::class), $this->tools, 'admin');
	}

	public function testOnlyAnAdministratorWithThePasswordRunsATool(): void {
		foreach (['tools', 'run'] as $name) {
			$this->assertSame([], (new \ReflectionMethod(AdminToolsController::class, $name))->getAttributes(NoAdminRequired::class));
		}
		$this->assertCount(1, (new \ReflectionMethod(AdminToolsController::class, 'run'))->getAttributes(PasswordConfirmationRequired::class));
	}

	public function testItListsTheTools(): void {
		$this->tools->method('all')->willReturn(['metrics' => ['fields' => []]]);

		$this->assertSame(['tools' => ['metrics' => ['fields' => []]]], $this->controller()->tools()->getData());
	}

	public function testAQueuedToolIsAcceptedAndAFinishedOneIsOk(): void {
		foreach (['waiting' => 202, 'done' => 200, 'failed' => 200] as $state => $status) {
			$run = ['state' => $state, 'output' => '', 'asked' => 1, 'finished' => 0];
			$this->tools = $this->createStub(AdminTools::class);
			$this->tools->method('start')->willReturnMap([['metrics', ['a' => 'b'], 'x', 'admin', $run]]);

			$response = $this->controller()->run('metrics', ['a' => 'b'], 'x');

			$this->assertSame($status, $response->getStatus());
			$this->assertSame(['run' => $run], $response->getData());
		}
	}

	public function testARefusalNamesItsCode(): void {
		$this->tools->method('start')->willThrowException(new SettingRefusedException('there is no such tool', 'tool-unknown'));

		$response = $this->controller()->run('nothing');

		$this->assertSame(422, $response->getStatus());
		$this->assertSame('tool-unknown', $response->getData()['code']);
	}

	public function testTheJobRunsWhatItWasGiven(): void {
		$tools = $this->createMock(AdminTools::class);
		$tools->expects($this->once())->method('runQueued')->with('media-usage', [], 5);
		$time = $this->createStub(ITimeFactory::class);

		foreach ([['tool' => 'media-usage', 'input' => [], 'asked' => 5], null, ['tool' => 'media-usage']] as $argument) {
			$job = new RunAdminTool($time, $tools);
			$job->setArgument($argument);
			$job->start($this->createStub(IJobList::class));
		}
	}
}
