<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Atproto\Identity\IdentityService;
use OCA\Social\Atproto\Identity\PlcOperation;
use OCA\Social\Atproto\Model\Identity;
use OCA\Social\Db\AtprotoPlcLogRequest;
use OCA\Social\Db\CoreRequestBuilder;
use OCA\Social\Exceptions\AtprotoException;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\UninstallService;
use OCP\App\IAppManager;
use OCP\Config\IUserConfig;
use OCP\Files\IAppData;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\Notification\IManager as INotificationManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[AllowMockObjectsWithoutExpectations]
class UninstallServiceTest extends TestCase {
	private CoreRequestBuilder&MockObject $builder;
	private IdentityService&MockObject $identities;
	private AtprotoPlcLogRequest&MockObject $plcLog;
	private IAppData&MockObject $appData;
	private ConfigService&MockObject $configService;
	private IUserConfig&MockObject $userConfig;
	private INotificationManager&MockObject $notifications;
	private IAppManager&MockObject $appManager;
	private UninstallService $service;

	protected function setUp(): void {
		$this->builder = $this->createMock(CoreRequestBuilder::class);
		$this->identities = $this->createMock(IdentityService::class);
		$this->plcLog = $this->createMock(AtprotoPlcLogRequest::class);
		$this->appData = $this->createMock(IAppData::class);
		$this->configService = $this->createMock(ConfigService::class);
		$this->userConfig = $this->createMock(IUserConfig::class);
		$this->notifications = $this->createMock(INotificationManager::class);
		$this->appManager = $this->createMock(IAppManager::class);

		$this->service = new UninstallService(
			$this->builder,
			$this->identities,
			$this->plcLog,
			$this->appData,
			$this->configService,
			$this->userConfig,
			$this->notifications,
			$this->appManager,
			$this->createStub(LoggerInterface::class),
		);
	}

	private function identity(int $id, string $state): Identity {
		return new Identity($id, 'https://social.test/@u' . $id, 'did:plc:u' . $id, 'u' . $id . '.social.test', 'sealed', 'did:key:z', '', $state, '', 0);
	}

	public function testOnlyIdentitiesThisServerStillControlsAreHosted(): void {
		$this->identities->method('getAll')->willReturn([
			$this->identity(1, Identity::STATE_ACTIVE),
			$this->identity(2, Identity::STATE_DEACTIVATED),
			$this->identity(3, Identity::STATE_PENDING),
			$this->identity(4, Identity::STATE_MOVED_AWAY),
			$this->identity(5, Identity::STATE_TOMBSTONED),
		]);

		$this->assertSame(
			['did:plc:u1', 'did:plc:u2'],
			array_map(static fn (Identity $identity): string => $identity->did, $this->service->hostedIdentities())
		);
	}

	public function testHostedIdentitiesAreReadPageByPage(): void {
		$full = array_map(fn (int $id): Identity => $this->identity($id, Identity::STATE_ACTIVE), range(1, 500));
		$this->identities->expects($this->exactly(2))->method('getAll')
			->willReturnCallback(static fn (int $limit, int $offset): array => $offset === 0
				? $full
				: [new Identity(501, 'https://social.test/@u501', 'did:plc:u501', 'u501.social.test', 'sealed', 'did:key:z', '', Identity::STATE_ACTIVE, '', 0)]);

		$this->assertCount(501, $this->service->hostedIdentities());
	}

	public function testTheDidsTheDirectoryDidNotConfirmAreReturned(): void {
		$confirmed = $this->identity(1, Identity::STATE_ACTIVE);
		$unconfirmed = $this->identity(2, Identity::STATE_ACTIVE);
		$throwing = $this->identity(3, Identity::STATE_ACTIVE);

		$this->identities->expects($this->exactly(3))->method('tombstone')
			->willReturnCallback(static function (Identity $identity): void {
				if ($identity->did === 'did:plc:u3') {
					throw new AtprotoException('sealed');
				}
			});
		$this->plcLog->method('getByDid')->willReturnCallback(static fn (string $did): array => match ($did) {
			'did:plc:u1' => [
				['operation' => ['type' => PlcOperation::TYPE_OPERATION], 'confirmed' => 100],
				['operation' => ['type' => PlcOperation::TYPE_TOMBSTONE], 'confirmed' => 200],
			],
			'did:plc:u2' => [
				['operation' => ['type' => PlcOperation::TYPE_OPERATION], 'confirmed' => 100],
				['operation' => ['type' => PlcOperation::TYPE_TOMBSTONE], 'confirmed' => 0],
			],
			default => [],
		});

		$this->assertSame(['did:plc:u2', 'did:plc:u3'], $this->service->tombstone([$confirmed, $unconfirmed, $throwing]));
	}

	public function testUninstallRemovesEverythingAndDisablesTheApp(): void {
		$calls = [];
		$this->builder->expects($this->once())->method('uninstallFromJobs')->willReturnCallback(function () use (&$calls): void {
			$calls[] = 'jobs';
		});
		$this->builder->expects($this->once())->method('uninstallSocialTables')->willReturnCallback(function () use (&$calls): void {
			$calls[] = 'tables';
		});
		$this->builder->expects($this->once())->method('uninstallFromMigrations');

		$folder = $this->createMock(ISimpleFolder::class);
		$folder->expects($this->exactly(2))->method('delete');
		$this->appData->method('getDirectoryListing')->willReturn([$folder, $folder]);

		$notification = $this->createMock(INotification::class);
		$notification->expects($this->once())->method('setApp')->with('social')->willReturnSelf();
		$this->notifications->method('createNotification')->willReturn($notification);
		$this->notifications->expects($this->once())->method('markProcessed')->with($notification);

		$this->userConfig->expects($this->once())->method('deleteApp')->with('social');
		$this->configService->expects($this->once())->method('unsetAppConfig')->willReturnCallback(function () use (&$calls): void {
			$calls[] = 'config';
		});
		$this->appManager->expects($this->once())->method('disableApp')->with('social')->willReturnCallback(function () use (&$calls): void {
			$calls[] = 'disable';
		});

		$this->service->uninstall();

		// no job runs against a dropped table, and the app ends disabled
		$this->assertSame(['jobs', 'tables', 'config', 'disable'], $calls);
	}
}
