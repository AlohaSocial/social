<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use PHPUnit\Framework\TestCase;

/**
 * Who asks Nextcloud for a cache directly. On an instance with no memcache
 * `createDistributed()` answers a `NullCache`, which forgets every write, so
 * whatever must be remembered there goes through `DurableCache`. A class that
 * may lose its cache is listed here with why that does no harm.
 */
class DistributedCacheUseTest extends TestCase {
	private const ALLOWED = [
		'Service/DurableCache.php' => 'the wrapper: it uses its table when there is no memcache',
		'Service/AccessBlockService.php' => 'only when a memcache is there; else it reads its table',
		'Service/RemoteMediaQuotaService.php' => 'only when a memcache is there; else the quota goes by what the cron measured',
		'Service/RateLimitService.php' => 'only when a memcache is there; else it counts through DurableCache',
		'Atproto/OAuth/ClientMetadataService.php' => 'only when a memcache is there; else a sign-in reads the app\'s document again',
		'Db/ModerationRequest.php' => 'spares one indexed query, which the table behind DurableCache would cost as well',
		'Service/InterestFeedService.php' => 'terms worked out from posts at hand; a row per ranked post would cost more than it spares',
		'Service/ArrivingPictureService.php' => 'only when a memcache is there; else readers\' fetches are not held to a number at once',
		'Service/CheckService.php' => 'the setup checks: an administrator opening the overview, and occ',
		'Atproto/Reader/BlueskySearch.php' => 'one person\'s typing for a minute: a row per keystroke, seldom read again',
		'Atproto/Identity/DidControlService.php' => 'one person\'s own page for a minute',
	];

	public function testOnlyTheListedClassesUseTheDistributedCacheDirectly(): void {
		$lib = dirname(__DIR__, 2) . '/lib/';
		$using = [];
		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($lib, \FilesystemIterator::SKIP_DOTS)) as $file) {
			if ($file->getExtension() === 'php'
				&& preg_match('/->createDistributed\(|cacheFactory\??->createLocal\(/i', (string)file_get_contents($file->getPathname())) === 1) {
				$using[] = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($lib)));
			}
		}
		sort($using);
		$allowed = array_keys(self::ALLOWED);
		sort($allowed);

		$this->assertSame(
			$allowed,
			$using,
			'createDistributed() forgets every write without a memcache: use DurableCache, or list the class here with why losing its cache does no harm'
		);
	}
}
