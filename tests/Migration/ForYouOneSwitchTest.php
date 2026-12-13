<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Migration;

use OCA\Social\Migration\Version1000Date20261213000001;
use OCA\Social\Service\ConfigService;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * For you has one switch: an instance that had only the ranked feed on keeps
 * For you on, and the two retired switches are gone.
 */
class ForYouOneSwitchTest extends TestCase {
	/** @return iterable<string, array{array<string, string>, string|null}> */
	public static function before(): iterable {
		yield 'the ranked feed on, For you off' => [['rec_v4_enabled' => '1', 'interests' => '0'], '1'];
		yield 'the ranked feed on, For you never saved' => [['rec_v4_enabled' => '1'], '1'];
		yield 'the ranked feed off, For you off' => [['rec_v4_enabled' => '0', 'interests' => '0'], '0'];
		yield 'the hashtag feed forced, For you on' => [['rec_force_legacy_feed' => '1', 'interests' => '1'], '1'];
		yield 'nothing stored' => [[], null];
	}

	/** @param array<string, string> $stored */
	#[DataProvider('before')]
	public function testForYouKeepsWhatWasOnAndTheRetiredSwitchesAreRemoved(array $stored, ?string $forYou): void {
		$values = $stored;
		$appConfig = $this->createStub(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			static function (string $app, string $key, string $default = '') use (&$values): string {
				self::assertSame('social', $app);
				return $values[$key] ?? $default;
			}
		);
		$appConfig->method('setValueString')->willReturnCallback(
			static function (string $app, string $key, string $value) use (&$values): bool {
				$values[$key] = $value;
				return true;
			}
		);
		$appConfig->method('deleteKey')->willReturnCallback(
			static function (string $app, string $key) use (&$values): void {
				unset($values[$key]);
			}
		);

		$step = new Version1000Date20261213000001($appConfig);
		$output = $this->createStub(IOutput::class);
		$step->postSchemaChange($output, static fn () => null, []);
		// a second run finds nothing left to change
		$step->postSchemaChange($output, static fn () => null, []);

		$this->assertSame($forYou, $values[ConfigService::SOCIAL_INTERESTS] ?? null);
		$this->assertArrayNotHasKey('rec_v4_enabled', $values);
		$this->assertArrayNotHasKey('rec_force_legacy_feed', $values);
	}
}
