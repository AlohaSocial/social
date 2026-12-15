<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Atproto\Reader;

use OCA\Social\Atproto\Move\MoveFailure;
use OCA\Social\Atproto\Move\PdsClient;
use OCA\Social\Atproto\Reader\BlueskyActorService;
use OCA\Social\Atproto\Reader\RepoStatusCheck;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * An account's status as its own PDS answers `com.atproto.sync.getRepoStatus`.
 * The fixtures are in the shape the reference PDS answers (the lexicon
 * `com.atproto.sync.getRepoStatus`: `did`, `active`, `status` when inactive,
 * `rev`; `RepoNotFound` for a DID it holds no repository of).
 */
#[AllowMockObjectsWithoutExpectations]
class RepoStatusCheckTest extends TestCase {
	private const BOB = 'did:plc:bob';

	private static function fixture(string $name): array {
		return json_decode((string)file_get_contents(__DIR__ . '/Jetstream/fixtures/' . $name . '.json'), true, 512, JSON_THROW_ON_ERROR);
	}

	private function check(int $status, array $body, string $endpoint = 'https://pds.example.org'): ?array {
		$actors = $this->createMock(BlueskyActorService::class);
		$actors->method('pdsEndpoint')->with(self::BOB, true)->willReturn($endpoint);
		$pds = $this->createMock(PdsClient::class);
		$pds->method('origin')->willReturnArgument(0);
		$pds->method('call')->with('https://pds.example.org', 'com.atproto.sync.getRepoStatus', 'GET', ['did' => self::BOB])
			->willReturn(['status' => $status, 'body' => $body]);

		return (new RepoStatusCheck($actors, $pds, new NullLogger()))->check(self::BOB);
	}

	public function testAnActiveAndASwitchedOffRepositoryAreSaidAsThePdsSaysThem(): void {
		$this->assertSame(['active' => true, 'status' => ''], $this->check(200, self::fixture('getRepoStatus-active')));
		$this->assertSame(['active' => false, 'status' => 'deactivated'], $this->check(200, self::fixture('getRepoStatus-deactivated')));
	}

	public function testARepositoryThePdsDoesNotHoldIsDeleted(): void {
		$this->assertSame(['active' => false, 'status' => 'deleted'], $this->check(400, self::fixture('getRepoStatus-not-found')));
	}

	public function testAnUnclearAnswerOrNoPdsSaysNothing(): void {
		$this->assertNull($this->check(200, ['did' => 'did:plc:somebody-else', 'active' => false]), 'another account\'s answer');
		$this->assertNull($this->check(502, []));
		$this->assertNull($this->check(400, ['error' => 'InvalidRequest']));
		$this->assertNull($this->check(200, self::fixture('getRepoStatus-active'), ''), 'no PDS in the DID document');

		$actors = $this->createMock(BlueskyActorService::class);
		$actors->method('pdsEndpoint')->willReturn('https://pds.example.org');
		$pds = $this->createMock(PdsClient::class);
		$pds->method('origin')->willReturnArgument(0);
		$pds->method('call')->willThrowException(new MoveFailure('pds-unreachable', 'down'));
		$this->assertNull((new RepoStatusCheck($actors, $pds, new NullLogger()))->check(self::BOB));
	}
}
