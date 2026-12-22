<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Helper;

use OCA\Social\Service\DurableCache;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\ICacheFactory;

/**
 * `DurableCache` as an instance with no memcache has it: on its table, here an
 * array, while `createDistributed()` forgets every write.
 */
trait BuildsDurableCache {
	private function durableCacheWithoutMemcache(
		?InMemoryDurableCacheRequest $table = null,
		?ITimeFactory $clock = null,
	): DurableCache {
		$cacheFactory = $this->createStub(ICacheFactory::class);
		$cacheFactory->method('isAvailable')->willReturn(false);

		return new DurableCache(
			$cacheFactory, $table ?? new InMemoryDurableCacheRequest(), $clock ?? new FrozenClock(time())
		);
	}
}
