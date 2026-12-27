<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Interfaces\Object;

use OCA\Social\Db\CacheActorsRequest;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Exceptions\StreamNotFoundException;
use OCA\Social\Interfaces\Object\NoteInterface;
use OCA\Social\Model\ActivityPub\Activity\Update;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\Details;
use OCA\Social\Model\StreamQueue;
use OCA\Social\Service\ForwardService;
use OCA\Social\Service\LinkPreviewService;
use OCA\Social\Service\PollService;
use OCA\Social\Service\PushService;
use OCA\Social\Service\QuoteAuthorizationService;
use OCA\Social\Service\StreamQueueService;
use OCA\Social\Tests\Interfaces\ActivityPubTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;

require_once __DIR__ . '/../ActivityPubTestCase.php';

/**
 * An incoming quote names a post this instance may never have seen. It is
 * fetched the way a reply's parent is — through the note's cache and the stream
 * queue — so the inbox request is not held up by a stranger's server.
 */
#[AllowMockObjectsWithoutExpectations]
class NoteInterfaceQuoteTest extends ActivityPubTestCase {
	private const NOTE = self::REMOTE_URL . '/notes/1';
	private const QUOTED = 'https://other.example/notes/quoted';

	private StreamRequest|MockObject $streamRequest;
	private StreamQueueService|MockObject $streamQueueService;
	private NoteInterface $handler;

	protected function setUp(): void {
		parent::setUp();

		$this->streamRequest = $this->createMock(StreamRequest::class);
		$this->streamQueueService = $this->createMock(StreamQueueService::class);
		$this->handler = new NoteInterface(
			$this->streamRequest,
			$this->createStub(CacheActorsRequest::class),
			$this->createStub(PollService::class),
			$this->createStub(PushService::class),
			$this->streamQueueService,
			$this->createStub(LinkPreviewService::class),
			$this->createStub(ForwardService::class),
			$this->createStub(\OCA\Social\Service\NotificationService::class),
			$this->createStub(\OCA\Social\Service\StatusRevisionService::class),
			$this->createStub(\OCA\Social\Service\FileCommentsService::class)
		);
	}

	private function quotingNote(): Note {
		$note = $this->note(self::NOTE, self::REMOTE_URL . '/users/bob');
		$note->setQuote(self::QUOTED);

		return $note;
	}

	public function testAQuoteOfAPostWeDoNotHoldIsQueuedForFetching(): void {
		$this->streamRequest->method('getStreamById')->willThrowException(new StreamNotFoundException());
		$note = $this->quotingNote();
		$this->streamQueueService->expects($this->once())->method('markUnknownReferences')
			->with($note)->willReturnCallback(static function (Note $saved): bool {
				$saved->addCacheItem(self::QUOTED);

				return true;
			});

		$this->streamRequest->expects($this->once())->method('save')
			->with($this->callback(
				static fn (Note $saved): bool => $saved->hasCache() && $saved->getCache()->hasItem(self::QUOTED)
			))
			->willReturn(true);
		// the same queue a reply's unknown parent uses, not a second one
		$this->streamQueueService->expects($this->once())->method('generateStreamQueue')
			->with($note->getRequestToken(), StreamQueue::TYPE_CACHE, self::NOTE);

		$this->handler->save($note);
	}

	public function testAQuoteOfAPostWeAlreadyHoldIsNotQueued(): void {
		$quoted = $this->note(self::QUOTED, 'https://other.example/users/carol');
		$this->streamRequest->method('getStreamById')
			->willReturnCallback(function (string $id) use ($quoted): Stream {
				if ($id === self::QUOTED) {
					return $quoted;
				}

				throw new StreamNotFoundException();
			});

		$this->streamQueueService->expects($this->never())->method('generateStreamQueue');

		$note = $this->quotingNote();
		$this->handler->save($note);

		$this->assertFalse($note->hasCache());
	}

	/** A note that quotes nothing brings nothing to fetch. */
	public function testANoteWithoutAQuoteIsNotQueued(): void {
		$this->streamRequest->method('getStreamById')->willThrowException(new StreamNotFoundException());

		$this->streamQueueService->expects($this->never())->method('generateStreamQueue');

		$note = $this->note(self::NOTE, self::REMOTE_URL . '/users/bob');
		$this->handler->save($note);

		$this->assertFalse($note->hasCache());
	}

	/** A quote of a reply to a quote is still one queue entry and one climb. */
	public function testAnUnknownParentAndAnUnknownQuoteShareOneQueueEntry(): void {
		$this->streamRequest->method('getStreamById')->willThrowException(new StreamNotFoundException());
		$note = $this->quotingNote();
		$note->setInReplyTo(self::REMOTE_URL . '/notes/parent');
		$this->streamQueueService->expects($this->once())->method('markUnknownReferences')
			->with($note)->willReturnCallback(static function (Note $saved): bool {
				$saved->addCacheItem(self::QUOTED);
				$saved->addCacheItem(self::REMOTE_URL . '/notes/parent');

				return true;
			});

		$this->streamRequest->expects($this->once())->method('save')
			->with($this->callback(static function (Note $saved): bool {
				return $saved->getCache()->hasItem(self::QUOTED)
					&& $saved->getCache()->hasItem(self::REMOTE_URL . '/notes/parent');
			}))
			->willReturn(true);
		$this->streamQueueService->expects($this->once())->method('generateStreamQueue');

		$this->handler->save($note);
	}

	/** The chain of fetches a quote can start is bounded like the reply climb. */
	public function testTheQuoteClimbStopsAtTheDepthCap(): void {
		$this->streamRequest->method('getStreamById')->willThrowException(new StreamNotFoundException());
		$note = $this->quotingNote();
		$note->setDetailInt(Details::ANCESTOR_DEPTH, StreamQueueService::MAX_ANCESTOR_DEPTH);

		$this->streamRequest->expects($this->once())->method('save')->willReturn(true);
		$this->streamQueueService->expects($this->never())->method('generateStreamQueue');

		$this->handler->save($note);

		$this->assertFalse($note->hasCache());
	}

	private function wrap(string $type, Note $note): \OCA\Social\Model\ActivityPub\ACore {
		return $this->incoming($type, self::NOTE . '/activity', self::REMOTE_URL . '/users/bob', $note, self::REMOTE_HOST);
	}

	/** The quoting note as it comes back from storage: with its author attached. */
	private function storedQuotingNote(): Note {
		$note = $this->quotingNote();
		$note->setActor($this->person(self::REMOTE_URL . '/users/bob'));

		return $note;
	}

	private function handlerWith(QuoteAuthorizationService $quoteAuthorizations): NoteInterface {
		return new NoteInterface(
			$this->streamRequest,
			$this->createStub(CacheActorsRequest::class),
			$this->createStub(PollService::class),
			$this->createStub(PushService::class),
			$this->streamQueueService,
			$this->createStub(LinkPreviewService::class),
			$this->createStub(ForwardService::class),
			$this->createStub(\OCA\Social\Service\NotificationService::class),
			$this->createStub(\OCA\Social\Service\StatusRevisionService::class),
			$this->createStub(\OCA\Social\Service\FileCommentsService::class),
			null,
			null,
			$quoteAuthorizations,
		);
	}

	/**
	 * A `quoteAuthorization` is not believed on arrival: the quote is stored
	 * as pending and its stamp is checked by the stream queue, after the
	 * inbox has answered.
	 */
	public function testAClaimedApprovalIsStoredPendingAndQueuedForChecking(): void {
		$this->streamRequest->method('getStreamById')->willThrowException(new StreamNotFoundException());
		$note = $this->quotingNote();
		$note->setQuoteAuthorization('https://other.example/notes/quoted/quote_authorizations/1');
		$quoteAuthorizations = $this->createMock(QuoteAuthorizationService::class);
		$quoteAuthorizations->expects($this->once())->method('assess')->with($note)
			->willReturnCallback(static function (Stream $assessed): bool {
				$assessed->setQuoteState(Stream::QUOTE_PENDING);

				return true;
			});

		$this->streamRequest->expects($this->once())->method('save')
			->with($this->callback(static fn (Note $saved): bool => $saved->getQuoteState() === Stream::QUOTE_PENDING))
			->willReturn(true);
		$this->streamQueueService->expects($this->once())->method('queueQuoteAuthorization')
			->with($note->getRequestToken(), self::NOTE);

		$this->handlerWith($quoteAuthorizations)->save($note);
	}

	/** An edit that keeps the quote and its stamp keeps the state already decided. */
	public function testAnEditThatKeepsTheQuoteIsNotJudgedAgain(): void {
		$stored = $this->storedQuotingNote();
		$stored->setQuoteAuthorization('https://other.example/notes/quoted/quote_authorizations/1');
		$this->streamRequest->method('getStreamById')->willReturn($stored);
		$edit = $this->quotingNote();
		$edit->setQuoteAuthorization('https://other.example/notes/quoted/quote_authorizations/1');
		$edit->setContent('<p>edited</p>');
		$quoteAuthorizations = $this->createMock(QuoteAuthorizationService::class);
		$quoteAuthorizations->expects($this->never())->method('assess');

		$this->handlerWith($quoteAuthorizations)->activity($this->wrap(Update::TYPE, $edit), $edit);
	}

	public function testAnEditThatChangesTheStampIsCheckedAgain(): void {
		$stored = $this->storedQuotingNote();
		$this->streamRequest->method('getStreamById')->willReturn($stored);
		$edit = $this->quotingNote();
		$edit->setQuoteAuthorization('https://other.example/notes/quoted/quote_authorizations/1');
		$quoteAuthorizations = $this->createMock(QuoteAuthorizationService::class);
		$quoteAuthorizations->expects($this->once())->method('assess')->willReturn(true);
		$this->streamRequest->expects($this->once())->method('updateDetails')->with($edit, Details::QUOTE_STATE);
		$this->streamQueueService->expects($this->once())->method('queueQuoteAuthorization');

		$this->handlerWith($quoteAuthorizations)->activity($this->wrap(Update::TYPE, $edit), $edit);
	}
}
