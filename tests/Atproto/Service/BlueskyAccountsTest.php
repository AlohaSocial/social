<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Atproto\Service;

use InvalidArgumentException;
use OCA\Social\Atproto\Identity\IdentityService;
use OCA\Social\Atproto\Model\Identity;
use OCA\Social\Atproto\Publisher\Publisher;
use OCA\Social\Atproto\Service\AtprotoConfig;
use OCA\Social\Atproto\Service\BlueskyAccounts;
use OCA\Social\Db\ActorsRequest;
use OCA\Social\Exceptions\ActorDoesNotExistException;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[AllowMockObjectsWithoutExpectations]
class BlueskyAccountsTest extends TestCase {
	/** @var array<string, Identity> user → identity */
	private array $made = [];
	/** @var list<string> */
	private array $announced = [];
	private bool $enabled = true;

	/** @param list<string> $users */
	private function accounts(array $users): BlueskyAccounts {
		$people = [];
		foreach ($users as $user) {
			$person = new Person();
			$person->setPreferredUsername($user)->setUserId($user)->setId('https://social.example/@' . $user);
			$people[$user] = $person;
		}
		$config = $this->createMock(AtprotoConfig::class);
		$config->method('isEnabled')->willReturnCallback(fn (): bool => $this->enabled);
		$config->method('handleHost')->willReturn('social.example');
		$identities = $this->createMock(IdentityService::class);
		$identities->method('forActor')->willReturnCallback(fn (Person $actor): ?Identity => $this->made[$actor->getUserId()] ?? null);
		$identities->method('create')->willReturnCallback(function (Person $actor): Identity {
			if ($actor->getUserId() === 'broken') {
				throw new \RuntimeException('no directory');
			}

			return $this->made[$actor->getUserId()] = $this->identity($actor->getUserId());
		});
		$identities->method('announce')->willReturnCallback(function (Identity $identity): void {
			$this->announced[] = $identity->did;
		});
		$actors = $this->createMock(ActorsRequest::class);
		$actors->method('getPage')->willReturn(array_values($people));
		$actors->method('getFromUserId')->willReturnCallback(static fn (string $user): Person => $people[$user] ?? throw new ActorDoesNotExistException());
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		return new BlueskyAccounts($config, $identities, $this->createMock(Publisher::class), $actors, $l10n, $this->createMock(LoggerInterface::class));
	}

	private function identity(string $user, string $state = Identity::STATE_ACTIVE): Identity {
		return new Identity(1, 'https://social.example/@' . $user, 'did:plc:' . $user, $user . '.social.example', '', '', '', $state, '', 0);
	}

	public function testThePageShowsTheNameAnAccountHasOrWouldGet(): void {
		$this->made['alice'] = $this->identity('alice');

		$this->assertSame([
			'accounts' => [
				['user' => 'alice', 'name' => 'alice', 'handle' => 'alice.social.example', 'did' => 'did:plc:alice', 'state' => 'active'],
				['user' => 'bob', 'name' => 'bob', 'handle' => 'bob.social.example', 'did' => '', 'state' => ''],
			],
			'next' => '',
		], $this->accounts(['alice', 'bob'])->page());
	}

	public function testOneThatFailsDoesNotKeepTheOthersOffBluesky(): void {
		$result = $this->accounts(['broken', 'bob'])->putPage();

		$this->assertSame(['broken'], $result['failed']);
		$this->assertSame(['bob'], array_column($result['accounts'], 'name'));
		$this->assertSame('', $result['next']);
	}

	public function testAnAccountSwitchedOffByItsOwnerStaysOff(): void {
		$this->made['alice'] = $this->identity('alice', Identity::STATE_DEACTIVATED);
		$accounts = $this->accounts(['alice']);

		$this->assertSame('deactivated', $accounts->put('alice')['state']);
		$this->expectException(InvalidArgumentException::class);
		$accounts->announce('alice');
	}

	public function testAnActiveAccountIsAnnounced(): void {
		$this->made['alice'] = $this->identity('alice');
		$this->accounts(['alice'])->announce('alice');

		$this->assertSame(['did:plc:alice'], $this->announced);
	}

	public function testNothingIsMadeWhileBlueskyIsOffOrForSomebodyUnknown(): void {
		$accounts = $this->accounts(['alice']);
		foreach ([false, true] as $enabled) {
			$this->enabled = $enabled;
			try {
				$accounts->put($enabled ? 'nobody' : 'alice');
				$this->fail('made');
			} catch (InvalidArgumentException) {
				$this->assertSame([], $this->made);
			}
		}
	}
}
