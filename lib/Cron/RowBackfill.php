<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Cron;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\QueuedJob;
use Psr\Log\LoggerInterface;

/**
 * A pass over rows stored before a column existed, run in the background
 * rather than inside `occ upgrade`, which holds the server in maintenance
 * mode while it runs. Queued once, by the migration that adds the column
 * (`queue()`), so not in `info.xml`.
 *
 * Walks its table by keyset from the cursor in its argument, a page at a time
 * for up to `SECONDS_PER_RUN`, and queues itself again with the cursor it
 * reached, until a page comes back short. Every pass skips what is already
 * filled in, so a page that is read twice is written the same way; a run
 * that fails is logged and queued again from the last page it finished.
 */
abstract class RowBackfill extends QueuedJob {
	/** How long one run may keep going, in seconds: a cron slot is shared. */
	public const SECONDS_PER_RUN = 60;

	/** The cursor a pass starts from: below every key of its table. */
	public const START = '0';

	public function __construct(
		ITimeFactory $time,
		protected IJobList $jobList,
		protected LoggerInterface $logger,
	) {
		parent::__construct($time);
	}

	/**
	 * Queues the pass from its start, unless it is waiting there already.
	 */
	public static function queue(IJobList $jobList): void {
		$argument = ['after' => static::START];
		if (!$jobList->has(static::class, $argument)) {
			$jobList->add(static::class, $argument);
		}
	}

	#[\Override]
	protected function run($argument): void {
		$after = (is_array($argument) && isset($argument['after'])) ? (string)$argument['after'] : static::START;
		$deadline = $this->time->getTime() + self::SECONDS_PER_RUN;

		try {
			do {
				$next = $this->page($after);
				if ($next === null) {
					$this->finish();

					return;
				}
				$after = $next;
			} while ($this->time->getTime() < $deadline);
		} catch (\Throwable $e) {
			$this->logger->warning('[' . static::class . '] could not fill in the rows after ' . $after
				. '; the next run goes on from there', ['exception' => $e]);
		}

		$this->jobList->add(static::class, ['after' => $after]);
	}

	/**
	 * Fills in one page of rows after the cursor.
	 *
	 * @return ?string the cursor to go on from, or null once the last page is done
	 */
	abstract public function page(string $after): ?string;

	/**
	 * What to do once every row is filled in.
	 */
	protected function finish(): void {
	}
}
