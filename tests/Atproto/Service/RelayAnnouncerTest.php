<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Atproto\Service;

use OCA\Social\Atproto\Firehose\FirehoseDaemon;
use OCA\Social\Atproto\Identity\IdentityService;
use OCA\Social\Atproto\Model\Identity;
use OCA\Social\Atproto\Service\AtprotoConfig;
use OCA\Social\Atproto\Service\RelayAnnouncer;
use OCA\Social\Service\CurlService;
use OCA\Social\Service\DurableCache;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class RelayAnnouncerTest extends TestCase {
	/** @var array<string, string> did → the relay's answer */
	private array $answers = [];
	private int $subscribers = 1;
	/** @var array<string, array{0: mixed, 1: int}> */
	private array $cached = [];
	/** @var list<string> */
	private array $announced = [];

	private function announcer(string $state = Identity::STATE_ACTIVE): RelayAnnouncer {
		$config = $this->createMock(AtprotoConfig::class);
		$config->method('relays')->willReturn(['https://bsky.network']);
		$identities = $this->createMock(IdentityService::class);
		$identities->method('getAll')->willReturn(array_map(
			static fn (string $did): Identity => new Identity(1, 'https://social.example/@' . $did, $did, $did . '.social.example', '', '', '', $state, '', 0),
			array_keys($this->answers),
		));
		$identities->method('announce')->willReturnCallback(function (Identity $identity): void {
			$this->announced[] = $identity->did;
		});
		$daemon = $this->createMock(FirehoseDaemon::class);
		$daemon->method('status')->willReturnCallback(fn (): array => ['running' => true, 'subscribers' => $this->subscribers]);
		$curl = $this->createMock(CurlService::class);
		$curl->method('doRequest')->willReturnCallback(fn (string $method, string $url): string => $this->answers[rawurldecode(substr($url, strpos($url, 'did=') + 4))]);
		$cache = $this->createMock(DurableCache::class);
		$cache->method('getShared')->willReturnCallback(fn (string $namespace, string $key): mixed => $this->cached[$key][0] ?? null);
		$cache->method('setShared')->willReturnCallback(function (string $namespace, string $key, mixed $value, int $ttl): void {
			$this->cached[$key] = [$value, $ttl];
		});

		return new RelayAnnouncer($config, $identities, $daemon, $curl, $cache);
	}

	public function testOnlyAnAccountTheRelayDoesNotKnowIsAnnouncedAndNotAtOnceAgain(): void {
		$this->answers = [
			'did:plc:known' => '{"did":"did:plc:known","active":true}',
			'did:plc:missed' => '{"error":"RepoNotFound","message":"no"}',
			'did:plc:unclear' => 'Bad gateway',
		];
		$announcer = $this->announcer();

		$this->assertSame(1, $announcer->run());
		$this->assertSame(0, $announcer->run());
		$this->assertSame(['did:plc:missed'], $this->announced);
		$this->assertGreaterThan($this->cached['did:plc:missed'][1], $this->cached['did:plc:known'][1]);
	}

	public function testNobodyIsAnnouncedWithoutASubscriberOrWhoIsNotActive(): void {
		$this->answers = ['did:plc:missed' => '{"error":"RepoNotFound"}'];

		$this->assertSame(0, $this->announcer(Identity::STATE_DEACTIVATED)->run());
		$this->subscribers = 0;
		$this->assertSame(0, $this->announcer()->run());
	}
}
