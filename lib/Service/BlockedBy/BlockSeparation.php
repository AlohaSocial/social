<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service\BlockedBy;

use OCA\Social\Db\ActorRelationRequest;
use OCA\Social\Db\DomainBlocksRequest;
use OCA\Social\Service\DomainBlockService;

/**
 * Which accounts a personal block keeps apart from another one, whichever of
 * the two made it: a block of the account, or of the instance it is on. Read
 * from what is recorded here; no network is asked.
 */
class BlockSeparation {
	public function __construct(
		private ActorRelationRequest $actorRelationRequest,
		private DomainBlocksRequest $domainBlocksRequest,
		private DomainBlockService $domainBlockService,
	) {
	}

	/**
	 * @param string[] $others actor ids
	 *
	 * @return array<string, true> those kept apart from the account, by id
	 */
	public function separatedFrom(string $actorId, array $others): array {
		$others = array_values(array_unique(array_filter(
			$others, static fn (string $id): bool => $id !== '' && $id !== $actorId
		)));
		if ($actorId === '' || $others === []) {
			return [];
		}

		$apart = array_fill_keys($this->actorRelationRequest->getBlockedBetween($actorId, $others), true)
			+ array_fill_keys(
				$this->domainBlocksRequest->getBlockersAmong($others, DomainBlockService::domainOf($actorId)), true
			);

		foreach ($others as $id) {
			if ($this->domainBlockService->isBlocking($actorId, $id)) {
				$apart[$id] = true;
			}
		}

		return $apart;
	}
}
