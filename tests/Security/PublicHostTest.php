<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Security;

use OCA\Social\Security\PublicHost;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PublicHostTest extends TestCase {
	/** @return iterable<string, array{string, list<string>, bool}> */
	public static function hosts(): iterable {
		yield 'a public name' => ['cloud.example.com', ['93.184.216.34'], true];
		yield 'with a port' => ['cloud.example.com:8443', ['93.184.216.34'], true];
		yield 'one public address is enough' => ['cloud.example.com', ['10.0.0.5', '2606:2800:220:1::1'], true];
		yield 'only private addresses' => ['cloud.example.com', ['10.0.0.5', 'fd00::1'], false];
		yield 'an unknown name' => ['cloud.example.com', [], false];
		yield 'an address instead of a name' => ['93.184.216.34', ['93.184.216.34'], false];
		yield 'a name without a domain' => ['cloud', ['93.184.216.34'], false];
		yield 'a reserved name' => ['cloud.local', ['93.184.216.34'], false];
	}

	/** @param list<string> $addresses */
	#[DataProvider('hosts')]
	public function testAHostIsReachableByAPublicNameWithAPublicAddress(string $host, array $addresses, bool $reachable): void {
		$public = $this->getStubBuilder(PublicHost::class)->onlyMethods(['addresses'])->getStub();
		$public->method('addresses')->willReturn($addresses);

		$this->assertSame($reachable, $public->isReachable($host));
	}

	public function testPublicAddresses(): void {
		foreach (['93.184.216.34', '100.63.255.255', '100.128.0.0', '223.255.255.255', '2606:2800:220:1::1'] as $ip) {
			$this->assertTrue(PublicHost::isPublicIp($ip), $ip);
		}
		foreach (['10.0.0.5', '127.0.0.1', '100.64.0.1', '100.127.255.254', '224.0.0.1', '239.255.255.250', 'fd00::1', '::1', '::a00:5', '::7f00:1', '::ffff:10.0.0.5', 'ff02::1', 'cloud.example.com', ''] as $ip) {
			$this->assertFalse(PublicHost::isPublicIp($ip), $ip);
		}
	}

	public function testReservedNames(): void {
		foreach (['localhost', 'LOCALHOST.', 'nas.local', 'x.test', 'a.home.arpa'] as $host) {
			$this->assertTrue(PublicHost::isReservedName($host), $host);
		}
		$this->assertFalse(PublicHost::isReservedName('local.example.com'));
	}
}
