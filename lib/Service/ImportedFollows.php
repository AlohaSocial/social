<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\Exceptions\FollowLimitException;
use OCA\Social\Exceptions\FollowSameAccountException;
use OCA\Social\Exceptions\ImportPausedException;
use OCA\Social\Exceptions\UnauthorizedFediverseException;
use OCA\Social\Model\ActivityPub\Actor\Person;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Follows a long list of accounts on behalf of an import, one at a time
 * through the ordinary follow path.
 *
 * Handed an `ImportRun` it can stop and go on: it waits when the account
 * reached the hourly limit of an import or a server asks for a pause, and
 * tries whoever could not be reached once more after the rest. Without one,
 * each of those is a failure of that entry.
 */
class ImportedFollows {
	private const STATE = 'followed';
	/** How long to wait at the follow limit before looking again, in seconds. */
	private const LIMIT_WAIT = 600;
	/** How long after the first pass the unreachable are tried again, in seconds. */
	public const AGAIN_AFTER = 600;
	/** How many unreachable accounts are kept for the second pass. */
	private const MAX_AGAIN = 2000;
	/** Why an entry failed, as `reasons` counts them. */
	public const BLOCKED = 'blocked';
	public const UNREACHABLE = 'unreachable';
	public const OTHER = 'other';
	/** How many servers are counted by name for one reason; the rest are counted under ''. */
	private const MAX_SERVERS = 500;
	/** How often one entry may make the run wait for a server. */
	private const MAX_WAITS = 3;

	public function __construct(
		private FollowService $followService,
		private LoggerInterface $logger,
	) {
	}

	/** How many entries of the list a run has handled so far. */
	public static function handled(ImportRun $run): int {
		return (int)($run->get(self::STATE)['at'] ?? 0);
	}

	/**
	 * @param list<string> $entries handles, actor ids or DIDs
	 * @param callable(string): Person $resolve the account an entry names
	 * @param callable(int, int): void|null $progress told how many are done, of how many; an ImportRun also keeps the place
	 * @param string $limit the hourly limit it is held to, one of FollowService's
	 *
	 * `failed` names the first REPORT_FAILURES of a run, `failed_count` counts them all,
	 * and `reasons` counts them by why and by server.
	 *
	 * @return array{followed: int, skipped: int, failed: array<string, string>, failed_count: int, reasons: array<string, array<string, int>>}
	 * @throws ImportPausedException when the run has to go on later
	 */
	public function followAll(
		Person $actor, array $entries, callable $resolve, ?callable $progress, string $limit = FollowService::LIMIT_IMPORT,
	): array {
		$run = $progress instanceof ImportRun ? $progress : null;
		$state = ($run?->get(self::STATE) ?? []) + [
			'at' => 0, 'waits' => 0, 'again' => [], 'again_at' => 0,
			'followed' => 0, 'skipped' => 0, 'failed' => [], 'failed_count' => 0,
		];
		// a run paused before the reasons were counted knows them by name only
		$state['reasons'] ??= self::reasonsOf($state['failed']);

		$total = count($entries);
		while ($state['at'] < $total) {
			if ($progress !== null) {
				$progress($state['at'], $total);
			}
			$this->follow($actor, $entries[$state['at']], $resolve, $state, $run, true, $limit);
			$state['at']++;
			$state['waits'] = 0;
			$run?->set(self::STATE, $state);
			$run?->breathe();
		}
		if ($progress !== null) {
			$progress($total, $total);
		}

		if ($run !== null && $state['again'] !== []) {
			$this->tryAgain($actor, $resolve, $state, $run, $limit);
		}

		return array_intersect_key($state, ['followed' => 1, 'skipped' => 1, 'failed' => 1, 'failed_count' => 1, 'reasons' => 1]);
	}

	/**
	 * @param callable(string): Person $resolve
	 * @param array<string, mixed> $state
	 * @throws ImportPausedException
	 */
	private function tryAgain(Person $actor, callable $resolve, array &$state, ImportRun $run, string $limit): void {
		if ($state['again_at'] === 0) {
			$state['again_at'] = $run->now() + self::AGAIN_AFTER;
			$run->set(self::STATE, $state);
		}
		if ($run->now() < $state['again_at']) {
			$run->pause($state['again_at'] - $run->now(), ImportPausedException::UNREACHABLE);
		}

		while ($state['again'] !== []) {
			$this->follow($actor, (string)$state['again'][0], $resolve, $state, $run, false, $limit);
			array_shift($state['again']);
			$run->set(self::STATE, $state);
			$run->breathe();
		}
	}

	/**
	 * @param callable(string): Person $resolve
	 * @param array<string, mixed> $state
	 * @throws ImportPausedException
	 */
	private function follow(Person $actor, string $entry, callable $resolve, array &$state, ?ImportRun $run, bool $mayWait, string $limit): void {
		try {
			if ($this->isActor($actor, $entry) || (str_starts_with($entry, 'http') && $this->followService->isFollowing($actor, $entry))) {
				$state['skipped']++;
			} elseif ($this->followService->followActor($actor, $resolve($entry), $limit)) {
				$state['followed']++;
			} else {
				$state['skipped']++;
			}
		} catch (FollowSameAccountException) {
			$state['skipped']++;
		} catch (Throwable $e) {
			if ($run !== null && $e instanceof FollowLimitException) {
				$run->set(self::STATE, $state);
				$run->pause(self::LIMIT_WAIT, ImportPausedException::FOLLOW_LIMIT);
			}

			$wait = $run !== null && $mayWait ? TemporaryFailure::secondsOf($e) : null;
			if ($wait !== null) {
				if (TemporaryFailure::isRateLimit($e) && $state['waits'] < self::MAX_WAITS) {
					$state['waits']++;
					$run->set(self::STATE, $state);
					$run->pause($wait, ImportPausedException::SERVER_BUSY);
				}
				if (count($state['again']) < self::MAX_AGAIN) {
					$state['again'][] = $entry;

					return;
				}
			}

			$state['failed_count']++;
			[$reason, $server] = self::whyAndWhere($e, $entry);
			self::count($state['reasons'], $reason, $server);
			if ($run === null || count($state['failed']) < ImportQueueService::REPORT_FAILURES) {
				$state['failed'][$entry] = $e->getMessage();
			}
			$this->logger->notice('cannot follow an account of an import', [
				'actor' => $actor->getId(), 'entry' => $entry, 'exception' => $e,
			]);
		}
	}

	/**
	 * Why an entry failed, and the server to blame: for a blocked one that is
	 * the server refused, which a handle need not name (`alice@example.org`
	 * can live on `social.example.org`).
	 *
	 * @return array{string, string}
	 */
	private static function whyAndWhere(Throwable $failure, string $entry): array {
		for ($cause = $failure; $cause !== null; $cause = $cause->getPrevious()) {
			if ($cause instanceof UnauthorizedFediverseException) {
				return [self::BLOCKED, strtolower($cause->getHost()) ?: self::serverOf($entry)];
			}
		}

		return [TemporaryFailure::secondsOf($failure) === null ? self::OTHER : self::UNREACHABLE, self::serverOf($entry)];
	}

	/**
	 * @param array<string, string> $failed entry => message
	 * @return array<string, array<string, int>>
	 */
	private static function reasonsOf(array $failed): array {
		$reasons = [];
		foreach ($failed as $entry => $message) {
			self::count($reasons, $message === 'Unauthorized Fediverse' ? self::BLOCKED : self::OTHER, self::serverOf((string)$entry));
		}

		return $reasons;
	}

	/** The server an entry names, or '' for one that names none, like a DID. */
	private static function serverOf(string $entry): string {
		$host = str_contains($entry, '://') ? parse_url($entry, PHP_URL_HOST) : substr((string)strrchr($entry, '@'), 1);

		return strtolower((string)$host);
	}

	/** @param array<string, array<string, int>> $reasons */
	private static function count(array &$reasons, string $reason, string $server): void {
		$servers = $reasons[$reason] ?? [];
		if (!isset($servers[$server]) && count($servers) >= self::MAX_SERVERS) {
			$server = '';
		}
		$reasons[$reason][$server] = ($servers[$server] ?? 0) + 1;
	}

	private function isActor(Person $actor, string $entry): bool {
		return strcasecmp($entry, $actor->getAccount()) === 0 || strcasecmp($entry, $actor->getId()) === 0;
	}
}
