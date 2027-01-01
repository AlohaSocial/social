<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Command;

use Closure;
use OCA\Social\Cron\FillInteractions;
use OCA\Social\Cron\FillPosts;
use OCA\Social\Cron\FillThread;
use OCA\Social\Cron\MastodonPushNotification;
use OCA\Social\Cron\ResolveActor;
use OCA\Social\Cron\SyncRemoteTimeline;
use OCA\Social\Exceptions\SocialAppConfigException;
use OCA\Social\Model\RequestQueue;
use OCA\Social\Security\AsyncRequestSigner;
use OCA\Social\Service\ActivityService;
use OCA\Social\Service\BackgroundServices;
use OCA\Social\Service\CacheActorService;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\ProcessMemos;
use OCA\Social\Service\RequestQueueService;
use OCA\Social\Service\StreamQueueService;
use OCA\Social\Service\WorkerStatus;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\IJobList;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * A process that drains the queues continuously, instead of every twelve
 * minutes.
 *
 * `Cron\Queue` reads 200 rows every 12 minutes with a 30-second timeout each
 * inside a 300-second budget, and Nextcloud runs one `cron.php` at a time.
 * This is the same delivery in a loop: each batch goes out in waves through
 * `ActivityService::manageRequests()`. Claiming a row is atomic
 * (`setAsRunning()` is an `UPDATE … WHERE status = standby` that throws when
 * it loses the race), so several workers may run at once, e.g. under systemd.
 *
 * A row whose attempt ends outside `ActivityService`'s own error handling is
 * put back on standby, and each pass starts with the Web Push jobs that are
 * due, which otherwise wait for the next cron run. After delivery and inbound
 * resolution it reads one interactive federation fetch job. The loop also reaps stale rows and forgets the breaker
 * rows of recovered hosts. An empty pass sleeps,
 * growing up to `IDLE_MAX`. `--once` drains and returns, `--max-seconds` gives
 * systemd something to restart around, and SIGTERM finishes the wave in hand
 * first. The cron job is unchanged.
 */
class Worker extends SocialCommand {
	/** How long an empty queue waits before asking again, and the ceiling on that. */
	private const IDLE_START = 1;
	private const IDLE_MAX = 15;

	/**
	 * How long one pass resolves inbound items before it looks for deliveries
	 * again, in seconds: an item may be a media download that takes minutes.
	 */
	protected const CACHE_SLICE = 5;

	/** How long one pass sends Web Push notifications before the deliveries' turn, in seconds. */
	protected const PUSH_SLICE = 5;

	/** How often the stale-row reaper runs, in seconds of wall clock. */
	private const REAP_EVERY = 300;

	/** Only remote fetches requested by visible pages, not maintenance or other apps. */
	private const INTERACTIVE_FETCH_JOBS = [
		SyncRemoteTimeline::class,
		ResolveActor::class,
		FillThread::class,
		FillPosts::class,
		FillInteractions::class,
	];

	/** Whether a signal has asked this worker to finish and stop. */
	private bool $stopping = false;

	public function __construct(
		private RequestQueueService $requestQueueService,
		private StreamQueueService $streamQueueService,
		private ActivityService $activityService,
		private ConfigService $configService,
		private CacheActorService $cacheActorService,
		private IDBConnection $connection,
		private LoggerInterface $logger,
		private IJobList $jobList,
		private WorkerStatus $status,
		private BackgroundServices $services,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure() {
		parent::configure();
		$this->setName('social:worker')
			->setDescription('Deliver queued activities continuously, rather than once every twelve minutes')
			->addOption(
				'once', '', InputOption::VALUE_NONE,
				'drain what is queued now and return, instead of waiting for more'
			)
			->addOption(
				'max-seconds', '', InputOption::VALUE_REQUIRED,
				'stop after this long, so a supervisor can restart it; 0 runs until stopped', '0'
			)
			->addOption(
				'quiet-log', '', InputOption::VALUE_NONE,
				'do not print a line per batch'
			)
			->addOption(
				'managed', '', InputOption::VALUE_NONE,
				'used by Nextcloud when it runs the worker itself: end when that is switched off or the app is updated'
			);
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$once = (bool)$input->getOption('once');
		$maxSeconds = max(0, (int)$input->getOption('max-seconds'));
		$deadline = ($maxSeconds > 0) ? time() + $maxSeconds : 0;
		$chatty = !$input->getOption('quiet-log');
		$mayGoOn = $input->getOption('managed') ? $this->services->mayGoOn(BackgroundServices::WORKER) : null;

		$this->listenForStop();

		$idle = self::IDLE_START;
		$reapedAt = 0;
		$delivered = 0;
		$beatAt = 0;

		while (!$this->stopping) {
			if (($deadline > 0 && time() >= $deadline) || ($mayGoOn !== null && !$mayGoOn())) {
				break;
			}

			// a worker that only drains the queue is not one to rely on
			if (!$once && time() - $beatAt >= WorkerStatus::BEAT_INTERVAL) {
				$beatAt = time();
				$this->report(fn () => $this->status->beat($beatAt));
			}

			if (time() - $reapedAt >= self::REAP_EVERY) {
				// a worker that died mid-delivery left its row `running`, where
				// nothing retries it — for either queue
				$this->requestQueueService->reapStaleRunning();
				$this->streamQueueService->reapStaleRunning();
				$this->requestQueueService->purgeFinished();
				$this->activityService->forgetRecoveredHosts();
				$reapedAt = time();
			}

			// a long-running process has no "one request" to bound the
			// per-request memos, so they are emptied between batches
			$this->cacheActorService->forgetMemoised();
			ProcessMemos::reset();

			$did = $this->pushBatch($deadline) + $this->deliverBatch($deadline) + $this->cacheBatch($deadline);
			$did += $this->nativeChatBatch($deadline);
			$did += $this->interactiveFetch($deadline);
			$delivered += $did;

			if ($did > 0) {
				$idle = self::IDLE_START;
				if ($chatty) {
					$output->writeln('  ' . $did . ' item(s)');
				}
				continue;
			}

			if ($once) {
				break;
			}

			// nothing to do: wait, and wait longer each time, so an idle
			// instance is not a database asked the same question in a loop
			sleep($idle);
			$idle = min(self::IDLE_MAX, $idle * 2);
		}

		if (!$once) {
			$this->report($this->status->stopped(...));
		}
		$output->writeln($delivered . ' item(s) handled' . ($this->stopping ? ' (stopped)' : ''));

		return 0;
	}

	/** Writes the heartbeat; a failure is logged and does not stop the deliveries. */
	private function report(Closure $write): void {
		try {
			$write();
		} catch (Throwable $e) {
			$this->logger->warning('[social:worker] could not record the heartbeat', ['exception' => $e]);
		}
	}

	/**
	 * The Web Push notifications of Mastodon apps that are due, first in each
	 * pass: somebody is waiting for a direct message. They are ordinary
	 * background jobs; `getNext()` reserves one atomically and `start()` takes
	 * it off the list before it sends, so neither the cron nor another worker
	 * sends it too.
	 *
	 * @param int $deadline when to start no more jobs, or 0 for none
	 * @return int how many jobs ran
	 */
	private function pushBatch(int $deadline): int {
		if ($this->shouldStopJob($deadline)) {
			return 0;
		}

		$until = time() + static::PUSH_SLICE;
		if ($deadline > 0) {
			$until = min($until, $deadline);
		}

		$done = 0;
		try {
			do {
				$job = $this->jobList->getNext(false, [MastodonPushNotification::class]);
				if ($job === null) {
					break;
				}
				if ($this->shouldStopJob($deadline)) {
					$this->jobList->unlockJob($job);
					break;
				}
				$job->start($this->jobList);
				$done++;
			} while (!$this->shouldStopJob($deadline) && time() < $until);
		} catch (Throwable $e) {
			$this->logger->warning('[social:worker] could not send the queued push notifications', ['exception' => $e]);
		}

		return $done;
	}

	/**
	 * Claim at most one visible-page fetch per pass, even if it is fast: a
	 * slow peer can make one fetch last longer than the worker's deadline,
	 * but an entire fetch backlog cannot delay the next delivery pass.
	 *
	 * Nextcloud reserves rows atomically and QueuedJob::start() removes the
	 * reserved row before running it, just as when invoked by cron. If
	 * stopping after the claim, unlock it rather than removing the job.
	 */
	private function interactiveFetch(int $deadline): int {
		if ($this->shouldStopJob($deadline)) {
			return 0;
		}

		try {
			$job = $this->jobList->getNext(false, self::INTERACTIVE_FETCH_JOBS);
			if ($job === null) {
				return 0;
			}
			if ($this->shouldStopJob($deadline)) {
				$this->jobList->unlockJob($job);
				return 0;
			}

			$job->start($this->jobList);

			return 1;
		} catch (Throwable $e) {
			$this->logger->warning('[social:worker] could not run a queued interactive federation fetch', ['exception' => $e]);
		}

		return 0;
	}

	/**
	 * One batch of deliveries, several servers at a time. A row whose host has
	 * an open circuit breaker is not attempted and does not count, or a batch
	 * of only those would keep the loop from ever sleeping.
	 *
	 * @param int $deadline when to start no more waves, or 0 for none
	 * @return int how many rows were attempted
	 */
	private function deliverBatch(int $deadline): int {
		$requests = $this->requestQueueService->getRequestStandby();
		if ($requests === []) {
			return 0;
		}

		foreach ($requests as $request) {
			$request->setTimeout(ActivityService::TIMEOUT_SERVICE);
		}

		$this->activityService->manageInit();

		return $this->activityService->manageRequests(
			$requests,
			$deadline,
			fn (RequestQueue $request, Throwable $e) => $this->failed($request, $e),
			fn (): bool => $this->stopping,
		);
	}

	/**
	 * One batch of thread-resolution work: the parents, authors and previews of
	 * what has arrived. Starts no further item after `CACHE_SLICE`; what is
	 * left stays on standby for the next pass.
	 *
	 * @param int $deadline when to start no more items, or 0 for none
	 * @return int how many rows were attempted
	 */
	private function cacheBatch(int $deadline): int {
		if ($this->shouldStopJob($deadline)) {
			return 0;
		}

		$until = time() + static::CACHE_SLICE;
		if ($deadline > 0) {
			$until = min($until, $deadline);
		}

		$total = 0;
		$items = $this->streamQueueService->getRequestStandby($total);
		$done = 0;

		foreach ($items as $item) {
			// The first item may exceed the local slice, not the overall deadline.
			if ($this->shouldStopJob($deadline) || ($done > 0 && time() >= $until)) {
				break;
			}

			try {
				$this->streamQueueService->manageStreamQueue($item);
			} catch (Throwable $e) {
				$this->logger->warning('[social:worker] could not resolve a queued item', [
					'exception' => $e,
				]);
			}
			$done++;
		}

		return $done;
	}

	/**
	 * Claim one due native chat message after each delivery/cache pass.
	 * A slow remote send cannot drain the entire queue before the next
	 * ordinary delivery. Nextcloud's reservation and start also protect
	 * this job against simultaneous cron or worker execution.
	 */
	private function nativeChatBatch(int $deadline): int {
		if ($this->shouldStopJob($deadline)) {
			return 0;
		}

		try {
			$class = $this->nativeChatJobClass();
			if ($class === null) {
				return 0;
			}
			$job = $this->jobList->getNext(false, [$class]);
			if ($job === null) {
				return 0;
			}
			if ($this->shouldStopJob($deadline)) {
				$this->jobList->unlockJob($job);
				return 0;
			}
			$job->start($this->jobList);
			return 1;
		} catch (Throwable $e) {
			$this->logger->warning('[social:worker] could not send a queued native Bluesky message', ['exception' => $e]);
		}

		return 0;
	}

	/** Recheck the asynchronous signal flag and deadline after reserving a job. */
	private function shouldStopJob(int $deadline): bool {
		return $this->stopping || ($deadline > 0 && time() >= $deadline);
	}

	/** @return class-string<IJob>|null The companion native-chat PR may not be installed yet. */
	protected function nativeChatJobClass(): ?string {
		$class = 'OCA\\Social\\Cron\\AtprotoChatPublish';
		if (!is_a($class, IJob::class, true)) {
			return null;
		}
		/** @var class-string<IJob> $class */
		return $class;
	}

	/**
	 * A row whose delivery ended in a way `ActivityService` does not handle
	 * itself: logged, and handed back to standby.
	 */
	private function failed(RequestQueue $request, Throwable $e): void {
		$token = AsyncRequestSigner::fingerprint($request->getToken());
		$reason = ($e instanceof SocialAppConfigException) ? ': the Social app is not configured' : ' failed';
		$this->logger->warning('[social:worker] delivery of ' . $token . $reason, [
			'exception' => $e, 'token' => $token,
		]);
		$this->release($request);
	}

	private function release(RequestQueue $request): void {
		try {
			$this->requestQueueService->endRequest($request, false);
		} catch (Throwable $e) {
			// the database is what just failed; the stale reaper is the backstop
			$this->logger->warning('[social:worker] cannot return a row to standby', [
				'exception' => $e,
			]);
		}
	}

	/**
	 * Finish the wave in hand, then stop: a delivery abandoned halfway may
	 * already have been taken by the peer. Without `pcntl` a worker runs
	 * until it is killed.
	 */
	private function listenForStop(): void {
		if (!function_exists('pcntl_signal') || !function_exists('pcntl_async_signals')) {
			return;
		}

		pcntl_async_signals(true);
		foreach ([SIGTERM, SIGINT] as $signal) {
			pcntl_signal($signal, function (): void {
				$this->stopping = true;
			});
		}
	}
}
