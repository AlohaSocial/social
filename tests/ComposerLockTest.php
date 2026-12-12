<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * composer.lock records a hash of composer.json, and `composer install`
 * warns on every run once the two disagree. composer.json carries the app's
 * version (DocumentationTest keeps it equal to appinfo/info.xml), so every
 * release bump changes the hash: a bump that does not also run
 * `composer update --lock` leaves the warning on for good, and the day a real
 * `require` change lands without a lock update nobody notices.
 */
class ComposerLockTest extends TestCase {
	/** The keys Composer's Locker::getContentHash() reads, in its own list. */
	private const RELEVANT = [
		'name', 'version', 'require', 'require-dev', 'conflict', 'replace',
		'provide', 'minimum-stability', 'prefer-stable', 'repositories', 'extra',
	];

	/**
	 * The packages in composer.lock whose `autoload.files` Nextcloud loads
	 * with the app. Each of these files declares its functions only when
	 * they do not exist yet, so another app shipping the same package in a
	 * different version cannot make them collide.
	 */
	private const GUARDED_AUTOLOAD_FILES = [
		'friendica/json-ld',
		'myclabs/deep-copy',
		'phpunit/phpunit',
		'ralouphie/getallheaders',
		'symfony/deprecation-contracts',
		'symfony/polyfill-ctype',
		'symfony/polyfill-intl-grapheme',
		'symfony/polyfill-intl-normalizer',
		'symfony/polyfill-mbstring',
		'symfony/polyfill-php80',
		'symfony/polyfill-php83',
		'symfony/polyfill-php84',
		'symfony/polyfill-php85',
		'symfony/polyfill-php86',
		'symfony/string',
	];

	public static function composerFiles(): array {
		$root = dirname(__DIR__);
		$dirs = ['.' => $root];
		foreach (glob($root . '/vendor-bin/*', GLOB_ONLYDIR) ?: [] as $dir) {
			$dirs['vendor-bin/' . basename($dir)] = $dir;
		}
		return array_map(static fn (string $dir): array => [$dir], $dirs);
	}

	#[DataProvider('composerFiles')]
	public function testTheLockFileMatchesComposerJson(string $dir): void {
		$composer = json_decode((string)file_get_contents($dir . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
		$lock = json_decode((string)file_get_contents($dir . '/composer.lock'), true, 512, JSON_THROW_ON_ERROR);

		$this->assertSame(
			self::contentHash($composer),
			$lock['content-hash'] ?? null,
			'composer.lock is stale: run `composer update --lock` and commit composer.lock with the version bump'
		);
	}

	/**
	 * A development tool that brings its own function files (Psalm's Amp 3
	 * declares `Amp\delay()`, which Mail's Amp 2 declares too) belongs in
	 * vendor-bin/, where `vendor/autoload.php` never loads it.
	 */
	public function testOnlyGuardedFunctionFilesReachTheAutoloader(): void {
		$lock = json_decode((string)file_get_contents(dirname(__DIR__) . '/composer.lock'), true, 512, JSON_THROW_ON_ERROR);

		$withFiles = [];
		foreach (array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []) as $package) {
			if (!empty($package['autoload']['files'])) {
				$withFiles[] = $package['name'];
			}
		}

		$this->assertSame(
			[],
			array_values(array_diff($withFiles, self::GUARDED_AUTOLOAD_FILES)),
			'these packages load function files with the app: install a development tool with `composer bin <tool> require <package>` instead'
		);
	}

	/** Composer 2's content hash of a composer.json. */
	private static function contentHash(array $composer): string {
		$relevant = [];
		foreach (array_intersect(self::RELEVANT, array_keys($composer)) as $key) {
			$relevant[$key] = $composer[$key];
		}
		if (isset($composer['config']['platform'])) {
			$relevant['config']['platform'] = $composer['config']['platform'];
		}
		ksort($relevant);

		return md5((string)json_encode($relevant, 0));
	}
}
