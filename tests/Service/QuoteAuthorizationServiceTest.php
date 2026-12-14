<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Db\FollowsRequest;
use OCA\Social\Db\HostBreakerRequest;
use OCA\Social\Db\QuoteGrantRequest;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Exceptions\FollowNotFoundException;
use OCA\Social\Exceptions\StreamNotFoundException;
use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\Details;
use OCA\Social\Model\QuoteGrant;
use OCA\Social\Service\CurlService;
use OCA\Social\Service\QuoteAuthorizationService;
use OCA\Social\Tools\Exceptions\RequestContentException;
use OCA\Social\Tools\Exceptions\RequestNetworkException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * FEP-044f verification of a quote another server sent, as Mastodon 4.5
 * does it: an approval is believed only once it is dereferenced on the
 * quoted post's server and names this quote, and a quote of one of our own
 * posts is decided by our author's grant or policy.
 *
 * The approval document is `tests/Federation/fixtures/mastodon-quote-authorization.json`,
 * shaped as Mastodon's `ActivityPub::QuoteAuthorizationSerializer` writes it
 * and as FEP-044f's example shows it (`interactingObject` and
 * `interactionTarget` in the GoToSocial namespace).
 */
class QuoteAuthorizationServiceTest extends TestCase {
	private const BOB = 'https://mastodon.example/users/bob';
	private const QUOTED = 'https://mastodon.example/users/bob/statuses/115000000000000002';
	private const STAMP = 'https://mastodon.example/users/bob/quote_authorizations/01JQUOTEAUTH0000000000000';
	private const CAROL = 'https://gts.example/users/carol';
	private const QUOTING = 'https://gts.example/users/carol/statuses/01JQUOTING00000000000000';
	private const ALICE = 'https://cloud.example/apps/social/@alice';
	private const LOCAL_POST = 'https://cloud.example/apps/social/@alice/1';

	/** @var array<string, Stream> */
	private array $posts = [];
	private StreamRequest $streamRequest;
	private QuoteGrantRequest $grants;
	private FollowsRequest $follows;
	private CurlService $curl;
	/** @var list<string> */
	private array $decided = [];

	protected function setUp(): void {
		$this->streamRequest = $this->createStub(StreamRequest::class);
		$this->streamRequest->method('getStreamById')->willReturnCallback(function (string $id): Stream {
			return $this->posts[$id] ?? throw new StreamNotFoundException();
		});
		$this->streamRequest->method('updateDetails')->willReturnCallback(function (Stream $stream, string $key): void {
			$this->decided[] = $key . '=' . $stream->getQuoteState();
		});
		$this->grants = $this->createStub(QuoteGrantRequest::class);
		$this->follows = $this->createStub(FollowsRequest::class);
		$this->follows->method('getByPersons')->willThrowException(new FollowNotFoundException());
		$this->curl = $this->createStub(CurlService::class);
	}

	private function service(): QuoteAuthorizationService {
		return new QuoteAuthorizationService(
			$this->streamRequest, $this->grants, $this->follows, $this->curl, new NullLogger(),
			$this->createStub(HostBreakerRequest::class),
		);
	}

	private function quoted(string $id = self::QUOTED, string $author = self::BOB, bool $local = false): Note {
		$note = new Note();
		$note->setId($id)->setAttributedTo($author)->setLocal($local);
		$note->setTo(ACore::CONTEXT_PUBLIC);

		return $this->posts[$id] = $note;
	}

	private function quoting(string $quote = self::QUOTED, string $authorization = self::STAMP): Note {
		$note = new Note();
		$note->setId(self::QUOTING)->setAttributedTo(self::CAROL);
		$note->setQuote($quote);
		$note->setQuoteAuthorization($authorization);

		return $note;
	}

	/** @return array<string, mixed> the approval Mastodon serves, as fetched */
	private static function stampDocument(): array {
		$document = json_decode((string)file_get_contents(__DIR__ . '/../Federation/fixtures/mastodon-quote-authorization.json'), true);
		$document['_contentType'] = 'application/activity+json';

		return $document;
	}

	// --- arriving

	public function testAQuoteClaimingAnApprovalIsPendingUntilTheApprovalIsChecked(): void {
		$this->quoted();
		$note = $this->quoting();

		$this->assertTrue($this->service()->assess($note));
		$this->assertSame(Stream::QUOTE_PENDING, $note->getQuoteState());
	}

	/** Only the quoted post's own server can approve a quote of it. */
	public function testAnApprovalFromAnyOtherServerIsNeverChecked(): void {
		$this->quoted();
		$note = $this->quoting(self::QUOTED, 'https://evil.example/quote_authorizations/1');

		$this->assertFalse($this->service()->assess($note));
		$this->assertSame(Stream::QUOTE_PENDING, $note->getQuoteState());
	}

	public function testAQuoteOfOurPostIsDecidedByOurAuthorsPolicy(): void {
		$open = $this->quoted(self::LOCAL_POST, self::ALICE, true);
		$note = $this->quoting(self::LOCAL_POST, '');

		$this->assertFalse($this->service()->assess($note));
		$this->assertSame(Stream::QUOTE_ACCEPTED, $note->getQuoteState());

		// a legacy quote (Misskey, Akkoma) of a post whose author said nobody
		$open->setQuotePolicy(Stream::QUOTE_POLICY_NOBODY);
		$note = $this->quoting(self::LOCAL_POST, '');
		$this->service()->assess($note);
		$this->assertSame(Stream::QUOTE_REJECTED, $note->getQuoteState());

		// and a stamp the quoting server made up is not a grant of ours
		$note = $this->quoting(self::LOCAL_POST, self::LOCAL_POST . '/quote_authorizations/forged');
		$this->service()->assess($note);
		$this->assertSame(Stream::QUOTE_REJECTED, $note->getQuoteState());
	}

	/** Narrowing the policy later does not take back what was granted. */
	public function testAQuoteOurAuthorAlreadyGrantedStaysAccepted(): void {
		$this->quoted(self::LOCAL_POST, self::ALICE, true)->setQuotePolicy(Stream::QUOTE_POLICY_NOBODY);
		$this->grants->method('get')->willReturn(new QuoteGrant());
		$note = $this->quoting(self::LOCAL_POST, self::LOCAL_POST . '/quote_authorizations/x');

		$this->service()->assess($note);

		$this->assertSame(Stream::QUOTE_ACCEPTED, $note->getQuoteState());
	}

	public function testAQuoteWithoutAnApprovalIsLeftAsItIs(): void {
		$this->quoted();
		$note = $this->quoting(self::QUOTED, '');

		$this->assertFalse($this->service()->assess($note));
		$this->assertSame('', $note->getQuoteState());
	}

	public function testOurOwnPostsAndPostsQuotingNothingAreNotJudged(): void {
		$ours = $this->quoting();
		$ours->setLocal(true);
		$this->assertNull($this->service()->assess($ours));

		$plain = new Note();
		$plain->setId(self::QUOTING);
		$this->assertNull($this->service()->assess($plain));
	}

	// --- checking the approval

	private function pendingQuote(): Note {
		$this->quoted();
		$note = $this->quoting();
		$note->setQuoteState(Stream::QUOTE_PENDING);

		return $this->posts[self::QUOTING] = $note;
	}

	public function testAnApprovalThatNamesThisQuoteAcceptsIt(): void {
		$this->pendingQuote();
		$this->curl->method('retrieveObject')->willReturn(self::stampDocument());

		$this->assertTrue($this->service()->verify(self::QUOTING));

		$this->assertSame([Details::QUOTE_STATE . '=' . Stream::QUOTE_ACCEPTED], $this->decided);
	}

	/**
	 * @return iterable<string, array{0: string, 1: mixed}>
	 */
	public static function mismatchProvider(): iterable {
		yield 'another quoting post' => ['interactingObject', 'https://gts.example/users/carol/statuses/other'];
		yield 'another quoted post' => ['interactionTarget', 'https://mastodon.example/users/bob/statuses/other'];
		yield 'somebody else on the quoted server' => ['attributedTo', 'https://mastodon.example/users/mallory'];
		yield 'not a QuoteAuthorization' => ['type', 'Note'];
		yield 'another id' => ['id', 'https://mastodon.example/users/bob/quote_authorizations/other'];
	}

	#[DataProvider('mismatchProvider')]
	public function testAnApprovalOfSomethingElseLeavesTheQuotePending(string $key, mixed $value): void {
		$this->pendingQuote();
		$document = self::stampDocument();
		$document[$key] = $value;
		$this->curl->method('retrieveObject')->willReturn($document);

		$this->assertTrue($this->service()->verify(self::QUOTING));

		$this->assertSame([], $this->decided);
	}

	public function testAnApprovalThatIsGoneRejectsTheQuote(): void {
		$this->pendingQuote();
		$this->curl->method('retrieveObject')->willThrowException(new RequestContentException(self::STAMP, 410));

		$this->assertTrue($this->service()->verify(self::QUOTING));

		$this->assertSame([Details::QUOTE_STATE . '=' . Stream::QUOTE_REJECTED], $this->decided);
	}

	public function testAnUnreachableServerIsAskedAgain(): void {
		$this->pendingQuote();
		$this->curl->method('retrieveObject')->willThrowException(new RequestNetworkException('down'));

		$this->assertFalse($this->service()->verify(self::QUOTING));
		$this->assertSame([], $this->decided);
	}

	public function testTheApprovalWaitsForTheQuotedPost(): void {
		$note = $this->quoting();
		$note->setQuoteState(Stream::QUOTE_PENDING);
		$this->posts[self::QUOTING] = $note;
		$this->curl->method('retrieveObject')->willThrowException(new \LogicException('not fetched before the quoted post is here'));

		$this->assertFalse($this->service()->verify(self::QUOTING));
	}

	public function testAnApprovalServedAsSomethingElseIsNotBelieved(): void {
		$this->pendingQuote();
		$document = self::stampDocument();
		$document['_contentType'] = 'application/json';
		$this->curl->method('retrieveObject')->willReturn($document);

		$this->assertTrue($this->service()->verify(self::QUOTING));
		$this->assertSame([], $this->decided);
	}
}
