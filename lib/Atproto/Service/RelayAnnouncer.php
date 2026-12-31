<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Atproto\Service;

use OCA\Social\Atproto\Firehose\FirehoseDaemon;
use OCA\Social\Atproto\Identity\IdentityService;
use OCA\Social\Atproto\Model\Identity;
use OCA\Social\Service\CurlService;
use OCA\Social\Service\DurableCache;
use Throwable;

/**
 * Announces the accounts a relay has not heard of again. A relay reads only
 * what is written after it connected, so an account made before that stays
 * unknown to it, and to Bluesky, until something new happens to it.
 */
class RelayAnnouncer {
	private const CACHE = 'social_atproto_announced';
	/** accounts asked about in one pass */
	private const BATCH = 10;
	/** accounts looked at in one pass, from where the last one stopped */
	private const PAGE = 200;
	private const POSITION = 'position';
	/** an account the relay knows is not asked about again for this long */
	private const KNOWN_FOR = 7 * 86400;
	/** a relay takes a moment, and one that refuses the server is not flooded */
	private const RETRY_AFTER = 3600;

	public function __construct(
		private AtprotoConfig $config,
		private IdentityService $identities,
		private FirehoseDaemon $firehose,
		private CurlService $curlService,
		private DurableCache $cache,
	) {
	}

	/** @return int how many accounts were announced again */
	public function run(): int {
		$relay = $this->config->relays()[0] ?? '';
		// with nobody connected an announcement would be missed as well
		if ($relay === '' || ($this->firehose->status()['subscribers'] ?? 0) === 0) {
			return 0;
		}
		$offset = (int)($this->cache->getShared(self::CACHE, self::POSITION) ?? 0);
		$page = $this->identities->getAll(self::PAGE, $offset);
		$announced = $asked = 0;
		foreach ($page as $identity) {
			if (!$identity->isActive() || $this->cache->getShared(self::CACHE, $identity->did) !== null) {
				continue;
			}
			if ($asked === self::BATCH) {
				// the rest of this page first
				return $announced;
			}
			$asked++;
			$known = $this->isKnown($relay, $identity);
			if ($known === false) {
				$this->identities->announce($identity);
				$announced++;
			}
			$this->cache->setShared(self::CACHE, $identity->did, '1', $known === true ? self::KNOWN_FOR : self::RETRY_AFTER);
		}
		$this->cache->setShared(self::CACHE, self::POSITION, (string)(count($page) < self::PAGE ? 0 : $offset + self::PAGE), self::KNOWN_FOR);

		return $announced;
	}

	/** @return bool|null null when the relay gave no clear answer */
	private function isKnown(string $relay, Identity $identity): ?bool {
		$status = 0;
		try {
			$body = $this->curlService->doRequest('get', $relay . '/xrpc/com.atproto.sync.getRepoStatus?did=' . rawurlencode($identity->did), [
				'timeout' => 5, 'json_headers' => false, 'accept_errors' => true, 'headers' => ['Accept' => 'application/json'],
				'allow_local_address' => !str_starts_with($relay, 'https://'),
			], $contentType, $status);
		} catch (Throwable) {
			return null;
		}
		$answer = json_decode($body, true);

		return match (true) {
			!is_array($answer) => null,
			($answer['did'] ?? '') === $identity->did => true,
			($answer['error'] ?? '') === 'RepoNotFound' => false,
			default => null,
		};
	}
}
