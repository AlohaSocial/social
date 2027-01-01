<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\Exceptions\ImportPausedException;
use OCA\Social\Exceptions\InvalidResourceException;
use OCA\Social\Model\ActivityPub\Actor\Person;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Moving here from another server, starting from nothing but the old handle.
 *
 * The old server publishes the account's `following` collection and public
 * `outbox`, and this reads them. `inspect()` says what the old account is and
 * what can be read; `prepare()` sets the alias and returns what the run
 * needs; `run()` is the background half, under `ImportQueueService`, following
 * everyone the old account follows and writing its public posts here through
 * the same `FollowService` and `PostImportService` paths the file imports use.
 *
 * Followers move only with the old server's `Move`. A server that hides its
 * collections (Mastodon's "hide your social graph", Pixelfed always) answers
 * with a count and no page; the CSV and archive imports remain for those, and
 * `inspect()` says so.
 *
 * A large account takes hours, most of them waiting: Mastodon answers 300
 * pages in fifteen minutes, and this server follows only so many accounts an
 * hour for one person. So the run keeps its place in the `ImportRun`: what it
 * read is kept in files, and a pause there goes on where it stopped. While
 * the follows wait, the posts go ahead.
 */
class MoveInService {
	/** The most accounts one run follows; a bigger list is a different kind of account. */
	public const MAX_FOLLOWS = 20000;
	/** The most posts one run brings over. */
	public const MAX_POSTS = 100000;
	/** The most pages one collection walk fetches, whatever they claim to hold. */
	public const MAX_PAGES = 15000;
	/** How many failures the report names; the count is kept whole. */
	public const REPORT_FAILURES = ImportQueueService::REPORT_FAILURES;

	/** Why a collection was not read to its end, as the report says it. */
	public const INCOMPLETE_HIDDEN = 'hidden';
	public const INCOMPLETE_UNREACHABLE = 'unreachable';
	public const INCOMPLETE_TOO_MANY = 'too-many';

	/** How many entries one kept file holds: ids, and whole posts. */
	private const FOLLOWS_KEPT = 1000;
	private const POSTS_KEPT = 500;
	/** How many posts are handed to the importer at once. */
	private const POSTS_AT_ONCE = 100;
	/** How many pages in a row may bring nothing before the walk is given up. */
	private const MAX_EMPTY_PAGES = 5;
	/**
	 * How often in a row the old server may ask for a pause or not answer,
	 * each wait twice as long as the last up to an hour: about seven hours.
	 */
	private const MAX_WAITS = 10;
	private const LONGEST_WAIT = 3600;

	public function __construct(
		private CacheActorService $cacheActorService,
		private CurlService $curlService,
		private ImportedFollows $importedFollows,
		private PostImportService $postImportService,
		private MigrationService $migrationService,
		private MoveFinishService $moveFinishService,
		private ConfigService $configService,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * The old account, and what its server lets this one read off it.
	 *
	 * @return array{id: string, acct: string, name: string, url: string, avatar: string,
	 *               following: array{total: int, readable: bool},
	 *               posts: array{total: int, readable: bool}, followers: int, finishable: bool, minutes: int}
	 * @throws InvalidResourceException when the handle names nobody
	 */
	public function inspect(string $handle): array {
		$actor = $this->migrationService->resolveActor($handle);
		$following = $this->describe($actor->getFollowing());
		$posts = $this->describe($actor->getOutbox());

		return [
			'id' => $actor->getId(),
			'acct' => $actor->getAccount(),
			'name' => $actor->getName() !== '' ? $actor->getName() : $actor->getPreferredUsername(),
			'url' => $actor->getUrl() !== '' ? $actor->getUrl() : $actor->getId(),
			'avatar' => $actor->getAvatar(),
			'following' => $following,
			'posts' => $posts,
			'followers' => $this->describe($actor->getFollowers())['total'],
			// the old server is this app too, so the last step can be done from here
			'finishable' => $this->moveFinishService->canFinish($actor),
			'minutes' => $this->minutesFor($following['total'], $posts['total']),
		];
	}

	/**
	 * About how long the run takes, so nobody takes hours of waiting for a
	 * fault: the follows up to the hourly limit, and next to them the pages
	 * at the pace Mastodon answers them and a second for each post.
	 */
	private function minutesFor(int $follows, int $posts): int {
		$limit = (int)$this->configService->getAppValue(ConfigService::SOCIAL_IMPORT_FOLLOW_LIMIT);
		$following = $follows + ($limit > 0 ? 3600 * intdiv(max(0, $follows - 1), $limit) : 0);
		$pages = intdiv($follows, 12) + intdiv($posts, 20);
		$reading = 900 * intdiv($pages, 300) + $pages;

		return intdiv(max($following, $reading + $posts) + 59, 60);
	}

	/**
	 * Names the old account as this one's alias and says what the run is for.
	 * The alias is set synchronously: the old server checks it before accepting
	 * a `Move`, and it federates nothing.
	 *
	 * @return array<string, mixed> the options the queued run reads
	 * @throws InvalidResourceException when the handle names nobody, or names this account
	 */
	public function prepare(string $userId, string $handle, bool $follows, bool $posts, bool $fetchMedia): array {
		$actor = $this->migrationService->resolveActor($handle);
		$this->migrationService->addAlias($userId, $actor->getId());

		return [
			'source' => $actor->getId(),
			'acct' => $actor->getAccount(),
			'follows' => $follows,
			'posts' => $posts,
			'fetch_media' => $fetchMedia,
			'finishable' => $this->moveFinishService->canFinish($actor),
		];
	}

	/**
	 * The background half: follows who the old account follows, brings its
	 * public posts over, and says what came of each.
	 *
	 * @param array<string, mixed> $options what prepare() returned
	 *
	 * @return array<string, mixed> the report the row keeps
	 * @throws ImportPausedException when the run has to go on later, with the same options and run
	 */
	public function run(Person $actor, array $options, ImportRun $run): array {
		$source = $this->source((string)($options['source'] ?? ''), $run);
		$withFollows = !empty($options['follows']);
		$withPosts = !empty($options['posts']);
		$follows = self::NOTHING_FOLLOWED;
		$waiting = null;

		if ($withFollows) {
			$ids = $this->read($run, 'following', $source['following'], self::MAX_FOLLOWS, self::FOLLOWS_KEPT, self::idOf(...));
			$run->step('following');
			$run->partOf((int)($run->get('written')['at'] ?? 0), $ids['count'] + (int)($run->get('posts')['count'] ?? 0));
			try {
				$follows = $this->importedFollows->followAll(
					$actor, $this->allKept($run, 'following', $ids['files']),
					fn (string $id): Person => $this->cacheActorService->getFromId($id, true),
					$run
				);
			} catch (ImportPausedException $pause) {
				if ($pause->reason === ImportPausedException::SLICE || !$withPosts) {
					throw $pause;
				}
				$waiting = $pause;
			}
		}

		if ($withPosts) {
			try {
				$this->read($run, 'posts', $source['outbox'], self::MAX_POSTS, self::POSTS_KEPT, self::ownPost(...));
				$this->write($actor, $run, (bool)($options['fetch_media'] ?? true));
			} catch (ImportPausedException $pause) {
				throw $waiting !== null && $waiting->resumeAt < $pause->resumeAt ? $waiting : $pause;
			}
		}
		if ($waiting !== null) {
			throw $waiting;
		}

		return $this->report($source['acct'], $follows, $withFollows, $withPosts, $run);
	}

	private const NOTHING_FOLLOWED = ['followed' => 0, 'skipped' => 0, 'failed' => [], 'failed_count' => 0, 'reasons' => []];
	private const NOTHING_WRITTEN = [
		'imported' => 0, 'already' => 0, 'skipped' => 0, 'failed' => 0, 'failures' => [], 'media' => 0,
	];

	/**
	 * @param array{followed: int, skipped: int, failed: array<string, string>, failed_count: int, reasons: array<string, array<string, int>>} $follows
	 * @return array<string, mixed>
	 */
	private function report(string $acct, array $follows, bool $withFollows, bool $withPosts, ImportRun $run): array {
		$following = ($run->get('following') ?? []) + self::UNREAD;
		$posts = ($run->get('posts') ?? []) + self::UNREAD;
		$written = ($run->get('written')['tally'] ?? []) + self::NOTHING_WRITTEN;

		return [
			'source' => $acct,
			'followed' => $follows['followed'],
			'skipped' => $follows['skipped'],
			'failed' => $follows['failed_count'],
			'failures' => $follows['failed'],
			'reasons' => $follows['reasons'],
			'imported' => $written['imported'],
			'already' => $written['already'],
			'posts_skipped' => $written['skipped'],
			'posts_failed' => $written['failed'],
			'post_failures' => $written['failures'],
			'media' => $written['media'],
			// an account that follows nobody was read, and one that hides whom was not
			'following_readable' => $following['count'] > 0 || $following['complete'],
			'posts_readable' => $posts['count'] > 0 || $posts['complete'],
			'following_total' => max($following['total'], $following['count']),
			'following_found' => $following['count'],
			'following_complete' => !$withFollows || $following['complete'],
			'following_incomplete' => $following['reason'],
			'posts_found' => $posts['count'],
			'posts_complete' => !$withPosts || $posts['complete'],
			'posts_incomplete' => $posts['reason'],
		];
	}

	/**
	 * What the run needs to know of the old account, asked for once.
	 *
	 * @return array{acct: string, following: string, outbox: string}
	 * @throws ImportPausedException
	 */
	private function source(string $id, ImportRun $run): array {
		$source = $run->get('source');
		if ($source !== null) {
			return $source;
		}

		$waits = (int)$run->get('source_waits', 0);
		try {
			$actor = $this->cacheActorService->getFromId($id, true);
		} catch (Throwable $e) {
			$this->waitFor($e, $waits, $run, fn () => $run->set('source_waits', $waits + 1));

			throw $e;
		}
		$source = [
			'acct' => $actor->getAccount(), 'following' => $actor->getFollowing(), 'outbox' => $actor->getOutbox(),
		];
		$run->set('source', $source);

		return $source;
	}

	/**
	 * Ends the run for a while when the old server only failed for now, each
	 * wait longer than the last. Returns when waiting is no use, or was tried
	 * often enough.
	 *
	 * @param callable(): void $before keeps what has to be known afterwards
	 * @throws ImportPausedException
	 */
	private function waitFor(Throwable $e, int $waits, ImportRun $run, callable $before): void {
		$seconds = TemporaryFailure::secondsOf($e);
		if ($seconds === null || $waits >= self::MAX_WAITS) {
			return;
		}

		$before();
		$run->pause(min(self::LONGEST_WAIT, $seconds << $waits), ImportPausedException::SERVER_BUSY);
	}

	/**
	 * Writes the posts that were read, from the last kept file to the first:
	 * an outbox lists the newest first, and a reply is written after the post
	 * it answers.
	 *
	 * @throws ImportPausedException
	 */
	private function write(Person $actor, ImportRun $run, bool $fetchMedia): void {
		$posts = $run->get('posts');
		$state = $run->get('written') ?? [
			'file' => $posts['files'] - 1, 'from_end' => 0, 'at' => 0, 'part' => 0, 'tally' => self::NOTHING_WRITTEN,
		];
		$total = (int)($run->get('following')['count'] ?? 0) + $posts['count'];
		$handled = ImportedFollows::handled($run);
		$run->step('writing-posts');

		while ($state['file'] >= 0) {
			$items = $run->kept('posts-' . $state['file']) ?? [];
			while ($state['from_end'] < count($items)) {
				$until = count($items) - $state['from_end'];
				$from = max(0, $until - self::POSTS_AT_ONCE);
				$run->partOf($handled + $state['at'], $total);
				$tally = $this->postImportService->importItems(
					$actor, array_slice($items, $from, $until - $from), $fetchMedia, $run
				);

				$state['tally'] = self::added($state['tally'], $tally, isset($tally['pause']) ? null : $state['part']);
				if (isset($tally['pause'])) {
					$state['part'] += $tally['imported'];
					$run->set('written', $state);
					throw $tally['pause'];
				}
				$state['from_end'] += $until - $from;
				$state['at'] += $until - $from;
				$state['part'] = 0;
				$run->set('written', $state);
				$run->breathe();
			}

			$run->drop('posts-' . $state['file']);
			$state['file']--;
			$state['from_end'] = 0;
			$run->set('written', $state);
		}
		$run->partOf(0, $total);
		$run($handled + $posts['count'], $total);
	}

	/**
	 * @param array<string, mixed> $sum
	 * @param array<string, mixed> $tally what one batch came to
	 * @param int|null $imported how many posts of the batch an interrupted attempt at it wrote,
	 *                           which this one found here already; null when this one was interrupted
	 * @return array<string, mixed>
	 */
	private static function added(array $sum, array $tally, ?int $imported): array {
		foreach (['imported', 'media', 'failed'] as $key) {
			$sum[$key] += $tally[$key];
		}
		if ($imported !== null) {
			// counted once, when the batch is through
			$sum['already'] += max(0, $tally['already'] - $imported);
			$sum['skipped'] += $tally['skipped'];
		}
		$sum['failures'] = array_slice($sum['failures'] + $tally['failures'], 0, self::REPORT_FAILURES, true);

		return $sum;
	}

	/**
	 * @return array{total: int, readable: bool}
	 */
	private function describe(string $url): array {
		if ($url === '') {
			return ['total' => 0, 'readable' => false];
		}

		try {
			$collection = $this->curlService->retrieveObject($url);
		} catch (Throwable $e) {
			return ['total' => 0, 'readable' => false];
		}

		$total = (int)($collection['totalItems'] ?? 0);
		$items = $collection['orderedItems'] ?? $collection['items'] ?? [];
		$first = $collection['first'] ?? null;

		// a collection with items, or with a page to turn to, can be read;
		// one that answers a count alone is hidden on purpose
		$readable = (is_array($items) && $items !== []) || is_string($first) || is_array($first);

		return ['total' => $total, 'readable' => $readable];
	}

	/** Where the reading of a collection starts. */
	private const UNREAD = [
		'next' => '', 'pages' => 0, 'empty' => 0, 'waits' => 0, 'files' => 0, 'count' => 0, 'seen' => 0, 'total' => 0,
		'done' => false, 'complete' => false, 'reason' => '',
	];

	/**
	 * Reads a collection into kept files, following `first` and `next` (a
	 * `first` that is already a page is read as one), up to `$max` entries or
	 * `MAX_PAGES` pages, since some servers answer `next` for ever.
	 *
	 * Where it got to is kept with every file, so a run that goes on asks for
	 * the page after the last one it kept.
	 *
	 * @param callable(mixed): mixed $pick what to keep of an entry, or null for one that is of no use
	 * @return array{files: int, count: int} how many files and entries were kept
	 * @throws ImportPausedException when the server asks for a pause, or the slice is over
	 */
	private function read(ImportRun $run, string $name, string $url, int $max, int $perFile, callable $pick): array {
		$state = ($run->get($name) ?? ['next' => $url]) + self::UNREAD;
		if ($state['done']) {
			return $state;
		}

		/** @var list<mixed> $entries */
		$entries = [];
		$keep = static function () use ($run, $name, &$state, &$entries): void {
			/** @psalm-suppress TypeDoesNotContainType, NoValue filled between the calls, through the reference */
			if ($entries !== []) {
				$run->keep($name . '-' . $state['files']++, $entries);
				$entries = [];
			}
			$run->set($name, $state);
			$run->save();
		};
		$end = static function (string $reason) use (&$state, $keep): array {
			$state['done'] = true;
			$state['complete'] = $reason === '';
			$state['reason'] = $reason;
			$keep();

			return $state;
		};

		while ($state['next'] !== '') {
			// by entries seen: an outbox counts the boosts, which are not kept
			$run->step('reading-' . $name, $state['count'], $state['total'] > 0 ? min(100, intdiv(100 * $state['seen'], $state['total'])) : 0);
			try {
				$page = $this->curlService->retrieveObject($state['next']);
			} catch (Throwable $e) {
				$this->waitFor($e, $state['waits'], $run, static function () use (&$state, $keep): void {
					$state['waits']++;
					$keep();
				});
				$this->logger->notice('[MoveInService] a collection could not be read to its end', [
					'url' => $state['next'], 'read' => $state['count'], 'exception' => $e,
				]);

				return $end(self::INCOMPLETE_UNREACHABLE);
			}
			$state['waits'] = 0;
			$state['total'] = max($state['total'], (int)($page['totalItems'] ?? 0));

			$asked = $state['next'];
			$state['next'] = '';
			do {
				$items = $page['orderedItems'] ?? $page['items'] ?? [];
				$items = is_array($items) ? $items : [];
				$state['pages']++;
				$state['seen'] += count($items);
				$state['empty'] = $items === [] ? $state['empty'] + 1 : 0;
				foreach ($items as $item) {
					$kept = $pick($item);
					if ($kept === null) {
						continue;
					}
					if ($state['count'] >= $max) {
						return $end(self::INCOMPLETE_TOO_MANY);
					}
					$entries[] = $kept;
					$state['count']++;
				}

				$page = $page['next'] ?? ($items === [] ? ($page['first'] ?? null) : null);
			} while (is_array($page));

			if (is_string($page) && $page !== $asked && $state['empty'] < self::MAX_EMPTY_PAGES) {
				$state['next'] = $page;
			}
			if ($state['next'] !== '' && $state['pages'] >= self::MAX_PAGES) {
				return $end(self::INCOMPLETE_TOO_MANY);
			}
			if (count($entries) >= $perFile || $run->isOver()) {
				$keep();
				$run->breathe();
			}
		}

		// a server that hides the list answers how long it is, and no page
		return $end($state['pages'] <= 1 && $state['count'] === 0 && ($url === '' || $state['total'] > 0) ? self::INCOMPLETE_HIDDEN : '');
	}

	/** @return list<string> the kept files of a list, as one */
	private function allKept(ImportRun $run, string $name, int $files): array {
		$all = [];
		for ($i = 0; $i < $files; $i++) {
			array_push($all, ...($run->kept($name . '-' . $i) ?? []));
		}

		return $all;
	}

	/** A post worth keeping: a boost is somebody else's, and half of many an outbox. */
	private static function ownPost(mixed $entry): ?array {
		return is_array($entry) && ($entry['type'] ?? '') !== 'Announce' ? $entry : null;
	}

	/** An entry is an id, or an object that has one. */
	private static function idOf(mixed $entry): ?string {
		$id = match (true) {
			is_string($entry) => $entry,
			is_array($entry) => (string)($entry['id'] ?? ''),
			default => '',
		};

		return str_starts_with($id, 'http') ? $id : null;
	}
}
