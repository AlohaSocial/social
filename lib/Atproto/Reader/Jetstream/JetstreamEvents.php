<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Atproto\Reader\Jetstream;

use OCA\Social\Atproto\Reader\AccountStatus;
use OCA\Social\Atproto\Reader\BlueskyActorService;
use OCA\Social\Atproto\Reader\BlueskyIds;
use OCA\Social\Atproto\Reader\FeedPoller;
use OCA\Social\Atproto\Reader\LocalRecordResolver;
use OCA\Social\Atproto\Reader\PostStore;
use OCA\Social\Atproto\Reader\RepoStatusCheck;
use OCA\Social\Db\AtprotoWatchRequest;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Exceptions\StreamNotFoundException;
use OCA\Social\Service\BlockedBy\BlockedByService;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * What a Jetstream event about a watched Bluesky account does here.
 * Jetstream sends plain JSON without the commit's signature, so an event is
 * a hint to ask an authoritative source, never acted on as it is. A post or
 * repost triggers a feed read through the AppView (`FeedPoller::pollWatch()`)
 * a moment later, retried briefly while the AppView lags; a profile or handle
 * change is read again from the AppView. A deleted post goes once the AppView,
 * or the author's PDS, no longer has it (`PostStore::deleteGone()`); a block
 * of a local account is recorded once the AppView says so
 * (`BlockedByService::ask()`), and a deleted one, which names nobody, has the
 * blocker's recorded blocks asked about again. An account's status is taken
 * from its own PDS (`RepoStatusCheck`): hidden or restored as that says, and
 * never purged from here; a deleted account is hidden, and purged once the
 * poller has heard the same from the AppView. Each check is retried along
 * DELAYS and then left to the regular sweeps; at most MAX_QUEUED wait at
 * once, and an account's status is asked at most once per STATUS_TTL.
 */
class JetstreamEvents {
	public const POST = 'app.bsky.feed.post';
	public const REPOST = 'app.bsky.feed.repost';
	public const PROFILE = 'app.bsky.actor.profile';
	public const BLOCK = 'app.bsky.graph.block';
	public const COLLECTIONS = [self::POST, self::REPOST, self::PROFILE, self::BLOCK];
	/** seconds after an event, and after each read that did not find it yet */
	public const DELAYS = [2, 5, 20];
	/** confirmations of each kind waiting at once; past that an event is left to the regular sweeps */
	public const MAX_QUEUED = 1000;
	/** confirmations of each kind sent per pass */
	public const PER_PASS = 25;
	/** seconds an account's status, once asked, is not asked again */
	public const STATUS_TTL = 60;

	/** @var array<string, true> the DIDs whose events are acted on */
	private array $watched = [];
	/** @var array<string, array{due: int, attempts: int, expect: list<array{0: string, 1: string}>}> by DID: what each event announced, as the kind and the id */
	private array $pending = [];
	/** @var array<string, array{due: int, attempts: int}> by DID: a blocker whose blocks are to be asked about again */
	private array $rechecks = [];
	/** @var array<string, array{due: int, attempts: int}> by post id: a deletion to confirm */
	private array $deletes = [];
	/** @var array<string, array{did: string, local: string, due: int, attempts: int}> by blocker and local account: a block to confirm */
	private array $blocks = [];
	/** @var array<string, array{due: int, attempts: int}> by DID: an account status to confirm */
	private array $statuses = [];
	/** @var array<string, int> by DID: when its status was last asked */
	private array $statusAsked = [];

	public function __construct(
		private AtprotoWatchRequest $watches,
		private FeedPoller $poller,
		private PostStore $store,
		private StreamRequest $streams,
		private BlueskyActorService $actors,
		private ITimeFactory $time,
		private LoggerInterface $logger,
		private ?BlockedByService $blockedBy = null,
		private ?LocalRecordResolver $local = null,
		private ?AccountStatus $status = null,
		private ?RepoStatusCheck $repoStatus = null,
	) {
	}

	/**
	 * @param string[] $dids
	 */
	public function setWatched(array $dids): void {
		$this->watched = array_fill_keys($dids, true);
	}

	public function hasPending(): bool {
		return $this->pending !== [] || $this->rechecks !== [] || $this->deletes !== [] || $this->blocks !== [] || $this->statuses !== [];
	}

	/**
	 * One event as Jetstream sends it.
	 */
	public function handle(array $event): void {
		$did = $event['did'] ?? null;
		$kind = $event['kind'] ?? null;
		if (!is_string($did) || $did === '' || !is_string($kind) || $kind === '') {
			return;
		}
		if (!isset($this->watched[$did])) {
			return;
		}
		try {
			match ($kind) {
				'commit' => $this->commit($did, is_array($event['commit'] ?? null) ? $event['commit'] : []),
				'identity' => $this->identity($did),
				'account' => $this->account($did),
				default => null,
			};
		} catch (Throwable $e) {
			$this->logger->info('Jetstream event not handled', ['did' => $did, 'exception' => $e]);
		}
	}

	/**
	 * The feeds whose time has come read, each again later while what the
	 * event announced is still not here.
	 *
	 * @return int how many rows were stored
	 */
	public function due(): int {
		$now = $this->time->getTime();
		$this->recheckBlocks($now);
		$this->confirmDeletes($now);
		$this->confirmBlocks($now);
		$this->confirmStatuses($now);
		$stored = 0;
		foreach ($this->pending as $did => $pending) {
			if ($pending['due'] > $now) {
				continue;
			}
			unset($this->pending[$did]);
			try {
				$watch = $this->watches->getByDid($did);
				if ($watch === null) {
					continue;
				}
				$stored += $this->poller->pollWatch($watch);
			} catch (Throwable $e) {
				$this->logger->info('Jetstream: feed not read', ['did' => $did, 'exception' => $e]);
			}
			$missing = array_values(array_filter($pending['expect'], fn (array $expected): bool => !$this->arrived($did, $expected)));
			if ($missing === []) {
				continue;
			}
			$attempts = max(1, $pending['attempts'] + 1);
			if ($attempts >= count(self::DELAYS)) {
				// the poller's next pass reads it, whatever backoff said
				$this->watches->wake($did, $now);
				continue;
			}
			$this->pending[$did] = ['due' => $now + self::DELAYS[$attempts], 'attempts' => $attempts, 'expect' => $missing];
		}

		return $stored;
	}

	private function commit(string $did, array $commit): void {
		$collection = (string)($commit['collection'] ?? '');
		$operation = (string)($commit['operation'] ?? '');
		$rkey = (string)($commit['rkey'] ?? '');
		if ($rkey === '') {
			return;
		}
		if ($collection === self::POST && $operation === 'create') {
			$this->expect($did, ['post', BlueskyIds::postId($did, $rkey)]);
		} elseif ($collection === self::POST && $operation === 'delete') {
			$id = BlueskyIds::postId($did, $rkey);
			if ($this->store->isKnown($id) && count($this->deletes) < self::MAX_QUEUED) {
				$this->deletes[$id] ??= ['due' => $this->time->getTime() + self::DELAYS[0], 'attempts' => 0];
			}
		} elseif ($collection === self::REPOST && $operation === 'create') {
			$subject = BlueskyIds::postIdOfUri((string)($commit['record']['subject']['uri'] ?? ''));
			if ($subject !== '') {
				$this->expect($did, ['repost', $subject]);
			}
		} elseif ($collection === self::PROFILE && $operation !== 'delete') {
			$this->actors->resolve($did, true);
		} elseif ($collection === self::BLOCK) {
			$this->block($did, $operation, (string)($commit['record']['subject'] ?? ''));
		}
	}

	/**
	 * A block made by `$did`: asked about when it names a local account;
	 * when it was deleted, asked about again for the local accounts it may
	 * have named.
	 */
	private function block(string $did, string $operation, string $subject): void {
		if ($this->blockedBy === null) {
			return;
		}
		if ($operation === 'create') {
			$local = $this->local?->actorId($subject) ?? '';
			if ($local !== '' && count($this->blocks) < self::MAX_QUEUED) {
				$this->blocks[$did . ' ' . $local] ??= ['did' => $did, 'local' => $local, 'due' => $this->time->getTime() + self::DELAYS[0], 'attempts' => 0];
			}
		} elseif ($operation === 'delete') {
			$this->rechecks[$did] ??= ['due' => $this->time->getTime() + self::DELAYS[0], 'attempts' => 0];
		}
	}

	/**
	 * The blockers whose time has come asked about again, each a little
	 * later while the AppView still says they block somebody here.
	 */
	private function recheckBlocks(int $now): void {
		foreach ($this->rechecks as $did => $recheck) {
			if ($recheck['due'] > $now) {
				continue;
			}
			unset($this->rechecks[$did]);
			try {
				$still = $this->blockedBy?->recheck(BlueskyIds::actorId($did)) ?? [];
			} catch (Throwable $e) {
				$this->logger->info('Jetstream: blocks not asked about again', ['did' => $did, 'exception' => $e]);
				$still = [];
			}
			$attempts = max(1, $recheck['attempts'] + 1);
			if ($still !== [] && $attempts < count(self::DELAYS)) {
				$this->rechecks[$did] = ['due' => $now + self::DELAYS[$attempts], 'attempts' => $attempts];
			}
		}
	}

	/**
	 * An account's identity changed: read again from the AppView, whose
	 * handle is the one it verified. The handle the event names is only what
	 * the relay passed on, and is not taken.
	 */
	private function identity(string $did): void {
		$handle = strtolower($this->actors->resolve($did, true)->getAccount());
		if ($handle !== '' && $handle !== 'handle.invalid') {
			$this->watches->setHandle($did, $handle);
		}
	}

	/**
	 * Bluesky stopped serving the account, or serves it again, the event
	 * says: its PDS is asked, at once unless it was asked within STATUS_TTL.
	 */
	private function account(string $did): void {
		if ($this->status === null || isset($this->statuses[$did])) {
			return;
		}
		$now = $this->time->getTime();
		if ($this->repoStatus === null || count($this->statuses) >= self::MAX_QUEUED) {
			$this->watches->wake($did, $now);

			return;
		}
		$this->statuses[$did] = ['due' => max($now, ($this->statusAsked[$did] ?? 0) + self::STATUS_TTL), 'attempts' => 0];
	}

	/**
	 * The deleted posts whose time has come asked about, a `getPosts` at a
	 * time: deleted here once the AppView, or the author's PDS, no longer
	 * has them; asked again later while it still does.
	 */
	private function confirmDeletes(int $now): void {
		$due = array_slice(array_keys(array_filter($this->deletes, static fn (array $delete): bool => $delete['due'] <= $now)), 0, self::PER_PASS);
		if ($due === []) {
			return;
		}
		try {
			$this->store->deleteGone($due);
		} catch (Throwable $e) {
			$this->logger->info('Jetstream: deleted posts not confirmed', ['exception' => $e]);
		}
		foreach ($due as $id) {
			$attempts = max(1, $this->deletes[$id]['attempts'] + 1);
			unset($this->deletes[$id]);
			if ($this->store->isKnown($id) && $attempts < count(self::DELAYS)) {
				$this->deletes[$id] = ['due' => $now + self::DELAYS[$attempts], 'attempts' => $attempts];
			}
		}
	}

	/**
	 * The blocks of local accounts whose time has come asked about as each
	 * local account (`BlockedByService::ask()` records the answer); asked
	 * again later while the AppView does not know of the block yet.
	 */
	private function confirmBlocks(int $now): void {
		$checked = 0;
		foreach ($this->blocks as $key => $block) {
			if ($block['due'] > $now || $checked >= self::PER_PASS) {
				continue;
			}
			$checked++;
			unset($this->blocks[$key]);
			$blocker = BlueskyIds::actorId($block['did']);
			try {
				$blocked = $this->blockedBy?->ask($block['local'], [$blocker], true)[$blocker] ?? false;
			} catch (Throwable $e) {
				$this->logger->info('Jetstream: block not confirmed', ['did' => $block['did'], 'exception' => $e]);
				$blocked = false;
			}
			$attempts = max(1, $block['attempts'] + 1);
			if (!$blocked && $attempts < count(self::DELAYS)) {
				$this->blocks[$key] = ['due' => $now + self::DELAYS[$attempts], 'attempts' => $attempts] + $block;
			}
		}
	}

	/**
	 * The account statuses whose time has come asked of each account's PDS
	 * and applied as it answers. One the PDS has no repository of is hidden
	 * and left for the poller to purge; one whose PDS does not answer is
	 * asked again, then left to the poller.
	 */
	private function confirmStatuses(int $now): void {
		$checked = 0;
		foreach ($this->statuses as $did => $check) {
			if ($check['due'] > $now || $checked >= self::PER_PASS) {
				continue;
			}
			$checked++;
			unset($this->statuses[$did]);
			$answer = $this->repoStatus?->check($did);
			if ($answer === null) {
				$attempts = max(1, $check['attempts'] + 1);
				if ($attempts < count(self::DELAYS)) {
					$this->statuses[$did] = ['due' => $now + self::DELAYS[$attempts], 'attempts' => $attempts];
				} else {
					$this->watches->wake($did, $now);
				}
				continue;
			}
			$this->statusAsked[$did] = $now;
			try {
				if ($answer['active']) {
					$this->status?->restore($did);
				} else {
					$this->status?->hide($did, $answer['status']);
					if (AccountStatus::isGone($answer['status'])) {
						$this->watches->wake($did, $now);
					}
				}
			} catch (Throwable $e) {
				$this->logger->info('Jetstream: account status not applied', ['did' => $did, 'exception' => $e]);
			}
		}
	}

	/**
	 * @param array{0: string, 1: string} $expected
	 */
	private function expect(string $did, array $expected): void {
		$pending = $this->pending[$did] ?? ['due' => $this->time->getTime() + self::DELAYS[0], 'attempts' => 0, 'expect' => []];
		$pending['expect'][] = $expected;
		$this->pending[$did] = $pending;
	}

	/**
	 * Whether what an event of `$did` announced is here: the post, or the
	 * boost the repost is.
	 *
	 * @param array{0: string, 1: string} $expected
	 */
	private function arrived(string $did, array $expected): bool {
		[$kind, $id] = $expected;
		if ($kind === 'post') {
			return $this->store->isKnown($id);
		}
		try {
			$this->streams->getAnnounceBy($id, BlueskyIds::actorId($did));

			return true;
		} catch (StreamNotFoundException) {
			return false;
		}
	}
}
