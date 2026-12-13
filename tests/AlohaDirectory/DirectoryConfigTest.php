<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\AlohaDirectory;

use OCA\Social\AlohaDirectory\DirectoryConfig;
use OCA\Social\Security\PrivateKeyCipher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The `@authority` requests are signed for, which the directory derives from its own address. */
class DirectoryConfigTest extends TestCase {
	public static function addresses(): array {
		return [
			'the default' => [null, 'directory.aloha.social'],
			'another host' => ['https://Directory.Example.ORG/', 'directory.example.org'],
			'a port' => ['http://localhost:8000', 'localhost:8000'],
			'a port and a path' => ['https://staging.example.org:8443/directory', 'staging.example.org:8443'],
		];
	}

	#[DataProvider('addresses')]
	public function testTheAuthorityIsTheHostWithTheNamedPort(?string $url, string $authority): void {
		$store = new AppConfigStore();
		if ($url !== null) {
			$store->values[DirectoryConfig::URL] = $url;
		}

		$config = new DirectoryConfig($store->mock($this), $this->createStub(PrivateKeyCipher::class));

		$this->assertSame($authority, $config->authority());
	}
}
