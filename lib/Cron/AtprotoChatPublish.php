<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Cron;

/** A bounded worker can claim native chat sends without running other publication jobs. */
class AtprotoChatPublish extends AtprotoPublish {
	#[\Override]
	protected function nativeOnly(): bool {
		return true;
	}

	#[\Override]
	protected function run($argument): void {
		if (is_array($argument) && ($argument['action'] ?? '') === 'message') {
			parent::run($argument);
		}
	}
}
