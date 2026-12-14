<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\Exceptions\InvalidResourceException;

/**
 * After how many minutes of continuous use the apps suggest a break: each
 * person's own choice, the same on every device they use. 0 is never.
 */
class BreakReminderService {
	/** The per-user value, in minutes. */
	public const USER_KEY = 'break_reminder_minutes';

	public const DEFAULT_MINUTES = 30;
	public const MAX_MINUTES = 1440;

	public function __construct(
		private ConfigService $configService,
	) {
	}

	/**
	 * This person's choice, or the default when they never made one. A stored
	 * value that is not a whole number is the default, and one outside the
	 * range is held to it.
	 */
	public function minutes(string $userId): int {
		if ($userId === '') {
			return self::DEFAULT_MINUTES;
		}

		$stored = trim((string)$this->configService->getUserValue(self::USER_KEY, $userId));
		if (preg_match('/^-?\d+$/', $stored) !== 1) {
			return self::DEFAULT_MINUTES;
		}

		return max(0, min(self::MAX_MINUTES, (int)$stored));
	}

	/**
	 * @param mixed $minutes what the client sent: a whole number from 0 to MAX_MINUTES
	 * @throws InvalidResourceException for anything else, which is not written
	 */
	public function setMinutes(string $userId, mixed $minutes): int {
		$value = is_int($minutes) ? $minutes
			: ((is_string($minutes) && preg_match('/^\d+$/', trim($minutes)) === 1) ? (int)trim($minutes) : null);
		if ($value === null || $value < 0 || $value > self::MAX_MINUTES) {
			throw new InvalidResourceException('minutes must be a whole number from 0 to ' . self::MAX_MINUTES);
		}

		$this->configService->setValueForUser($userId, self::USER_KEY, (string)$value);

		return $value;
	}

	/** @return array{minutes: int} the choice as the client API answers it */
	public function export(string $userId): array {
		return ['minutes' => $this->minutes($userId)];
	}
}
