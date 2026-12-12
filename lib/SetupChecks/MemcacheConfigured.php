<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\SetupChecks;

use OCA\Social\Service\DurableCache;
use OCP\ICacheFactory;
use OCP\IL10N;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;

/**
 * Whether there is a memcache for Social's short-lived state, and whether
 * every web server shares it. Without one the API rate limits, the inbox
 * throttle, the accepted-signature record and the duplicate-post protection
 * fall back to the database, and computed figures are worked out again on
 * every request. With APCu alone each web server keeps its own.
 */
class MemcacheConfigured implements ISetupCheck {
	public const DOC = Docs::ADMIN_GUIDE . '#no-memory-cache';

	public function __construct(
		private IL10N $l10n,
		private ICacheFactory $cacheFactory,
		private DurableCache $durableCache,
	) {
	}

	#[\Override]
	public function getCategory(): string {
		return 'system';
	}

	#[\Override]
	public function getName(): string {
		return $this->l10n->t('Aloha Social: memory cache');
	}

	#[\Override]
	public function run(): SetupResult {
		if (!$this->cacheFactory->isAvailable()) {
			return SetupResult::warning(
				$this->l10n->t('No memory cache is configured (memcache.local or memcache.distributed). Aloha Social counts its API rate limits, its inbox throttle, its record of signatures already accepted and its duplicate-post protection in the database instead, which costs queries on every API request, and works out the network figures, trends and suggestions again on every request. Configure APCu or Redis.'),
				self::DOC
			);
		}

		if (!$this->durableCache->isSharedMemcache()) {
			return SetupResult::info(
				$this->l10n->t('Only a local memory cache such as APCu is configured, which is enough on a single web server. With several web servers, each one counts the API rate limits and the inbox throttle and keeps the record of signatures already accepted and the duplicate-post protection on its own. Configure Redis as memcache.distributed if there are several web servers.'),
				self::DOC
			);
		}

		return SetupResult::success(
			$this->l10n->t('A memory cache every web server shares is configured, so Aloha Social keeps its counters and caches in it.')
		);
	}
}
