<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Service\AddressProbe;
use OCA\Social\Service\CheckService;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\CurlService;
use OCA\Social\Service\WebServerInfo;
use OCP\IConfig;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class WebServerInfoTest extends TestCase {
	/** @var list<int> */
	private array $ports = [];

	/** @param array<string, mixed> $server */
	private function info(array $server, string $front, array $proxies = []): WebServerInfo {
		$request = $this->createMock(FakeServerRequest::class);
		$request->server = $server;
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')->willReturnCallback(static fn (string $key, mixed $default = ''): mixed => $key === 'trusted_proxies' ? $proxies : $default);
		$settings = $this->createMock(ConfigService::class);
		$settings->method('getCloudUrl')->willReturnCallback(static fn (bool $noPhp = false): string => 'https://cloud.example/nextcloud' . ($noPhp ? '' : '/index.php'));
		$settings->method('getCloudHost')->willReturn('cloud.example');
		$probe = $this->createMock(AddressProbe::class);
		$probe->method('localBackend')->willReturnCallback(function (array $ports, string $host, string $webroot): string {
			$this->ports = $ports;
			$this->assertSame(['cloud.example', '/nextcloud'], [$host, $webroot]);

			return 'http://127.0.0.1:8080';
		});
		$curl = $this->createMock(CurlService::class);
		$curl->method('doRequest')->willReturnCallback(static function (string $method, string $url, array $options, &$type = null, &$status = null, &$headers = null) use ($front): string {
			$headers = $front === '' ? [] : ['Server' => $front];

			return '';
		});

		return new WebServerInfo($request, $config, $settings, $this->createMock(CheckService::class), $probe, $curl);
	}

	public function testTheProxyInFrontIsToldApartFromTheServerBehindIt(): void {
		$info = $this->info(['SERVER_SOFTWARE' => 'Apache/2.4.62 (Debian)', 'SERVER_PORT' => '8088'], 'openresty', ['10.0.0.1', '127.0.0.1'])->describe();

		$this->assertSame('apache', $info['server']);
		$this->assertSame('nginx', $info['front']);
		$this->assertSame('http://127.0.0.1:8080', $info['backend']);
		$this->assertSame('https://cloud.example', $info['cloud']);
		$this->assertSame('/nextcloud', $info['webroot']);
		$this->assertTrue($info['trustsBackend']);
		$this->assertSame(\OC::$SERVERROOT, $info['path']);
		$this->assertSame(2, $info['nextTrustedProxy']);
		$this->assertSame(8088, $this->ports[0], 'the port this request came in on is asked first');
	}

	public function testAnUnknownFrontLeavesTheServerItself(): void {
		$info = $this->info(['SERVER_SOFTWARE' => 'nginx/1.27.1', 'SERVER_PORT' => '443', 'HTTPS' => 'on'], 'cloudflare')->describe();

		$this->assertSame('nginx', $info['front']);
		$this->assertFalse($info['trustsBackend']);
		$this->assertSame(0, $info['nextTrustedProxy']);
		$this->assertNotContains(443, $this->ports);
	}

	public function testEveryWebServerIsKnownByItsName(): void {
		$this->assertSame('caddy', WebServerInfo::nameOf('Caddy/v2.9.1'));
		$this->assertSame('apache', WebServerInfo::nameOf('Apache'));
		$this->assertSame('', WebServerInfo::nameOf('LiteSpeed'));
	}
}

/** The server's request also answers `server`, which its interface does not say. */
abstract class FakeServerRequest implements IRequest {
	/** @var array<string, mixed> */
	public $server = [];
}
