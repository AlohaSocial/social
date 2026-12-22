<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Integration\Federation;

use OCA\Social\Cron\HiddenServerFollows;
use OCA\Social\Db\ActorsRequest;
use OCA\Social\Db\CoreRequestBuilder;
use OCA\Social\Db\FollowsRequest;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Follow;
use OCA\Social\Service\DomainBlockService;
use OCA\Social\Service\SignatureService;
use OCP\BackgroundJob\IJobList;
use OCP\Server;

/** Follows between an account and a server it has hidden, against the real database. */
class HiddenServerFollowsTest extends InboxTestCase {
	private const HIDDEN = 'hidden.example';
	private const BOB = 'https://hidden.example/users/bob';
	private const DAVE = 'https://hidden.example/users/dave';
	private const CAROL = 'https://sub.hidden.example/users/carol';

	private Person $viewer;

	protected function hosts(): array {
		return [self::HIDDEN, 'sub.hidden.example'];
	}

	protected function setUp(): void {
		parent::setUp();
		$this->viewer = Server::get(ActorsRequest::class)->getFromUsername(self::LOCAL);
		$this->remoteActor(self::BOB, 'bob');
		$this->remoteActor(self::DAVE, 'dave');
		$this->remoteActor(self::CAROL, 'carol');
	}

	protected function tearDown(): void {
		$domains = Server::get(DomainBlockService::class);
		$domains->unblock($this->viewer, self::HIDDEN);
		Server::get(IJobList::class)->remove(HiddenServerFollows::class, $this->argument());
		Server::get(FollowsRequest::class)->deleteRelatedId($this->alice());
		$qb = $this->connection->getQueryBuilder();
		$qb->delete(CoreRequestBuilder::TABLE_REQUEST_QUEUE)
			->where($qb->expr()->eq('author', $qb->createNamedParameter($this->alice())));
		$qb->executeStatement();
		parent::tearDown();
	}

	/** @return array{actor: string, domain: string} */
	private function argument(): array {
		return ['actor' => $this->viewer->getId(), 'domain' => self::HIDDEN];
	}

	private function follow(string $actor, string $object, bool $accepted = true): void {
		$follow = new Follow();
		$follow->setId($actor . '#follows/' . md5($object));
		$follow->setActorId($actor);
		$follow->setObjectId($object);
		$follow->setFollowId($object . '/followers');
		$follow->setAccepted($accepted);
		$this->assertTrue(Server::get(FollowsRequest::class)->save($follow));
	}

	/** @return list<string> "follower > followed", sorted */
	private function follows(): array {
		$qb = $this->connection->getQueryBuilder();
		$qb->select('actor_id', 'object_id')->from(CoreRequestBuilder::TABLE_FOLLOWS)
			->where($qb->expr()->orX(
				$qb->expr()->eq('actor_id', $qb->createNamedParameter($this->alice())),
				$qb->expr()->eq('object_id', $qb->createNamedParameter($this->alice()))
			));
		$cursor = $qb->executeQuery();
		$rows = [];
		while ($row = $cursor->fetch()) {
			if ($row['actor_id'] !== $row['object_id']) {
				$rows[] = basename((string)$row['actor_id']) . ' > ' . basename((string)$row['object_id']);
			}
		}
		$cursor->closeCursor();
		sort($rows);

		return $rows;
	}

	/** @return list<string> "Type to inbox" of what waits for delivery, sorted */
	private function sent(): array {
		$qb = $this->connection->getQueryBuilder();
		$qb->select('activity', 'instance')->from(CoreRequestBuilder::TABLE_REQUEST_QUEUE)
			->where($qb->expr()->eq('author', $qb->createNamedParameter($this->alice())));
		$cursor = $qb->executeQuery();
		$rows = [];
		while ($row = $cursor->fetch()) {
			$rows[] = json_decode((string)$row['activity'], true)['type'] . ' to ' . json_decode((string)$row['instance'], true)['uri'];
		}
		$cursor->closeCursor();
		sort($rows);

		return $rows;
	}

	private function deliverFollowFrom(string $actor): void {
		$activity = $this->importService->importFromJson((string)json_encode([
			'@context' => 'https://www.w3.org/ns/activitystreams',
			'id' => $actor . '#follows/new',
			'type' => 'Follow',
			'actor' => $actor,
			'object' => $this->alice(),
		]));
		$activity->setOrigin((string)parse_url($actor, PHP_URL_HOST), SignatureService::ORIGIN_HEADER, time());
		$this->importService->parseIncomingRequest($activity);
	}

	public function testANewFollowFromAHiddenServerIsRefused(): void {
		Server::get(DomainBlockService::class)->block($this->viewer, self::HIDDEN);

		$this->deliverFollowFrom(self::BOB);
		$this->assertSame([], $this->follows());
		$this->assertSame(['Reject to ' . self::BOB . '/inbox'], $this->sent());

		$this->deliverFollowFrom(self::CAROL);
		$this->assertSame(['carol > @' . self::LOCAL], $this->follows(), 'a subdomain is another server');
	}

	public function testHidingAServerEndsTheFollowsInBothDirections(): void {
		$me = '@' . self::LOCAL;
		$this->follow($this->alice(), self::BOB);
		$this->follow(self::BOB, $this->alice());
		$this->follow(self::DAVE, $this->alice(), false);
		$this->follow(self::CAROL, $this->alice());

		Server::get(DomainBlockService::class)->block($this->viewer, self::HIDDEN);
		$this->assertTrue(Server::get(IJobList::class)->has(HiddenServerFollows::class, $this->argument()));

		$job = Server::get(HiddenServerFollows::class);
		(new \ReflectionMethod($job, 'run'))->invoke($job, $this->argument());

		$this->assertSame(['carol > ' . $me], $this->follows());
		$this->assertSame([
			'Reject to ' . self::BOB . '/inbox',
			'Reject to ' . self::DAVE . '/inbox',
			'Undo to ' . self::BOB . '/inbox',
		], $this->sent());
		$this->assertFalse(Server::get(IJobList::class)->has(HiddenServerFollows::class, $this->argument()));
	}
}
