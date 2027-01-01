<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\SetupChecks;

use OCA\Social\Service\AccountKeyBackup;
use OCP\IL10N;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;

/**
 * Whether the accounts' signing keys can be read, and whether the secret
 * they are sealed with is known to be backed up. See `AccountKeyBackup`.
 */
class AccountKeysSafe implements ISetupCheck {
	public const DOC = Docs::ADMIN_GUIDE . '#backup-and-restore';

	public function __construct(
		private IL10N $l10n,
		private AccountKeyBackup $backup,
	) {
	}

	#[\Override]
	public function getCategory(): string {
		return 'system';
	}

	#[\Override]
	public function getName(): string {
		return $this->l10n->t('Aloha Social: account keys');
	}

	#[\Override]
	public function run(): SetupResult {
		$open = $this->backup->keysOpen();
		if ($open === null) {
			return SetupResult::success($this->l10n->t('There is no account yet whose key could get lost.'));
		}
		if (!$open) {
			return SetupResult::error(
				$this->l10n->t('The keys of the accounts cannot be opened, so other servers refuse everything they send. This happens when "secret" in config.php is not the one the accounts were created with, for example after a restore. Put the old "secret" back.'),
				self::DOC
			);
		}
		if (!$this->backup->isConfirmed()) {
			return SetupResult::info(
				$this->l10n->t('Make sure that your backup contains config.php. Without its "secret", the accounts can never talk to other servers again after a restore, even if you have the database. Confirm the backup under "Health" in the Aloha Social settings to hide this message.'),
				self::DOC
			);
		}

		return SetupResult::success($this->l10n->t('The account keys can be opened, and "secret" from config.php is backed up.'));
	}
}
