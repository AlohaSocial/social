<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Atproto\Reader;

use OCA\Social\Atproto\Move\PdsClient;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Whether an account's own PDS still serves its repository, as
 * `com.atproto.sync.getRepoStatus` there says: the authoritative answer
 * when an unsigned source (Jetstream) claims the account changed. The PDS
 * is the one the DID document names now, read again for each check, so an
 * account that moved is asked where it lives.
 */
class RepoStatusCheck {
	public function __construct(
		private BlueskyActorService $actors,
		private PdsClient $pds,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @return array{active: bool, status: string}|null null when the PDS could not be found or did not answer clearly
	 */
	public function check(string $did): ?array {
		$endpoint = $this->actors->pdsEndpoint($did, true);
		if ($endpoint === '') {
			return null;
		}
		try {
			$answer = $this->pds->call($this->pds->origin($endpoint), 'com.atproto.sync.getRepoStatus', 'GET', ['did' => $did]);
		} catch (Throwable $e) {
			$this->logger->notice('Bluesky account status not checked at its PDS', ['did' => $did, 'exception' => $e]);

			return null;
		}
		$body = is_array($answer['body'] ?? null) ? $answer['body'] : [];
		if ($answer['status'] === 200 && ($body['did'] ?? '') === $did && is_bool($body['active'] ?? null)) {
			return ['active' => $body['active'], 'status' => $body['active'] ? '' : (is_string($body['status'] ?? null) && $body['status'] !== '' ? $body['status'] : AccountStatus::DEACTIVATED)];
		}
		$status = AccountStatus::ERRORS[(string)($body['error'] ?? '')] ?? '';
		if (in_array($answer['status'], [400, 404], true) && $status !== '') {
			return ['active' => false, 'status' => $status];
		}

		return null;
	}
}
