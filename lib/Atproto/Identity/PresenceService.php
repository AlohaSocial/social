<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Atproto\Identity;

use InvalidArgumentException;
use OCA\Social\AppInfo\Application;
use OCA\Social\Atproto\Model\Identity;
use OCA\Social\Db\ActorsRequest;
use OCA\Social\Db\AtprotoClientRequest;
use OCA\Social\Db\AtprotoOAuthRequest;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Stream;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * A person's switch for their presence on Bluesky (D22, §4.6). Off, the
 * identity is deactivated as Bluesky deactivates an account and signed-in
 * apps are signed out; the DID, handle and repository stay theirs. What was
 * written while it was off is never published.
 *
 * Switched off from a Bluesky app (`deactivateAccount`), an app may sign in
 * again only to switch it back on (`switchedOffInApp()`), as the reference
 * PDS lets a deactivated account do; switched off here, only here.
 */
class PresenceService {
	/** when the person last switched their presence back on, in seconds */
	public const ON_SINCE = 'atproto_on_since';
	/** set while the presence is off because a Bluesky app switched it off */
	public const OFF_IN_APP = 'atproto_off_in_app';

	public function __construct(
		private IdentityService $identities,
		private AtprotoClientRequest $clients,
		private AtprotoOAuthRequest $oauth,
		private IConfig $config,
		private ITimeFactory $time,
		private LoggerInterface $logger,
		private ?ActorsRequest $actors = null,
	) {
	}

	/**
	 * @return Identity the identity as it is now
	 * @throws InvalidArgumentException when the account has no identity here to switch
	 */
	public function switchOff(Person $actor, bool $inApp = false): Identity {
		$identity = $this->switchable($actor);
		if (!$inApp) {
			$this->config->deleteUserValue($actor->getUserId(), Application::APP_ID, self::OFF_IN_APP);
		} elseif ($identity->state === Identity::STATE_ACTIVE) {
			$this->config->setUserValue($actor->getUserId(), Application::APP_ID, self::OFF_IN_APP, '1');
		}
		$this->identities->deactivate($identity);
		$this->clients->removeSessionsOfUser($actor->getUserId());
		$this->oauth->deleteByUser($actor->getUserId());
		$this->logger->info('Presence on Bluesky switched off', ['did' => $identity->did]);

		return $this->identities->getByDid($identity->did);
	}

	/**
	 * @return Identity the identity as it is now
	 * @throws InvalidArgumentException when the account has no identity here to switch
	 */
	public function switchOn(Person $actor): Identity {
		$identity = $this->switchable($actor);
		if ($identity->state === Identity::STATE_DEACTIVATED) {
			$this->config->deleteUserValue($actor->getUserId(), Application::APP_ID, self::OFF_IN_APP);
			$this->config->setUserValue($actor->getUserId(), Application::APP_ID, self::ON_SINCE, (string)$this->time->getTime());
			$this->identities->activate($identity);
			$this->logger->info('Presence on Bluesky switched back on', ['did' => $identity->did]);
		}

		return $this->identities->getByDid($identity->did);
	}

	/**
	 * Whether the person's presence is off because a Bluesky app switched
	 * it off, so that an app may sign in to switch it back on.
	 */
	public function switchedOffInApp(string $userId): bool {
		return $this->config->getUserValue($userId, Application::APP_ID, self::OFF_IN_APP, '') === '1';
	}

	/**
	 * Whether a post was written before its author last switched back on:
	 * while they were off, so it is never published, however soon a pass
	 * comes by to publish what is missing.
	 */
	public function writtenWhileOff(Person $author, Stream $post): bool {
		if (!$author->isLocal()) {
			return false;
		}
		$userId = $author->getUserId();
		if ($userId === '' && $this->actors !== null) {
			// a cached actor does not carry its Nextcloud user: the account does
			try {
				$userId = $this->actors->getFromId($author->getId())->getUserId();
			} catch (Throwable) {
				return false;
			}
		}
		if ($userId === '') {
			return false;
		}
		$onSince = (int)$this->config->getUserValue($userId, Application::APP_ID, self::ON_SINCE, '0');
		$published = $post->getPublishedTime();

		return $onSince > 0 && $published > 0 && $published < $onSince;
	}

	/**
	 * @throws InvalidArgumentException
	 */
	private function switchable(Person $actor): Identity {
		$identity = $this->identities->forActor($actor, false);
		if ($identity === null) {
			throw new InvalidArgumentException('This account has no Bluesky identity');
		}
		if ($identity->state !== Identity::STATE_ACTIVE && $identity->state !== Identity::STATE_DEACTIVATED) {
			throw new InvalidArgumentException('This Bluesky account is no longer hosted here');
		}

		return $identity;
	}
}
