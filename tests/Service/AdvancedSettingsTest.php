<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Exceptions\SettingRefusedException;
use OCA\Social\Service\AdvancedSettings;
use OCA\Social\Service\ConfigService;
use OCP\Config\IUserConfig;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AdvancedSettingsTest extends TestCase {
	/** @var array<string, string> */
	private array $stored = [];

	private function settings(): AdvancedSettings {
		$appConfig = $this->createStub(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(fn (string $app, string $key, string $default = ''): string => $this->stored[$key] ?? $default);
		$appConfig->method('setValueString')->willReturnCallback(function (string $app, string $key, string $value): bool {
			$this->stored[$key] = $value;

			return true;
		});
		$appConfig->method('deleteKey')->willReturnCallback(function (string $app, string $key): void {
			unset($this->stored[$key]);
		});

		return new AdvancedSettings(new ConfigService(
			null, $appConfig, $this->createStub(IUserConfig::class), $this->createStub(IConfig::class), $this->createStub(IURLGenerator::class),
		));
	}

	public function testAServerNobodyChangedHasTheDefaults(): void {
		$settings = $this->settings()->current();

		foreach ($settings as $key => $setting) {
			$this->assertSame($setting['default'], $setting['value'], $key);
		}
		$this->assertSame(100, $settings['follow_limit']['value']);
		$this->assertTrue($settings['federate_blocks']['value']);
		$this->assertTrue($settings['network_stats']['value']);
		$this->assertSame('auto', $settings['publish_video_objects']['value']);
		$this->assertNull($settings['directories']['value']);
		$this->assertNull($settings['directory_peers']['value']);
	}

	/** What ships has to be a value the page would take back. */
	public function testEveryDefaultIsAccepted(): void {
		$defaults = array_map(static fn (array $setting): mixed => $setting['default'], $this->settings()->current());

		$this->assertSame($defaults, array_map(static fn (array $setting): mixed => $setting['value'], $this->settings()->save($defaults)));
	}

	public function testThePageNamesEverySetting(): void {
		$page = (string)file_get_contents(__DIR__ . '/../../src/components/admin/AdvancedSection.vue');

		preg_match_all("/key: '([a-z_]+)'/", $page, $named);
		$this->assertEqualsCanonicalizing(AdvancedSettings::keys(), $named[1]);
	}

	#[DataProvider('accepted')]
	public function testAValueIsStoredTheWayTheAppReadsIt(string $key, mixed $value, string $stored): void {
		$this->settings()->save([$key => $value]);

		$this->assertSame($stored, $this->stored[$key]);
	}

	/** @return iterable<array{string, mixed, string}> */
	public static function accepted(): iterable {
		yield ['follow_limit', 250, '250'];
		yield ['follow_limit', '0', '0'];
		yield ['interests_threshold', 2.5, '2.5'];
		yield ['federate_blocks', false, '0'];
		yield ['publish_video_objects', 'off', 'off'];
		yield ['ai_tags', ' #aiart,aiimage  #aiart ', 'aiart, aiimage'];
		yield ['atproto_video_service', '', ''];
		yield ['atproto_moderation_endpoint', 'http://ozone.internal:3000/', 'http://ozone.internal:3000'];
		yield ['atproto_appview_did', 'did:web:api.example.org', 'did:web:api.example.org'];
		yield ['directories', [], '[]'];
		yield ['directories', ['Mastodon.social', ' ', 'misskey.io misskey Misskey here'], '[{"host":"mastodon.social","kind":"mastodon"},{"host":"misskey.io","kind":"misskey","label":"Misskey here"}]'];
	}

	#[DataProvider('refused')]
	public function testAValueOutOfBoundsIsRefusedByName(string $key, mixed $value, string $code): void {
		try {
			$this->settings()->save(['follow_limit' => 5, $key => $value]);
			$this->fail('accepted');
		} catch (SettingRefusedException $e) {
			$this->assertSame($code, $e->errorCode);
			$this->assertSame($key, $e->params['field']);
		}
		$this->assertSame([], $this->stored, 'nothing is written when one is refused');
	}

	/** @return iterable<array{string, mixed, string}> */
	public static function refused(): iterable {
		yield ['rate_limit_window', 0, 'setting-out-of-range'];
		yield ['import_follow_limit', -1, 'setting-out-of-range'];
		yield ['import_follow_limit', 'many', 'setting-out-of-range'];
		yield ['import_follow_limit', 1.5, 'setting-out-of-range'];
		yield ['import_follow_limit', true, 'setting-out-of-range'];
		yield ['interests_threshold', 0.1, 'setting-out-of-range'];
		yield ['publish_video_objects', 'sometimes', 'setting-not-choice'];
		yield ['atproto_appview_auth', '', 'setting-not-address'];
		yield ['atproto_appview_auth', 'https://api.example.org/path', 'setting-not-address'];
		yield ['atproto_moderation_endpoint', 'file:///etc/passwd', 'setting-not-address'];
		yield ['atproto_moderation_did', 'api.bsky.app', 'setting-not-did'];
		yield ['directories', ['mastodon.social gopher'], 'setting-not-directory'];
		yield ['directories', ['https://mastodon.social'], 'setting-not-directory'];
		yield ['directories', array_fill(0, 51, 'mastodon.social'), 'setting-too-many'];
		yield ['cloud_url', 'https://elsewhere.example', 'setting-unknown'];
	}

	public function testNullPutsASettingBackToItsDefault(): void {
		$this->stored = ['follow_limit' => '5', 'directories' => '[]'];

		$settings = $this->settings()->save(['follow_limit' => null, 'directories' => null]);

		$this->assertSame([], $this->stored);
		$this->assertSame(100, $settings['follow_limit']['value']);
	}

	public function testWhatOccStoredIsShownAsTheAppReadsIt(): void {
		$this->stored = ['publish_video_objects' => 'yes', 'directory_discovery' => 'on', 'network_stats' => '0', 'directories' => '[{"host":"lemmy.world","kind":"lemmy"},"odd"]'];
		$settings = $this->settings()->current();

		$this->assertSame('on', $settings['publish_video_objects']['value']);
		$this->assertSame('1', $settings['directory_discovery']['value']);
		$this->assertFalse($settings['network_stats']['value']);
		$this->assertSame(['lemmy.world lemmy'], $settings['directories']['value']);
	}
}
