<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Atproto\Service;

use InvalidArgumentException;
use OCA\Social\Atproto\Identity\HandleMapper;
use OCA\Social\Atproto\Identity\IdentityService;
use OCA\Social\Atproto\Publisher\Publisher;
use OCA\Social\Db\ActorsRequest;
use OCA\Social\Exceptions\ActorDoesNotExistException;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCP\IL10N;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The accounts of this server and whether each is on Bluesky, for the
 * administration page: what `occ social:atproto:identities` does, a page of
 * accounts at a time.
 */
class BlueskyAccounts {
	private const PAGE = 25;
	/** each account made is a request to the directory */
	private const BATCH = 5;

	public function __construct(
		private AtprotoConfig $config,
		private IdentityService $identities,
		private Publisher $publisher,
		private ActorsRequest $actors,
		private IL10N $l10n,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @return array{accounts: list<array{user: string, name: string, handle: string, did: string, state: string}>, next: string}
	 *                                                                                                                            `state` is '' for an account not on Bluesky, whose `handle` is the one it would get
	 */
	public function page(string $after = ''): array {
		$actors = $this->actors->getPage(self::PAGE, $after);

		return [
			'accounts' => array_values(array_map(fn (Person $actor): array => $this->describe($actor), array_filter($actors, $this->mayBeOnBluesky(...)))),
			'next' => $this->next($actors, self::PAGE),
		];
	}

	/**
	 * Puts one account on Bluesky.
	 *
	 * @throws InvalidArgumentException when Bluesky is off or there is no such account
	 */
	public function put(string $userId): array {
		$this->putActor($actor = $this->actor($userId));

		return $this->describe($actor);
	}

	/**
	 * Puts the accounts after $after on Bluesky, a few at a time: a request
	 * for each goes to the directory.
	 *
	 * @return array{accounts: list<array>, failed: list<string>, next: string} `next` is '' at the end
	 * @throws InvalidArgumentException when Bluesky is off
	 */
	public function putPage(string $after = ''): array {
		$this->assertEnabled();
		$actors = $this->actors->getPage(self::BATCH, $after);
		$accounts = $failed = [];
		foreach (array_filter($actors, $this->mayBeOnBluesky(...)) as $actor) {
			try {
				$this->putActor($actor);
				$accounts[] = $this->describe($actor);
			} catch (Throwable $e) {
				$this->logger->warning('Account not put on Bluesky', ['actor' => $actor->getId(), 'exception' => $e]);
				$failed[] = $actor->getPreferredUsername();
			}
		}

		return ['accounts' => $accounts, 'failed' => $failed, 'next' => $this->next($actors, self::BATCH)];
	}

	/**
	 * Tells the relays about an account again.
	 *
	 * @throws InvalidArgumentException when Bluesky is off, or the account is not active there
	 */
	public function announce(string $userId): void {
		$identity = $this->identities->forActor($this->actor($userId), false);
		if ($identity === null || !$identity->isActive()) {
			throw new InvalidArgumentException($this->l10n->t('This account is not on Bluesky.'));
		}
		$this->identities->announce($identity);
	}

	private function putActor(Person $actor): void {
		if ($this->identities->forActor($actor, false) === null) {
			$this->identities->create($actor);
		}
		$this->publisher->publishProfile($actor);
	}

	private function actor(string $userId): Person {
		$this->assertEnabled();
		try {
			$actor = $this->actors->getFromUserId($userId);
		} catch (ActorDoesNotExistException) {
			$actor = null;
		}
		if ($actor === null || !$this->mayBeOnBluesky($actor)) {
			throw new InvalidArgumentException($this->l10n->t('There is no such account.'));
		}

		return $actor;
	}

	private function assertEnabled(): void {
		if (!$this->config->isEnabled()) {
			throw new InvalidArgumentException($this->l10n->t('Switch Bluesky on first.'));
		}
	}

	private function mayBeOnBluesky(Person $actor): bool {
		return $actor->getMovedTo() === '' && $actor->getUserId() !== '';
	}

	/** @param Person[] $actors */
	private function next(array $actors, int $limit): string {
		return count($actors) < $limit ? '' : $actors[array_key_last($actors)]->getStoredIdPrim();
	}

	/** @return array{user: string, name: string, handle: string, did: string, state: string} */
	private function describe(Person $actor): array {
		$identity = $this->identities->forActor($actor, false);

		return [
			'user' => $actor->getUserId(),
			'name' => $actor->getPreferredUsername(),
			'handle' => $identity?->handle ?? HandleMapper::handle($actor->getPreferredUsername(), $this->config->handleHost(), $this->identities->handleTaken(...)),
			'did' => $identity?->did ?? '',
			'state' => $identity?->state ?? '',
		];
	}
}
