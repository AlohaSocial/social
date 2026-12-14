<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\AppInfo\Application;
use OCA\Social\Atproto\Identity\IdentityService;
use OCA\Social\Atproto\Identity\PlcOperation;
use OCA\Social\Atproto\Model\Identity;
use OCA\Social\Db\AtprotoPlcLogRequest;
use OCA\Social\Db\CoreRequestBuilder;
use OCP\App\IAppManager;
use OCP\Config\IUserConfig;
use OCP\Files\IAppData;
use OCP\Notification\IManager as INotificationManager;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * `occ social:reset --uninstall`: removes what the app stored on this server
 * and leaves it disabled. docs/OCC-Commands.md lists what stays. The
 * tombstoning of hosted Bluesky identities also runs before a plain reset.
 */
class UninstallService {
	private const PAGE = 500;

	public function __construct(
		private CoreRequestBuilder $coreRequestBuilder,
		private IdentityService $identities,
		private AtprotoPlcLogRequest $plcLog,
		private IAppData $appData,
		private ConfigService $configService,
		private IUserConfig $userConfig,
		private INotificationManager $notificationManager,
		private IAppManager $appManager,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * The Bluesky identities this server still controls at the PLC directory:
	 * neither tombstoned, nor moved to another server, nor waiting for the
	 * directory to take their genesis.
	 *
	 * @return Identity[]
	 */
	public function hostedIdentities(): array {
		$hosted = [];
		$offset = 0;
		do {
			$page = $this->identities->getAll(self::PAGE, $offset);
			foreach ($page as $identity) {
				if (in_array($identity->state, [Identity::STATE_ACTIVE, Identity::STATE_DEACTIVATED], true)) {
					$hosted[] = $identity;
				}
			}
			$offset += self::PAGE;
		} while (count($page) === self::PAGE);

		return $hosted;
	}

	/**
	 * Tombstones each identity at the PLC directory, as deleting its account
	 * does. Nothing retries afterwards, so the ones the directory did not
	 * confirm are returned.
	 *
	 * @param Identity[] $identities
	 *
	 * @return string[] the DIDs that are not tombstoned
	 */
	public function tombstone(array $identities): array {
		$failed = [];
		foreach ($identities as $identity) {
			try {
				$this->identities->tombstone($identity);
			} catch (Throwable $e) {
				$this->logger->warning('Bluesky identity not tombstoned on uninstall', ['did' => $identity->did, 'exception' => $e]);
			}
			if (!$this->tombstoneConfirmed($identity->did)) {
				$failed[] = $identity->did;
			}
		}

		return $failed;
	}

	/**
	 * Removes the app's tables, migrations, background jobs, files in app
	 * data, notifications, user preferences and app config, then disables it.
	 */
	public function uninstall(): void {
		$this->coreRequestBuilder->uninstallFromJobs();
		$this->coreRequestBuilder->uninstallSocialTables();
		$this->coreRequestBuilder->uninstallFromMigrations();
		$this->removeAppData();

		$notification = $this->notificationManager->createNotification();
		$notification->setApp(Application::APP_ID);
		$this->notificationManager->markProcessed($notification);

		$this->userConfig->deleteApp(Application::APP_ID);
		$this->configService->unsetAppConfig();
		$this->appManager->disableApp(Application::APP_ID);
	}

	private function removeAppData(): void {
		foreach ($this->appData->getDirectoryListing() as $folder) {
			$folder->delete();
		}
	}

	private function tombstoneConfirmed(string $did): bool {
		foreach ($this->plcLog->getByDid($did) as $row) {
			if (($row['operation']['type'] ?? '') === PlcOperation::TYPE_TOMBSTONE && $row['confirmed'] > 0) {
				return true;
			}
		}

		return false;
	}
}
