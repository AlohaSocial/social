<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Cron;

use OCA\Social\Atproto\Firehose\EventService;
use OCA\Social\Atproto\Identity\CustomHandleService;
use OCA\Social\Atproto\Identity\IdentityService;
use OCA\Social\Atproto\Identity\InstanceKeyService;
use OCA\Social\Atproto\Move\StaleMoves;
use OCA\Social\Atproto\Publisher\BlueskyLists;
use OCA\Social\Atproto\Publisher\Publisher;
use OCA\Social\Atproto\Reader\DeletionSweep;
use OCA\Social\Atproto\Reader\DetachedQuoteSweep;
use OCA\Social\Atproto\Repository\BlobLifecycle;
use OCA\Social\Atproto\Service\AtprotoConfig;
use OCA\Social\Atproto\Service\RelayAnnouncer;
use OCA\Social\Atproto\Service\RelayCrawlScheduler;
use OCA\Social\Db\AtprotoClientRequest;
use OCA\Social\Db\AtprotoOAuthRequest;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The Bluesky housekeeping: publishes what the listener missed, resends
 * PLC operations the directory never confirmed, prunes the firehose past
 * its replay window, drops retired keys past theirs, removes a page of
 * the Bluesky posts read here that were deleted there, picks up the
 * account moves whose job stopped (StaleMoves), and removes the uploaded
 * blobs no record named within their grace period (BlobLifecycle).
 */
class AtprotoMaintenance extends TimedJob {
	private const INTERVAL = 5 * 60;

	public function __construct(
		ITimeFactory $time,
		private AtprotoConfig $config,
		private Publisher $publisher,
		private IdentityService $identities,
		private EventService $events,
		private InstanceKeyService $instanceKeys,
		private DeletionSweep $deletions,
		private DetachedQuoteSweep $detachedQuotes,
		private AtprotoClientRequest $clients,
		private AtprotoOAuthRequest $oauth,
		private CustomHandleService $customHandles,
		private StaleMoves $staleMoves,
		private BlobLifecycle $blobs,
		private LoggerInterface $logger,
		private ?BlueskyLists $lists = null,
		private ?RelayCrawlScheduler $relayCrawl = null,
		private ?RelayAnnouncer $announcer = null,
	) {
		parent::__construct($time);
		$this->setInterval(self::INTERVAL);
	}

	#[\Override]
	protected function run($argument): void {
		if (!$this->config->isEnabled()) {
			return;
		}
		foreach ([
			'relay crawl and firehose recovery' => fn (): int => $this->runRelayCrawl(),
			'reconcile' => fn (): int => $this->publisher->reconcile(),
			'repair' => fn (): int => $this->identities->repair(),
			'accounts the relays missed' => fn (): int => $this->announcer?->run() ?? 0,
			'prune events' => fn (): int => $this->events->prune(),
			'prune keys' => fn (): int => $this->instanceKeys->pruneRetired($this->time->getTime()),
			'deleted on Bluesky' => fn (): int => $this->deletions->run(),
			'quotes detached on Bluesky' => fn (): int => $this->detachedQuotes->run(),
			'expired app sessions' => fn (): int => $this->clients->pruneSessions($this->time->getTime()),
			'expired OAuth requests and sessions' => fn (): int => $this->oauth->prune($this->time->getTime()),
			'custom handles that no longer resolve' => fn (): int => $this->customHandles->recheck(),
			'public lists not on Bluesky yet' => fn (): int => $this->lists?->publishMissing() ?? 0,
			'account moves whose job stopped' => fn (): int => $this->staleMoves->recover(),
			'uploaded blobs no record named' => fn (): int => $this->blobs->expire(),
		] as $step => $run) {
			try {
				$run();
			} catch (Throwable $e) {
				$this->logger->warning('Bluesky maintenance step failed: ' . $step, ['exception' => $e]);
			}
		}
	}

	private function runRelayCrawl(): int {
		$this->relayCrawl?->run();

		return 0;
	}
}
