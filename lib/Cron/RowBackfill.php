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
 *
 * Nextcloud takes a queued job off the list before it runs, so each run first
 * queues a row that repeats it, due after `RESUME_AFTER`, and removes it once
 * the next step is queued: a run whose process is killed is resumed from that
 * row, one that ends any other way leaves none.
 *
 * The failures at one cursor travel in the argument too. After
 * `FAILURES_BEFORE_ISOLATING` of them the next run goes one row a page, and a
 * row that fails alone is logged and passed over (`keyAfter()`), so one row
 * that can never be filled in does not hold the pass, and `finish()`, back
 * for ever.
 */
abstract class RowBackfill extends QueuedJob {
	/** How long one run may keep going, in seconds: a cron slot is shared. */
	public const SECONDS_PER_RUN = 60;

	/**
	 * How long after its start a run is taken to have been killed, in seconds:
	 * well past `SECONDS_PER_RUN` and one slow page.
	 */
	public const RESUME_AFTER = 3600;

	/** The cursor a pass starts from: below every key of its table. */
	public const START = '0';

	/** Rows per page; each pass sets its own. */
	public const BATCH = 1000;

	/**
	 * How often a page may fail at one cursor before the rows after it are
	 * taken one at a time, so the one that fails can be named and passed
	 * over. One failure is retried whole: a database that went away comes
	 * back.
	 */
	public const FAILURES_BEFORE_ISOLATING = 2;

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
		$argument = is_array($argument) ? $argument : [];
		if (($argument['resume'] ?? false) === true && $this->anotherWaits()) {
			return;
		}

		$started = isset($argument['after']) ? (string)$argument['after'] : static::START;
		$failures = (int)($argument['failures'] ?? 0);
		$limit = ($failures >= self::FAILURES_BEFORE_ISOLATING) ? 1 : static::BATCH;
		$deadline = $this->time->getTime() + self::SECONDS_PER_RUN;

		// being killed counts as a failure at this cursor
		$resume = ['after' => $started, 'failures' => $failures + 1, 'resume' => true];
		$this->jobList->scheduleAfter(static::class, $this->time->getTime() + self::RESUME_AFTER, $resume);

		$next = $this->walk($started, $failures, $limit, $deadline);
		if ($next !== null) {
			$this->jobList->add(static::class, $next);
		}
		$this->jobList->remove(static::class, $resume);
	}

	/**
	 * Fills in pages after the cursor until the deadline.
	 *
	 * @return ?array{after: string, failures?: int} the argument of the next
	 *                                               run, null once every row is filled in
	 */
	private function walk(string $started, int $failures, int $limit, int $deadline): ?array {
		$after = $started;
		try {
			do {
				$next = $this->page($after, $limit);
				if ($next === null) {
					$this->finish();

					return null;
				}
				$after = $next;
			} while ($this->time->getTime() < $deadline);
		} catch (\Throwable $e) {
			return $this->failed($after, ($after === $started) ? $failures + 1 : 1, $limit, $e);
		}

		return ['after' => $after];
	}

	/**
	 * Whether a row of this pass is in the job list: the run a resuming row
	 * stands for got as far as queueing the next step, and going on from here
	 * too would walk the table twice.
	 */
	private function anotherWaits(): bool {
		// the list may hand out this very object for the row it reads
		$id = $this->getId();
		$argument = $this->getArgument();
		try {
			foreach ($this->jobList->getJobsIterator(static::class, 1, 0) as $_) {
				return true;
			}

			return false;
		} finally {
			$this->setId($id);
			$this->setArgument($argument);
		}
	}

	/**
	 * Fills in one page of rows after the cursor.
	 *
	 * @param int $limit how many rows the page reads at most; a page that
	 *                   reads fewer is the last
	 *
	 * @return ?string the cursor to go on from, or null once the last page is done
	 */
	abstract public function page(string $after, int $limit = self::BATCH): ?string;

	/**
	 * The key of the first row a page after the cursor reads, or null when
	 * there is none: the row passed over when a page of one fails.
	 */
	abstract protected function keyAfter(string $after): ?string;

	/**
	 * What to do once every row is filled in.
	 */
	protected function finish(): void {
	}

	/**
	 * Logs a failed page and says where the next run starts: a page of one
	 * that failed is the row that cannot be filled in, and the next run goes
	 * on after it; any other failure is counted against its cursor.
	 *
	 * @return array{after: string, failures?: int} the argument of the next run
	 */
	private function failed(string $after, int $failures, int $limit, \Throwable $e): array {
		$poison = null;
		if ($limit === 1) {
			try {
				$poison = $this->keyAfter($after);
			} catch (\Throwable) {
				// the database is what is failing; counted below, retried next run
			}
		}

		if ($poison !== null) {
			$this->logger->warning('[' . static::class . '] skipping the row ' . $poison
				. ': it cannot be filled in', ['exception' => $e]);

			return ['after' => $poison];
		}

		$this->logger->warning('[' . static::class . '] could not fill in the rows after ' . $after
			. ' (attempt ' . $failures . '); the next run goes on from there', ['exception' => $e]);

		return ['after' => $after, 'failures' => $failures];
	}
}
