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
 * throttle, the accepted-signature record, the duplicate-post protection and
 * the answers of other servers are kept in the database. With APCu alone each
 * web server keeps its own.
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
				$this->l10n->t('No memory cache is configured. Aloha Social uses the database instead, which is slower. Configure APCu or Redis (memcache.local or memcache.distributed).'),
				self::DOC
			);
		}

		if (!$this->durableCache->isSharedMemcache()) {
			return SetupResult::info(
				$this->l10n->t('Only a local memory cache (such as APCu) is configured. This is fine for a single web server. If you have several, configure Redis as memcache.distributed.'),
				self::DOC
			);
		}

		return SetupResult::success(
			$this->l10n->t('A memory cache every web server shares is configured, so Aloha Social keeps its counters and caches in it.')
		);
	}
}
