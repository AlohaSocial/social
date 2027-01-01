<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Db\CacheDocumentsRequest;
use OCA\Social\Db\ScheduledStatusesRequest;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Exceptions\InvalidActionException;
use OCA\Social\Exceptions\ItemNotFoundException;
use OCA\Social\Exceptions\PostHeldException;
use OCA\Social\Exceptions\ScheduledIdempotencyConflictException;
use OCA\Social\Exceptions\StreamNotFoundException;
use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\Client\MediaAttachment;
use OCA\Social\Model\Client\ScheduledStatus;
use OCA\Social\Model\Client\Status;
use OCA\Social\Model\HeldPost;
use OCA\Social\Model\Post;
use OCA\Social\Service\AccountService;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\DocumentService;
use OCA\Social\Service\InstanceService;
use OCA\Social\Service\PostService;
use OCA\Social\Service\ScheduledStatusService;
use OCA\Social\Service\StatusAssemblyService;
use OCA\Social\Service\StreamService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Notification\IManager as INotificationManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A post that was scheduled must not be published now, must be published then,
 * and must be published the way an immediate post is.
 */
#[AllowMockObjectsWithoutExpectations]
class ScheduledStatusServiceTest extends TestCase {
	/** a Friday, 14:00 in whatever zone the test process runs in */
	private const NOW = 1757937600;
	private const ALICE = 'https://social.example/@alice';
	private const BOB = 'https://social.example/@bob';

	private ScheduledStatusesRequest|MockObject $scheduledRequest;
	private AccountService|Stub $accountService;
	private DocumentService|Stub $documentService;
	private StreamService|MockObject $streamService;
	private PostService|Stub $postService;
	private CacheDocumentsRequest|Stub $cacheDocumentsRequest;
	private ScheduledStatusService $service;

	private IUserManager&Stub $userManager;
	/** the row the service handed to save(), as save() saw it */
	private ?ScheduledStatus $saved = null;
	/** @var Post[] the posts createPost() was handed */
	private array $posts = [];
	/** @var array<string, Note> the posts there are, by id */
	private array $stored = [];
	/** @var list<array{user: string, object: string, subject: string, link: string}> what reached the bell */
	private array $told = [];
	/** @var list<string> the objects whose bell entry was withdrawn */
	private array $withdrawn = [];
	private int $now = self::NOW;

	protected function setUp(): void {
		$this->scheduledRequest = $this->createMock(ScheduledStatusesRequest::class);
		$this->accountService = $this->createStub(AccountService::class);
		$this->documentService = $this->createStub(DocumentService::class);
		$this->streamService = $this->createMock(StreamService::class);
		$this->postService = $this->createStub(PostService::class);
		$this->cacheDocumentsRequest = $this->createStub(CacheDocumentsRequest::class);

		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);

		$this->accountService->method('getDefaultPrivacy')->willReturn(Stream::TYPE_PUBLIC);

		// the real assembler over the same mocks: what a waiting request turns
		// back into is half of what this service does, and a mock of it would
		// assert that the service called something rather than that the post
		// came out right
		$assembly = new StatusAssemblyService(
			$this->documentService,
			$this->streamService,
			new NullLogger()
		);

		$this->service = new ScheduledStatusService(
			$this->scheduledRequest,
			$this->accountService,
			$this->documentService,
			$this->postService,
			$assembly,
			$this->createStub(IURLGenerator::class),
			$time,
			new NullLogger(),
			$this->userManager = $this->createStub(IUserManager::class),
			$this->streams(),
			$this->config(),
			$this->notifications()
		);
	}

	private function streams(): StreamRequest {
		$streams = $this->createStub(StreamRequest::class);
		$streams->method('getStreamById')->willReturnCallback(
			fn (string $id): Stream => $this->stored[$id] ?? throw new StreamNotFoundException('Stream not found')
		);

		return $streams;
	}

	private function config(): ConfigService {
		$config = $this->createStub(ConfigService::class);
		$config->method('getSocialUrl')->willReturn('https://social.example/');
		$minted = 0;
		$config->method('generateId')->willReturnCallback(static function (string $path) use (&$minted): string {
			return 'https://social.example/' . $path . '/' . ++$minted;
		});

		return $config;
	}

	private function notifications(): INotificationManager {
		$manager = $this->createStub(INotificationManager::class);
		$manager->method('createNotification')->willReturnCallback(function (): INotification {
			$notification = $this->createStub(INotification::class);
			$said = ['user' => '', 'object' => '', 'subject' => '', 'link' => ''];
			foreach (['setApp', 'setDateTime'] as $method) {
				$notification->method($method)->willReturn($notification);
			}
			$notification->method('setUser')->willReturnCallback(function (string $user) use ($notification, &$said): INotification {
				$said['user'] = $user;

				return $notification;
			});
			$notification->method('setObject')->willReturnCallback(function (string $type, string $id) use ($notification, &$said): INotification {
				$said['object'] = $type . ' ' . $id;

				return $notification;
			});
			$notification->method('setSubject')->willReturnCallback(function (string $subject, array $params) use ($notification, &$said): INotification {
				$said['subject'] = $subject;
				$said['link'] = $params['link'];

				return $notification;
			});
			$notification->method('getSubjectParameters')->willReturnCallback(static function () use (&$said): array {
				return $said;
			});

			return $notification;
		});
		$manager->method('notify')->willReturnCallback(function (INotification $notification): void {
			$this->told[] = $notification->getSubjectParameters();
		});
		$manager->method('markProcessed')->willReturnCallback(function (INotification $notification): void {
			$this->withdrawn[] = $notification->getSubjectParameters()['object'];
		});

		return $manager;
	}

	private function alice(): Person {
		$actor = new Person();
		$actor->setId(self::ALICE);
		$actor->setUserId('alice');
		$actor->setPreferredUsername('alice');

		return $actor;
	}

	/** @param array<string, mixed> $data */
	private function aStatus(array $data): Status {
		return (new Status())->import($data);
	}

	/** An ISO 8601 instant, the way a Mastodon client sends one. */
	private function iso(int $timestamp): string {
		return gmdate('Y-m-d\TH:i:s', $timestamp) . '.000Z';
	}

	/**
	 * Records the row the service stores, and stamps it with an id the way the
	 * real `save()` does — the id is the one the API hands the client.
	 */
	private function captureSave(): void {
		$this->scheduledRequest->method('save')
			->willReturnCallback(function (ScheduledStatus $scheduled): int {
				$this->saved = $scheduled;
				$scheduled->setId(42);

				return 42;
			});
	}

	// ---------------------------------------------------------------- parsing

	public function testARequestWithoutScheduledAtIsNotAScheduledPost(): void {
		$this->assertSame(0, $this->service->requestedTime(['status' => 'hi']));
		$this->assertSame(0, $this->service->requestedTime(['scheduled_at' => null]));
		$this->assertSame(0, $this->service->requestedTime(['scheduled_at' => '  ']));
	}

	public function testScheduledAtIsReadAsTheIso8601AClientSends(): void {
		$when = self::NOW + 86400;

		$this->assertSame($when, $this->service->requestedTime(['scheduled_at' => $this->iso($when)]));
	}

	/**
	 * Silently treating an unparseable date as "post now" is the defect this
	 * whole feature exists to fix, one layer down.
	 */
	public function testAScheduledAtThatIsNotADateIsRefusedRatherThanPostedNow(): void {
		$this->expectException(InvalidActionException::class);

		$this->service->requestedTime(['scheduled_at' => 'next tuesday-ish']);
	}

	public function testAScheduledAtThatIsNotEvenScalarIsRefused(): void {
		$this->expectException(InvalidActionException::class);

		$this->service->requestedTime(['scheduled_at' => ['2030-01-01']]);
	}

	public function testAKeyedRequestReplaysBeforeCheckingTheLeadTimeOrCapacity(): void {
		$when = self::NOW + 60;
		$row = (new ScheduledStatus())->setActorId(self::ALICE)->setId(42)->setScheduledAt($when)->setParams(['text' => 'later']);
		$this->scheduledRequest->expects($this->once())->method('getByIdempotencyKey')
			->with(self::ALICE, 'key', $this->isString(), self::NOW)->willReturn($row);
		$this->scheduledRequest->expects($this->never())->method('countByActor');
		$this->scheduledRequest->expects($this->never())->method('save');
		$this->scheduledRequest->expects($this->never())->method('saveIdempotently');
		$data = ['status' => 'later', 'scheduled_at' => $this->iso($when)];
		$this->assertSame($row, $this->service->schedule($this->alice(), $this->aStatus($data), $data, 'key'));
	}

	public function testAKeyedRequestUsesAtomicStorageAndObjectKeyOrderDoesNotChangeTheDigest(): void {
		$data = ['status' => 'later', 'scheduled_at' => $this->iso(self::NOW + 86400), 'unknown' => ['a' => 1, 'b' => 2]];
		$reordered = ['unknown' => ['b' => 2, 'a' => 1], 'scheduled_at' => $data['scheduled_at'], 'status' => 'later'];
		$row = null;
		$digest = '';
		$this->scheduledRequest->expects($this->exactly(2))->method('getByIdempotencyKey')
			->willReturnCallback(function (string $actor, string $key, string $hash, int $now) use (&$row, &$digest): ?ScheduledStatus {
				$this->assertSame(self::ALICE, $actor);
				$this->assertSame('key', $key);
				$this->assertSame(self::NOW, $now);
				if ($row !== null) {
					$this->assertSame($digest, $hash);
				}
				return $row;
			});
		$this->scheduledRequest->expects($this->once())->method('saveIdempotently')
			->willReturnCallback(function (ScheduledStatus $scheduled, string $key, string $hash, int $now) use (&$row, &$digest): ScheduledStatus {
				$this->assertSame('key', $key);
				$this->assertSame(self::NOW, $now);
				$this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $hash);
				$digest = $hash;
				$row = $scheduled->setId(42);
				return $row;
			});
		$this->scheduledRequest->expects($this->never())->method('save');
		$first = $this->service->schedule($this->alice(), $this->aStatus($data), $data, 'key');
		$this->assertSame($first, $this->service->schedule($this->alice(), $this->aStatus($reordered), $reordered, 'key'));
	}

	public function testListOrderChangesTheRequestDigest(): void {
		$when = $this->iso(self::NOW + 60);
		$hashes = [];
		$row = (new ScheduledStatus())->setId(42)->setActorId(self::ALICE);
		$this->scheduledRequest->expects($this->exactly(2))->method('getByIdempotencyKey')
			->willReturnCallback(static function (string $actor, string $key, string $hash) use (&$hashes, $row): ScheduledStatus {
				$hashes[] = $hash;
				return $row;
			});
		foreach ([[1, 2], [2, 1]] as $ids) {
			$data = ['status' => 'later', 'scheduled_at' => $when, 'media_ids' => $ids];
			$this->service->schedule($this->alice(), $this->aStatus($data), $data, 'key');
		}
		$this->assertNotSame($hashes[0], $hashes[1]);
	}

	public function testAConcurrentReplayThatFilledTheLastSlotReturnsTheWinner(): void {
		$when = self::NOW + 86400;
		$row = (new ScheduledStatus())->setId(42)->setActorId(self::ALICE)->setScheduledAt($when);
		$this->scheduledRequest->expects($this->exactly(2))->method('getByIdempotencyKey')->willReturn(null, $row);
		$this->scheduledRequest->method('countByActor')->willReturn(ScheduledStatusService::MAX_PENDING);
		$this->scheduledRequest->expects($this->never())->method('saveIdempotently');
		$data = ['status' => 'later', 'scheduled_at' => $this->iso($when)];
		$this->assertSame($row, $this->service->schedule($this->alice(), $this->aStatus($data), $data, 'key'));
	}

	public function testAConflictingRequestIsNeverStored(): void {
		$this->scheduledRequest->expects($this->once())->method('getByIdempotencyKey')
			->willThrowException(new ScheduledIdempotencyConflictException('different request'));
		$this->scheduledRequest->expects($this->never())->method('save');
		$this->scheduledRequest->expects($this->never())->method('saveIdempotently');
		$this->expectException(ScheduledIdempotencyConflictException::class);
		$data = ['status' => 'later', 'scheduled_at' => $this->iso(self::NOW + 60)];
		$this->service->schedule($this->alice(), $this->aStatus($data), $data, 'key');
	}

	public function testAConcurrentConflictingScheduleDoesNotChangeTheUploadsVisibility(): void {
		$this->scheduledRequest->expects($this->once())->method('getByIdempotencyKey')->willReturn(null);
		$this->scheduledRequest->expects($this->once())->method('saveIdempotently')
			->willThrowException(new ScheduledIdempotencyConflictException('different request'));
		$attachment = (new MediaAttachment())->setId('7');
		$resolved = [];
		$this->documentService->method('mediaAttachmentsForEdit')->willReturnCallback(
			static function (array $ids, string $account, string $visibility, bool $scopeVisibility = true) use (&$resolved, $attachment): array {
				$resolved = [$ids, $account, $visibility, $scopeVisibility];
				return [$attachment];
			}
		);
		$data = ['status' => 'later', 'visibility' => 'public', 'media_ids' => ['7'], 'scheduled_at' => $this->iso(self::NOW + 86400)];
		try {
			$this->service->schedule($this->alice(), $this->aStatus($data), $data, 'key');
			$this->fail('The conflicting request was accepted');
		} catch (ScheduledIdempotencyConflictException $e) {
			$this->assertSame('different request', $e->getMessage());
		}
		$this->assertSame([[7], 'alice', Stream::TYPE_PUBLIC, false], $resolved);
	}

	// ------------------------------------------------------------ the 5-minute rule

	public function testAPostDueSoonerThanFiveMinutesIsRefused(): void {
		$this->scheduledRequest->expects($this->never())->method('save');
		$this->expectException(InvalidActionException::class);
		$this->expectExceptionMessage('at least 5 minutes in the future');

		$this->service->schedule(
			$this->alice(),
			$this->aStatus(['status' => 'hi']),
			['scheduled_at' => $this->iso(self::NOW + ScheduledStatusService::MIN_LEAD_TIME - 1)]
		);
	}

	public function testAPostDueInExactlyFiveMinutesIsAccepted(): void {
		$this->captureSave();
		$when = self::NOW + ScheduledStatusService::MIN_LEAD_TIME;

		$scheduled = $this->service->schedule(
			$this->alice(), $this->aStatus(['status' => 'hi']), ['scheduled_at' => $this->iso($when)]
		);

		$this->assertSame($when, $scheduled->getScheduledAt());
		$this->assertSame(42, $scheduled->getId());
		$this->assertSame($when, $this->saved->getScheduledAt());
	}

	public function testAPostDueInThePastIsRefused(): void {
		$this->expectException(InvalidActionException::class);

		$this->service->schedule(
			$this->alice(), $this->aStatus(['status' => 'hi']),
			['scheduled_at' => $this->iso(self::NOW - 86400)]
		);
	}

	// ------------------------------------------------------------------- caps

	public function testAnAccountAtTheTotalCapCannotScheduleAnother(): void {
		$this->scheduledRequest->method('countByActor')
			->willReturn(ScheduledStatusService::MAX_PENDING);
		$this->scheduledRequest->expects($this->never())->method('save');
		$this->expectException(InvalidActionException::class);
		$this->expectExceptionMessage('300 scheduled statuses');

		$this->service->schedule(
			$this->alice(), $this->aStatus(['status' => 'hi']),
			['scheduled_at' => $this->iso(self::NOW + 86400)]
		);
	}

	public function testAnAccountOneBelowTheTotalCapStillCanScheduleAnother(): void {
		$this->scheduledRequest->method('countByActor')
			->willReturn(ScheduledStatusService::MAX_PENDING - 1);
		$this->captureSave();

		$scheduled = $this->service->schedule(
			$this->alice(), $this->aStatus(['status' => 'hi']),
			['scheduled_at' => $this->iso(self::NOW + 86400)]
		);

		$this->assertSame(42, $scheduled->getId());
	}

	public function testAnAccountAtTheDailyCapCannotScheduleAnotherForThatDay(): void {
		$this->scheduledRequest->method('countByActorBetween')
			->willReturn(ScheduledStatusService::MAX_PENDING_PER_DAY);
		$this->scheduledRequest->expects($this->never())->method('save');
		$this->expectException(InvalidActionException::class);
		$this->expectExceptionMessage('25 statuses scheduled for that day');

		$this->service->schedule(
			$this->alice(), $this->aStatus(['status' => 'hi']),
			['scheduled_at' => $this->iso(self::NOW + 86400)]
		);
	}

	/**
	 * The cap is per day, so the window it counts over has to be the day the
	 * post is being scheduled *for* — counting the whole table, or today,
	 * refuses posts that are nowhere near a full day.
	 */
	public function testTheDailyCapCountsTheDayThePostIsScheduledFor(): void {
		$when = self::NOW + 3 * 86400;
		$window = [];
		$this->scheduledRequest->method('countByActorBetween')
			->willReturnCallback(function (string $actorId, int $from, int $until) use (&$window): int {
				$window = [$actorId, $from, $until];

				return 0;
			});
		$this->captureSave();

		$this->service->schedule(
			$this->alice(), $this->aStatus(['status' => 'hi']), ['scheduled_at' => $this->iso($when)]
		);

		$this->assertSame(self::ALICE, $window[0]);
		$this->assertSame((int)strtotime('today', $when), $window[1]);
		$this->assertSame((int)strtotime('tomorrow', $when), $window[2]);
		$this->assertLessThanOrEqual($when, $window[1]);
		$this->assertGreaterThan($when, $window[2]);
		$this->assertSame(86400, $window[2] - $window[1]);
	}

	// ------------------------------------------------------- what gets stored

	public function testTheStoredParamsAreTheRequestMastodonEchoesBack(): void {
		$this->captureSave();
		$when = self::NOW + 86400;

		$this->service->schedule(
			$this->alice(),
			$this->aStatus([
				'status' => 'hello #fediverse',
				'visibility' => 'unlisted',
				'spoiler_text' => 'cw',
				'sensitive' => true,
				'media_ids' => ['7', '8'],
				'in_reply_to_id' => '99',
				'quote_id' => '5',
				'language' => 'de',
			]),
			['scheduled_at' => $this->iso($when)]
		);

		$params = $this->saved->getParams();
		// the body is `status` on the way in and `text` in a ScheduledStatus
		$this->assertSame('hello #fediverse', $params['text']);
		$this->assertSame(['7', '8'], $params['media_ids']);
		$this->assertSame('unlisted', $params['visibility']);
		$this->assertSame('cw', $params['spoiler_text']);
		$this->assertTrue($params['sensitive']);
		$this->assertSame('99', $params['in_reply_to_id']);
		$this->assertSame('5', $params['quoted_status_id']);
		$this->assertSame('de', $params['language']);
		$this->assertNull($params['poll']);
	}

	/** A Mastodon 4.5 client's `quoted_status_id` waits with the post too. */
	public function testAScheduledQuoteFromAMastodonClientIsKept(): void {
		$this->captureSave();

		$this->service->schedule(
			$this->alice(),
			$this->aStatus(['status' => 'later', 'quoted_status_id' => '5']),
			['scheduled_at' => $this->iso(self::NOW + 86400)]
		);

		$this->assertSame('5', $this->saved->getParams()['quoted_status_id']);
	}

	/**
	 * The account's default is read now, so that changing it later cannot
	 * widen — or narrow — the audience of a post that is already waiting.
	 */
	public function testAnAbsentVisibilityIsResolvedToTheAccountDefaultAndStored(): void {
		$this->captureSave();

		$this->service->schedule(
			$this->alice(), $this->aStatus(['status' => 'hi']),
			['scheduled_at' => $this->iso(self::NOW + 86400)]
		);

		$this->assertSame(Stream::TYPE_PUBLIC, $this->saved->getParams()['visibility']);
	}

	public function testAVisibilityThisAppDoesNotPostWithIsRefused(): void {
		$this->scheduledRequest->expects($this->never())->method('save');
		$this->expectException(InvalidActionException::class);

		$this->service->schedule(
			$this->alice(), $this->aStatus(['status' => 'hi', 'visibility' => 'secret']),
			['scheduled_at' => $this->iso(self::NOW + 86400)]
		);
	}

	/**
	 * `params.scheduled_at` would be the stale half of two copies of the same
	 * fact the moment the post is moved.
	 */
	public function testTheStoredParamsDoNotCarryASecondCopyOfTheTime(): void {
		$this->captureSave();

		$this->service->schedule(
			$this->alice(), $this->aStatus(['status' => 'hi']),
			['scheduled_at' => $this->iso(self::NOW + 86400)]
		);

		$this->assertArrayHasKey('scheduled_at', $this->saved->getParams());
		$this->assertNull($this->saved->getParams()['scheduled_at']);
	}

	public function testNothingTheClientSmuggledInIsStored(): void {
		$this->captureSave();

		$this->service->schedule(
			$this->alice(), $this->aStatus(['status' => 'hi']),
			['scheduled_at' => $this->iso(self::NOW + 86400), 'payload' => 'anything']
		);

		$this->assertArrayNotHasKey('payload', $this->saved->getParams());
	}

	// -------------------------------- refusals brought forward from publishing

	public function testAPostTooLongToEverBePublishedIsRefusedNow(): void {
		$this->scheduledRequest->expects($this->never())->method('save');
		$this->expectException(InvalidActionException::class);
		$this->expectExceptionMessage('may not be longer than');

		$this->service->schedule(
			$this->alice(),
			$this->aStatus(['status' => str_repeat('a', InstanceService::MAX_CHARACTERS + 1)]),
			['scheduled_at' => $this->iso(self::NOW + 86400)]
		);
	}

	public function testTheSpoilerCountsTowardsTheSameLengthBudget(): void {
		$this->expectException(InvalidActionException::class);

		$this->service->schedule(
			$this->alice(),
			$this->aStatus([
				'status' => str_repeat('a', InstanceService::MAX_CHARACTERS),
				'spoiler_text' => 'x',
			]),
			['scheduled_at' => $this->iso(self::NOW + 86400)]
		);
	}

	/**
	 * `createPost()` would refuse this, and the cron answers nothing at all:
	 * from a scheduled post it would be a silent drop weeks after the author
	 * was told yes.
	 */
	public function testAPollWithTooFewUsableOptionsIsRefusedNow(): void {
		$this->scheduledRequest->expects($this->never())->method('save');
		$this->expectException(InvalidActionException::class);
		$this->expectExceptionMessage('at least two options');

		$this->service->schedule(
			$this->alice(),
			$this->aStatus(['status' => 'pick one', 'poll' => ['options' => ['yes', '  ']]]),
			['scheduled_at' => $this->iso(self::NOW + 86400)]
		);
	}

	public function testAPollWithMoreOptionsThanAdvertisedIsRefusedNow(): void {
		$this->scheduledRequest->expects($this->never())->method('save');
		$this->expectException(InvalidActionException::class);
		$this->expectExceptionMessage('at most');

		$this->service->schedule(
			$this->alice(),
			$this->aStatus(['status' => 'pick one', 'poll' => ['options' => ['a', 'b', 'c', 'd', 'e']]]),
			['scheduled_at' => $this->iso(self::NOW + 86400)]
		);
	}

	public function testAUsablePollIsScheduled(): void {
		$this->captureSave();

		$this->service->schedule(
			$this->alice(),
			$this->aStatus(['status' => 'pick one', 'poll' => ['options' => ['yes', 'no']]]),
			['scheduled_at' => $this->iso(self::NOW + 86400)]
		);

		$this->assertSame(['yes', 'no'], $this->saved->getParams()['poll']['options']);
	}

	// --------------------------------------------------------------- read/edit

	public function testEveryReadIsScopedToTheAccountThatAsked(): void {
		$asked = [];
		$this->scheduledRequest->method('getById')
			->willReturnCallback(function (int $id, string $actorId) use (&$asked): ScheduledStatus {
				$asked[] = [$id, $actorId];

				return (new ScheduledStatus())->setId($id);
			});
		$this->scheduledRequest->method('getByActor')
			->willReturnCallback(function (string $actorId) use (&$asked): array {
				$asked[] = ['all', $actorId];

				return [];
			});

		$this->service->getOne($this->alice(), 7);
		$this->service->getAll($this->alice());

		$this->assertSame([[7, self::ALICE], ['all', self::ALICE]], $asked);
	}

	public function testDeletingSomethingThatIsNotYoursIsANotFound(): void {
		$this->scheduledRequest->method('delete')->willReturn(false);
		$this->expectException(ItemNotFoundException::class);

		$this->service->delete($this->alice(), 7);
	}

	public function testDeletingIsScopedToTheAccountThatAsked(): void {
		$asked = [];
		$this->scheduledRequest->method('delete')
			->willReturnCallback(function (int $id, string $actorId) use (&$asked): bool {
				$asked = [$id, $actorId];

				return true;
			});

		$this->service->delete($this->alice(), 7);

		$this->assertSame([7, self::ALICE], $asked);
	}

	public function testReschedulingSomethingThatIsNotYoursChangesNothing(): void {
		$this->scheduledRequest->method('getById')
			->willThrowException(new ItemNotFoundException('Record not found'));
		$this->scheduledRequest->expects($this->never())->method('reschedule');
		$this->expectException(ItemNotFoundException::class);

		$this->service->reschedule(
			$this->alice(), 7, ['scheduled_at' => $this->iso(self::NOW + 86400)]
		);
	}

	public function testReschedulingObeysTheFiveMinuteRuleToo(): void {
		$this->scheduledRequest->expects($this->never())->method('reschedule');
		$this->expectException(InvalidActionException::class);

		$this->service->reschedule(
			$this->alice(), 7, ['scheduled_at' => $this->iso(self::NOW + 60)]
		);
	}

	public function testReschedulingWithoutATimeIsRefused(): void {
		$this->scheduledRequest->expects($this->never())->method('reschedule');
		$this->expectException(InvalidActionException::class);

		$this->service->reschedule($this->alice(), 7, []);
	}

	public function testMovingAPostWithinItsOwnDayIsNotCountedAgainstThatDay(): void {
		$when = self::NOW + 86400;
		$this->scheduledRequest->method('getById')
			->willReturn((new ScheduledStatus())->setId(7)->setScheduledAt($when));
		// an account at the cap would otherwise be unable to move any of that
		// day's posts by an hour, because the post counts against itself
		$this->scheduledRequest->method('countByActorBetween')
			->willReturn(ScheduledStatusService::MAX_PENDING_PER_DAY);
		$moved = [];
		$this->scheduledRequest->method('reschedule')
			->willReturnCallback(function (int $id, string $actorId, int $at) use (&$moved): void {
				$moved = [$id, $actorId, $at];
			});

		$scheduled = $this->service->reschedule(
			$this->alice(), 7, ['scheduled_at' => $this->iso($when + 3600)]
		);

		$this->assertSame([7, self::ALICE, $when + 3600], $moved);
		$this->assertSame($when + 3600, $scheduled->getScheduledAt());
	}

	public function testMovingAPostIntoAFullDayIsRefused(): void {
		$this->scheduledRequest->method('getById')
			->willReturn((new ScheduledStatus())->setId(7)->setScheduledAt(self::NOW + 86400));
		$this->scheduledRequest->method('countByActorBetween')
			->willReturn(ScheduledStatusService::MAX_PENDING_PER_DAY);
		$this->scheduledRequest->expects($this->never())->method('reschedule');
		$this->expectException(InvalidActionException::class);

		$this->service->reschedule(
			$this->alice(), 7, ['scheduled_at' => $this->iso(self::NOW + 5 * 86400)]
		);
	}

	// ----------------------------------------------------------- publishing

	/** @param array<string, mixed> $params */
	private function waiting(int $id, array $params, string $actorId = self::ALICE): ScheduledStatus {
		return (new ScheduledStatus())->setId($id)->setActorId($actorId)->setParams($params);
	}

	private function expectActorLookup(): void {
		$this->accountService->method('getFromId')
			->willReturnCallback(function (string $id): Person {
				$actor = new Person();
				$actor->setId($id);
				$actor->setPreferredUsername(($id === self::BOB) ? 'bob' : 'alice');

				return $actor;
			});
	}

	private function capturePosts(): void {
		$this->postService->method('createPost')
			->willReturnCallback(function (Post $post): ?ACore {
				$this->posts[] = $post;

				return null;
			});
	}

	public function testOnlyWhatIsDueIsPublished(): void {
		$asked = [];
		$this->scheduledRequest->method('getDue')
			->willReturnCallback(function (int $now, int $limit) use (&$asked): array {
				$asked = [$now, $limit];

				return [];
			});

		$this->assertSame(0, $this->service->publishDue());
		$this->assertSame([self::NOW, ScheduledStatusService::PUBLISH_PER_RUN], $asked);
	}

	/**
	 * A disabled user's waiting posts are held, not published and not
	 * dropped, and their account is left out of the next read so their posts
	 * do not take everybody else's place in the window.
	 */
	public function testTheWaitingPostsOfADisabledUserAreHeld(): void {
		$this->accountService->method('getFromId')->willReturnCallback(function (string $id): Person {
			$actor = new Person();
			$actor->setId($id);
			$actor->setUserId(($id === self::BOB) ? 'bob' : 'alice');
			$actor->setPreferredUsername(($id === self::BOB) ? 'bob' : 'alice');

			return $actor;
		});
		$disabled = $this->createStub(IUser::class);
		$disabled->method('isEnabled')->willReturn(false);
		$enabled = $this->createStub(IUser::class);
		$enabled->method('isEnabled')->willReturn(true);
		$this->userManager->method('get')->willReturnCallback(
			static fn (string $uid): IUser => ($uid === 'alice') ? $disabled : $enabled
		);
		$this->capturePosts();

		$reads = [];
		$this->scheduledRequest->method('getDue')->willReturnCallback(
			function (int $now, int $limit, array $except) use (&$reads): array {
				$reads[] = $except;

				return ($except === [])
					? [$this->waiting(1, ['text' => 'a'], self::ALICE), $this->waiting(2, ['text' => 'b'], self::ALICE)]
					: [$this->waiting(3, ['text' => 'from bob'], self::BOB)];
			}
		);
		$claimed = [];
		$this->scheduledRequest->method('claim')->willReturnCallback(function (int $id) use (&$claimed): bool {
			$claimed[] = $id;

			return true;
		});

		$this->assertSame(1, $this->service->publishDue());

		$this->assertSame([3], $claimed, 'the disabled user\'s posts stay in the table');
		$this->assertSame([[], [self::ALICE]], $reads, 'read again without the held account, once');
		$this->assertSame('from bob', $this->posts[0]->getContent());
	}

	public function testADuePostIsPublishedThroughTheSamePathAnImmediatePostTakes(): void {
		$this->expectActorLookup();
		$this->capturePosts();
		$this->scheduledRequest->method('getDue')->willReturn([
			$this->waiting(1, [
				'text' => 'later, world',
				'visibility' => 'unlisted',
				'spoiler_text' => 'cw',
				'sensitive' => true,
				'language' => 'de',
				'quoted_status_id' => '5',
			]),
		]);
		$this->scheduledRequest->method('claim')->willReturn(true);

		$this->assertSame(1, $this->service->publishDue());

		$this->assertCount(1, $this->posts);
		$this->assertSame('later, world', $this->posts[0]->getContent());
		$this->assertSame(self::ALICE, $this->posts[0]->getActor()->getId());
		$this->assertSame(Stream::TYPE_UNLISTED, $this->posts[0]->getType());
		$this->assertSame('cw', $this->posts[0]->getSpoilerText());
		$this->assertTrue($this->posts[0]->isSensitive());
		$this->assertSame('de', $this->posts[0]->getLanguage());
		$this->assertSame('5', $this->posts[0]->getQuotedId());
		$this->assertSame(Post::REVIEW_EXEMPT, $this->posts[0]->getReview(), 'reviewed when it was scheduled, not again now');
	}

	// ----------------------------------------------------------------- review

	/** Reviewed when it is scheduled, as the post it will be, with its time. */
	public function testAPostIsReviewedWhenItIsScheduled(): void {
		$this->captureSave();
		$when = self::NOW + 3600;
		$asked = [];
		$this->postService->method('review')
			->willReturnCallback(function (Post $post, string $inReplyTo = '', int $scheduledAt = 0) use (&$asked): void {
				$asked[] = [$post->getContent(), $post->getType(), $post->getReview(), $scheduledAt];
			});

		$this->service->schedule($this->alice(), $this->aStatus(['status' => 'next hour', 'visibility' => 'unlisted']), ['scheduled_at' => $this->iso($when)]);

		$this->assertSame([['next hour', Stream::TYPE_UNLISTED, Post::REVIEW_HOLD, $when]], $asked);
		$this->assertNotNull($this->saved);
	}

	/** A post a rule holds is not scheduled: it waits for a moderator, and its author is told now. */
	public function testAPostARuleHoldsWhenItIsScheduledIsNotStored(): void {
		$this->postService->method('review')->willThrowException(new PostHeldException(HeldPost::REASON_FIRST_POST, new HeldPost()));
		$this->scheduledRequest->expects($this->never())->method('save');

		$this->expectException(PostHeldException::class);
		$this->service->schedule($this->alice(), $this->aStatus(['status' => 'hi']), ['scheduled_at' => $this->iso(self::NOW + 3600)]);
	}

	public function testAnApprovedPostIsScheduledForTheTimeItWasHeldWith(): void {
		$this->captureSave();
		$when = self::NOW + 86400;

		$this->assertTrue($this->service->scheduleApproved($this->alice(), ['text' => 'tomorrow', 'scheduled_at' => $when], $when));

		$this->assertSame($when, $this->saved->getScheduledAt());
		$this->assertSame(self::ALICE, $this->saved->getActorId());
		$this->assertSame('tomorrow', $this->saved->paramText());
	}

	/** @return array<string, array{int}> */
	public static function timesTooCloseToSchedule(): array {
		return [
			'passed while it waited' => [self::NOW - 60],
			'closer than five minutes' => [self::NOW + ScheduledStatusService::MIN_LEAD_TIME - 1],
			'never scheduled' => [0],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('timesTooCloseToSchedule')]
	public function testAnApprovedPostWhoseTimeIsTooCloseIsLeftToBePublishedNow(int $when): void {
		$this->scheduledRequest->expects($this->never())->method('save');

		$this->assertFalse($this->service->scheduleApproved($this->alice(), ['text' => 'now'], $when));
	}

	public function testAPostIsClaimedBeforeItIsPublished(): void {
		$this->expectActorLookup();
		$order = [];
		$this->scheduledRequest->method('getDue')->willReturn([$this->waiting(1, ['text' => 'x'])]);
		$this->scheduledRequest->method('claim')
			->willReturnCallback(function (int $id) use (&$order): bool {
				$order[] = 'claim:' . $id;

				return true;
			});
		$this->postService->method('createPost')
			->willReturnCallback(function (Post $post) use (&$order): ?ACore {
				$order[] = 'post';

				return null;
			});

		$this->service->publishDue();

		$this->assertSame(['claim:1', 'post'], $order);
	}

	/**
	 * Two cron workers can read the same due row. Only the one whose claim
	 * changed the row may publish it, or the post is federated twice — and a
	 * duplicate post cannot be taken back.
	 */
	public function testARowAnotherWorkerClaimedIsNotPublishedAgain(): void {
		$this->expectActorLookup();
		$this->capturePosts();
		$this->scheduledRequest->method('getDue')->willReturn([
			$this->waiting(1, ['text' => 'mine']),
			$this->waiting(2, ['text' => 'theirs']),
		]);
		$this->scheduledRequest->method('claim')
			->willReturnCallback(static fn (int $id): bool => $id === 1);

		$this->assertSame(1, $this->service->publishDue());

		$this->assertSame(['mine'], array_map(static fn (Post $p): string => $p->getContent(), $this->posts));
	}

	public function testOnePostThatCannotBePublishedCostsOnlyThatPost(): void {
		$this->expectActorLookup();
		$this->scheduledRequest->method('getDue')->willReturn([
			$this->waiting(1, ['text' => 'boom']),
			$this->waiting(2, ['text' => 'fine']),
		]);
		$this->scheduledRequest->method('claim')->willReturn(true);
		$published = [];
		$this->postService->method('createPost')
			->willReturnCallback(function (Post $post) use (&$published): ?ACore {
				if ($post->getContent() === 'boom') {
					throw new \RuntimeException('the account is suspended');
				}
				$published[] = $post->getContent();

				return null;
			});

		$this->assertSame(1, $this->service->publishDue());

		$this->assertSame(['fine'], $published);
	}

	public function testAttachmentsAreResolvedForTheAudienceThePostGoesOutTo(): void {
		$this->expectActorLookup();
		$this->capturePosts();
		$attachment = (new MediaAttachment())->setId('7');
		$asked = [];
		$this->documentService->method('mediaAttachmentsForEdit')
			->willReturnCallback(function (array $ids, string $account, string $visibility, bool $scopeVisibility = true) use (&$asked, $attachment): array {
				$asked = [$ids, $account, $visibility, $scopeVisibility];

				return [$attachment];
			});
		$this->scheduledRequest->method('getDue')->willReturn([
			$this->waiting(1, ['text' => 'look', 'media_ids' => ['7'], 'visibility' => 'public']),
		]);
		$this->scheduledRequest->method('claim')->willReturn(true);

		$this->service->publishDue();

		$this->assertSame([[7], 'alice', Stream::TYPE_PUBLIC, true], $asked);
		$this->assertSame([$attachment], $this->posts[0]->getMedias());
	}

	public function testAReplyIsPublishedAgainstThePostItAnswers(): void {
		$this->expectActorLookup();
		$this->capturePosts();
		$note = new Note();
		$note->setId('https://social.example/@bob/1');
		$this->streamService->method('getStreamByNid')->with(99)->willReturn($note);
		$this->scheduledRequest->method('getDue')->willReturn([
			$this->waiting(1, ['text' => 'agreed', 'in_reply_to_id' => '99']),
		]);
		$this->scheduledRequest->method('claim')->willReturn(true);

		$this->service->publishDue();

		$this->assertSame('https://social.example/@bob/1', $this->posts[0]->getReplyTo());
	}

	/**
	 * The post being answered had until the scheduled time to be deleted, and
	 * without it nothing says how wide the reply may go: a reply to a direct
	 * message would otherwise go out to the author's default audience.
	 */
	public function testAReplyToAPostThatWasDeletedMeanwhileIsNotPublished(): void {
		$this->expectActorLookup();
		$this->capturePosts();
		$this->streamService->method('getStreamByNid')
			->willThrowException(new StreamNotFoundException('gone'));
		$this->scheduledRequest->method('getDue')->willReturn([
			$this->waiting(1, ['text' => 'agreed', 'in_reply_to_id' => '99']),
		]);
		$this->scheduledRequest->method('claim')->willReturn(true);

		$this->assertSame(0, $this->service->publishDue());

		$this->assertSame([], $this->posts);
	}

	public function testEachPostIsPublishedAsItsOwnAuthor(): void {
		$this->expectActorLookup();
		$this->capturePosts();
		$this->scheduledRequest->method('getDue')->willReturn([
			$this->waiting(1, ['text' => 'a'], self::ALICE),
			$this->waiting(2, ['text' => 'b'], self::BOB),
		]);
		$this->scheduledRequest->method('claim')->willReturn(true);

		$this->service->publishDue();

		$this->assertSame(
			[self::ALICE, self::BOB],
			array_map(static fn (Post $p): string => $p->getActor()->getId(), $this->posts)
		);
	}

	// ---------------------------------------------------- attempts that fail

	/**
	 * One row as the table keeps it, behind the statements the service sends:
	 * what is due, whether a claim takes it, and where a failure leaves it.
	 */
	private function table(ScheduledStatus $row, int $retryAt = 0): \ArrayObject {
		$table = new \ArrayObject(['row' => $row, 'retry_at' => $retryAt]);
		$this->scheduledRequest->method('getDue')->willReturnCallback(
			static fn (int $now): array => ($table['row'] !== null && !$table['row']->isFailed() && $table['retry_at'] <= $now)
				? [clone $table['row']] : []
		);
		$this->scheduledRequest->method('getById')->willReturnCallback(
			static fn (): ScheduledStatus => clone $table['row']
		);
		$this->scheduledRequest->method('claim')->willReturnCallback(
			static function (int $id, string $postId, int $attempts, int $now, int $until) use ($table): bool {
				if ($table['row']->isFailed() || $table['row']->getAttempts() !== $attempts || $table['retry_at'] > $now) {
					return false;
				}
				$table['row']->setState(ScheduledStatus::STATE_PUBLISHING)->setAttempts($attempts + 1)->setPostId($postId);
				$table['retry_at'] = $until;

				return true;
			}
		);
		$this->scheduledRequest->method('claimFailed')->willReturnCallback(
			static function (int $id, string $postId, int $until) use ($table): bool {
				if (!$table['row']->isFailed()) {
					return false;
				}
				$table['row']->setState(ScheduledStatus::STATE_PUBLISHING)->setAttempts(1)->setPostId($postId);
				$table['retry_at'] = $until;

				return true;
			}
		);
		$this->scheduledRequest->method('release')->willReturnCallback(
			static function (int $id, int $attempts, int $retryAt) use ($table): void {
				$table['row']->setState(ScheduledStatus::STATE_SCHEDULED);
				$table['retry_at'] = $retryAt;
			}
		);
		$this->scheduledRequest->method('fail')->willReturnCallback(
			static function () use ($table): bool {
				$table['row']->setState(ScheduledStatus::STATE_FAILED);
				$table['retry_at'] = 0;

				return true;
			}
		);
		$this->scheduledRequest->method('finish')->willReturnCallback(static function () use ($table): void {
			$table['row'] = null;
		});

		return $table;
	}

	/** Alice as the actors table has her, with the Nextcloud user the bell needs. */
	private function expectAlice(): void {
		$this->accountService->method('getFromId')->willReturn($this->alice());
	}

	/** @param callable(Post): void $does what createPost() does instead of publishing */
	private function createPost(callable $does): void {
		$this->postService->method('createPost')->willReturnCallback(static function (Post $post) use ($does): ?ACore {
			$does($post);

			return null;
		});
	}

	public function testAPostThatFailedOnceIsPublishedByALaterRun(): void {
		$this->expectAlice();
		$table = $this->table($this->waiting(1, ['text' => 'hello']));
		$ids = [];
		$this->createPost(static function (Post $post) use (&$ids): void {
			$ids[] = $post->getId();
			if (count($ids) === 1) {
				throw new \RuntimeException('the database went away');
			}
		});

		$this->assertSame(0, $this->service->publishDue());
		$this->assertNotNull($table['row'], 'the post is still there');
		$this->assertSame(0, $this->service->publishDue(), 'and not tried again at once');

		$this->now += ScheduledStatusService::RETRY_AFTER[0];
		$this->assertSame(1, $this->service->publishDue());

		$this->assertNull($table['row']);
		$this->assertSame(['https://social.example/@alice/1', 'https://social.example/@alice/1'], $ids, 'both attempts are for the same post');
		$this->assertSame([], $this->told);
	}

	public function testAPostThatNeverGoesOutIsKeptAsFailedAndItsAuthorToldOnce(): void {
		$this->expectAlice();
		$table = $this->table($this->waiting(7, ['text' => 'hello']));
		$tries = 0;
		$this->createPost(static function () use (&$tries): void {
			$tries++;
			throw new \RuntimeException('still broken');
		});

		for ($run = 0; $run < 40; $run++) {
			$this->service->publishDue();
			$this->now += 300;
		}

		$this->assertSame(ScheduledStatusService::MAX_ATTEMPTS, $tries);
		$this->assertTrue($table['row']->isFailed());
		$this->assertSame([[
			'user' => 'alice',
			'object' => 'scheduled_status 7',
			'subject' => ScheduledStatusService::FAILED_SUBJECT,
			'link' => 'https://social.example/@alice/drafts',
		]], $this->told);
	}

	/** A suspended account, a parent that is gone: the next attempt gets the same answer. */
	public function testARefusedPostFailsAtOnce(): void {
		$this->expectAlice();
		$table = $this->table($this->waiting(7, ['text' => 'hello']));
		$this->createPost(static function (): void {
			throw new InvalidActionException('this account is suspended');
		});

		$this->service->publishDue();

		$this->assertTrue($table['row']->isFailed());
		$this->assertCount(1, $this->told);
	}

	/**
	 * A process killed after the post was stored: the claim lapses, and the
	 * run that takes the row over finds the post instead of making another.
	 */
	public function testAPostStoredByAKilledProcessIsCompletedNotPublishedAgain(): void {
		$this->expectAlice();
		$post = new Note();
		$this->stored['https://social.example/@alice/9'] = $post;
		$claimed = $this->waiting(1, ['text' => 'hello'])->setState(ScheduledStatus::STATE_PUBLISHING)
			->setAttempts(1)->setPostId('https://social.example/@alice/9');
		$table = $this->table($claimed, self::NOW + ScheduledStatusService::CLAIM_SECONDS);
		$this->capturePosts();
		$completed = [];
		$this->postService->method('completePost')->willReturnCallback(
			static function (Person $actor, Stream $stored) use (&$completed): void {
				$completed[] = $stored;
			}
		);

		$this->assertSame(0, $this->service->publishDue(), 'the claim still holds');
		$this->now += ScheduledStatusService::CLAIM_SECONDS;
		$this->assertSame(1, $this->service->publishDue());

		$this->assertSame([], $this->posts, 'no second post');
		$this->assertSame([$post], $completed);
		$this->assertNull($table['row']);
	}

	public function testAPostWhoseProcessWasKilledBeforeItWasStoredIsPublished(): void {
		$this->expectAlice();
		$claimed = $this->waiting(1, ['text' => 'hello'])->setState(ScheduledStatus::STATE_PUBLISHING)
			->setAttempts(1)->setPostId('https://social.example/@alice/9');
		$this->table($claimed, self::NOW);
		$this->capturePosts();

		$this->assertSame(1, $this->service->publishDue());

		$this->assertSame('https://social.example/@alice/9', $this->posts[0]->getId());
	}

	/** A post that ends every process it meets is given up like any other. */
	public function testAPostWhoseLastAttemptWasKilledFails(): void {
		$this->expectAlice();
		$claimed = $this->waiting(1, ['text' => 'hello'])->setState(ScheduledStatus::STATE_PUBLISHING)
			->setAttempts(ScheduledStatusService::MAX_ATTEMPTS)->setPostId('https://social.example/@alice/9');
		$table = $this->table($claimed, self::NOW);
		$this->capturePosts();

		$this->service->publishDue();

		$this->assertSame([], $this->posts);
		$this->assertTrue($table['row']->isFailed());
	}

	/** Failing after the post is out is not a post that failed. */
	public function testAPostThatWasStoredBeforeTheAttemptFailedIsNeverCalledFailed(): void {
		$this->expectAlice();
		$table = $this->table($this->waiting(1, ['text' => 'hello']));
		$tries = 0;
		$this->createPost(function (Post $post) use (&$tries): void {
			$tries++;
			$this->stored[$post->getId()] = new Note();
			throw new InvalidActionException('a listener refused');
		});
		$this->postService->method('completePost')->willThrowException(new \RuntimeException('the queue is broken'));

		for ($run = 0; $run < 40; $run++) {
			$this->service->publishDue();
			$this->now += 300;
		}

		$this->assertSame(1, $tries);
		$this->assertNull($table['row']);
		$this->assertSame([], $this->told);
	}

	public function testTheAuthorCanTryAFailedPostAgain(): void {
		$table = $this->table($this->waiting(7, ['text' => 'hello'])->setState(ScheduledStatus::STATE_FAILED)->setAttempts(4));
		$this->capturePosts();

		$this->service->retry($this->alice(), 7);

		$this->assertSame('hello', $this->posts[0]->getContent());
		$this->assertNull($table['row']);
		$this->assertSame(['scheduled_status 7'], $this->withdrawn);
	}

	public function testATryThatFailsAgainSaysWhyAndLeavesThePostFailed(): void {
		$table = $this->table($this->waiting(7, ['text' => 'hello'])->setState(ScheduledStatus::STATE_FAILED)->setAttempts(4));
		$this->createPost(static function (): void {
			throw new InvalidActionException('this account is suspended');
		});

		try {
			$this->service->retry($this->alice(), 7);
			$this->fail('the caller was told it went out');
		} catch (InvalidActionException $e) {
			$this->assertSame('this account is suspended', $e->getMessage());
		}

		$this->assertTrue($table['row']->isFailed());
		$this->assertSame([], $this->told, 'the caller has been told already');
		$this->assertSame([], $this->withdrawn);
	}

	/** It would go out before its time, or twice. */
	public function testAPostThatHasNotFailedCannotBeTriedAgain(): void {
		$this->table($this->waiting(7, ['text' => 'hello']));
		$this->capturePosts();

		try {
			$this->service->retry($this->alice(), 7);
			$this->fail('a waiting post was published');
		} catch (ItemNotFoundException) {
			$this->assertSame([], $this->posts);
		}
	}
}
