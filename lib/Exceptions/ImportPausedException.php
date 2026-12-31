<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Exceptions;

use Exception;

/**
 * An import has done what it can for now and goes on later from where it is.
 * Not a failure: `ImportQueueService` puts the row back in the queue.
 */
class ImportPausedException extends Exception {
	/** The run's time is up; it goes on with the next cron run. */
	public const SLICE = 'slice';
	/** The account followed as many accounts in the last hour as an import may. */
	public const FOLLOW_LIMIT = 'follow-limit';
	/** The other server asked for a pause, or did not answer. */
	public const SERVER_BUSY = 'server-busy';
	/** Some accounts could not be reached and are tried once more. */
	public const UNREACHABLE = 'unreachable';

	public function __construct(
		public readonly int $resumeAt,
		public readonly string $reason,
	) {
		parent::__construct('the import goes on later: ' . $reason);
	}
}
