<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Exceptions\SettingRefusedException;
use OCA\Social\Service\CollectionPackService;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\StarterPackSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StarterPackSettingsTest extends TestCase {
	private const PACK = ['name' => 'Our people', 'description' => 'Everybody here', 'handles' => ['@frank@example.org', ' ', 'frank@example.org', 'someone.bsky.social']];

	/** @var array<string, string> */
	private array $stored = [];

	private function settings(): StarterPackSettings {
		$config = $this->createStub(ConfigService::class);
		$config->method('getAppValue')->willReturnCallback(fn (string $key): string => $this->stored[$key] ?? '');
		$config->method('setAppValue')->willReturnCallback(function (string $key, string $value): void {
			$this->stored[$key] = $value;
		});
		$config->method('deleteAppValue')->willReturnCallback(function (string $key): void {
			unset($this->stored[$key]);
		});
		$sources = $this->createStub(CollectionPackService::class);
		$sources->method('sources')->willReturnCallback(fn (): array => json_decode($this->stored['starter_pack_sources'], true));

		return new StarterPackSettings($config, $sources);
	}

	public function testAServerNobodyChangedOffersWhatShips(): void {
		$current = $this->settings()->current();

		$this->assertTrue($current['offered']);
		$this->assertSame([], $current['packs']);
		$this->assertNull($current['sources']);
		$this->assertContains('photography', array_column($current['shipped'], 'slug'));
	}

	public function testSavingWhatShipsStoresNothing(): void {
		$this->settings()->save(true, [], null);

		$this->assertSame([], $this->stored);
	}

	public function testAPackOfThisServerIsStoredCleanWithASlug(): void {
		$current = $this->settings()->save(true, [self::PACK, self::PACK], ['@Gargron@mastodon.social', '']);

		$this->assertCount(2, $current['packs'], 'two packs of one name are two packs');
		$this->assertSame(['frank@example.org', 'someone.bsky.social'], $current['packs'][0]['handles']);
		$this->assertMatchesRegularExpression('/^our-people-[0-9a-f]+$/', $current['packs'][0]['slug']);
		$this->assertSame(['Gargron@mastodon.social'], $current['sources']);
		$this->assertSame($current, $this->settings()->save(true, $current['packs'], $current['sources']), 'a slug is kept');
	}

	public function testSwitchedOffNobodyIsSuggested(): void {
		$this->assertFalse($this->settings()->save(false, [self::PACK], [])['offered']);
		$this->assertSame(['starter_packs' => '[]', 'starter_pack_sources' => '[]'], $this->stored);
	}

	/** @param array<string, mixed> $change */
	#[DataProvider('refused')]
	public function testAPackThatCannotBeOfferedIsRefused(array $change, array $sources, string $code): void {
		try {
			$this->settings()->save(true, [$change + self::PACK], $sources);
			$this->fail('accepted');
		} catch (SettingRefusedException $e) {
			$this->assertSame($code, $e->errorCode);
		}
		$this->assertSame([], $this->stored);
	}

	/** @return iterable<array{array<string, mixed>, list<string>, string}> */
	public static function refused(): iterable {
		yield [['name' => ' '], [], 'starter-pack-name'];
		yield [['description' => str_repeat('a', 501)], [], 'setting-too-long'];
		yield [['handles' => ['not an account']], [], 'starter-pack-handle'];
		yield [['handles' => []], [], 'starter-pack-size'];
		yield [[], ['http://insecure.example/collection'], 'starter-pack-source'];
		yield [[], array_map(static fn (int $i): string => 'user' . $i . '@example.org', range(1, 21)), 'setting-too-many'];
	}
}
