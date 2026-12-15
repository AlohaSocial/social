<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Atproto\Client;

use OCA\Social\AppInfo\Application;
use OCP\IConfig;

/**
 * The e-mail address a person confirmed for Bluesky with a code from a
 * Bluesky app (`confirmEmail`), kept apart from Nextcloud's own
 * verification, which is Nextcloud's to set. It holds for that address
 * only: a changed address is not confirmed until it is confirmed again.
 */
class EmailConfirmation {
	/** the address confirmed, a user setting */
	public const KEY = 'atproto_email_confirmed';

	public function __construct(
		private IConfig $config,
	) {
	}

	public function isConfirmed(string $userId, string $email): bool {
		$confirmed = $this->config->getUserValue($userId, Application::APP_ID, self::KEY, '');

		return $confirmed !== '' && strcasecmp($confirmed, trim($email)) === 0;
	}

	public function confirm(string $userId, string $email): void {
		$this->config->setUserValue($userId, Application::APP_ID, self::KEY, strtolower(trim($email)));
	}
}
