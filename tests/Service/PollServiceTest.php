<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\AP;
use OCA\Social\Cron\PollCounts;
use OCA\Social\Db\ActionsRequest;
use OCA\Social\Db\StreamActionsRequest;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Exceptions\ActionDoesNotExistException;
use OCA\Social\Exceptions\InvalidActionException;
use OCA\Social\Exceptions\StreamActionDoesNotExistException;
use OCA\Social\Exceptions\StreamNotFoundException;
use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Activity\Create;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Model\ActivityPub\Object\Question;
use OCA\Social\Model\StreamAction;
use OCA\Social\Service\AccountService;
use OCA\Social\Service\ActivityService;
use OCA\Social\Service\CacheActorService;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\NotificationService;
use OCA\Social\Service\PollService;
use OCA\Social\Service\SignatureService;
use OCA\Social\Service\StreamActionService;
use OCP\BackgroundJob\IJobList;
use OCP\IURLGenerator;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionClass;

#[AllowMockObjectsWithoutExpectations]
class PollServiceTest extends TestCase {
	private const VIEWER = 'https://cloud.example/@viewer';
	private const AUTHOR = 'https://mastodon.social/users/alice';
	private const POLL_ID = self::AUTHOR . '/statuses/1';

	private StreamRequest|MockObject $streamRequest;
	private CacheActorService|MockObject $cacheActorService;
	private ActivityService|MockObject $activityService;
	private StreamActionService|MockObject $streamActionService;
	private StreamActionsRequest|Stub $streamActionsRequest;
	private NotificationService|Stub $notificationService;
	private ConfigService|Stub $configService;

	/** @var array<int, array<string, mixed>> the polls that were announced closed */
	private array $announced = [];
	/** @var array<string, string> the app values the sweep reads and writes */
	private array $stored = [];
	private ActionsRequest|Stub $actionsRequest;
	private AccountService|MockObject $accountService;
	private PollService $service;
	/** @var array<string, array{int, array<string, mixed>}> the queued jobs: when and with what, by argument */
	private array $jobs = [];

	protected function setUp(): void {
		$this->bootActivityPub();
		\OC::$server->register(IURLGenerator::class, $this->createStub(IURLGenerator::class));

		$this->streamRequest = $this->createMock(StreamRequest::class);
		$this->cacheActorService = $this->createMock(CacheActorService::class);
		$this->activityService = $this->createMock(ActivityService::class);
		$this->streamActionService = $this->createMock(StreamActionService::class);
		$this->streamActionsRequest = $this->createStub(StreamActionsRequest::class);
		$this->streamActionsRequest->method('getAction')
			->willThrowException(new StreamActionDoesNotExistException());

		$this->actionsRequest = $this->createStub(ActionsRequest::class);
		$this->actionsRequest->method('getAction')
			->willThrowException(new ActionDoesNotExistException());
		$this->accountService = $this->createMock(AccountService::class);
		$this->notificationService = $this->createStub(NotificationService::class);
		$this->notificationService->method('onPollClosed')->willReturnCallback(
			function (Question $poll, array $voters): void {
				$this->announced[] = ['poll' => $poll->getId(), 'voters' => $voters];
			}
		);
		$this->configService = $this->createStub(ConfigService::class);
		$this->configService->method('getAppValue')->willReturnCallback(
			fn (string $key): string => $this->stored[$key] ?? ''
		);
		$this->configService->method('setAppValue')->willReturnCallback(
			function (string $key, string $value): void {
				$this->stored[$key] = $value;
			}
		);

		$this->service = new PollService(
			$this->streamRequest,
			$this->actionsRequest,
			$this->accountService,
			$this->cacheActorService,
			$this->activityService,
			$this->createStub(SignatureService::class),
			$this->streamActionService,
			$this->streamActionsRequest,
			$this->notificationService,
			$this->configService,
			new NullLogger(),
			jobs: $this->jobList(),
		);
	}

	private function jobList(): IJobList {
		$list = $this->createStub(IJobList::class);
		$list->method('has')->willReturnCallback(
			fn (string $class, array $argument): bool => isset($this->jobs[$class . json_encode($argument)])
		);
		$list->method('scheduleAfter')->willReturnCallback(
			function (string $class, int $at, array $argument): void {
				$this->jobs[$class . json_encode($argument)] = [$at, $argument];
			}
		);

		return $list;
	}

	protected function tearDown(): void {
		AP::set(null);
		\OC::$server->reset();
	}

	/** A real AP registry over mocked interfaces, so vote notes get built for real. */
	private function bootActivityPub(): void {
		$args = [];
		foreach ((new ReflectionClass(AP::class))->getConstructor()->getParameters() as $parameter) {
			$class = $parameter->getType()->getName();
			$mock = $this->createStub($class);
			if ($class === ConfigService::class) {
				$mock->method('getCloudUrl')->willReturn('https://cloud.example');
			}
			$args[] = $mock;
		}
		AP::set(new AP(...$args));
	}

	private function viewer(): Person {
		$viewer = new Person();
		$viewer->setId(self::VIEWER);
		$viewer->setLocal(true);

		return $viewer;
	}

	private function poll(array $extra = [], bool $local = false): Question {
		$question = new Question();
		$question->importFromDatabase([
			'id' => self::POLL_ID,
			'nid' => 42,
			'attributed_to' => self::AUTHOR,
			'local' => $local ? 1 : 0,
			'source' => json_encode(array_merge([
				'type' => 'Question',
				'endTime' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600),
				'oneOf' => [
					['name' => 'Cats', 'replies' => ['totalItems' => 1]],
					['name' => 'Dogs', 'replies' => ['totalItems' => 2]],
				],
			], $extra)),
		]);
		$this->streamRequest->method('getStreamByNid')->with(42)->willReturn($question);

		return $question;
	}

	private function author(): Person {
		$author = new Person();
		$author->setId(self::AUTHOR);
		$author->setInbox(self::AUTHOR . '/inbox');
		$this->cacheActorService->method('getFromId')->with(self::AUTHOR)->willReturn($author);

		return $author;
	}

	public function testVoteFederatesTheChoiceAndRemembersIt(): void {
		$this->poll();
		$this->author();

		$sent = [];
		$this->activityService->method('request')
			->willReturnCallback(function (ACore $activity) use (&$sent): string {
				$sent[] = $activity;

				return 'token';
			});
		$this->streamActionService->expects($this->once())
			->method('setAction')
			->with(self::VIEWER, self::POLL_ID, StreamAction::POLL_VOTES, json_encode([1]));

		$result = $this->service->vote($this->viewer(), 42, [1]);

		$this->assertCount(1, $sent);
		$this->assertInstanceOf(Create::class, $sent[0]);
		/** @var Note $vote */
		$vote = $sent[0]->getObject();
		$this->assertSame('Dogs', $vote->getName());
		$this->assertSame(self::POLL_ID, $vote->getInReplyTo());
		$this->assertSame(self::AUTHOR, $vote->getTo());
		$this->assertSame(self::AUTHOR . '/inbox', $sent[0]->getInstancePaths()[0]->getUri());

		$poll = $result->exportAsLocal()['poll'];
		$this->assertTrue($poll['voted']);
		$this->assertSame([1], $poll['own_votes']);
	}

	public function testASingleChoicePollRefusesMultipleChoices(): void {
		$this->poll();
		$this->activityService->expects($this->never())->method('request');

		$this->expectException(InvalidActionException::class);

		$this->service->vote($this->viewer(), 42, [0, 1]);
	}

	public function testAMultipleChoicePollAcceptsSeveralChoices(): void {
		$this->poll(['anyOf' => [
			['name' => 'Cats', 'replies' => ['totalItems' => 1]],
			['name' => 'Dogs', 'replies' => ['totalItems' => 2]],
		], 'oneOf' => null]);
		$this->author();
		$sent = 0;
		$this->activityService->method('request')->willReturnCallback(function () use (&$sent): string {
			$sent++;

			return 'token';
		});

		$this->service->vote($this->viewer(), 42, [0, 1]);

		$this->assertSame(2, $sent, 'one vote note per choice');
	}

	public function testAnInvalidOptionIndexIsRefused(): void {
		$this->poll();

		$this->expectException(InvalidActionException::class);

		$this->service->vote($this->viewer(), 42, [7]);
	}

	/** @return array<string, array{array}> */
	public static function invalidChoiceInputs(): array {
		return [
			'not numeric' => [['not an index']],
			'numeric prefix' => [['1dog']],
			'fraction' => [[1.9]],
			'fraction string' => [['1.9']],
			'boolean' => [[true]],
			'null' => [[null]],
			'nested array' => [[[1]]],
			'empty string' => [['']],
			'overflow' => [['18446744073709551616']],
			'mixed valid and invalid' => [[1, 'not an index']],
		];
	}

	#[DataProvider('invalidChoiceInputs')]
	public function testMalformedChoicesNeverCastVotes(array $choices): void {
		$poll = $this->poll(['anyOf' => [
			['name' => 'Cats', 'replies' => ['totalItems' => 1]],
			['name' => 'Dogs', 'replies' => ['totalItems' => 2]],
		], 'oneOf' => null], true);
		$this->streamRequest->expects($this->never())->method('update');
		$this->streamActionService->expects($this->never())->method('setAction');
		$this->activityService->expects($this->never())->method('request');
		try {
			$this->service->vote($this->viewer(), 42, $choices);
			$this->fail('an invalid choice was accepted');
		} catch (InvalidActionException $e) {
			$this->assertSame('invalid poll option', $e->getMessage());
		}
		$this->assertSame(1, $poll->getOptions()[0]['votes_count']);
		$this->assertSame(2, $poll->getOptions()[1]['votes_count']);
	}

	public function testFormEncodedChoiceIndicesAreAccepted(): void {
		$this->poll();
		$this->author();
		$this->streamActionService->expects($this->once())
			->method('setAction')
			->with(self::VIEWER, self::POLL_ID, StreamAction::POLL_VOTES, '[1]');
		$result = $this->service->vote($this->viewer(), 42, ['1']);
		$this->assertSame([1], $result->exportAsLocal()['poll']['own_votes']);
	}

	public function testAnExpiredPollRefusesVotes(): void {
		$this->poll(['endTime' => gmdate('Y-m-d\TH:i:s\Z', time() - 60)]);

		$this->expectException(InvalidActionException::class);

		$this->service->vote($this->viewer(), 42, [0]);
	}

	public function testALocalPollCountsTheVoteHereAndQueuesTheNewCounts(): void {
		$poll = $this->poll([], true);

		// nothing is sent to an origin server: this instance is the origin
		$this->activityService->expects($this->never())->method('request');
		$this->streamRequest->expects($this->once())->method('update')->with($this->identicalTo($poll));
		// and the request that votes does not write to the followers' servers
		$this->activityService->expects($this->never())->method('updateActivity');

		$before = time();
		$result = $this->service->vote($this->viewer(), 42, [1]);

		$this->assertSame(3, $result->getOptions()[1]['votes_count']);
		$this->assertSame(1, $result->getVotersCount());
		$this->assertStringContainsString('"totalItems":3', $result->getSource());

		$exported = $result->exportAsLocal()['poll'];
		$this->assertTrue($exported['voted']);
		$this->assertSame([1], $exported['own_votes']);

		$this->assertCount(1, $this->jobs);
		[$due, $argument] = array_values($this->jobs)[0];
		$this->assertSame(['nid' => '42'], $argument);
		$this->assertEqualsWithDelta($before + PollService::COUNTS_DELAY, $due, 5);
	}

	/** One job per poll, due when the first of its votes said. */
	public function testAFurtherVoteLeavesTheWaitingJobAlone(): void {
		$this->localPoll();
		$waiting = [1234, ['nid' => '42']];
		$this->jobs[PollCounts::class . json_encode(['nid' => '42'])] = $waiting;

		$this->assertTrue($this->service->handleIncomingVote($this->voteNote()));

		$this->assertSame([$waiting], array_values($this->jobs));
	}

	public function testCountsOfAPollAboutToCloseAreDueAsItCloses(): void {
		$end = time() + 60;
		$this->poll(['endTime' => gmdate('Y-m-d\TH:i:s\Z', $end)], true);

		$this->service->vote($this->viewer(), 42, [1]);

		$this->assertSame([$end + 1], array_column(array_values($this->jobs), 0));
	}

	/**
	 * An edited poll keeps its edit time through every later vote, so an id
	 * made of it would be the same for all of them and dropped by the peers.
	 */
	public function testTheQueuedCountsGoToTheFollowersUnderAnIdOfTheirOwn(): void {
		$poll = $this->poll(['updated' => '2026-01-01T00:00:00Z'], true);
		$author = new Person();
		$author->setId(self::AUTHOR);
		$this->accountService->method('getFromId')->with(self::AUTHOR)->willReturn($author);
		$serials = [];
		$this->activityService->expects($this->exactly(2))->method('updateActivity')->willReturnCallback(
			function (Person $actor, ACore $item, int $holdUntil, string $serial) use ($author, $poll, &$serials): string {
				$this->assertSame($author, $actor);
				$this->assertSame($poll, $item);
				$this->assertSame(self::AUTHOR, $item->getInstancePaths()[0]->getUri());
				$serials[] = $serial;

				return '';
			}
		);

		$this->service->federateCounts('42');
		usleep(2000);
		$this->service->federateCounts('42');

		$this->assertNotContains('', $serials);
		$this->assertCount(2, array_unique($serials));
	}

	public function testTheCountsOfARemotePollAreNotOursToSend(): void {
		$this->poll();
		$this->activityService->expects($this->never())->method('updateActivity');

		$this->service->federateCounts('42');
	}

	public function testVotingTwiceIsRefused(): void {
		$question = $this->poll();
		$action = new StreamAction(self::VIEWER, self::POLL_ID);
		$action->updateValue(StreamAction::POLL_VOTES, json_encode([0]));
		$question->setAction($action);
		$this->activityService->expects($this->never())->method('request');

		$this->expectException(InvalidActionException::class);

		$this->service->vote($this->viewer(), 42, [1]);
	}

	/**
	 * Two requests at once both read "not voted yet" and counts that did not
	 * include each other, so both were counted and the second write lost the
	 * first. The vote is checked and counted under the poll's lock, on a copy
	 * of the poll read once the lock is held.
	 */
	public function testAVoteIsCheckedAndCountedUnderThePollsLockOnAFreshRead(): void {
		$events = [];
		$locks = $this->createMock(ILockingProvider::class);
		$locks->method('acquireLock')->willReturnCallback(function (string $path) use (&$events): void {
			$events[] = 'lock ' . $path;
		});
		$locks->method('releaseLock')->willReturnCallback(function (string $path) use (&$events): void {
			$events[] = 'release ' . $path;
		});
		$stale = $this->poll([], true);
		$stale->setNid(42);
		$fresh = clone $stale;
		$action = new StreamAction(self::VIEWER, self::POLL_ID);
		$action->updateValue(StreamAction::POLL_VOTES, json_encode([0]));
		$fresh->setAction($action);
		$this->streamRequest = $this->createMock(StreamRequest::class);
		$this->streamRequest->method('getStreamByNid')->willReturnCallback(function () use (&$events, $stale, $fresh): Question {
			$events[] = 'read';

			return (count($events) === 1) ? $stale : $fresh;
		});
		$this->streamRequest->expects($this->never())->method('update');
		$this->service = $this->serviceWithLocks($locks);

		try {
			$this->service->vote($this->viewer(), 42, [1]);
			$this->fail('the vote counted before it was refused');
		} catch (InvalidActionException $e) {
			$this->assertSame('you already voted on this poll', $e->getMessage());
		}

		$this->assertSame(['read', 'lock social/poll-vote/42', 'read', 'release social/poll-vote/42'], $events);
	}

	public function testAPollHeldByAnotherVoteForTooLongIsRefusedNotCountedUnlocked(): void {
		$locks = $this->createMock(ILockingProvider::class);
		$locks->method('acquireLock')->willThrowException(new LockedException('social/poll-vote/42'));
		$locks->expects($this->never())->method('releaseLock');
		$poll = $this->poll([], true);
		$poll->setNid(42);
		$this->streamRequest->expects($this->never())->method('update');
		$this->service = $this->serviceWithLocks($locks);

		$this->expectException(InvalidActionException::class);

		$this->service->vote($this->viewer(), 42, [1]);
	}

	private function serviceWithLocks(ILockingProvider $locks): PollService {
		// no waiting for a lock that is never let go
		return new class($this->streamRequest, $this->actionsRequest, $this->accountService, $this->cacheActorService, $this->activityService, $this->createStub(SignatureService::class), $this->streamActionService, $this->streamActionsRequest, $this->notificationService, $this->configService, new NullLogger(), null, $locks) extends PollService {
			protected const VOTE_LOCK_WAIT = 0;
		};
	}

	// handleIncomingVote()

	private function localPoll(): Question {
		$question = new Question();
		$question->setId(self::POLL_ID);
		$question->setNid(42);
		$question->setAttributedTo(self::AUTHOR);
		$question->setLocal(true);
		$question->setPollData(['Cats', 'Dogs'], false, 3600);
		$this->streamRequest->method('getStreamById')->with(self::POLL_ID)->willReturn($question);

		return $question;
	}

	private function voteNote(string $option = 'Dogs'): Note {
		$note = new Note();
		$note->setId('https://remote.example/users/bob/vote/1');
		$note->setName($option);
		$note->setInReplyTo(self::POLL_ID);
		$note->setAttributedTo('https://remote.example/users/bob');

		return $note;
	}

	public function testAnIncomingVoteIsCountedStoredAndQueued(): void {
		$poll = $this->localPoll();
		$saved = [];
		$this->actionsRequest->method('save')->willReturnCallback(function ($vote) use (&$saved): bool {
			$saved[] = $vote;

			return true;
		});
		$this->activityService->expects($this->never())->method('updateActivity');
		$this->streamRequest->expects($this->once())->method('update')->with($this->identicalTo($poll));

		$this->assertTrue($this->service->handleIncomingVote($this->voteNote()));

		$this->assertSame(1, $poll->getOptions()[1]['votes_count']);
		$this->assertSame(1, $poll->getVotersCount());
		$this->assertCount(1, $saved);
		$this->assertSame('Vote', $saved[0]->getType());
		$this->assertStringContainsString('"totalItems":1', $poll->getSource(), 'counts snapshot into the source');
		$this->assertCount(1, $this->jobs, 'the counts wait for their job');
	}

	public function testADuplicateVoteIsConsumedButNotCounted(): void {
		$poll = $this->localPoll();
		// every dedupe lookup finds an existing vote row
		$this->actionsRequest = $this->createStub(ActionsRequest::class);
		$this->notificationService = $this->createStub(NotificationService::class);
		$this->notificationService->method('onPollClosed')->willReturnCallback(
			function (Question $poll, array $voters): void {
				$this->announced[] = ['poll' => $poll->getId(), 'voters' => $voters];
			}
		);
		$this->configService = $this->createStub(ConfigService::class);
		$this->configService->method('getAppValue')->willReturnCallback(
			fn (string $key): string => $this->stored[$key] ?? ''
		);
		$this->configService->method('setAppValue')->willReturnCallback(
			function (string $key, string $value): void {
				$this->stored[$key] = $value;
			}
		);

		$this->service = new PollService(
			$this->streamRequest, $this->actionsRequest, $this->accountService,
			$this->cacheActorService, $this->activityService,
			$this->createStub(SignatureService::class),
			$this->streamActionService, $this->streamActionsRequest,
			$this->notificationService, $this->configService, new NullLogger()
		);
		$this->actionsRequest->method('getAction')->willReturn(new Note());
		$this->streamRequest->expects($this->never())->method('update');

		$this->assertTrue($this->service->handleIncomingVote($this->voteNote()));
		$this->assertSame(0, $poll->getVotersCount());
	}

	public function testAVoteForAnUnknownOptionIsConsumedSilently(): void {
		$poll = $this->localPoll();
		$this->streamRequest->expects($this->never())->method('update');

		$this->assertTrue($this->service->handleIncomingVote($this->voteNote('Fish')));
		$this->assertSame(0, $poll->getOptions()[0]['votes_count']);
	}

	public function testAnOrdinaryReplyIsNotAVote(): void {
		$note = $this->voteNote();
		$note->setName('');

		$this->assertFalse($this->service->handleIncomingVote($note));
	}

	public function testAReplyToARemotePollIsNotConsumed(): void {
		$question = new Question();
		$question->setId(self::POLL_ID);
		$question->setLocal(false);
		$question->setPollData(['Cats', 'Dogs'], false, 3600);
		$this->streamRequest->method('getStreamById')->willReturn($question);

		$this->assertFalse($this->service->handleIncomingVote($this->voteNote()));
	}

	/** An ActionsRequest that only knows about the votes named here. */
	private function votesAlreadyCast(array $options): void {
		$this->actionsRequest = $this->createStub(ActionsRequest::class);
		$this->notificationService = $this->createStub(NotificationService::class);
		$this->notificationService->method('onPollClosed')->willReturnCallback(
			function (Question $poll, array $voters): void {
				$this->announced[] = ['poll' => $poll->getId(), 'voters' => $voters];
			}
		);
		$this->configService = $this->createStub(ConfigService::class);
		$this->configService->method('getAppValue')->willReturnCallback(
			fn (string $key): string => $this->stored[$key] ?? ''
		);
		$this->configService->method('setAppValue')->willReturnCallback(
			function (string $key, string $value): void {
				$this->stored[$key] = $value;
			}
		);

		$this->service = new PollService(
			$this->streamRequest, $this->actionsRequest, $this->accountService,
			$this->cacheActorService, $this->activityService,
			$this->createStub(SignatureService::class),
			$this->streamActionService, $this->streamActionsRequest,
			$this->notificationService, $this->configService, new NullLogger()
		);
		$this->actionsRequest->method('getAction')
			->willReturnCallback(function (string $actorId, string $objectId) use ($options) {
				foreach ($options as $option) {
					if ($objectId === self::POLL_ID . '#option-' . $option) {
						return new Note();
					}
				}

				throw new ActionDoesNotExistException();
			});
	}

	public function testASecondIncomingVoteOnASingleChoicePollIsNotCounted(): void {
		$poll = $this->localPoll();
		$this->votesAlreadyCast([1]);
		$this->streamRequest->expects($this->never())->method('update');

		$this->assertTrue($this->service->handleIncomingVote($this->voteNote('Cats')));

		$this->assertSame(0, $poll->getOptions()[0]['votes_count']);
		$this->assertSame(0, $poll->getVotersCount());
	}

	public function testASecondIncomingVoteOnAMultipleChoicePollIsCounted(): void {
		$poll = $this->localPoll();
		$poll->setPollData(['Cats', 'Dogs'], true, 3600);
		$this->votesAlreadyCast([1]);
		$author = new Person();
		$author->setId(self::AUTHOR);
		$this->accountService->method('getFromId')->willReturn($author);
		$this->streamRequest->expects($this->once())->method('update');

		$this->assertTrue($this->service->handleIncomingVote($this->voteNote('Cats')));

		$this->assertSame(1, $poll->getOptions()[0]['votes_count']);
	}

	public function testANonPollStatusIsNotFound(): void {
		$note = new Note();
		$this->streamRequest->method('getStreamByNid')->willReturn($note);

		$this->expectException(StreamNotFoundException::class);

		$this->service->getPoll(42);
	}

	// the closed-poll sweep

	/** The service again, over whatever the test has replaced. */
	private function rebuild(): void {
		$this->service = new PollService(
			$this->streamRequest, $this->actionsRequest, $this->accountService,
			$this->cacheActorService, $this->activityService,
			$this->createStub(SignatureService::class),
			$this->streamActionService, $this->streamActionsRequest,
			$this->notificationService, $this->configService, new NullLogger()
		);
	}

	private function closedPoll(string $id, int $endedAt): Question {
		$poll = new Question();
		$poll->setId($id)->setAttributedTo('https://cloud.example/users/alice');
		// the end time is set by setPollData() relative to now, which is the
		// only way in: a poll that ended a minute ago was given a lifetime of
		// minus a minute
		$poll->setPollData(['yes', 'no'], false, $endedAt - time());

		return $poll;
	}

	/**
	 * A poll closes by its end time passing, so nothing happens at the moment
	 * it does: without a sweep, a voter never learns the result arrived.
	 */
	public function testTheSweepAnnouncesEveryPollThatClosed(): void {
		$poll = $this->closedPoll('https://cloud.example/polls/1', time() - 60);
		$this->streamRequest->method('getPollsClosedSince')->willReturn([$poll]);
		$this->actionsRequest->method('votersOfPolls')->willReturn([
			'https://cloud.example/polls/1' => ['https://cloud.example/users/bob'],
		]);

		$this->assertSame(1, $this->service->announceClosedPolls());
		$this->assertSame([[
			'poll' => 'https://cloud.example/polls/1',
			'voters' => ['https://cloud.example/users/bob'],
		]], $this->announced);
	}

	/** How far the sweep got is remembered, so the next one starts there. */
	public function testTheSweepRecordsHowFarItGot(): void {
		$this->streamRequest->method('getPollsClosedSince')->willReturn([]);

		$this->service->announceClosedPolls();

		$this->assertGreaterThan(
			time() - 5, (int)$this->stored[\OCA\Social\Service\ConfigService::SOCIAL_POLLS_SWEPT]
		);
	}

	/**
	 * Without a floor, the first sweep on an instance that has never run one
	 * would announce every poll that ever closed, to everybody who ever voted.
	 */
	public function testAFirstSweepDoesNotReachBackForEver(): void {
		$asked = 0;
		$this->streamRequest->method('getPollsClosedSince')->willReturnCallback(
			function (int $since) use (&$asked): array {
				$asked = $since;

				return [];
			}
		);

		$this->service->announceClosedPolls();

		$this->assertGreaterThanOrEqual(time() - PollService::SWEEP_FLOOR - 5, $asked);
	}

	/** A sweep that has run before starts where it left off. */
	public function testALaterSweepStartsWhereTheLastOneStopped(): void {
		$this->stored[\OCA\Social\Service\ConfigService::SOCIAL_POLLS_SWEPT] = (string)(time() - 600);
		$asked = 0;
		$this->streamRequest->method('getPollsClosedSince')->willReturnCallback(
			function (int $since) use (&$asked): array {
				$asked = $since;

				return [];
			}
		);

		$this->service->announceClosedPolls();

		$this->assertEqualsWithDelta(time() - 600, $asked, 5);
	}

	/** One poll failing does not stop the rest of the sweep. */
	public function testOnePollThatCannotBeAnnouncedDoesNotStopTheOthers(): void {
		$first = $this->closedPoll('https://cloud.example/polls/1', time() - 60);
		$second = $this->closedPoll('https://cloud.example/polls/2', time() - 30);
		$this->streamRequest->method('getPollsClosedSince')->willReturn([$first, $second]);
		$this->actionsRequest->method('votersOfPolls')->willReturn([]);
		$this->notificationService = $this->createStub(NotificationService::class);
		$this->notificationService->method('onPollClosed')->willReturnCallback(
			static function (Question $poll): void {
				if (str_ends_with($poll->getId(), '/1')) {
					throw new \Exception('no notification to be had');
				}
			}
		);
		$this->rebuild();

		$this->assertSame(1, $this->service->announceClosedPolls());
	}

	/**
	 * The voters of every closed poll are read in one query rather than one
	 * per poll, and each poll is announced to its own.
	 */
	public function testTheVotersOfEveryPollAreReadAtOnce(): void {
		$first = $this->closedPoll('https://cloud.example/polls/1', time() - 60);
		$second = $this->closedPoll('https://cloud.example/polls/2', time() - 30);
		$this->streamRequest->method('getPollsClosedSince')->willReturn([$first, $second]);
		$actionsRequest = $this->createMock(ActionsRequest::class);
		$actionsRequest->expects($this->once())->method('votersOfPolls')
			->with(['https://cloud.example/polls/1', 'https://cloud.example/polls/2'])
			->willReturn([
				'https://cloud.example/polls/1' => ['https://cloud.example/users/bob'],
				'https://cloud.example/polls/2' => [],
			]);
		$this->actionsRequest = $actionsRequest;
		$this->rebuild();

		$this->assertSame(2, $this->service->announceClosedPolls());
		$this->assertSame([
			['poll' => 'https://cloud.example/polls/1', 'voters' => ['https://cloud.example/users/bob']],
			['poll' => 'https://cloud.example/polls/2', 'voters' => []],
		], $this->announced);
	}

	/** A sweep whose voters cannot be read is not recorded, so it is tried again. */
	public function testASweepThatCannotReadTheVotersIsTriedAgain(): void {
		$this->stored[\OCA\Social\Service\ConfigService::SOCIAL_POLLS_SWEPT] = (string)(time() - 600);
		$poll = $this->closedPoll('https://cloud.example/polls/1', time() - 60);
		$this->streamRequest->method('getPollsClosedSince')->willReturn([$poll]);
		$this->actionsRequest->method('votersOfPolls')->willThrowException(new \Exception('database gone'));

		try {
			$this->service->announceClosedPolls();
			$this->fail('the failure was swallowed');
		} catch (\Exception) {
		}

		$this->assertSame((string)(time() - 600), $this->stored[\OCA\Social\Service\ConfigService::SOCIAL_POLLS_SWEPT]);
		$this->assertSame([], $this->announced);
	}

	/**
	 * A sweep cut off at its limit starts the next one where it stopped, so
	 * the polls that closed after the last one it read are not skipped.
	 */
	public function testASweepCutOffAtItsLimitResumesAfterTheLastPollItRead(): void {
		$this->stored[\OCA\Social\Service\ConfigService::SOCIAL_POLLS_SWEPT] = (string)(time() - 3600);
		$first = $this->closedPoll('https://cloud.example/polls/1', time() - 1800);
		$second = $this->closedPoll('https://cloud.example/polls/2', time() - 1200);
		$this->streamRequest->method('getPollsClosedSince')->willReturn([$first, $second]);
		$this->actionsRequest->method('votersOfPolls')->willReturn([]);

		$this->service->announceClosedPolls(2);

		$this->assertSame(
			(string)($second->getEndTimestamp() - 1),
			$this->stored[\OCA\Social\Service\ConfigService::SOCIAL_POLLS_SWEPT]
		);
	}
}
