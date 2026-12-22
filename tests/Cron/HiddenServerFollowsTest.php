<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Cron;

use OCA\Social\Cron\HiddenServerFollows;
use OCA\Social\Db\DomainBlocksRequest;
use OCA\Social\Db\FollowsRequest;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Follow;
use OCA\Social\Service\CacheActorService;
use OCA\Social\Service\FollowService;
use OCA\Social\Service\RelationshipService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** The job that ends the follows with a server somebody has hidden. */
class HiddenServerFollowsTest extends TestCase {
	private const ALICE = 'https://cloud.example/users/alice';
	private const ARGUMENT = ['actor' => self::ALICE, 'domain' => 'spam.example'];

	private bool $hidden = true;
	/** @var string[] the accounts there are follows with */
	private array $linked = [];
	/** @var string[] those of them that are no longer in the actor cache */
	private array $unknown = [];
	/** @var string[] the accounts the follows were ended with, and told */
	private array $ended = [];
	/** @var array<int, array{string, string}> the follows deleted without a word */
	private array $forgotten = [];
	/** @var string[] what was done to the job list, in order */
	private array $list = [];
	private bool $failing = false;
	/** @var string[] the handles unfollowed the way the button does it */
	private array $unfollowed = [];

	private function runJob(mixed $argument = self::ARGUMENT): void {
		$follows = $this->createStub(FollowsRequest::class);
		$follows->method('getLinkedOnDomain')->willReturnCallback(
			fn (string $actorId, string $domain, int $limit): array => array_slice($this->linked, 0, $limit)
		);
		$follows->method('deleteByPersons')->willReturnCallback(function (Follow $follow): void {
			$this->forgotten[] = [$follow->getActorId(), $follow->getObjectId()];
		});
		$blocks = $this->createStub(DomainBlocksRequest::class);
		$blocks->method('isBlocked')->willReturnCallback(fn (): bool => $this->hidden);
		$cache = $this->createStub(CacheActorService::class);
		$cache->method('getCachedFromId')->willReturnCallback(fn (string $id): Person => $this->person($id));
		$cache->method('getCachedFromIds')->willReturnCallback(function (array $ids): array {
			$known = array_diff($ids, $this->unknown);

			return array_combine($known, array_map($this->person(...), $known));
		});
		$relationships = $this->createStub(RelationshipService::class);
		$relationships->method('endFollows')->willReturnCallback(function (Person $viewer, Person $target): void {
			if ($this->failing) {
				throw new \RuntimeException('the database went away');
			}
			$this->assertSame(self::ALICE, $viewer->getId());
			$this->ended[] = $target->getId();
		});
		$following = $this->createStub(FollowService::class);
		$following->method('unfollowAccount')->willReturnCallback(function (Person $actor, string $account): bool {
			$this->unfollowed[] = $account;

			return true;
		});
		$jobs = $this->createStub(IJobList::class);
		foreach (['add', 'remove'] as $method) {
			$jobs->method($method)->willReturnCallback(function (string $job, mixed $argument) use ($method): void {
				$this->assertSame([HiddenServerFollows::class, self::ARGUMENT], [$job, $argument]);
				$this->list[] = $method;
			});
		}
		$jobs->method('scheduleAfter')->willReturnCallback(function (string $job, int $after, mixed $argument): void {
			$this->assertSame([HiddenServerFollows::class, self::ARGUMENT], [$job, $argument]);
			$this->assertGreaterThan(1000, $after);
			$this->list[] = 'later';
		});
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(1000);

		$job = new HiddenServerFollows($time, $follows, $blocks, $cache, $relationships, $following, $jobs, new NullLogger());
		(new \ReflectionMethod($job, 'run'))->invoke($job, $argument);
	}

	private function person(string $id): Person {
		$person = new Person();
		$person->setId($id);
		$person->setAccount(basename($id) . '@' . parse_url($id, PHP_URL_HOST));

		return $person;
	}

	public function testTheFollowsEndAndTheJobIsDone(): void {
		$this->linked = ['https://spam.example/users/a', 'https://spam.example/users/b'];

		$this->runJob();

		$this->assertSame($this->linked, $this->ended);
		$this->assertSame(['later', 'remove'], $this->list, 'kept for a killed run, then taken off');
	}

	public function testAFullRunAsksForAnother(): void {
		$this->linked = array_map(
			static fn (int $n): string => 'https://spam.example/users/' . $n,
			range(1, HiddenServerFollows::ACCOUNTS_PER_RUN + 1)
		);

		$this->runJob();

		$this->assertCount(HiddenServerFollows::ACCOUNTS_PER_RUN, $this->ended);
		$this->assertSame(['later', 'add'], $this->list);
	}

	public function testAServerShownAgainKeepsWhatIsLeft(): void {
		$this->hidden = false;
		$this->linked = ['https://spam.example/users/a'];

		$this->runJob();

		$this->assertSame([], $this->ended);
		$this->assertSame(['later', 'remove'], $this->list);
	}

	/** Left alone, its rows would be found again by every run. */
	public function testTheFollowsWithAnUnknownAccountGoBothWays(): void {
		$gone = 'https://spam.example/users/gone';
		$this->linked = [$gone];
		$this->unknown = [$gone];

		$this->runJob();

		$this->assertSame([], $this->ended);
		$this->assertSame([[self::ALICE, $gone], [$gone, self::ALICE]], $this->forgotten);
	}

	/** A Bluesky follow is a record to take back; there is no inbox for an Undo. */
	public function testABlueskyFollowIsTakenBackOnBluesky(): void {
		$did = 'did:plc:abcdefghijklmnopqrstuvwx';
		$this->linked = ['https://bsky.app/profile/' . $did];

		$this->runJob();

		$this->assertSame([], $this->ended);
		$this->assertSame([$did . '@bsky.app'], $this->unfollowed);
	}

	public function testAFailureIsNotRetriedForEver(): void {
		$this->linked = ['https://spam.example/users/a'];
		$this->failing = true;

		$this->runJob();

		$this->assertSame(['later', 'remove'], $this->list);
	}

	public function testWithoutAnArgumentNothingHappens(): void {
		$this->runJob(null);
		$this->runJob(['actor' => self::ALICE]);

		$this->assertSame([], $this->list);
	}
}
