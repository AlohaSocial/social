<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use InvalidArgumentException;
use OCA\Social\Atproto\Service\AtprotoStatusService;
use OCA\Social\Exceptions\SocialAppConfigException;
use OCA\Social\Service\AboutService;
use OCA\Social\Service\AddressProbe;
use OCA\Social\Service\BackgroundServices;
use OCA\Social\Service\CheckService;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\SetupGuideService;
use OCA\Social\Service\TestMessage;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class SetupGuideServiceTest extends TestCase {
	private const NOW = 1800000000;

	/** @var array<string, string> */
	private array $values = [];
	private string $cloudUrl = 'https://cloud.example/nextcloud';
	private string $separate = '';
	private string $probed = '';
	private string $mode = 'cron';
	private int $lastCron = self::NOW - 60;
	/** @var list<string> */
	private array $missing = [];
	private string $message = TestMessage::NONE;

	private function guide(): SetupGuideService {
		$config = $this->createMock(ConfigService::class);
		$config->method('getAppValue')->willReturnCallback(fn (string $key): string => $this->values[$key] ?? '');
		$config->method('setAppValue')->willReturnCallback(function (string $key, string $value): void {
			$this->values[$key] = $value;
		});
		$config->method('getCloudUrl')->willReturnCallback(fn (): string => $this->cloudUrl ?: throw new SocialAppConfigException());
		$config->method('getSocialAddress')->willReturnCallback(fn (): string => $this->separate ?: 'cloud.example');
		$check = $this->createMock(CheckService::class);
		$check->method('separateAccountDomain')->willReturnCallback(fn (): string => $this->separate);
		$probe = $this->createMock(AddressProbe::class);
		$probe->method('webFinger')->willReturnCallback(function (string $origin): array {
			$this->probed = $origin;

			return ['result' => 'ok', 'status' => 200];
		});
		$about = $this->createMock(AboutService::class);
		$about->method('missingBasics')->willReturnCallback(fn (): array => $this->missing);
		$message = $this->createMock(TestMessage::class);
		$message->method('status')->willReturnCallback(fn (): array => ['state' => $this->message, 'to' => '']);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(fn (): string => $this->mode);
		$appConfig->method('getValueInt')->willReturnCallback(fn (): int => $this->lastCron);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(self::NOW);

		return new SetupGuideService($config, $check, $probe, $this->createMock(BackgroundServices::class), $about, $message, $this->createMock(AtprotoStatusService::class), $appConfig, $time);
	}

	/** @return array<string, string> */
	private function states(): array {
		return array_column($this->guide()->current()['steps'], 'state', 'id');
	}

	public function testAServerThatWasSetUpBeforeIsNotSentThroughTheGuide(): void {
		$this->assertTrue($this->guide()->current()['finished']);
		$this->assertSame('done', $this->states()['address']);

		$this->cloudUrl = '';
		$this->assertFalse($this->guide()->current()['finished']);
		$this->assertSame('open', $this->states()['address']);
	}

	public function testAStepIsDoneOnlyWhenItsTestPassed(): void {
		$guide = $this->guide();
		$guide->start();
		$this->assertFalse($guide->current()['finished']);

		// Webcron runs one job per call, which is not enough either
		foreach (['ajax', 'webcron'] as $this->mode) {
			$this->assertFalse($guide->check('cron')['passed'], $this->mode);
		}
		$this->mode = 'cron';
		$this->lastCron = self::NOW - 3600;
		$this->assertFalse($guide->check('cron')['passed']);
		$this->assertSame('open', $this->states()['cron']);
		$this->lastCron = self::NOW - 300;
		$this->assertTrue($guide->check('cron')['passed']);
		$this->assertSame('done', $this->states()['cron']);

		// and it is open again when a later test fails
		$this->lastCron = self::NOW - 3600;
		$guide->check('cron');
		$this->assertSame('open', $this->states()['cron']);
	}

	public function testWebFingerIsAskedWhereOtherServersAsk(): void {
		$this->assertTrue($this->guide()->check('webfinger')['passed']);
		$this->assertSame('https://cloud.example', $this->probed);

		$this->separate = 'example.org';
		$details = $this->guide()->check('webfinger')['details'];
		$this->assertSame('https://example.org', $this->probed);
		$this->assertSame(['cloud' => 'https://cloud.example', 'domain' => 'example.org', 'separate' => true, 'result' => 'ok', 'status' => 200], $details);
	}

	public function testTheLegalLinksDoNotHoldTheStepBack(): void {
		$this->missing = ['rules', 'privacy_policy'];
		$this->assertSame(['missing' => ['rules']], $this->guide()->check('about')['details']);
		$this->missing = ['privacy_policy', 'legal_notice'];
		$this->assertTrue($this->guide()->check('about')['passed']);
	}

	public function testAnAcceptedMessageIsEnough(): void {
		foreach ([TestMessage::NONE => false, TestMessage::RETRYING => false, TestMessage::ACCEPTED => true, TestMessage::ANSWERED => true] as $state => $passed) {
			$this->message = $state;
			$this->assertSame($passed, $this->guide()->check('message')['passed'], $state);
		}
	}

	public function testAStepCanBeSkippedButNotTheAddress(): void {
		$guide = $this->guide();
		$guide->start();
		$guide->skip('bluesky');
		$guide->check('cron');
		$guide->skip('cron');
		$this->assertSame('skipped', $this->states()['bluesky']);
		$this->assertSame('done', $this->states()['cron'], 'a passed step stays passed');

		$guide->finish(true);
		$this->assertTrue($guide->current()['finished']);
		$this->assertSame('skipped', $this->states()['bluesky']);

		$this->expectException(InvalidArgumentException::class);
		$guide->skip('address');
	}

	public function testNothingPassesBeforeTheAddressIsSet(): void {
		$this->cloudUrl = '';
		$this->assertSame(['passed' => false, 'details' => []], $this->guide()->check('webfinger'));
		$this->assertSame('', $this->probed);
	}
}
