<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\Db\FollowsRequest;
use OCA\Social\Db\ImportsRequest;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ImportJob;
use OCA\Social\SetupChecks\CronRanRecently;
use OCP\SetupCheck\SetupResult;
use Throwable;

/**
 * Whether the last step of moving here can be taken, the old server's `Move`:
 * it cannot be taken back and may be repeated only after thirty days, so what
 * would make it go wrong is looked at first.
 *
 * Every server a follower is on fetches this account, checks its alias and
 * sends a `Follow` for each of them. That takes an address they reach, the
 * alias, and background jobs to answer with.
 */
class MoveReadinessService {
	/** Where the follows and posts of the old account are, as `arrived` says it. */
	public const ARRIVED_NOTHING = 'none';
	public const ARRIVED_RUNNING = 'running';
	public const ARRIVED_PARTLY = 'incomplete';
	public const ARRIVED_ALL = 'done';

	public function __construct(
		private AccountService $accountService,
		private CacheActorService $cacheActorService,
		private CheckService $checkService,
		private ConfigService $configService,
		private CronRanRecently $cronRanRecently,
		private CurlService $curlService,
		private FollowsRequest $followsRequest,
		private ImportsRequest $importsRequest,
		private MoveFinishService $moveFinishService,
	) {
	}

	/**
	 * @return array{ready: bool, cron: bool, reachable: bool, alias: bool, arrived: string,
	 *               moved: bool, approves_followers: bool, followers: int, old_followers: int|null,
	 *               source: array{id: string, acct: string, finishable: bool, move_url: string}|null}
	 */
	public function of(string $userId): array {
		$actor = $this->accountService->getActorFromUserId($userId);
		$jobs = array_values(array_filter(
			$this->importsRequest->getByUser($userId),
			static fn (ImportJob $job): bool => $job->getKind() === ImportJob::KIND_MOVE_IN
		));
		$options = $jobs === [] ? [] : $jobs[0]->getOptions();
		$old = $this->oldAccount((string)($options['source'] ?? ''));
		$arrived = self::arrived($jobs);

		$answer = [
			'cron' => $this->cronRanRecently->delivery()->getSeverity() === SetupResult::SUCCESS,
			'reachable' => $this->isReachable($actor),
			'alias' => $options !== [] && in_array($options['source'], $actor->getAlsoKnownAs(), true),
			'arrived' => $arrived,
			'moved' => $old !== null && $old->getMovedTo() === $actor->getId(),
			'approves_followers' => $actor->isLocked(),
			'followers' => $this->followsRequest->countFollowers($actor->getId()),
			'old_followers' => $old === null ? null : $this->followersOf($old),
			'source' => $options === [] ? null : [
				'id' => (string)$options['source'],
				'acct' => (string)($options['acct'] ?? ''),
				'finishable' => (bool)($options['finishable'] ?? false),
				'move_url' => $old === null ? '' : $this->moveFinishService->moveUrl($old),
			],
		];

		return ['ready' => $answer['cron'] && $answer['reachable'] && $answer['alias']
			&& in_array($arrived, [self::ARRIVED_ALL, self::ARRIVED_PARTLY], true)] + $answer;
	}

	/**
	 * What the newest run of each half came to: the posts may have been
	 * brought by another run than the follows.
	 *
	 * @param list<ImportJob> $jobs the moves here, newest first
	 */
	private static function arrived(array $jobs): string {
		$complete = [];
		foreach ($jobs as $job) {
			if ($job->isActive()) {
				return self::ARRIVED_RUNNING;
			}
			$finished = $job->getStatus() === ImportJob::STATUS_DONE;
			foreach (['follows' => 'following_complete', 'posts' => 'posts_complete'] as $half => $flag) {
				if (!empty($job->getOptions()[$half])) {
					// a run from before the report said so counts as complete
					$complete[$half] ??= $finished && ($job->getReport()[$flag] ?? true) === true;
				}
			}
		}
		if ($complete === []) {
			return self::ARRIVED_NOTHING;
		}

		return in_array(false, $complete, true) ? self::ARRIVED_PARTLY : self::ARRIVED_ALL;
	}

	/** The old account as its server says it is now, which is where a move shows. */
	private function oldAccount(string $id): ?Person {
		if ($id === '') {
			return null;
		}
		try {
			return $this->cacheActorService->getFromId($id, true);
		} catch (Throwable) {
		}
		try {
			return $this->cacheActorService->getCachedFromId($id);
		} catch (Throwable) {
			return null;
		}
	}

	private function followersOf(Person $old): ?int {
		try {
			$total = $this->curlService->retrieveObject($old->getFollowers())['totalItems'] ?? null;
		} catch (Throwable) {
			return null;
		}

		return is_int($total) ? $total : null;
	}

	/** Whether other servers find this account and are answered over https. */
	private function isReachable(Person $actor): bool {
		$username = $actor->getPreferredUsername();

		return str_starts_with((string)$this->configService->getAppValue(ConfigService::SOCIAL_URL), 'https://')
			&& $this->checkService->checkWellKnown($username)
			&& $this->checkService->checkAccountDomain($username);
	}
}
