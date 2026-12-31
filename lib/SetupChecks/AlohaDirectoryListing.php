<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\SetupChecks;

use OCA\Social\AlohaDirectory\DirectoryParticipation;
use OCP\IL10N;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;

/**
 * Administration → Overview: a server that is to be listed in the Aloha
 * Directory, which is the default while anybody can sign up, and is not yet,
 * because the directory needs something only the administrator can say.
 */
class AlohaDirectoryListing implements ISetupCheck {
	public const DOC = Docs::ADMIN_GUIDE . '#aloha-directory';

	public function __construct(
		private IL10N $l10n,
		private DirectoryParticipation $participation,
	) {
	}

	#[\Override]
	public function getCategory(): string {
		return 'network';
	}

	#[\Override]
	public function getName(): string {
		return $this->l10n->t('Aloha Social: Aloha Directory');
	}

	#[\Override]
	public function run(): SetupResult {
		if ($this->participation->phase() === DirectoryParticipation::PHASE_WITHDRAWING) {
			return SetupResult::info($this->l10n->t('Withdrawal is pending. The directory is asked again until it confirms.'), self::DOC);
		}
		if (!$this->participation->takesPart()) {
			return SetupResult::success($this->l10n->t('This server is not listed in the Aloha Directory.'));
		}
		if ($this->participation->phase() !== DirectoryParticipation::PHASE_NONE) {
			return SetupResult::success($this->l10n->t('This server takes part in the Aloha Directory.'));
		}

		$needs = array_map(fn (string $obstacle): string => match ($obstacle) {
			DirectoryParticipation::NEEDS_SIGNUPS => $this->l10n->t('open sign-ups'),
			DirectoryParticipation::NEEDS_CONTACT => $this->l10n->t('a contact address'),
			default => $this->l10n->t('a complete profile'),
		}, $this->participation->obstacles());

		return $needs === []
			? SetupResult::success($this->l10n->t('This server asks the Aloha Directory to list it shortly.'))
			: SetupResult::info(
				$this->l10n->t('This server is set to be listed in the Aloha Directory, so that people can find it, but the directory still needs: %1$s. You can add this, or switch the listing off, in the Aloha Social settings.', [implode(', ', $needs)]),
				self::DOC,
			);
	}
}
