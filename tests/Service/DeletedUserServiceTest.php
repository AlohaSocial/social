<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Db\ActorsRequest;
use OCA\Social\Db\ExternalUsersRequest;
use OCA\Social\Db\RecommendationPreferenceRequest;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Service\AccountService;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\DeletedUserService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Config\IUserConfig;
use OCP\IConfig;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * An account whose Nextcloud user was deleted while the app was disabled is
 * found and deleted; one whose user backend is only unavailable is not.
 */
#[AllowMockObjectsWithoutExpectations]
class DeletedUserServiceTest extends TestCase {
	private const NOW = 1_800_000_000;

	private ActorsRequest&MockObject $actorsRequest;
	private AccountService&MockObject $accountService;
	private IConfig&MockObject $config;
	private IUserManager&MockObject $userManager;
	private IUserConfig&MockObject $userConfig;
	private ExternalUsersRequest&MockObject $externalUsers;
	private ConfigService&MockObject $configService;
	private DeletedUserService $service;

	/** @var array<string, string> app config of the bookkeeping keys */
	private array $stored = [];

	/** @var array<string, list<string>> Nextcloud users and the apps holding settings for them */
	private array $settings = [];

	/** @var string[] user ids a user backend knows */
	private array $existing = [];

	protected function setUp(): void {
		$this->actorsRequest = $this->createMock(ActorsRequest::class);
		$this->accountService = $this->createMock(AccountService::class);
		$this->config = $this->createMock(IConfig::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->userConfig = $this->createMock(IUserConfig::class);
		$this->externalUsers = $this->createMock(ExternalUsersRequest::class);
		$this->configService = $this->createMock(ConfigService::class);
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(self::NOW);

		$this->userManager->method('userExists')
			->willReturnCallback(fn (string $uid): bool => in_array($uid, $this->existing, true));
		$this->userConfig->method('getApps')
			->willReturnCallback(fn (string $uid): array => $this->settings[$uid] ?? []);
		$this->configService->method('getLazyAppValue')
			->willReturnCallback(fn (string $key): string => $this->stored[$key] ?? '');
		$this->configService->method('setLazyAppValue')
			->willReturnCallback(function (string $key, string $value): void {
				$this->stored[$key] = $value;
			});
		$this->actorsRequest->method('getFromUserId')->willReturnCallback(static function (string $uid): Person {
			$actor = new Person();
			$actor->setPreferredUsername('h-' . $uid);

			return $actor;
		});

		$this->service = new DeletedUserService(
			$this->actorsRequest,
			$this->accountService,
			$this->config,
			$this->createStub(LoggerInterface::class),
			$this->createStub(RecommendationPreferenceRequest::class),
			$this->userManager,
			$this->userConfig,
			$this->externalUsers,
			$this->configService,
			$time,
		);
	}

	/** @param string[] $userIds */
	private function accounts(array $userIds): void {
		$page = [];
		foreach ($userIds as $userId) {
			$page['prim-' . $userId] = ['userId' => $userId, 'handle' => 'h-' . $userId];
		}
		$this->actorsRequest->method('getUserAccountsPage')->willReturn($page);
	}

	public function testAnExistingUserIsNoOrphan(): void {
		$this->existing = ['alice'];

		$this->assertNull($this->service->status('alice'));
	}

	public function testAnExternalUserIsNoOrphanEvenWithoutItsBackend(): void {
		$this->externalUsers->method('get')->willReturnCallback(
			static fn (string $uid): ?array => $uid === 'guest' ? ['uid' => 'guest'] : null
		);

		$this->assertNull($this->service->status('guest'));
	}

	public function testAUserNextcloudDeletedIsAnOrphan(): void {
		$this->assertSame(DeletedUserService::ORPHANED, $this->service->status('gone'));
	}

	public function testSettingsOnlyThisAppWroteDoNotKeepAnOrphan(): void {
		$this->settings['gone'] = ['social'];

		$this->assertSame(DeletedUserService::ORPHANED, $this->service->status('gone'));
	}

	public function testADeletionNextcloudHasNotFinishedIsAnOrphan(): void {
		$this->settings['gone'] = ['core'];
		$this->config->method('getUserValue')->willReturnCallback(
			static fn (string $uid, string $app, string $key): string => ($app === 'core' && $key === 'deleted') ? 'true' : ''
		);

		$this->assertSame(DeletedUserService::ORPHANED, $this->service->status('gone'));
	}

	public function testAUserWhoseBackendIsUnavailableIsOnlyUnconfirmed(): void {
		// an LDAP user while user_ldap is switched off: no backend knows the
		// id, but core still holds the settings it removes on deletion
		$this->settings['ldap-user'] = ['core', 'user_ldap', 'social'];

		$this->assertSame(DeletedUserService::UNCONFIRMED, $this->service->status('ldap-user'));
	}

	public function testABackendThatFailsToAnswerCountsAsExisting(): void {
		$userManager = $this->createStub(IUserManager::class);
		$userManager->method('userExists')->willThrowException(new \RuntimeException('LDAP server not available'));
		$service = new DeletedUserService(
			$this->actorsRequest, $this->accountService, $this->config, $this->createStub(LoggerInterface::class),
			$this->createStub(RecommendationPreferenceRequest::class), $userManager, $this->userConfig,
			$this->externalUsers, $this->configService, $this->createStub(ITimeFactory::class),
		);

		$this->assertNull($service->status('alice'));
	}

	public function testFindAllListsBothKindsAndNothingElse(): void {
		$this->existing = ['alice'];
		$this->settings['ldap-user'] = ['core'];
		$this->accounts(['alice', 'gone', 'ldap-user']);

		$this->assertSame([
			['userId' => 'gone', 'handle' => 'h-gone', 'status' => DeletedUserService::ORPHANED],
			['userId' => 'ldap-user', 'handle' => 'h-ldap-user', 'status' => DeletedUserService::UNCONFIRMED],
		], $this->service->findAll());
	}

	public function testAnOrphanIsOnlyRecordedOnTheRunThatFindsIt(): void {
		$this->settings['ldap-user'] = ['core'];
		$this->accounts(['gone', 'ldap-user']);
		$this->accountService->expects($this->never())->method('deleteActor');

		$this->assertSame(['deleted' => 0, 'found' => 1, 'unconfirmed' => 1], $this->service->reconcile());
		$this->assertSame(['gone' => self::NOW], json_decode($this->stored[ConfigService::ORPHANED_ACCOUNTS_SEEN], true));
		$this->assertSame('', $this->stored[ConfigService::ORPHANED_ACCOUNTS_CURSOR], 'a short page ends the walk');
	}

	public function testAnOrphanSeenADayAgoIsDeleted(): void {
		$this->stored[ConfigService::ORPHANED_ACCOUNTS_SEEN] = json_encode(['gone' => self::NOW - DeletedUserService::GRACE]);
		$this->accounts([]);
		$this->accountService->expects($this->once())->method('deleteActor')->with('h-gone');

		$this->assertSame(['deleted' => 1, 'found' => 0, 'unconfirmed' => 0], $this->service->reconcile());
		$this->assertSame('', $this->stored[ConfigService::ORPHANED_ACCOUNTS_SEEN]);
	}

	public function testAnOrphanSeenLessThanADayAgoWaits(): void {
		$this->stored[ConfigService::ORPHANED_ACCOUNTS_SEEN] = json_encode(['gone' => self::NOW - 60]);
		$this->accounts(['gone']);
		$this->accountService->expects($this->never())->method('deleteActor');

		$this->assertSame(0, $this->service->reconcile()['deleted']);
		$this->assertSame(['gone' => self::NOW - 60], json_decode($this->stored[ConfigService::ORPHANED_ACCOUNTS_SEEN], true));
	}

	public function testAUserWhoCameBackIsForgottenNotDeleted(): void {
		$this->stored[ConfigService::ORPHANED_ACCOUNTS_SEEN] = json_encode(['back' => self::NOW - 2 * DeletedUserService::GRACE]);
		$this->existing = ['back'];
		$this->accounts([]);
		$this->accountService->expects($this->never())->method('deleteActor');

		$this->assertSame(0, $this->service->reconcile()['deleted']);
		$this->assertSame('', $this->stored[ConfigService::ORPHANED_ACCOUNTS_SEEN]);
	}

	public function testARunDeletesABoundedNumber(): void {
		$seen = [];
		foreach (range(1, DeletedUserService::DELETE_PER_RUN + 5) as $i) {
			$seen['gone' . $i] = self::NOW - DeletedUserService::GRACE;
		}
		$this->stored[ConfigService::ORPHANED_ACCOUNTS_SEEN] = json_encode($seen);
		$this->accounts([]);
		$this->accountService->expects($this->exactly(DeletedUserService::DELETE_PER_RUN))->method('deleteActor');

		$this->assertSame(DeletedUserService::DELETE_PER_RUN, $this->service->reconcile()['deleted']);
		$this->assertCount(5, json_decode($this->stored[ConfigService::ORPHANED_ACCOUNTS_SEEN], true));
	}

	public function testTheWalkGoesOnWhereTheLastRunStopped(): void {
		$this->stored[ConfigService::ORPHANED_ACCOUNTS_CURSOR] = 'prim-41';
		$this->existing = ['alice'];
		$full = [];
		foreach (range(1, 500) as $i) {
			$full['prim-' . (100 + $i)] = ['userId' => 'alice', 'handle' => 'alice'];
		}
		$after = [];
		$this->actorsRequest->method('getUserAccountsPage')
			->willReturnCallback(function (int $limit, string $afterPrim) use (&$after, $full): array {
				$after[] = $afterPrim;

				return $full;
			});

		$this->service->reconcile();

		$this->assertCount(DeletedUserService::SCAN_PER_RUN / 500, $after);
		$this->assertSame('prim-41', $after[0]);
		$this->assertSame('prim-600', $this->stored[ConfigService::ORPHANED_ACCOUNTS_CURSOR]);
	}
}
