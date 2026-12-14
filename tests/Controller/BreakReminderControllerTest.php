<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Controller;

use OCA\Social\Controller\BreakReminderController;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Service\AccountService;
use OCA\Social\Service\BreakReminderService;
use OCA\Social\Service\ClientService;
use OCA\Social\Service\ConfigService;
use OCP\AppFramework\Http;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The viewer's break reminder: read and written as `{"minutes": N}`, stored
 * per account, and a value outside 0 to 1440 leaves it as it was.
 */
#[AllowMockObjectsWithoutExpectations]
class BreakReminderControllerTest extends TestCase {
	private IRequest|Stub $request;
	private IUserSession|Stub $userSession;
	private AccountService|Stub $accountService;
	private ConfigService|Stub $configService;
	private bool $csrf = true;
	/** @var array<string, array<string, string>> user id => key => value as stored */
	private array $stored = [];

	protected function setUp(): void {
		$this->request = $this->createStub(IRequest::class);
		$this->request->method('getId')->willReturn('test');
		$this->request->method('getHeader')->willReturn('');
		$this->request->method('passesCSRFCheck')->willReturnCallback(fn (): bool => $this->csrf);
		$this->request->method('getRequestUri')->willReturn('/index.php/apps/social/api/v1/social/break_reminder');

		$this->userSession = $this->createStub(IUserSession::class);
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$this->userSession->method('getUser')->willReturn($user);

		$this->accountService = $this->createStub(AccountService::class);
		$this->accountService->method('getActorFromUserId')->willReturnCallback(function (): Person {
			$viewer = new Person();
			$viewer->setId('https://cloud.example/users/alice');
			$viewer->setUserId('alice');

			return $viewer;
		});

		$this->configService = $this->createStub(ConfigService::class);
		$this->configService->method('getUserValue')
			->willReturnCallback(fn (string $key, string $uid = ''): string => $this->stored[$uid][$key] ?? '');
		$this->configService->method('setValueForUser')->willReturnCallback(function ($uid, $key, $value): void {
			$this->stored[$uid][$key] = $value;
		});

		\OC::$server->register(IRequest::class, $this->request);
	}

	protected function tearDown(): void {
		\OC::$server->reset();
	}

	public function testItIsThirtyMinutesUntilThePersonChooses(): void {
		$response = $this->controller()->show();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['minutes' => 30], $response->getData());
	}

	public function testAChoiceIsStoredForTheViewerAndAnsweredWith(): void {
		$response = $this->controller()->update(45);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['minutes' => 45], $response->getData());
		$this->assertSame('45', $this->stored['alice'][BreakReminderService::USER_KEY]);
		$this->assertSame(['minutes' => 45], $this->controller()->show()->getData());
	}

	public function testZeroTurnsItOffAndADayIsTheLongest(): void {
		$this->assertSame(['minutes' => 0], $this->controller()->update(0)->getData());
		$this->assertSame(['minutes' => 1440], $this->controller()->update('1440')->getData());
	}

	public function testWhatIsNotAWholeNumberInRangeIsRefused(): void {
		foreach ([null, '', 'soon', -1, 1441, '12.5', 12.5, true, ['x']] as $raw) {
			$response = $this->controller()->update($raw);
			$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus(), var_export($raw, true));
			$this->assertStringContainsString('minutes', $response->getData()['error']);
		}
		$this->assertSame([], $this->stored, 'a refused request must not change the choice');
	}

	public function testItNeedsAViewer(): void {
		$this->csrf = false;

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller()->update(45)->getStatus());
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller()->show()->getStatus());
		$this->assertSame([], $this->stored);
	}

	private function controller(): BreakReminderController {
		return new BreakReminderController(
			$this->request,
			$this->userSession,
			new NullLogger(),
			$this->accountService,
			$this->createStub(ClientService::class),
			new BreakReminderService($this->configService),
		);
	}
}
