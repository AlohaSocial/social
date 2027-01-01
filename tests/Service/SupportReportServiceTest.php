<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Atproto\Service\AtprotoConfig;
use OCA\Social\Service\BackgroundHealthService;
use OCA\Social\Service\BackgroundServices;
use OCA\Social\Service\CheckService;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\FederationHealthService;
use OCA\Social\Service\SupportReportService;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\ServerVersion;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class SupportReportServiceTest extends TestCase {
	private function report(): SupportReportService {
		$own = $this->createMock(ConfigService::class);
		$own->method('getAppValue')->willReturnCallback(static fn (string $key): string => match ($key) {
			ConfigService::SOCIAL_URL => 'https://aloha.example.sh/apps/social/',
			ConfigService::CLOUD_URL => 'https://example.sh',
			default => '',
		});
		$jobs = $this->createMock(BackgroundHealthService::class);
		$jobs->method('summary')->willReturn(['jobs' => [
			['label' => 'Delivery', 'registered' => true, 'last' => time() - 7200, 'late' => true],
			['label' => 'Shorts', 'registered' => false, 'last' => 0, 'late' => false],
		], 'late' => 1, 'worst' => 7200]);
		$federation = $this->createMock(FederationHealthService::class);
		$federation->method('stuck')->willReturn(['abandoned' => 4, 'stale' => 2]);
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->willReturnCallback(static fn (string $key): string => match ($key) {
			'datadirectory' => '/mnt/clouddata',
			'overwrite.cli.url' => 'https://cloud.example.org/nextcloud',
			default => '',
		});

		$config->method('getSystemValue')->willReturn(['localhost', 'nextcloud', '*.family.md:8443']);

		return new SupportReportService(
			$own, $jobs, $federation, $this->createMock(BackgroundServices::class), $this->createMock(AtprotoConfig::class),
			$this->createMock(CheckService::class), $this->createMock(IAppManager::class), $this->createMock(IAppConfig::class),
			$this->createMock(ICacheFactory::class), $config, $this->createMock(IDBConnection::class), $this->createMock(ServerVersion::class),
		);
	}

	public function testItSaysWhatIsWrongAndNotWhoseServerItIs(): void {
		$text = $this->report()->create([[
			'id' => 'WebFingerReachable', 'name' => '', 'severity' => 'error', 'link' => null,
			'description' => 'https://cloud.example.org/.well-known/webfinger does not answer for @alice@example.org',
		]]);

		$this->assertStringContainsString('- **error** WebFingerReachable: https://[host]/.well-known/webfinger does not answer for [account]', $text);
		$this->assertStringContainsString('- Deliveries given up: 4', $text);
		$this->assertStringContainsString('- Address in a subfolder: yes', $text);
		$this->assertStringContainsString('- Delivery: ran 120 minutes ago (late)', $text);
		$this->assertStringContainsString('- Shorts: not registered', $text);
		$this->assertStringNotContainsString('example', $text);
		$this->assertStringNotContainsString('alice', $text);
	}

	/** @return array<string, array{string, string}> */
	public static function private(): array {
		return [
			'an address keeps its scheme and path' => ['http://10.0.0.4:8080/api/v1/instance', 'http://[host]/api/v1/instance'],
			'an address with a name and password' => ['https://bob:pw@files.example.org/x', 'https://[host]/x'],
			'an email' => ['mail bob.b+x@mail.example.co.uk now', 'mail [account] now'],
			'an account on a local server' => ['@bob@localhost:8080', '[account]'],
			'a host by itself' => ['mastodon.example answered 503', '[host] answered 503'],
			'this server, whose name looks like a script' => ['This server is at aloha.example.sh, which', 'This server is at [host], which'],
			'its other names' => ['example.sh and files.family.md:8443', '[host] and [host]'],
			'an account on it' => ['ask @bob@example.sh', 'ask [account]'],
			'a host with a port' => ['ask db.example.org:3306', 'ask [host]'],
			'an international name' => ['bücher.example', '[host]'],
			'an IPv4 address' => ['from 192.168.1.20.', 'from [ip].'],
			'an IPv6 address' => ['from 2001:db8::1 today', 'from [ip] today'],
			'the data folder' => ['cannot write /mnt/clouddata/appdata', 'cannot write [data folder]/appdata'],
		];
	}

	#[DataProvider('private')]
	public function testWhatIsPrivateIsTakenOut(string $text, string $expected): void {
		$this->assertSame($expected, $this->report()->redact($text));
	}

	public function testWhatHelpsStays(): void {
		foreach ([
			'"secret" in config.php, upload_max_filesize 2M, see apache-social-root.conf',
			'Configure APCu or Redis (memcache.local or memcache.distributed).',
			'overwrite.cli.url is set, version 36.0.1, at 12:30:15',
			'https://github.com/alohasocial/social/blob/main/docs/Admin.md#bluesky',
			'Nextcloud runs entrypoint.sh, see my-example.sh and README.md',
			'Nothing failed. The web interface works.',
		] as $text) {
			$this->assertSame($text, $this->report()->redact($text));
		}
	}
}
