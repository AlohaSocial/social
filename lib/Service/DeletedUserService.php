<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\AppInfo\Application;
use OCA\Social\Db\ActorsRequest;
use OCA\Social\Db\ExternalUsersRequest;
use OCA\Social\Db\RecommendationPreferenceRequest;
use OCA\Social\Exceptions\ActorDoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Config\IUserConfig;
use OCP\IConfig;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Takes the Aloha Social account down with its Nextcloud user: on
 * `UserDeletedEvent`, and afterwards for users deleted while the app was
 * disabled, which no event reached.
 *
 * Such an account is an orphan only once Nextcloud itself says the user was
 * deleted: no user backend knows the id, and Nextcloud holds no settings for
 * it any more (core removes them all as the last step of a deletion) or holds
 * the `core/deleted` flag of a deletion it has not finished. A user whose
 * backend cannot answer right now — an LDAP or SSO app switched off — still
 * has its settings, and is reported as unconfirmed rather than deleted.
 */
class DeletedUserService {
	/** Nextcloud deleted the user. */
	public const ORPHANED = 'orphaned';

	/** No user backend knows the id, but Nextcloud still holds its settings. */
	public const UNCONFIRMED = 'unconfirmed';

	/** Accounts the background job looks at per run; the next run goes on from there. */
	public const SCAN_PER_RUN = 5000;

	/** Orphans the background job deletes per run at most. */
	public const DELETE_PER_RUN = 100;

	/** How long an orphan is seen before the background job deletes it. */
	public const GRACE = 86400;

	private const PAGE = 500;

	public function __construct(
		private ActorsRequest $actorsRequest,
		private AccountService $accountService,
		private IConfig $config,
		private LoggerInterface $logger,
		private RecommendationPreferenceRequest $recommendationPreferences,
		private IUserManager $userManager,
		private IUserConfig $userConfig,
		private ExternalUsersRequest $externalUsersRequest,
		private ConfigService $configService,
		private ITimeFactory $timeFactory,
	) {
	}

	/**
	 * Deletes what belongs to a deleted user: their For You data, the record
	 * of the registration notice, and their account, whose deletion is
	 * federated. Failures are logged rather than thrown: the user is already
	 * gone.
	 */
	public function cleanUp(string $userId): void {
		try {
			$this->recommendationPreferences->purge($userId);
		} catch (Throwable $e) {
			$this->logger->error('could not clear recommendation preferences for a deleted user', [
				'userId' => $userId, 'exception' => $e,
			]);
		}
		try {
			$this->config->deleteUserValue($userId, 'social', ConfigService::USER_EXTERNAL_SIGNUP_NOTICE_VERSION);
			$this->config->deleteUserValue($userId, 'social', ConfigService::USER_EXTERNAL_SIGNUP_NOTICE_ACCEPTED);
			$this->config->deleteUserValue($userId, 'social', ConfigService::USER_EXTERNAL_SIGNUP_NOTICE_SNAPSHOT);
		} catch (Throwable $e) {
			// Account deletion must still reach the Social cleanup if the audit
			// values cannot be removed independently.
			$this->logger->warning('could not clear the registration notice record for a deleted user', [
				'userId' => $userId, 'exception' => $e,
			]);
		}

		try {
			// the handle is the actor's own, which is not always the user id
			$actor = $this->actorsRequest->getFromUserId($userId);
		} catch (ActorDoesNotExistException $e) {
			// the user never opened Social; there is nothing of theirs here
			return;
		} catch (\Exception $e) {
			$this->logger->error('could not look up the Social account of a deleted user', [
				'userId' => $userId, 'exception' => $e,
			]);

			return;
		}

		try {
			// marks the actor deleted, drops what belongs to it, and federates a
			// Delete so the servers that cached it drop their copies too
			$this->accountService->deleteActor($actor->getPreferredUsername());
		} catch (\Exception $e) {
			$this->logger->error('could not delete the Social account of a deleted user', [
				'userId' => $userId, 'account' => $actor->getPreferredUsername(), 'exception' => $e,
			]);
		}
	}

	/**
	 * Whether the user of an account is gone: null while it exists (or the
	 * question cannot be answered), else `ORPHANED` or `UNCONFIRMED`.
	 */
	public function status(string $userId): ?string {
		try {
			if ($this->userManager->userExists($userId) || $this->externalUsersRequest->get($userId) !== null) {
				return null;
			}

			// what this app wrote does not count: it may write for an account
			// whose user it has not yet noticed is gone
			$apps = array_values(array_diff($this->userConfig->getApps($userId), [Application::APP_ID]));
			if ($apps === [] || $this->config->getUserValue($userId, 'core', 'deleted', '') === 'true') {
				return self::ORPHANED;
			}
		} catch (Throwable $e) {
			$this->logger->warning('could not tell whether the user of a Social account exists', [
				'userId' => $userId, 'exception' => $e,
			]);

			return null;
		}

		return self::UNCONFIRMED;
	}

	/**
	 * Every live account of a person whose Nextcloud user is gone.
	 *
	 * @return list<array{userId: string, handle: string, status: string}>
	 */
	public function findAll(): array {
		$found = [];
		$after = '';
		do {
			$page = $this->actorsRequest->getUserAccountsPage(self::PAGE, $after);
			foreach ($page as $prim => $account) {
				$after = (string)$prim;
				$status = $this->status($account['userId']);
				if ($status !== null) {
					$found[] = ['userId' => $account['userId'], 'handle' => $account['handle'], 'status' => $status];
				}
			}
		} while (count($page) === self::PAGE);

		return $found;
	}

	/**
	 * The background job's pass: deletes the orphans seen at least `GRACE`
	 * ago that are still orphans, then looks at the next `SCAN_PER_RUN`
	 * accounts for new ones.
	 *
	 * @return array{deleted: int, found: int, unconfirmed: int}
	 */
	public function reconcile(): array {
		$now = $this->timeFactory->getTime();
		$seen = $this->seen();

		$deleted = 0;
		foreach ($seen as $userId => $since) {
			if ($deleted >= self::DELETE_PER_RUN) {
				break;
			}
			if ($now - $since < self::GRACE) {
				continue;
			}
			unset($seen[$userId]);
			if ($this->status($userId) !== self::ORPHANED) {
				continue;
			}
			$this->cleanUp($userId);
			$deleted++;
		}

		$found = 0;
		$unconfirmed = 0;
		$after = $this->configService->getLazyAppValue(ConfigService::ORPHANED_ACCOUNTS_CURSOR);
		$checked = 0;
		while ($checked < self::SCAN_PER_RUN) {
			$page = $this->actorsRequest->getUserAccountsPage(self::PAGE, $after);
			foreach ($page as $prim => $account) {
				$after = (string)$prim;
				$checked++;
				$userId = $account['userId'];
				if (isset($seen[$userId])) {
					continue;
				}
				$status = $this->status($userId);
				if ($status === self::ORPHANED) {
					$seen[$userId] = $now;
					$found++;
				} elseif ($status === self::UNCONFIRMED) {
					$unconfirmed++;
				}
			}
			if (count($page) < self::PAGE) {
				$after = '';
				break;
			}
		}

		$this->configService->setLazyAppValue(ConfigService::ORPHANED_ACCOUNTS_CURSOR, $after);
		$this->configService->setLazyAppValue(ConfigService::ORPHANED_ACCOUNTS_SEEN, $seen === [] ? '' : (string)json_encode($seen, JSON_FORCE_OBJECT));

		return ['deleted' => $deleted, 'found' => $found, 'unconfirmed' => $unconfirmed];
	}

	/** @return array<string, int> when each orphan waiting for deletion was first seen, by user id */
	private function seen(): array {
		$stored = json_decode($this->configService->getLazyAppValue(ConfigService::ORPHANED_ACCOUNTS_SEEN), true);
		if (!is_array($stored)) {
			return [];
		}

		$seen = [];
		foreach ($stored as $userId => $since) {
			if (is_int($since)) {
				$seen[(string)$userId] = $since;
			}
		}

		return $seen;
	}
}
