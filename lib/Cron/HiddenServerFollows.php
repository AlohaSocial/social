<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Cron;

use OCA\Social\Atproto\Reader\BlueskyActorService;
use OCA\Social\Db\DomainBlocksRequest;
use OCA\Social\Db\FollowsRequest;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Follow;
use OCA\Social\Service\CacheActorService;
use OCA\Social\Service\FollowService;
use OCA\Social\Service\RelationshipService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\QueuedJob;
use Psr\Log\LoggerInterface;

/**
 * Ends the follows between an account and a server it has hidden, in both
 * directions, telling the other side as a block of each account would. Queued
 * with both by `DomainBlockService::block()`, so not registered in `info.xml`.
 *
 * A run ends a bounded number and re-queues itself while any remain. It finds
 * them by what is still stored, so a repeated run repeats nothing, and it stops
 * when the server has been shown again in the meantime.
 */
class HiddenServerFollows extends QueuedJob {
	/** Accounts per run, each worth up to two deliveries in the queue. */
	public const ACCOUNTS_PER_RUN = 100;

	/** Seconds after which a run that was killed is taken up again. */
	private const RESUME_AFTER = 3600;

	public function __construct(
		ITimeFactory $time,
		private FollowsRequest $followsRequest,
		private DomainBlocksRequest $domainBlocksRequest,
		private CacheActorService $cacheActorService,
		private RelationshipService $relationshipService,
		private FollowService $followService,
		private IJobList $jobList,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
	}

	#[\Override]
	protected function run($argument): void {
		$actorId = is_array($argument) ? (string)($argument['actor'] ?? '') : '';
		$domain = is_array($argument) ? (string)($argument['domain'] ?? '') : '';
		if ($actorId === '' || $domain === '') {
			return;
		}

		// a queued job leaves the list before it runs: back it goes, so that a
		// killed run is resumed
		$argument = ['actor' => $actorId, 'domain' => $domain];
		$this->jobList->scheduleAfter(self::class, $this->time->getTime() + self::RESUME_AFTER, $argument);

		$remain = false;
		try {
			$remain = $this->endSome($actorId, $domain);
		} catch (\Throwable $e) {
			// not retried for ever: the server stays hidden, and hiding it again
			// queues what is left
			$this->logger->warning('[Cron\\HiddenServerFollows] could not end the follows with a hidden server', [
				'actor' => $actorId, 'domain' => $domain, 'exception' => $e,
			]);
		}

		if ($remain) {
			$this->jobList->add(self::class, $argument);
		} else {
			$this->jobList->remove(self::class, $argument);
		}
	}

	/** @return bool whether there may be more */
	private function endSome(string $actorId, string $domain): bool {
		if (!$this->domainBlocksRequest->isBlocked($actorId, $domain)) {
			return false;
		}

		$ids = $this->followsRequest->getLinkedOnDomain($actorId, $domain, self::ACCOUNTS_PER_RUN);
		if ($ids === []) {
			return false;
		}

		$viewer = $this->cacheActorService->getCachedFromId($actorId);
		$accounts = $this->cacheActorService->getCachedFromIds($ids);
		foreach ($ids as $id) {
			$account = $accounts[$id] ?? null;
			if ($account !== null && !BlueskyActorService::isBluesky($account)) {
				$this->relationshipService->endFollows($viewer, $account);
				continue;
			}

			if ($account !== null) {
				// all of Bluesky is one server here, `bsky.app`: the follow is a
				// record there, taken back rather than undone
				$this->followService->unfollowAccount($viewer, $account->getAccount());
			}
			$this->forget($viewer, $id);
		}

		return count($ids) === self::ACCOUNTS_PER_RUN;
	}

	/** What there is no inbox to tell about: only the rows go. */
	private function forget(Person $viewer, string $id): void {
		foreach ([[$viewer->getId(), $id], [$id, $viewer->getId()]] as [$from, $to]) {
			$follow = new Follow();
			$follow->setActorId($from);
			$follow->setObjectId($to);
			$this->followsRequest->deleteByPersons($follow);
		}
	}
}
