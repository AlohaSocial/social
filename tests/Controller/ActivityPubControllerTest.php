<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Controller;

use Exception;
use OCA\Social\Controller\ActivityPubController;
use OCA\Social\Controller\SocialPubController;
use OCA\Social\Db\QuoteGrantRequest;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Exceptions\AccountDoesNotExistException;
use OCA\Social\Exceptions\ActivityPubFormatException;
use OCA\Social\Exceptions\CacheActorDoesNotExistException;
use OCA\Social\Exceptions\InvalidOriginException;
use OCA\Social\Exceptions\ItemNotFoundException;
use OCA\Social\Exceptions\ItemUnknownException;
use OCA\Social\Exceptions\SignatureException;
use OCA\Social\Exceptions\SignatureIsGoneException;
use OCA\Social\Exceptions\SocialAppConfigException;
use OCA\Social\Exceptions\StreamNotFoundException;
use OCA\Social\Exceptions\TooManyRequestsException;
use OCA\Social\Exceptions\UnauthorizedFediverseException;
use OCA\Social\Interfaces\Activity\QuoteRequestInterface;
use OCA\Social\Interfaces\Activity\ReplyRequestInterface;
use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Actor\InstanceActor;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\AnnounceAuthorization;
use OCA\Social\Model\ActivityPub\Object\LikeAuthorization;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Model\ActivityPub\Object\QuoteAuthorization;
use OCA\Social\Model\ActivityPub\Object\ReplyAuthorization;
use OCA\Social\Model\ActivityPub\Object\Story as ApStory;
use OCA\Social\Model\ActivityPub\OrderedCollection;
use OCA\Social\Model\ActivityPub\OrderedCollectionPage;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\Client\MediaAttachment;
use OCA\Social\Model\Client\Story as ClientStory;
use OCA\Social\Model\QuoteGrant;
use OCA\Social\Service\AccountService;
use OCA\Social\Service\AuthorizedFetchService;
use OCA\Social\Service\CacheActorService;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\FediverseDirectoryService;
use OCA\Social\Service\FediverseService;
use OCA\Social\Service\FollowService;
use OCA\Social\Service\ImportService;
use OCA\Social\Service\InboxLimiter;
use OCA\Social\Service\InstanceActorService;
use OCA\Social\Service\InteractionAuthorizationService;
use OCA\Social\Service\PinService;
use OCA\Social\Service\SignatureService;
use OCA\Social\Service\StoryService;
use OCA\Social\Service\StreamQueueService;
use OCA\Social\Service\StreamService;
use OCA\Social\Tools\Exceptions\DateTimeException;
use OCA\Social\Tools\Exceptions\MalformedArrayException;
use OCA\Social\Tools\Exceptions\RequestNetworkException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IConfig;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * TAsync::async() closes PHPUnit's output buffer and sends headers; the
 * controller under test is subclassed so the call is recorded instead.
 */
class AsyncFreeActivityPubController extends ActivityPubController {
	public int $asyncCalls = 0;

	public function async(string $result = ''): void {
		$this->asyncCalls++;
	}
}

#[AllowMockObjectsWithoutExpectations]
class ActivityPubControllerTest extends TestCase {
	/** @var string[] the usernames of the accounts that hide their lists */
	private array $hiding = [];
	private const SOCIAL_URL = 'https://cloud.example/apps/social/';
	private const LD_JSON = 'application/ld+json; profile="https://www.w3.org/ns/activitystreams"';

	/** @var IRequest&Stub */
	private $request;
	/** @var SocialPubController&MockObject */
	private $socialPubController;
	/** @var FediverseService&MockObject */
	private $fediverseService;
	/** @var CacheActorService&MockObject */
	private $cacheActorService;
	/** @var SignatureService&MockObject */
	private $signatureService;
	/** @var StreamQueueService&MockObject */
	private $streamQueueService;
	/** @var ImportService&MockObject */
	private $importService;
	/** @var AccountService&Stub */
	private $accountService;
	/** @var FollowService&MockObject */
	private $followService;
	/** @var StreamService&MockObject */
	private $streamService;
	/** @var StreamRequest&MockObject */
	private $streamRequest;
	/** @var PinService&MockObject */
	private $pinService;
	/** @var InstanceActorService&Stub */
	private $instanceActorService;
	private $authorizedFetchService;
	/** @var StoryService|\PHPUnit\Framework\MockObject\MockObject */
	private $storyService;

	/** The remote account a signed GET resolved to, if a test says so. */
	private ?Person $signedReader = null;
	/** Whether this instance answers only signed GETs. */
	private bool $secureMode = false;
	/** @var ConfigService&Stub */
	private $configService;
	/** @var InboxLimiter&MockObject */
	private $inboxLimiter;
	/** @var QuoteGrantRequest&MockObject */
	private $quoteGrantRequest;
	/** @var IConfig&Stub */
	private $systemConfig;
	/** @var LoggerInterface&MockObject */
	private $logger;
	private AsyncFreeActivityPubController $controller;

	protected function setUp(): void {
		$this->request = $this->createStub(IRequest::class);
		$this->socialPubController = $this->createMock(SocialPubController::class);
		$this->fediverseService = $this->createMock(FediverseService::class);
		$this->cacheActorService = $this->createMock(CacheActorService::class);
		$this->signatureService = $this->createMock(SignatureService::class);
		$this->streamQueueService = $this->createMock(StreamQueueService::class);
		$this->importService = $this->createMock(ImportService::class);
		$this->inboxLimiter = $this->createMock(InboxLimiter::class);
		$this->accountService = $this->createStub(AccountService::class);
		$this->followService = $this->createMock(FollowService::class);
		$this->streamService = $this->createMock(StreamService::class);
		$this->streamRequest = $this->createMock(StreamRequest::class);
		$this->pinService = $this->createMock(PinService::class);
		$this->instanceActorService = $this->createStub(InstanceActorService::class);
		$this->configService = $this->createStub(ConfigService::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		$this->configService->method('getSocialUrl')->willReturn(self::SOCIAL_URL);

		// Response::getHeaders() stamps X-Request-Id from the container's request
		\OC::$server->register(IRequest::class, $this->request);

		$this->storyService = $this->createMock(StoryService::class);
		$this->quoteGrantRequest = $this->createMock(QuoteGrantRequest::class);
		$this->systemConfig = $this->createStub(IConfig::class);
		$this->systemConfig->method('getSystemValueString')->with('secret', '')->willReturn('test-secret');

		$this->authorizedFetchService = $this->createStub(AuthorizedFetchService::class);
		$this->authorizedFetchService->method('reader')->willReturnCallback(
			fn (): ?Person => $this->signedReader
		);
		$this->authorizedFetchService->method('assertReadable')->willReturnCallback(
			function (IRequest $request, ?Person $reader): void {
				if ($this->secureMode && $reader === null) {
					throw new SignatureException('signed requests only');
				}
			}
		);
		$this->authorizedFetchService->method('isSecureMode')->willReturnCallback(
			fn (): bool => $this->secureMode
		);

		$this->hiding = [];
		$hiddenCollections = $this->createStub(\OCA\Social\Service\HiddenCollectionsService::class);
		$hiddenCollections->method('hidesFor')->willReturnCallback(
			fn (Person $actor): bool => in_array($actor->getPreferredUsername(), $this->hiding, true)
		);

		$this->controller = new AsyncFreeActivityPubController(
			$this->request,
			$this->socialPubController,
			$this->fediverseService,
			$this->cacheActorService,
			$this->signatureService,
			$this->streamQueueService,
			$this->importService,
			$this->inboxLimiter,
			$this->accountService,
			$this->followService,
			$this->streamService,
			$this->streamRequest,
			$this->pinService,
			$this->instanceActorService,
			$this->authorizedFetchService,
			$this->storyService,
			$this->createStub(\OCA\Social\Service\FeedService::class),
			$this->quoteGrantRequest,
			$this->systemConfig,
			$this->configService,
			$this->logger,
			$hiddenCollections,
		);
	}

	protected function tearDown(): void {
		\OC::$server->reset();
	}

	/**
	 * The request's headers, by name rather than by a single `with('Accept')`:
	 * the story route also reads `Authorization`, and a mock constrained to
	 * one header fails the call for any other.
	 */
	private function acceptHeader(string $accept, string $authorization = '', string $ifNoneMatch = ''): void {
		$request = $this->request;
		$request->method('getHeader')->willReturnCallback(
			static fn (string $name): string => match (strtolower($name)) {
				'accept' => $accept,
				'authorization' => $authorization,
				'if-none-match' => $ifNoneMatch,
				default => '',
			}
		);
	}

	/** @return Person&MockObject */
	private function localActor(string $username, ?Person $actor = null): Person {
		$actor ??= $this->createMock(Person::class);
		$this->cacheActorService->method('getFromLocalAccount')->with($username)->willReturn($actor);

		return $actor;
	}

	private function assertActivityPubResponse(DataResponse $response, object $expectedData): void {
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame($expectedData, $response->getData());
		$this->assertSame(self::LD_JSON, $response->getHeaders()['Content-Type']);
	}

	/**
	 * $status has no default: what a rejected delivery answers is the whole
	 * point of the inbox's error handling, so every caller states it.
	 */
	private function assertFailure(DataResponse $response, string $exceptionClass, int $status): void {
		$this->assertSame($status, $response->getStatus());
		$data = $response->getData();
		$this->assertSame(-1, $data['status']);
		// several of these routes are public: the class and message of the
		// exception ($exceptionClass here) must never reach the response
		$this->assertSame('request failed', $data['error']);
		$this->assertArrayNotHasKey('exception', $data);
		$this->assertArrayNotHasKey('message', $data);
	}

	// actor()

	/** @return iterable<string, array{string}> */
	public static function activityStreamsAcceptHeaders(): iterable {
		yield 'activity+json' => ['application/activity+json'];
		yield 'ld+json with profile' => ['application/ld+json; profile="https://www.w3.org/ns/activitystreams"'];
		yield 'ld+json among other types' => ['text/html, application/ld+json;q=0.9'];
		yield 'whitespace around type' => [' application/activity+json '];
	}

	#[DataProvider('activityStreamsAcceptHeaders')]
	public function testActorReturnsActivityPubJsonForActivityStreamsClients(string $accept): void {
		$this->acceptHeader($accept);
		$actor = $this->localActor('alice');
		$actor->expects($this->once())->method('setDisplayW3ContextSecurity')->with(true);
		$this->socialPubController->expects($this->never())->method('actor');

		$response = $this->controller->actor('alice');

		$this->assertActivityPubResponse($response, $actor);
	}

	/** @return iterable<string, array{string}> */
	public static function humanAcceptHeaders(): iterable {
		yield 'browser' => ['text/html,application/xhtml+xml,*/*;q=0.8'];
		yield 'plain json' => ['application/json'];
		yield 'no header' => [''];
	}

	#[DataProvider('humanAcceptHeaders')]
	public function testActorFallsBackToPublicPageForBrowsers(string $accept): void {
		$this->acceptHeader($accept);
		$page = new TemplateResponse('social', 'main');
		$this->socialPubController->expects($this->once())->method('actor')->with('alice')->willReturn($page);
		$this->cacheActorService->expects($this->never())->method('getFromLocalAccount');

		$this->assertSame($page, $this->controller->actor('alice'));
	}

	public function testActorAliasBehavesLikeActor(): void {
		$this->acceptHeader('application/activity+json');
		$actor = $this->localActor('alice');

		$this->assertActivityPubResponse($this->controller->actorAlias('alice'), $actor);
	}

	public function testActorAliasFallsBackToPublicPageForBrowsers(): void {
		$this->acceptHeader('text/html');
		$page = new TemplateResponse('social', 'main');
		$this->socialPubController->method('actor')->with('bob')->willReturn($page);

		$this->assertSame($page, $this->controller->actorAlias('bob'));
	}

	public function testUnknownActorIsA404(): void {
		$this->acceptHeader('application/activity+json');
		$this->cacheActorService->method('getFromLocalAccount')
			->willThrowException(new CacheActorDoesNotExistException('nope'));

		$response = $this->controller->actor('ghost');

		$this->assertFailure($response, CacheActorDoesNotExistException::class, Http::STATUS_NOT_FOUND);
	}

	/** A lost actor cache row is rebuilt from the account instead of answering a peer with 404. */
	public function testActorRebuildsAMissingCacheRow(): void {
		$this->acceptHeader('application/activity+json');
		$this->cacheActorService->method('getFromLocalAccount')
			->willThrowException(new CacheActorDoesNotExistException('cache row gone'));
		$actor = $this->createMock(Person::class);
		$actor->method('getId')->willReturn('https://cloud.example/@alice');
		$actor->method('getPreferredUsername')->willReturn('alice');
		$actor->method('setDisplayW3ContextSecurity')->willReturnSelf();
		$this->accountService->method('getCachedLocalActor')->with('alice')->willReturn($actor);

		$response = $this->controller->actor('alice');

		$this->assertActivityPubResponse($response, $actor);
	}

	/** @return iterable<string, array{string}> */
	public static function refusedActivityStreamsAcceptHeaders(): iterable {
		yield 'another JSON-LD profile' => ['application/ld+json; profile="https://example.org/other"'];
		yield 'q=0 on activity+json' => ['application/activity+json;q=0'];
		yield 'q=0 on profiled ld+json' => ['application/ld+json; profile="https://www.w3.org/ns/activitystreams"; q=0.0'];
	}

	#[DataProvider('refusedActivityStreamsAcceptHeaders')]
	public function testActorIgnoresRefusedActivityStreamsRanges(string $accept): void {
		$this->acceptHeader($accept);
		$page = new TemplateResponse('social', 'main');
		$this->socialPubController->expects($this->once())->method('actor')->with('alice')->willReturn($page);
		$this->cacheActorService->expects($this->never())->method('getFromLocalAccount');

		$this->assertSame($page, $this->controller->actor('alice'));
	}

	public function testActorNegotiationAcceptsUppercaseMediaType(): void {
		$this->acceptHeader('APPLICATION/ACTIVITY+JSON');
		$actor = $this->localActor('alice');
		$actor->method('setDisplayW3ContextSecurity')->willReturnSelf();

		$this->assertActivityPubResponse($this->controller->actor('alice'), $actor);
	}

	public function testActorAnswersAnUnchangedDocumentWith304(): void {
		$ifNoneMatch = '';
		$this->request->method('getHeader')->willReturnCallback(
			static function (string $name) use (&$ifNoneMatch): string {
				return match (strtolower($name)) {
					'accept' => 'application/activity+json',
					'if-none-match' => $ifNoneMatch,
					default => '',
				};
			}
		);
		$actor = $this->localActor('alice');
		$actor->method('setDisplayW3ContextSecurity')->willReturnSelf();

		$first = $this->controller->actor('alice');
		$ifNoneMatch = $first->getHeaders()['ETag'] ?? '';
		$this->assertNotSame('', $ifNoneMatch);
		$this->assertSame('public, no-cache', $first->getHeaders()['Cache-Control']);
		$this->assertSame('Accept', $first->getHeaders()['Vary']);

		$again = $this->controller->actor('alice');

		$this->assertSame(Http::STATUS_NOT_MODIFIED, $again->getStatus());
		$this->assertSame($ifNoneMatch, $again->getHeaders()['ETag']);
		$this->assertSame([], $again->getData());
	}

	public function testInSecureModeASignedActorFetchIsNotPubliclyCached(): void {
		$this->secureMode = true;
		$this->signedReader = $this->createStub(Person::class);
		$ifNoneMatch = '';
		$this->request->method('getHeader')->willReturnCallback(
			static function (string $name) use (&$ifNoneMatch): string {
				return match (strtolower($name)) {
					'accept' => 'application/activity+json',
					'if-none-match' => $ifNoneMatch,
					default => '',
				};
			}
		);
		$actor = $this->localActor('alice');
		$actor->method('setDisplayW3ContextSecurity')->willReturnSelf();

		$first = $this->controller->actor('alice');
		$ifNoneMatch = $first->getHeaders()['ETag'] ?? '';
		$this->assertNotSame('', $ifNoneMatch);
		$this->assertSame('private, no-cache', $first->getHeaders()['Cache-Control']);
		$this->assertSame('Accept, Signature, Signature-Input', $first->getHeaders()['Vary']);

		$built = $this->controller->buildResponse($first, 'activity+json');
		self::assertSame('private, no-cache', $built->getHeaders()['Cache-Control']);

		$again = $this->controller->actor('alice');

		$this->assertSame(Http::STATUS_NOT_MODIFIED, $again->getStatus());
		$this->assertSame('private, no-cache', $again->getHeaders()['Cache-Control']);
		$this->assertSame('Accept, Signature, Signature-Input', $again->getHeaders()['Vary']);
	}

	// sharedInbox() / inbox()

	private function signedRequestFrom(string $origin, int $time = 1700000000, string $signedBy = ''): void {
		$this->signatureService->method('checkRequest')
			->willReturnCallback(function (
				IRequest $request, string $body, int &$requestTime, string &$signer = '',
			) use ($origin, $time, $signedBy): string {
				$requestTime = $time;
				$signer = $signedBy;

				return $origin;
			});
	}

	/** @return ACore&MockObject */
	private function incomingActivity(string $token = 'req-token'): ACore {
		$activity = $this->createMock(ACore::class);
		$activity->method('getRequestToken')->willReturn($token);
		$this->importService->method('importFromJson')->willReturn($activity);

		return $activity;
	}

	public function testAThrottledSharedInboxDeliveryIs429AndSkipsSignatureWork(): void {
		$this->inboxLimiter->method('assertAllowed')
			->willThrowException(new TooManyRequestsException());
		$this->signatureService->expects($this->never())->method('checkRequest');
		$this->importService->expects($this->never())->method('importFromJson');

		$response = $this->controller->sharedInbox();

		$this->assertSame(Http::STATUS_TOO_MANY_REQUESTS, $response->getStatus());
	}

	public function testAThrottledUserInboxDeliveryIs429(): void {
		$this->inboxLimiter->method('assertAllowed')
			->willThrowException(new TooManyRequestsException());
		$this->importService->expects($this->never())->method('importFromJson');

		$this->assertSame(
			Http::STATUS_TOO_MANY_REQUESTS,
			$this->controller->inbox('alice')->getStatus()
		);
	}

	/**
	 * The per-origin ceiling is spent on the origin the signature proved, not on
	 * the keyId as it arrived: an unverified name is anyone's to write, and
	 * charging it would let a stranger throttle the instance it names.
	 */
	public function testTheOriginCeilingIsChargedOnlyAfterTheSignatureVerified(): void {
		$this->signedRequestFrom('remote.example');
		$this->inboxLimiter->expects($this->once())->method('assertOriginAllowed')
			->with('remote.example')
			->willThrowException(new TooManyRequestsException());
		$this->importService->expects($this->never())->method('importFromJson');

		$this->assertSame(
			Http::STATUS_TOO_MANY_REQUESTS,
			$this->controller->sharedInbox()->getStatus()
		);
	}

	public function testSharedInboxRejectsRequestsWithInvalidSignature(): void {
		$this->signatureService->method('checkRequest')->willThrowException(new SignatureException('bad signature'));
		$this->importService->expects($this->never())->method('importFromJson');
		$this->importService->expects($this->never())->method('parseIncomingRequest');

		$response = $this->controller->sharedInbox();

		// a signature that does not verify is not a fault of this server, and a
		// peer must not redeliver it: 500 had it retrying for two days
		$this->assertFailure($response, SignatureException::class, Http::STATUS_UNAUTHORIZED);
		$this->assertSame(0, $this->controller->asyncCalls);
	}

	public function testSharedInboxAcknowledgesActivitiesFromGoneActorsWithoutImporting(): void {
		$this->signatureService->method('checkRequest')->willThrowException(new SignatureIsGoneException());
		$this->importService->expects($this->never())->method('importFromJson');

		$response = $this->controller->sharedInbox();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['result' => [], 'status' => 1], $response->getData());
	}

	public function testSharedInboxRejectsUnauthorizedInstances(): void {
		$this->signedRequestFrom('https://blocked.example');
		$this->fediverseService->method('authorized')->with('https://blocked.example')
			->willThrowException(new UnauthorizedFediverseException('blocked'));
		$this->importService->expects($this->never())->method('importFromJson');

		// blocking an instance has to *end* its deliveries; answering 500 made
		// each one come back a dozen times
		$this->assertFailure(
			$this->controller->sharedInbox(), UnauthorizedFediverseException::class, Http::STATUS_FORBIDDEN
		);
	}

	public function testSharedInboxImportsTheActivityAndTagsItsOrigin(): void {
		$this->signedRequestFrom('https://remote.example', 1234);
		// the signer's origin on the way in, and the origin the activity ends
		// up carrying once it has been read
		$this->fediverseService->expects($this->exactly(2))->method('authorized')
			->with('https://remote.example')->willReturn(true);
		$activity = $this->incomingActivity('tok-1');
		$activity->method('getOrigin')->willReturn('https://remote.example');
		$this->signatureService->method('checkObject')->with($activity)->willReturn(false);
		$activity->expects($this->once())->method('setOrigin')
			->with('https://remote.example', SignatureService::ORIGIN_HEADER, 1234);
		$this->importService->expects($this->once())->method('parseIncomingRequest')->with($activity);
		$this->streamQueueService->expects($this->once())->method('cacheStreamByToken')->with('tok-1');

		$response = $this->controller->sharedInbox();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(1, $response->getData()['status']);
		$this->assertSame(1, $this->controller->asyncCalls, 'response is flushed before the queue is processed');
	}

	/**
	 * A Linked Data signature moves the origin off the host that delivered the
	 * request and onto the object's own actor. Only the deliverer was ever
	 * checked against the block list, so a relay forwarding for a blocked
	 * domain had its activities stored.
	 */
	public function testSharedInboxRefusesALinkedDataSignedActivityFromABlockedOrigin(): void {
		$this->signedRequestFrom('https://relay.example');
		$activity = $this->incomingActivity();
		$this->signatureService->method('checkObject')->willReturn(true);
		$this->importService->method('readSignedPart')->willReturnArgument(0);
		$activity->method('getOrigin')->willReturn('blocked.example');
		$this->fediverseService->method('authorized')->willReturnCallback(
			static function (string $origin): bool {
				if ($origin === 'blocked.example') {
					throw new UnauthorizedFediverseException($origin);
				}

				return true;
			}
		);
		$this->importService->expects($this->never())->method('parseIncomingRequest');

		$this->assertFailure(
			$this->controller->sharedInbox(), UnauthorizedFediverseException::class, Http::STATUS_FORBIDDEN
		);
	}

	public function testSharedInboxKeepsLinkedDataSignatureOriginWhenPresent(): void {
		$this->signedRequestFrom('https://remote.example');
		$activity = $this->incomingActivity();
		$this->signatureService->method('checkObject')->willReturn(true);
		$activity->expects($this->never())->method('setOrigin');

		$this->assertSame(Http::STATUS_OK, $this->controller->sharedInbox()->getStatus());
	}

	public function testSharedInboxMakesTheSignerAnswerForTheActivity(): void {
		// the host matching proves the server, not the person: without this the
		// holder of any account on a server can act as anybody else on it
		$this->signedRequestFrom('https://remote.example', 1234, 'https://remote.example/users/mallory');
		$activity = $this->incomingActivity('tok-1');
		$this->signatureService->method('checkObject')->willReturn(false);
		$this->signatureService->expects($this->once())->method('assertSignerSpeaksFor')
			->with('https://remote.example/users/mallory', $activity);

		$this->assertSame(Http::STATUS_OK, $this->controller->sharedInbox()->getStatus());
	}

	public function testSharedInboxRefusesAnActivityItsSignerMayNotSpeakFor(): void {
		$this->signedRequestFrom('https://remote.example', 1234, 'https://remote.example/users/mallory');
		$this->incomingActivity();
		$this->signatureService->method('checkObject')->willReturn(false);
		$this->signatureService->method('assertSignerSpeaksFor')
			->willThrowException(new InvalidOriginException('not yours'));

		$response = $this->controller->sharedInbox();

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
	}

	/**
	 * A reply forwarded by the server of the post it answers (AP §7.1.2),
	 * written on a server that makes no Linked Data signatures.
	 */
	private function forwardedActivity(string $type, string $objectId, string $actorId): void {
		$this->configService->method('getCloudHost')->willReturn('cloud.example');
		$this->signedRequestFrom('https://mastodon.example', 1234, 'https://mastodon.example/users/carol');
		$activity = $this->incomingActivity();
		$activity->method('getType')->willReturn($type);
		$activity->method('getActorId')->willReturn($actorId);
		$activity->method('hasObject')->willReturn(false);
		$activity->method('getObjectId')->willReturn($objectId);
		$this->signatureService->method('checkObject')->willReturn(false);
		$this->signatureService->method('assertSignerSpeaksFor')
			->willThrowException(new InvalidOriginException('not yours'));
	}

	public function testAForwardedCreateIsFetchedFromItsOriginNotImported(): void {
		$this->forwardedActivity('Create', 'https://gts.example/users/dan/statuses/1', 'https://gts.example/users/dan');
		$this->importService->expects($this->never())->method('parseIncomingRequest');
		$this->streamQueueService->expects($this->once())->method('queueFetch')
			->with($this->isString(), 'https://gts.example/users/dan/statuses/1')
			->willReturn(true);
		$this->streamQueueService->expects($this->once())->method('cacheStreamByToken');

		$this->assertSame(Http::STATUS_ACCEPTED, $this->controller->sharedInbox()->getStatus());
		$this->assertSame(1, $this->controller->asyncCalls);
	}

	public function testAForwardedUpdateReachesTheUserInboxTooAndIsFetched(): void {
		$this->forwardedActivity('Update', 'https://gts.example/users/dan/statuses/1', 'https://gts.example/users/dan');
		$this->localActor('alice');
		$this->importService->expects($this->never())->method('parseIncomingRequest');
		$this->streamQueueService->expects($this->once())->method('queueFetch')->willReturn(true);

		$this->assertSame(Http::STATUS_ACCEPTED, $this->controller->inbox('alice')->getStatus());
	}

	public function testAForwardedObjectOffItsActorsHostIsNotFetched(): void {
		// an actor on one server "creating" an object on another is no reason
		// to go and fetch it: the answer could not be theirs
		$this->forwardedActivity('Create', 'https://elsewhere.example/notes/1', 'https://gts.example/users/dan');
		$this->importService->expects($this->never())->method('parseIncomingRequest');
		$this->streamQueueService->expects($this->never())->method('queueFetch');

		$this->assertSame(Http::STATUS_ACCEPTED, $this->controller->sharedInbox()->getStatus());
	}

	public function testALocalObjectIsNeverFetchedBackFromThisServer(): void {
		$this->forwardedActivity('Create', 'https://cloud.example/apps/social/@alice/1', 'https://cloud.example/apps/social/@alice');
		$this->streamQueueService->expects($this->never())->method('queueFetch');

		$this->assertSame(Http::STATUS_ACCEPTED, $this->controller->sharedInbox()->getStatus());
	}

	public function testAForwardedDeleteIsAcknowledgedAndDropped(): void {
		$this->forwardedActivity('Delete', 'https://gts.example/users/dan/statuses/1', 'https://gts.example/users/dan');
		$this->importService->expects($this->never())->method('parseIncomingRequest');
		$this->streamQueueService->expects($this->never())->method('queueFetch');

		$this->assertSame(Http::STATUS_ACCEPTED, $this->controller->sharedInbox()->getStatus());
	}

	public function testAFollowItsSignerMayNotSpeakForIsStillRefused(): void {
		$this->forwardedActivity('Follow', 'https://cloud.example/apps/social/@alice', 'https://gts.example/users/dan');
		$this->streamQueueService->expects($this->never())->method('queueFetch');

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller->sharedInbox()->getStatus());
	}

	public function testARequestTakenInOnceIsAcknowledgedAndNotProcessedAgain(): void {
		$this->signedRequestFrom('https://remote.example');
		$this->signatureService->method('isReplayed')->willReturn(true);
		$this->importService->expects($this->never())->method('importFromJson');
		$this->signatureService->expects($this->never())->method('rememberRequest');

		$this->assertSame(Http::STATUS_OK, $this->controller->sharedInbox()->getStatus());
	}

	public function testATakenInRequestIsRemembered(): void {
		$this->signedRequestFrom('https://remote.example');
		$this->incomingActivity();
		$this->signatureService->method('checkObject')->willReturn(true);
		$this->signatureService->expects($this->once())->method('rememberRequest');

		$this->assertSame(Http::STATUS_OK, $this->controller->sharedInbox()->getStatus());
	}

	public function testAFailedRequestIsNotRememberedSoItsRetryIsProcessed(): void {
		$this->signedRequestFrom('https://remote.example');
		$this->incomingActivity();
		$this->signatureService->method('checkObject')->willReturn(true);
		$this->importService->method('parseIncomingRequest')->willThrowException(new \RuntimeException('database went away'));
		$this->signatureService->expects($this->never())->method('rememberRequest');

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $this->controller->sharedInbox()->getStatus());
	}

	public function testSharedInboxLetsALinkedDataSignatureSpeakForAForwardedActivity(): void {
		// a relayed or forwarded activity is signed by the server that passed it
		// on; the signature on the object itself is what vouches for the actor
		$this->signedRequestFrom('https://relay.example', 1234, 'https://relay.example/actor');
		$this->incomingActivity();
		$this->signatureService->method('checkObject')->willReturn(true);
		$this->signatureService->expects($this->never())->method('assertSignerSpeaksFor');
		$this->signatureService->method('signerSpeaksFor')->willReturn(false);
		// and the activity is read from what that signature covers
		$signed = $this->createStub(ACore::class);
		$this->importService->expects($this->once())->method('readSignedPart')->willReturn($signed);
		$this->importService->expects($this->once())->method('parseIncomingRequest')->with($this->identicalTo($signed));

		$this->assertSame(Http::STATUS_OK, $this->controller->sharedInbox()->getStatus());
	}

	public function testAnActivityItsActorDeliveredIsReadWhole(): void {
		$this->signedRequestFrom('https://remote.example');
		$activity = $this->incomingActivity();
		$this->signatureService->method('checkObject')->willReturn(true);
		$this->signatureService->method('signerSpeaksFor')->willReturn(true);
		$this->importService->expects($this->never())->method('readSignedPart');
		$this->importService->expects($this->once())->method('parseIncomingRequest')->with($this->identicalTo($activity));

		$this->assertSame(Http::STATUS_OK, $this->controller->sharedInbox()->getStatus());
	}

	public function testSharedInboxIgnoresUnknownActivityTypes(): void {
		$this->signedRequestFrom('https://remote.example');
		$this->incomingActivity('tok-2');
		$this->importService->method('parseIncomingRequest')->willThrowException(new ItemUnknownException());
		$this->streamQueueService->expects($this->once())->method('cacheStreamByToken')->with('tok-2');

		$response = $this->controller->sharedInbox();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(1, $response->getData()['status']);
	}

	/**
	 * An activity with no handler used to be answered 200 with nothing written
	 * anywhere: the only symptom of a whole class of activity being ignored was
	 * that nothing happened, which is indistinguishable from the peer never
	 * having sent it. This line is the app's most useful federation diagnostic.
	 */
	public function testAnUnhandledActivityIsLoggedWithItsTypeAndOrigin(): void {
		$this->signedRequestFrom('remote.example');
		$activity = $this->incomingActivity();
		$activity->method('getType')->willReturn('Arrive');
		$activity->method('getId')->willReturn('https://remote.example/activities/1');
		$activity->method('getActorId')->willReturn('https://remote.example/users/bob');
		$activity->method('getObjectId')->willReturn('https://remote.example/places/1');
		$this->importService->method('parseIncomingRequest')
			->willThrowException(new ItemUnknownException('no interface'));

		$logged = [];
		$this->logger->expects($this->once())
			->method('notice')
			->willReturnCallback(function (string $message, array $context) use (&$logged): void {
				$logged = $context;
			});

		$this->assertSame(Http::STATUS_OK, $this->controller->sharedInbox()->getStatus());

		$this->assertSame('Arrive', $logged['activityType']);
		$this->assertSame('remote.example', $logged['origin']);
		$this->assertSame('https://remote.example/activities/1', $logged['activity']);
		$this->assertSame('https://remote.example/users/bob', $logged['actor']);
		$this->assertSame('https://remote.example/places/1', $logged['object']);
	}

	public function testAnUnhandledActivityOnAUserInboxIsLoggedToo(): void {
		$this->signedRequestFrom('remote.example');
		$this->localActor('alice');
		$activity = $this->incomingActivity();
		$activity->method('getType')->willReturn('Arrive');
		$this->importService->method('parseIncomingRequest')
			->willThrowException(new ItemUnknownException());

		$this->logger->expects($this->once())->method('notice');

		$this->assertSame(Http::STATUS_OK, $this->controller->inbox('alice')->getStatus());
	}

	/**
	 * An activity whose own `type` has no model here never became an item, so
	 * the import throws. That used to answer 500, which makes a peer redeliver
	 * something we will never understand for as long as its queue allows.
	 */
	public function testAnActivityOfAnEntirelyUnknownTypeIsAcceptedAndLogged(): void {
		$this->signedRequestFrom('remote.example');
		$this->importService->method('importFromJson')
			->willThrowException(new ItemUnknownException('Arrive'));
		$this->logger->expects($this->once())->method('notice');

		$response = $this->controller->sharedInbox();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(1, $response->getData()['status']);
	}

	public function testInboxRejectsRequestsWithInvalidSignature(): void {
		$this->signatureService->method('checkRequest')->willThrowException(new SignatureException('bad'));
		$this->cacheActorService->expects($this->never())->method('getFromLocalAccount');
		$this->importService->expects($this->never())->method('importFromJson');

		$this->assertFailure(
			$this->controller->inbox('alice'), SignatureException::class, Http::STATUS_UNAUTHORIZED
		);
	}

	public function testBothInboxesRefuseAnActivityForALocalActorBeforeVerifyingIt(): void {
		$this->signedRequestFrom('https://remote.example');
		$this->localActor('alice');
		$this->incomingActivity('tok-local');
		$this->signatureService->method('assertRemoteActor')
			->willThrowException(new InvalidOriginException('local actor'));
		$this->signatureService->expects($this->never())->method('checkObject');
		$this->importService->expects($this->never())->method('parseIncomingRequest');

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller->sharedInbox()->getStatus());
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller->inbox('alice')->getStatus());
	}

	public function testInboxFailsForUnknownLocalUser(): void {
		$this->signedRequestFrom('https://remote.example');
		$this->cacheActorService->method('getFromLocalAccount')->with('ghost')
			->willThrowException(new CacheActorDoesNotExistException());
		$this->importService->expects($this->never())->method('importFromJson');

		$this->assertFailure(
			$this->controller->inbox('ghost'), CacheActorDoesNotExistException::class, Http::STATUS_NOT_FOUND
		);
	}

	public function testInboxImportsActivityForExistingLocalUser(): void {
		$this->signedRequestFrom('https://remote.example', 99);
		$this->localActor('alice');
		$activity = $this->incomingActivity('tok-3');
		$this->signatureService->method('checkObject')->willReturn(false);
		$activity->expects($this->once())->method('setOrigin')->with('https://remote.example', SignatureService::ORIGIN_HEADER, 99);
		$this->importService->expects($this->once())->method('parseIncomingRequest')->with($activity);
		$this->streamQueueService->expects($this->once())->method('cacheStreamByToken')->with('tok-3');

		$response = $this->controller->inbox('alice');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(1, $this->controller->asyncCalls);
	}

	/**
	 * The status is the only thing a peer reads to decide what to do with the
	 * activity it could not deliver, and Mastodon re-queues a 5xx with backoff
	 * for about two days. Every one of these used to be a 500, so refusing a
	 * delivery — blocking an instance most of all — multiplied its traffic
	 * instead of ending it.
	 *
	 * @return iterable<string, array{Exception, int}>
	 */
	public static function inboxRejections(): iterable {
		yield 'blocked instance' => [new UnauthorizedFediverseException('blocked'), Http::STATUS_FORBIDDEN];
		yield 'bad signature' => [new SignatureException('does not verify'), Http::STATUS_UNAUTHORIZED];
		yield 'incomplete signature header' => [new MalformedArrayException('keyId'), Http::STATUS_UNAUTHORIZED];
		yield 'origin mismatch' => [new InvalidOriginException('signed by someone else'), Http::STATUS_UNAUTHORIZED];
		yield 'unparseable date' => [new DateTimeException('not a date'), Http::STATUS_BAD_REQUEST];
		yield 'key host unreachable' => [new RequestNetworkException('timeout'), Http::STATUS_SERVICE_UNAVAILABLE];
		yield 'key fetch in backoff' => [
			new SignatureException('attempted too recently', Http::STATUS_SERVICE_UNAVAILABLE),
			Http::STATUS_SERVICE_UNAVAILABLE,
		];
		yield 'a fault of our own' => [new SocialAppConfigException('no url'), Http::STATUS_INTERNAL_SERVER_ERROR];
	}

	#[DataProvider('inboxRejections')]
	public function testARejectedDeliveryAnswersWhatTheRejectionActuallyIs(Exception $e, int $status): void {
		$this->signatureService->method('checkRequest')->willThrowException($e);

		$this->assertFailure($this->controller->sharedInbox(), get_class($e), $status);
	}

	public function testAMalformedBodyIsRefusedOnceInsteadOfRedelivered(): void {
		$this->signedRequestFrom('https://remote.example');
		$this->importService->method('importFromJson')
			->willThrowException(new ActivityPubFormatException('not json'));

		$this->assertFailure(
			$this->controller->sharedInbox(), ActivityPubFormatException::class, Http::STATUS_BAD_REQUEST
		);
	}

	public function testTheUserInboxRefusesABlockedInstanceWithoutInvitingARetry(): void {
		$this->signedRequestFrom('https://blocked.example');
		$this->fediverseService->method('authorized')
			->willThrowException(new UnauthorizedFediverseException('blocked'));

		$this->assertFailure(
			$this->controller->inbox('alice'), UnauthorizedFediverseException::class, Http::STATUS_FORBIDDEN
		);
	}

	/**
	 * The per-user inbox moves the origin onto a Linked Data signature's actor
	 * just as the shared one does, and has to put that origin to the access
	 * list too: the relay that delivered it is not who it came from.
	 */
	public function testTheUserInboxRefusesALinkedDataSignedActivityFromABlockedOrigin(): void {
		$this->signedRequestFrom('https://relay.example');
		$this->localActor('alice');
		$activity = $this->incomingActivity();
		$this->signatureService->method('checkObject')->willReturn(true);
		$this->importService->method('readSignedPart')->willReturnArgument(0);
		$activity->method('getOrigin')->willReturn('blocked.example');
		$this->fediverseService->method('authorized')->willReturnCallback(
			static function (string $origin): bool {
				if ($origin === 'blocked.example') {
					throw new UnauthorizedFediverseException($origin);
				}

				return true;
			}
		);
		$this->importService->expects($this->never())->method('parseIncomingRequest');

		$this->assertFailure(
			$this->controller->inbox('alice'), UnauthorizedFediverseException::class, Http::STATUS_FORBIDDEN
		);
	}

	public function testInboxAcknowledgesGoneSignatures(): void {
		$this->signatureService->method('checkRequest')->willThrowException(new SignatureIsGoneException());

		$response = $this->controller->inbox('alice');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(1, $response->getData()['status']);
	}

	// getInbox()

	public function testGetInboxReturnsAnEmptyOrderedCollection(): void {
		$actor = $this->localActor('alice');
		$actor->method('getInbox')->willReturn('https://cloud.example/apps/social/@alice/inbox');

		$response = $this->controller->getInbox('alice');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(self::LD_JSON, $response->getHeaders()['Content-Type']);
		$collection = $response->getData();
		$this->assertInstanceOf(OrderedCollection::class, $collection);
		$this->assertSame('https://cloud.example/apps/social/@alice/inbox', $collection->getId());
		$this->assertSame(0, $collection->getTotalItems());
		$this->assertSame('OrderedCollection', $collection->jsonSerialize()['type']);
	}

	public function testGetInboxOfUnknownUserIs404(): void {
		$this->cacheActorService->method('getFromLocalAccount')->willThrowException(new CacheActorDoesNotExistException());

		$response = $this->controller->getInbox('ghost');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame([], $response->getData());
	}

	// outbox() / followers() / following()

	public function testOutboxReturnsTheActorsOutboxCollection(): void {
		$actor = $this->localActor('alice');
		$collection = new OrderedCollection();
		$this->streamService->method('getOutboxCollection')->with($actor)->willReturn($collection);

		$this->assertActivityPubResponse($this->controller->outbox('alice'), $collection);
	}

	public function testOutboxOfUnknownUserFails(): void {
		$this->cacheActorService->method('getFromLocalAccount')->willThrowException(new CacheActorDoesNotExistException());

		$this->assertFailure(
			$this->controller->outbox('ghost'), CacheActorDoesNotExistException::class,
			Http::STATUS_INTERNAL_SERVER_ERROR
		);
	}

	public function testFeaturedServesThePinnedPostsAsAnOrderedCollection(): void {
		$actor = new Person();
		$actor->setId('https://cloud.example/@alice');
		$actor->setFeatured('https://cloud.example/@alice/collections/featured');
		$this->localActor('alice', $actor);

		$first = new Note();
		$first->setId('https://cloud.example/@alice/notes/2');
		$second = new Note();
		$second->setId('https://cloud.example/@alice/notes/1');
		$this->pinService->method('getPinnedPosts')->with('https://cloud.example/@alice')
			->willReturn([$first, $second]);

		$response = $this->controller->featured('alice');
		$this->assertSame(Http::STATUS_OK, $response->getStatus());

		/** @var OrderedCollection $collection */
		$collection = $response->getData();
		$this->assertInstanceOf(OrderedCollection::class, $collection);
		$this->assertSame('https://cloud.example/@alice/collections/featured', $collection->getId());
		$this->assertSame(2, $collection->getTotalItems());
		$this->assertSame(
			['https://cloud.example/@alice/notes/2', 'https://cloud.example/@alice/notes/1'],
			array_column($collection->getOrderedItems(), 'id'),
			'the posts themselves are inlined, newest pin first'
		);
	}

	/**
	 * A row read with its author joined is flagged for complete details, and
	 * exported that way it carries the stored document as `source`, the whole
	 * author as `actor_info` and this app's counters and queue state.
	 */
	private function bookkeptNote(string $id): Note {
		$author = new Person();
		$author->setId('https://cloud.example/@alice');
		$note = new Note();
		$note->setId($id);
		$note->setAttributedTo('https://cloud.example/@alice');
		$note->setActor($author);
		$note->setSource('{"id":"' . $id . '"}');
		$note->setCompleteDetails(true);

		return $note;
	}

	private function assertNoBookkeeping(array $object): void {
		foreach (['source', 'actor_info', 'details', 'cache', 'action', 'publishedTime'] as $key) {
			$this->assertArrayNotHasKey($key, $object);
		}
	}

	public function testTheOutboxServesNoInternalBookkeeping(): void {
		$actor = new Person();
		$actor->setId('https://cloud.example/@alice');
		$actor->setOutbox('https://cloud.example/@alice/outbox');
		$this->localActor('alice', $actor);
		$this->streamRequest->method('getPublicByAuthor')
			->willReturn([$this->bookkeptNote('https://cloud.example/@alice/notes/1')]);

		$page = json_decode((string)json_encode($this->controller->outbox('alice', '1')->getData()), true);

		$this->assertNoBookkeeping($page['orderedItems'][0]['object']);
	}

	public function testTheFeaturedCollectionServesNoInternalBookkeeping(): void {
		$actor = new Person();
		$actor->setId('https://cloud.example/@alice');
		$this->localActor('alice', $actor);
		$this->pinService->method('getPinnedPosts')
			->willReturn([$this->bookkeptNote('https://cloud.example/@alice/notes/1')]);

		$collection = json_decode((string)json_encode($this->controller->featured('alice')->getData()), true);

		$this->assertNoBookkeeping($collection['orderedItems'][0]);
	}

	public function testFeaturedAlwaysServesActivityPubEvenToBrowsers(): void {
		// unlike followers/following there is no public page to fall back to
		$this->acceptHeader('text/html');
		$actor = new Person();
		$actor->setId('https://cloud.example/@alice');
		$this->localActor('alice', $actor);
		$this->pinService->method('getPinnedPosts')->willReturn([]);

		$this->assertSame(self::LD_JSON, $this->controller->featured('alice')->getHeaders()['Content-Type']);
	}

	public function testFeaturedOfUnknownUserIsANotFound(): void {
		$this->cacheActorService->method('getFromLocalAccount')->willThrowException(new CacheActorDoesNotExistException());

		$this->assertFailure(
			$this->controller->featured('ghost'), CacheActorDoesNotExistException::class, Http::STATUS_NOT_FOUND
		);
	}

	public function testFollowersReturnsCollectionForActivityStreamsClients(): void {
		$this->acceptHeader('application/activity+json');
		$actor = $this->localActor('alice');
		$collection = new OrderedCollection();
		$this->followService->method('getFollowersCollection')->with($actor)->willReturn($collection);

		$this->assertActivityPubResponse($this->controller->followers('alice'), $collection);
	}

	public function testFollowersFallsBackToPublicPageForBrowsers(): void {
		$this->acceptHeader('text/html');
		$page = new TemplateResponse('social', 'main');
		$this->socialPubController->expects($this->once())->method('followers')->with('alice')->willReturn($page);
		$this->followService->expects($this->never())->method('getFollowersCollection');

		$this->assertSame($page, $this->controller->followers('alice'));
	}

	public function testFollowingReturnsCollectionForActivityStreamsClients(): void {
		$this->acceptHeader('application/ld+json');
		$actor = $this->localActor('alice');
		$collection = new OrderedCollection();
		$this->followService->method('getFollowingCollection')->with($actor)->willReturn($collection);

		$this->assertActivityPubResponse($this->controller->following('alice'), $collection);
	}

	public function testFollowingFallsBackToPublicPageForBrowsers(): void {
		$this->acceptHeader('text/html');
		$page = new TemplateResponse('social', 'main');
		$this->socialPubController->expects($this->once())->method('following')->with('alice')->willReturn($page);

		$this->assertSame($page, $this->controller->following('alice'));
	}

	/**
	 * `?page=1` used to answer with the collection again, whose `first` pointed
	 * at itself: a consumer following it looped or gave up, and nobody could
	 * enumerate a local actor's followers.
	 */
	public function testFollowersWithAPageParameterReturnsARealPage(): void {
		$this->acceptHeader('application/activity+json');
		$actor = $this->localActor('alice');
		$page = new OrderedCollectionPage();
		$this->followService->expects($this->once())
			->method('getFollowersPage')
			->with($actor, 2)
			->willReturn($page);
		$this->followService->expects($this->never())->method('getFollowersCollection');

		$this->assertActivityPubResponse($this->controller->followers('alice', '2'), $page);
	}

	/** Mastodon refuses a page of a hidden list; the collection still carries the count. */
	public function testAPageOfAHiddenListIsRefused(): void {
		$this->acceptHeader('application/activity+json');
		$this->localActor('alice', (new Person())->setPreferredUsername('alice'));
		$this->hiding = ['alice'];
		$this->followService->expects($this->never())->method('getFollowersPage');
		$this->followService->expects($this->never())->method('getFollowingPage');

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller->followers('alice', '1')->getStatus());
		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller->following('alice', '', 'https://cloud.example/follow/1')->getStatus());
	}

	/** `?page=true` is how Mastodon asks for the first page. */
	public function testAPageParameterOfTrueMeansTheFirstPage(): void {
		$this->acceptHeader('application/activity+json');
		$actor = $this->localActor('alice');
		$page = new OrderedCollectionPage();
		$this->followService->expects($this->once())
			->method('getFollowersPage')
			->with($actor, 1)
			->willReturn($page);

		$this->assertActivityPubResponse($this->controller->followers('alice', 'true'), $page);
	}

	/** @return iterable<string, array{string}> */
	public static function unusablePageParameters(): iterable {
		yield 'absent' => [''];
		yield 'zero' => ['0'];
		yield 'negative' => ['-1'];
		yield 'not a number' => ['second'];
		yield 'an expression' => ['1 OR 1'];
	}

	#[DataProvider('unusablePageParameters')]
	public function testAnUnusablePageParameterServesTheCollectionItself(string $page): void {
		$this->acceptHeader('application/activity+json');
		$actor = $this->localActor('alice');
		$collection = new OrderedCollection();
		$this->followService->method('getFollowersCollection')->with($actor)->willReturn($collection);
		$this->followService->expects($this->never())->method('getFollowersPage');

		$this->assertActivityPubResponse($this->controller->followers('alice', $page), $collection);
	}

	public function testFollowingWithAPageParameterReturnsARealPage(): void {
		$this->acceptHeader('application/activity+json');
		$actor = $this->localActor('alice');
		$page = new OrderedCollectionPage();
		$this->followService->expects($this->once())
			->method('getFollowingPage')
			->with($actor, 3)
			->willReturn($page);

		$this->assertActivityPubResponse($this->controller->following('alice', '3'), $page);
	}

	public function testOutboxWithAPageParameterReturnsTheCreateActivitiesOfThatPage(): void {
		$actor = new Person();
		$actor->setId('https://cloud.example/@alice');
		$actor->setOutbox('https://cloud.example/@alice/outbox');
		$this->localActor('alice', $actor);

		$note = new Note();
		$note->setId('https://cloud.example/@alice/notes/1');
		$note->setAttributedTo('https://cloud.example/@alice');
		$note->setContent('<p>hello</p>');
		$note->setTo(ACore::CONTEXT_PUBLIC);
		$this->streamRequest->expects($this->once())
			->method('getPublicByAuthor')
			->with('https://cloud.example/@alice', OrderedCollection::PAGE_SIZE, 0)
			->willReturn([$note]);
		$this->streamService->expects($this->never())->method('getOutboxCollection');

		$response = $this->controller->outbox('alice', '1');
		/** @var OrderedCollectionPage $page */
		$page = $response->getData();

		$this->assertInstanceOf(OrderedCollectionPage::class, $page);
		$this->assertSame('https://cloud.example/@alice/outbox?page=1', $page->getId());
		$this->assertSame('https://cloud.example/@alice/outbox', $page->getPartOf());
		$this->assertSame('', $page->getNext(), 'a page that is not full is the last one');
		$this->assertSame('', $page->getPrev());

		$items = json_decode(json_encode($page), true)['orderedItems'];
		$this->assertCount(1, $items);
		$this->assertSame('Create', $items[0]['type']);
		$this->assertSame('https://cloud.example/@alice/notes/1/activity', $items[0]['id']);
		$this->assertSame('https://cloud.example/@alice', $items[0]['actor']);
		$this->assertSame('https://cloud.example/@alice/notes/1', $items[0]['object']['id']);
		$this->assertSame('<p>hello</p>', $items[0]['object']['content']);
		$this->assertSame(ACore::CONTEXT_PUBLIC, $items[0]['to']);
		$this->assertArrayNotHasKey(
			'@context', $items[0], 'an activity nested inside a page is not a document root'
		);
		$this->assertArrayNotHasKey('@context', $items[0]['object']);
	}

	public function testAFullOutboxPagePointsAtTheNextOne(): void {
		$actor = new Person();
		$actor->setId('https://cloud.example/@alice');
		$actor->setOutbox('https://cloud.example/@alice/outbox');
		$this->localActor('alice', $actor);

		$posts = [];
		for ($i = 0; $i < OrderedCollection::PAGE_SIZE; $i++) {
			$note = new Note();
			$note->setId('https://cloud.example/@alice/notes/' . $i);
			$note->setAttributedTo('https://cloud.example/@alice');
			$note->setNid((string)(1790000000000000100 - $i));
			$posts[] = $note;
		}
		$this->streamRequest->method('getPublicByAuthor')->willReturn($posts);

		/** @var OrderedCollectionPage $page */
		$page = $this->controller->outbox('alice', '2')->getData();

		// the next page starts below this one's last post, not at an offset
		$this->assertSame(
			'https://cloud.example/@alice/outbox?page=true&max_id=' . (1790000000000000100 - OrderedCollection::PAGE_SIZE + 1),
			$page->getNext()
		);
		$this->assertSame('https://cloud.example/@alice/outbox?page=1', $page->getPrev());
	}

	/**
	 * A cursor page reads below its cursor rather than at an offset: page
	 * 2,500 used to read and discard 100,000 posts first, on every fetch.
	 */
	public function testAnOutboxCursorPageIsReadBelowItsCursor(): void {
		$actor = new Person();
		$actor->setId('https://cloud.example/@alice');
		$actor->setOutbox('https://cloud.example/@alice/outbox');
		$this->localActor('alice', $actor);

		$this->streamRequest->expects($this->once())->method('getPublicByAuthor')
			->with('https://cloud.example/@alice', OrderedCollection::PAGE_SIZE, 0, '1790000000000000077')
			->willReturn([]);

		/** @var OrderedCollectionPage $page */
		$page = $this->controller->outbox('alice', 'true', '1790000000000000077')->getData();

		$this->assertSame('https://cloud.example/@alice/outbox?page=true&max_id=1790000000000000077', $page->getId());
		$this->assertSame('', $page->getNext());
	}

	public function testAnOutboxCursorThatIsNotANidStartsNoPage(): void {
		$actor = new Person();
		$actor->setId('https://cloud.example/@alice');
		$actor->setOutbox('https://cloud.example/@alice/outbox');
		$this->localActor('alice', $actor);

		$this->streamRequest->expects($this->never())->method('getPublicByAuthor');

		/** @var OrderedCollectionPage $page */
		$page = $this->controller->outbox('alice', 'true', "1' OR 1=1")->getData();

		$this->assertSame([], $page->getOrderedItems());
	}

	public function testFollowersOfUnknownUserFails(): void {
		$this->acceptHeader('application/activity+json');
		$this->cacheActorService->method('getFromLocalAccount')->willThrowException(new CacheActorDoesNotExistException());

		$this->assertFailure(
			$this->controller->followers('ghost'), CacheActorDoesNotExistException::class,
			Http::STATUS_INTERNAL_SERVER_ERROR
		);
	}

	// displayPost()

	/** @return iterable<string, array{string, string}> */
	public static function reservedTokens(): iterable {
		yield 'outbox' => ['outbox', 'getOutboxCollection'];
		yield 'Outbox, mixed case' => ['Outbox', 'getOutboxCollection'];
	}

	#[DataProvider('reservedTokens')]
	public function testDisplayPostRoutesReservedTokensToTheCollections(string $token, string $method): void {
		$this->acceptHeader('application/activity+json');
		$actor = $this->localActor('alice');
		$collection = new OrderedCollection();
		$this->streamService->expects($this->once())->method($method)->with($actor)->willReturn($collection);
		$this->streamService->expects($this->never())->method('getStreamById');

		$this->assertActivityPubResponse($this->controller->displayPost('alice', $token), $collection);
	}

	public function testDisplayPostRoutesFollowersTokenToTheFollowersCollection(): void {
		$this->acceptHeader('application/activity+json');
		$actor = $this->localActor('alice');
		$collection = new OrderedCollection();
		$this->followService->expects($this->once())->method('getFollowersCollection')->with($actor)->willReturn($collection);

		$this->assertActivityPubResponse($this->controller->displayPost('alice', 'FOLLOWERS'), $collection);
	}

	public function testDisplayPostRoutesFollowingTokenToTheFollowingCollection(): void {
		$this->acceptHeader('application/activity+json');
		$actor = $this->localActor('alice');
		$collection = new OrderedCollection();
		$this->followService->expects($this->once())->method('getFollowingCollection')->with($actor)->willReturn($collection);

		$this->assertActivityPubResponse($this->controller->displayPost('alice', 'following'), $collection);
	}

	public function testDisplayPostReturnsTheStreamAsActivityPub(): void {
		$this->acceptHeader('application/activity+json');
		$viewer = $this->createStub(Person::class);
		$this->accountService->method('getCurrentViewer')->willReturn($viewer);
		$this->streamService->expects($this->once())->method('setViewer')->with($viewer);
		$stream = $this->createMock(Stream::class);
		$stream->method('isLocal')->willReturn(true);
		$this->streamService->method('getStreamById')->with(self::SOCIAL_URL . '@alice/abc123', true)->willReturn($stream);
		$stream->expects($this->once())->method('setCompleteDetails')->with(false);

		$this->assertActivityPubResponse($this->controller->displayPost('alice', 'abc123'), $stream);
	}

	public function testDisplayPostWorksForAnonymousActivityPubClients(): void {
		$this->acceptHeader('application/activity+json');
		$this->accountService->method('getCurrentViewer')->willThrowException(new AccountDoesNotExistException());
		$this->streamService->expects($this->never())->method('setViewer');
		$stream = $this->createStub(Stream::class);
		$stream->method('isLocal')->willReturn(true);
		$this->streamService->method('getStreamById')->willReturn($stream);

		$this->assertActivityPubResponse($this->controller->displayPost('alice', 'abc123'), $stream);
	}

	/**
	 * A row under one of this instance's post ids that was not written here
	 * was taken from another server's answer, and serving it would vouch for
	 * it as the local author's own.
	 */
	public function testDisplayPostOfARowNotWrittenHereIs404(): void {
		$this->acceptHeader('application/activity+json');
		$this->accountService->method('getCurrentViewer')->willThrowException(new AccountDoesNotExistException());
		$stream = $this->createMock(Stream::class);
		$stream->method('isLocal')->willReturn(false);
		$stream->expects($this->never())->method('setCompleteDetails');
		$this->streamService->method('getStreamById')->willReturn($stream);

		$response = $this->controller->displayPost('alice', 'abc123');

		$this->assertFailure($response, StreamNotFoundException::class, Http::STATUS_NOT_FOUND);
	}

	/**
	 * The controller with a directory that knows what tube.example,
	 * tube.local:9000 and pixelfed.example run, and `publish_video_objects`
	 * at `$mode`.
	 */
	private function controllerKnowingSoftware(string $mode): AsyncFreeActivityPubController {
		$directory = $this->createStub(FediverseDirectoryService::class);
		$directory->method('knownSoftware')->willReturnCallback(
			static fn (string $server): string => [
				'tube.example' => 'peertube', 'tube.local:9000' => 'peertube', 'pixelfed.example' => 'pixelfed',
			][$server] ?? ''
		);
		$config = $this->createStub(ConfigService::class);
		$config->method('getSocialUrl')->willReturn(self::SOCIAL_URL);
		$config->method('videoObjectMode')->willReturn($mode);

		return new AsyncFreeActivityPubController(
			$this->request, $this->socialPubController, $this->fediverseService, $this->cacheActorService,
			$this->signatureService, $this->streamQueueService, $this->importService, $this->inboxLimiter,
			$this->accountService, $this->followService, $this->streamService, $this->streamRequest,
			$this->pinService, $this->instanceActorService, $this->authorizedFetchService, $this->storyService,
			$this->createStub(\OCA\Social\Service\FeedService::class), $this->quoteGrantRequest,
			$this->systemConfig, $config, $this->logger, null, $directory,
		);
	}

	/** A local post that is one video, which records the shape it is asked for. */
	private function servedVideo(): Note&MockObject {
		$video = $this->createMock(Note::class);
		$video->method('isLocal')->willReturn(true);
		$video->method('isPublic')->willReturn(true);
		$video->method('getAttachments')->willReturn([(new MediaAttachment())->setId('7')->setType('video')]);
		$this->accountService->method('getCurrentViewer')->willThrowException(new AccountDoesNotExistException());
		$this->streamService->method('getStreamById')->willReturn($video);

		return $video;
	}

	private function signedBy(string $actorId): void {
		$reader = new Person();
		$reader->setId($actorId);
		$this->signedReader = $reader;
	}

	/**
	 * PeerTube fetches the object it was sent, signed by its instance actor,
	 * and drops it unless it is a `Video`: a server known to run PeerTube is
	 * served the `Video`, whatever the default.
	 */
	public function testAVideoFetchedByPeerTubeIsServedAsAVideo(): void {
		$this->acceptHeader('application/activity+json');
		$this->signedBy('https://tube.example/accounts/peertube');
		$video = $this->servedVideo();
		$video->expects($this->once())->method('setVideoRepresentationOverride')->with(true);

		$response = $this->controllerKnowingSoftware(ConfigService::VIDEO_OBJECTS_AUTO)->displayPost('alice', 'abc123');

		$this->assertSame('private, no-cache', $response->getHeaders()['Cache-Control']);
		$this->assertSame('Accept, Signature, Signature-Input', $response->getHeaders()['Vary']);
	}

	/** A PeerTube on a port of its own is known by host and port. */
	public function testAVideoFetchedByPeerTubeOnItsOwnPortIsServedAsAVideo(): void {
		$this->acceptHeader('application/activity+json');
		$this->signedBy('http://tube.local:9000/accounts/peertube');
		$video = $this->servedVideo();
		$video->expects($this->once())->method('setVideoRepresentationOverride')->with(true);

		$this->controllerKnowingSoftware(ConfigService::VIDEO_OBJECTS_AUTO)->displayPost('alice', 'abc123');
	}

	public function testAVideoFetchedByPixelfedIsServedAsANote(): void {
		$this->acceptHeader('application/activity+json');
		$this->signedBy('https://pixelfed.example/i/actor');
		$video = $this->servedVideo();
		$video->expects($this->once())->method('setVideoRepresentationOverride')->with(false);

		$response = $this->controllerKnowingSoftware(ConfigService::VIDEO_OBJECTS_ON)->displayPost('alice', 'abc123');

		$this->assertSame('private, no-cache', $response->getHeaders()['Cache-Control']);
		$this->assertSame('Accept, Signature, Signature-Input', $response->getHeaders()['Vary']);
	}

	/** An unsigned fetch, an unknown server, or `off`: the default, untouched. */
	public function testOtherwiseTheDefaultShapeIsServed(): void {
		$this->acceptHeader('application/activity+json');
		$video = $this->servedVideo();
		$video->expects($this->never())->method('setVideoRepresentationOverride');

		$unsigned = $this->controllerKnowingSoftware(ConfigService::VIDEO_OBJECTS_AUTO)->displayPost('alice', 'abc123');
		$this->assertSame('public, no-cache', $unsigned->getHeaders()['Cache-Control']);
		$this->signedBy('https://mastodon.example/actor');
		$unknown = $this->controllerKnowingSoftware(ConfigService::VIDEO_OBJECTS_AUTO)->displayPost('alice', 'abc123');
		$this->assertSame('public, no-cache', $unknown->getHeaders()['Cache-Control']);
		$this->signedBy('https://tube.example/accounts/peertube');
		$modeOff = $this->controllerKnowingSoftware(ConfigService::VIDEO_OBJECTS_OFF)->displayPost('alice', 'abc123');
		$this->assertSame('public, no-cache', $modeOff->getHeaders()['Cache-Control']);
	}

	public function testDisplayPostOfUnknownStreamIs404WithTheLookedUpId(): void {
		$this->acceptHeader('application/activity+json');
		$this->accountService->method('getCurrentViewer')->willThrowException(new AccountDoesNotExistException());
		$this->streamService->method('getStreamById')->willThrowException(new StreamNotFoundException());

		$response = $this->controller->displayPost('alice', 'missing');

		$this->assertFailure($response, StreamNotFoundException::class, Http::STATUS_NOT_FOUND);
		$this->assertSame(self::SOCIAL_URL . '@alice/missing', $response->getData()['stream']);
	}

	/**
	 * A browser is somebody reading, and who they are decides between the app
	 * and the public page. `SocialPubController` knows both; the ActivityPub
	 * half only has to keep out of the way — resolving the post here as well
	 * would read it twice, once as nobody.
	 */
	#[DataProvider('humanAcceptHeaders')]
	public function testDisplayPostHandsABrowserToThePublicController(string $accept): void {
		$this->acceptHeader($accept);
		$page = new TemplateResponse('social', 'main');
		$this->socialPubController->expects($this->once())->method('displayPost')
			->with('alice', '1789250751711653456')->willReturn($page);
		$this->streamService->expects($this->never())->method('getStreamById');
		$this->streamService->expects($this->never())->method('getStreamByNid');

		$this->assertSame($page, $this->controller->displayPost('alice', '1789250751711653456'));
	}

	public function testDisplayPostStillRoutesReservedTokensForBrowsers(): void {
		$this->acceptHeader('text/html');
		$page = new TemplateResponse('social', 'main');
		$this->socialPubController->expects($this->once())->method('followers')->with('alice')->willReturn($page);
		$this->socialPubController->expects($this->never())->method('displayPost');

		$this->assertSame($page, $this->controller->displayPost('alice', 'followers'));
	}

	// instanceActor()

	/**
	 * Every outbound signed fetch names this document's URL as its `keyId`; a
	 * peer running authorized-fetch dereferences it before answering, so a
	 * signature naming a key nobody can find is worse than no signature.
	 */
	public function testTheInstanceActorIsServedAsActivityPub(): void {
		$actor = new InstanceActor();
		$actor->setId(self::SOCIAL_URL . 'actor');
		$this->instanceActorService->method('getActor')->willReturn($actor);

		$response = $this->controller->instanceActor();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(self::LD_JSON, $response->getHeaders()['Content-Type']);
		$this->assertSame($actor, $response->getData());
	}

	/** An instance that cannot produce one says so rather than half-serving it. */
	public function testAnInstanceActorThatCannotBeBuiltIsA404(): void {
		$this->instanceActorService->method('getActor')
			->willThrowException(new SocialAppConfigException('no cloud address yet'));

		$response = $this->controller->instanceActor();

		$this->assertFailure($response, SocialAppConfigException::class, Http::STATUS_NOT_FOUND);
	}

	// replies()

	public function testRepliesServesTheCollectionOfAPost(): void {
		$post = $this->quotablePost();
		$collection = new OrderedCollection();
		$this->streamService->expects($this->once())
			->method('getRepliesCollection')
			->with($this->identicalTo($post))
			->willReturn($collection);

		$response = $this->controller->replies('alice', 'abc123');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(self::LD_JSON, $response->getHeaders()['Content-Type']);
		$this->assertSame($collection, $response->getData());
	}

	/** @return iterable<string, array{string, int}> */
	public static function requestedReplyPages(): iterable {
		yield 'a numbered page' => ['2', 2];
		yield "Mastodon's page=true, which means the first" => ['true', 1];
	}

	#[DataProvider('requestedReplyPages')]
	public function testRepliesServesTheRequestedPage(string $page, int $expected): void {
		$this->quotablePost();
		$collectionPage = new OrderedCollectionPage();
		$this->streamService->expects($this->once())
			->method('getRepliesPage')
			->with($this->anything(), $expected)
			->willReturn($collectionPage);

		$response = $this->controller->replies('alice', 'abc123', $page);

		$this->assertSame($collectionPage, $response->getData());
	}

	/** Somebody else's replies live under an id this instance does not own. */
	public function testRepliesOfARemotePostIsA404(): void {
		$post = $this->quotablePost();
		$post->setLocal(false);
		$this->streamService->expects($this->never())->method('getRepliesCollection');

		$response = $this->controller->replies('alice', 'abc123');

		$this->assertFailure($response, ItemUnknownException::class, Http::STATUS_NOT_FOUND);
	}

	/**
	 * A followers-only or direct post is not confirmed to exist to a reader it
	 * was not addressed to -- displayPost() answers them a 404 -- and its
	 * replies collection is a list of ids that are enough to go and fetch
	 * the replies, so it answers the same.
	 */
	public function testRepliesOfAPostNotAddressedToThePublicIsA404(): void {
		foreach ([Stream::TYPE_FOLLOWERS, Stream::TYPE_DIRECT] as $visibility) {
			$this->setUp();
			$post = $this->quotablePost();
			$post->setVisibility($visibility);
			$this->streamService->expects($this->never())->method('getRepliesCollection');

			$response = $this->controller->replies('alice', 'abc123');

			$this->assertFailure($response, ItemUnknownException::class, Http::STATUS_NOT_FOUND);
		}
	}

	/** Unlisted names the public collection in `cc`; anybody may read it, so anybody may read its replies. */
	public function testRepliesOfAnUnlistedPostAreServed(): void {
		$post = $this->quotablePost();
		$post->setVisibility(Stream::TYPE_UNLISTED);
		$this->streamService->method('getRepliesCollection')->willReturn(new OrderedCollection());

		$this->assertSame(Http::STATUS_OK, $this->controller->replies('alice', 'abc123')->getStatus());
	}

	public function testRepliesOfAnUnknownPostIsA404(): void {
		$this->streamService->method('getStreamById')->willThrowException(new StreamNotFoundException());

		$response = $this->controller->replies('alice', 'missing');

		$this->assertFailure($response, StreamNotFoundException::class, Http::STATUS_NOT_FOUND);
		$this->assertSame(self::SOCIAL_URL . '@alice/missing', $response->getData()['stream']);
	}

	// likes() and dislikes()

	/** PeerTube fetches both counts for every video it takes in. */
	public function testTheLikesAndDislikesOfAPostAreServed(): void {
		$post = $this->quotablePost();
		$likes = new OrderedCollection();
		$dislikes = new OrderedCollection();
		$this->streamService->method('getRatesCollection')->willReturnCallback(
			fn (Stream $of, string $path): OrderedCollection => ($of === $post && $path === Stream::LIKES_PATH) ? $likes : $dislikes
		);

		$response = $this->controller->likes('alice', 'abc123');
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(self::LD_JSON, $response->getHeaders()['Content-Type']);
		$this->assertSame($likes, $response->getData());

		$this->assertSame($dislikes, $this->controller->dislikes('alice', 'abc123')->getData());
	}

	/** The same post that has no public replies collection has no public counts. */
	public function testTheCountsOfAPostNotAddressedToThePublicAreA404(): void {
		foreach ([Stream::TYPE_FOLLOWERS, Stream::TYPE_DIRECT] as $visibility) {
			$this->setUp();
			$post = $this->quotablePost();
			$post->setVisibility($visibility);
			$this->streamService->expects($this->never())->method('getRatesCollection');

			$this->assertFailure($this->controller->likes('alice', 'abc123'), ItemUnknownException::class, Http::STATUS_NOT_FOUND);
			$this->assertFailure($this->controller->dislikes('alice', 'abc123'), ItemUnknownException::class, Http::STATUS_NOT_FOUND);
		}
	}

	public function testTheCountsOfARemotePostAreA404(): void {
		$this->quotablePost()->setLocal(false);

		$this->assertFailure($this->controller->likes('alice', 'abc123'), ItemUnknownException::class, Http::STATUS_NOT_FOUND);
	}

	// displayQuoteAuthorization()

	private function quotablePost(string $token = 'abc123'): Note {
		$post = new Note();
		$post->setId(self::SOCIAL_URL . '@alice/' . $token);
		$post->setAttributedTo(self::SOCIAL_URL . '@alice');
		$post->setLocal(true);
		$post->setVisibility(Stream::TYPE_PUBLIC);
		$this->streamService->method('getStreamById')->with($post->getId())->willReturn($post);

		return $post;
	}

	public function testQuoteAuthorizationNamesTheAuthorAndBothPosts(): void {
		$quoted = $this->quotablePost();
		$quoting = 'https://remote.example/users/bob/statuses/7';
		$stamp = QuoteRequestInterface::stamp($quoting);

		$response = $this->controller->displayQuoteAuthorization('alice', 'abc123', $stamp);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(self::LD_JSON, $response->getHeaders()['Content-Type']);
		$authorization = $response->getData();
		$this->assertInstanceOf(QuoteAuthorization::class, $authorization);
		$this->assertSame($quoted->getAttributedTo(), $authorization->getAttributedTo());
		$this->assertSame($quoting, $authorization->getInteractingObject());
		$this->assertSame($quoted->getId(), $authorization->getInteractionTarget());
	}

	/**
	 * The document has to be served from the URI it claims, or a verifier that
	 * compares the two treats it as somebody else's approval.
	 */
	public function testQuoteAuthorizationIdIsTheUrlItWasFetchedFrom(): void {
		$this->quotablePost();
		$stamp = QuoteRequestInterface::stamp('https://remote.example/users/bob/statuses/7');

		$response = $this->controller->displayQuoteAuthorization('alice', 'abc123', $stamp);

		$this->assertSame(
			self::SOCIAL_URL . '@alice/abc123/quote_authorizations/' . $stamp,
			$response->getData()->getId()
		);
	}

	/**
	 * The `Accept` and this endpoint have to agree about what the URI in the
	 * `Accept` means, or every approval we grant is a dead link.
	 */
	public function testTheApprovalUriWeFederateIsTheOneThisEndpointAnswers(): void {
		$quoted = $this->quotablePost();
		$quoting = 'https://remote.example/users/bob/statuses/7';
		$granted = $quoted->getId() . '/quote_authorizations/' . QuoteRequestInterface::stamp($quoting);

		$path = substr($granted, strlen(self::SOCIAL_URL));
		$this->assertSame(1, preg_match('#^@(.+?)/(.+?)/quote_authorizations/(.+)$#', $path, $m));

		$response = $this->controller->displayQuoteAuthorization($m[1], $m[2], $m[3]);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame($granted, $response->getData()->getId());
		$this->assertSame($quoting, $response->getData()->getInteractingObject());
	}

	public function testQuoteAuthorizationOfAnUnknownPostIs404(): void {
		$this->streamService->method('getStreamById')->willThrowException(new StreamNotFoundException());

		$response = $this->controller->displayQuoteAuthorization('alice', 'missing', QuoteRequestInterface::stamp('https://remote.example/1'));

		$this->assertFailure($response, StreamNotFoundException::class, Http::STATUS_NOT_FOUND);
		$this->assertSame(self::SOCIAL_URL . '@alice/missing', $response->getData()['stream']);
	}

	/**
	 * The stamp is only the quoting post's id encoded, so anybody can mint
	 * one. For a post whose author lets only followers quote it, the
	 * approval exists where the author's server accepted that request --
	 * `QuoteRequestInterface::accept()` wrote it down -- and nowhere else.
	 */
	public function testAFollowersOnlyQuotePolicyApprovesOnlyTheQuotesThatWereGranted(): void {
		$post = $this->quotablePost();
		$post->setQuotePolicy(Stream::QUOTE_POLICY_FOLLOWERS);
		$granted = 'https://remote.example/users/bob/statuses/7';
		$this->quoteGrantRequest->method('get')
			->willReturnCallback(static fn (string $target, string $quoting): ?QuoteGrant
				=> ($target === $post->getId() && $quoting === $granted) ? new QuoteGrant() : null);

		$approved = $this->controller->displayQuoteAuthorization('alice', 'abc123', QuoteRequestInterface::stamp($granted));
		$this->assertSame(Http::STATUS_OK, $approved->getStatus());
		$this->assertSame($granted, $approved->getData()->getInteractingObject());

		$minted = $this->controller->displayQuoteAuthorization(
			'alice', 'abc123', QuoteRequestInterface::stamp('https://remote.example/users/mallory/statuses/9')
		);
		$this->assertFailure($minted, ItemUnknownException::class, Http::STATUS_NOT_FOUND);
	}

	/** A post nobody may quote approves nothing, whatever the stamp says. */
	public function testANobodyQuotePolicyApprovesNoQuote(): void {
		$post = $this->quotablePost();
		$post->setQuotePolicy(Stream::QUOTE_POLICY_NOBODY);
		$this->quoteGrantRequest->method('get')->willReturn(null);

		$response = $this->controller->displayQuoteAuthorization('alice', 'abc123', QuoteRequestInterface::stamp('https://remote.example/1'));

		$this->assertFailure($response, ItemUnknownException::class, Http::STATUS_NOT_FOUND);
	}

	/** A post open to everybody's quotes needs no grant row: the policy is the approval. */
	public function testAPublicQuotePolicyApprovesWithoutAGrant(): void {
		$this->quotablePost()->setQuotePolicy(Stream::QUOTE_POLICY_PUBLIC);
		$this->quoteGrantRequest->expects($this->never())->method('get');

		$response = $this->controller->displayQuoteAuthorization('alice', 'abc123', QuoteRequestInterface::stamp('https://remote.example/1'));

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	/**
	 * A post narrowed after the approval was granted stops being quotable, and
	 * the approval has to stop with it — a verifier that re-checks is how the
	 * author's change of mind reaches the other server.
	 */
	public function testQuoteAuthorizationIsWithdrawnOnceThePostIsNoLongerQuotable(): void {
		$post = $this->quotablePost();
		$post->setVisibility(Stream::TYPE_FOLLOWERS);
		$this->quoteGrantRequest->method('get')->willReturn(null);

		$response = $this->controller->displayQuoteAuthorization('alice', 'abc123', QuoteRequestInterface::stamp('https://remote.example/1'));

		$this->assertFailure($response, ItemUnknownException::class, Http::STATUS_NOT_FOUND);
	}

	/** Somebody else's post is not ours to grant permission over. */
	public function testQuoteAuthorizationIsNotServedForARemotePost(): void {
		$post = $this->quotablePost();
		$post->setLocal(false);

		$response = $this->controller->displayQuoteAuthorization('alice', 'abc123', QuoteRequestInterface::stamp('https://remote.example/1'));

		$this->assertFailure($response, ItemUnknownException::class, Http::STATUS_NOT_FOUND);
	}

	/** @return iterable<string, array{string}> */
	public static function unservableStamps(): iterable {
		yield 'not base64 at all' => ['not a stamp'];
		yield 'padded, which we never emit' => [rtrim(strtr(base64_encode('https://remote.example/1'), '+/', '-_'), '=') . '='];
		yield 'base64 of something that is not an address' => [rtrim(strtr(base64_encode('../../admin'), '+/', '-_'), '=')];
		// decodes to exactly the same URI as `aHR0cHM6Ly9yZW1vdGUuZXhhbXBsZS8xMg`,
		// in the unused low bits of the last character: base64 spells some byte
		// strings more than one way, and only one of those spellings is a URI
		// this server ever handed out
		yield 'a second spelling of a stamp we do emit' => ['aHR0cHM6Ly9yZW1vdGUuZXhhbXBsZS8xMh'];
		yield 'empty' => [''];
	}

	#[DataProvider('unservableStamps')]
	public function testAStampWeNeverIssuedGetsNoApproval(string $stamp): void {
		$this->quotablePost();

		$response = $this->controller->displayQuoteAuthorization('alice', 'abc123', $stamp);

		$this->assertFailure($response, ItemUnknownException::class, Http::STATUS_NOT_FOUND);
	}

	/**
	 * The approval is a public statement about a public post; reading it must
	 * not depend on, or reveal, who is asking.
	 */
	public function testQuoteAuthorizationIsServedWithoutAViewer(): void {
		$this->quotablePost();
		$this->streamService->expects($this->never())->method('setViewer');

		$response = $this->controller->displayQuoteAuthorization('alice', 'abc123', QuoteRequestInterface::stamp('https://remote.example/1'));

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testTheApprovalSerialisesAsAQuoteAuthorizationDocument(): void {
		$this->quotablePost();
		$quoting = 'https://remote.example/users/bob/statuses/7';

		$exported = $this->controller
			->displayQuoteAuthorization('alice', 'abc123', QuoteRequestInterface::stamp($quoting))
			->getData()
			->exportAsActivityPub();

		$this->assertSame('QuoteAuthorization', $exported['type']);
		$this->assertSame(self::SOCIAL_URL . '@alice', $exported['attributedTo']);
		$this->assertSame($quoting, $exported['interactingObject']);
		$this->assertSame(self::SOCIAL_URL . '@alice/abc123', $exported['interactionTarget']);
		$this->assertContains(
			'QuoteAuthorization',
			array_keys(end($exported['@context'])),
			'the document names a type no reader can resolve without the FEP-044f terms'
		);
	}

	// displayReplyAuthorization(): the URL accepted in a ReplyRequest must be
	// fetchable by GoToSocial, and a private post must not disclose an approval.

	public function testReplyAuthorizationUriAcceptedByTheHandlerIsDereferenceable(): void {
		$target = $this->quotablePost();
		$reply = 'https://remote.example/users/bob/statuses/reply-7';
		$stamp = ReplyRequestInterface::authorizationStamp($reply, $target->getId(), 'test-secret');
		$authorizationUrl = $target->getId() . '/reply_authorizations/' . $stamp;

		$response = $this->controller->displayReplyAuthorization('alice', 'abc123', $stamp);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(self::LD_JSON, $response->getHeaders()['Content-Type']);
		$this->assertInstanceOf(ReplyAuthorization::class, $response->getData());
		$this->assertSame($authorizationUrl, $response->getData()->getId());
		$this->assertSame($reply, $response->getData()->getInteractingObject());
		$this->assertSame($target->getId(), $response->getData()->getInteractionTarget());
	}

	public function testReplyAuthorizationIsNotDereferenceableForRestrictedPosts(): void {
		$post = $this->quotablePost();
		$post->setVisibility(Stream::TYPE_FOLLOWERS);
		$reply = 'https://remote.example/users/bob/statuses/reply-7';
		$stamp = ReplyRequestInterface::authorizationStamp($reply, $post->getId(), 'test-secret');

		$response = $this->controller->displayReplyAuthorization('alice', 'abc123', $stamp);

		$this->assertFailure($response, ItemUnknownException::class, Http::STATUS_NOT_FOUND);
	}

	/**
	 * The `LikeAuthorization` and `AnnounceAuthorization` named in the Accept
	 * of a GoToSocial `LikeRequest` or `AnnounceRequest` are served at their
	 * id, as GoToSocial dereferences them to verify an interaction.
	 */
	public function testLikeAndAnnounceAuthorizationsAreDereferenceable(): void {
		$target = $this->quotablePost();
		$like = 'https://gts.example/users/erin/liked/01J0GTS';
		$boost = 'https://gts.example/users/erin/statuses/01J0GTS';
		$likeStamp = InteractionAuthorizationService::stamp(InteractionAuthorizationService::KIND_LIKE, $like, $target->getId(), 'test-secret');
		$boostStamp = InteractionAuthorizationService::stamp(InteractionAuthorizationService::KIND_ANNOUNCE, $boost, $target->getId(), 'test-secret');

		$liked = $this->controller->displayLikeAuthorization('alice', 'abc123', $likeStamp);
		$boosted = $this->controller->displayAnnounceAuthorization('alice', 'abc123', $boostStamp);

		$this->assertSame(Http::STATUS_OK, $liked->getStatus());
		$this->assertInstanceOf(LikeAuthorization::class, $liked->getData());
		$this->assertSame($target->getId() . '/like_authorizations/' . $likeStamp, $liked->getData()->getId());
		$this->assertSame($like, $liked->getData()->getInteractingObject());
		$this->assertSame($target->getId(), $liked->getData()->getInteractionTarget());
		$this->assertSame('gts:LikeAuthorization', $liked->getData()->exportAsActivityPub()['@context'][1]['LikeAuthorization']);
		$this->assertInstanceOf(AnnounceAuthorization::class, $boosted->getData());
		$this->assertSame($boost, $boosted->getData()->getInteractingObject());
	}

	/** A stamp issued for one kind of interaction authorizes no other. */
	public function testAnInteractionAuthorizationIsNotServedForAnotherKind(): void {
		$target = $this->quotablePost();
		$like = 'https://gts.example/users/erin/liked/01J0GTS';
		$likeStamp = InteractionAuthorizationService::stamp(InteractionAuthorizationService::KIND_LIKE, $like, $target->getId(), 'test-secret');

		$this->assertFailure($this->controller->displayAnnounceAuthorization('alice', 'abc123', $likeStamp), ItemUnknownException::class, Http::STATUS_NOT_FOUND);
		$this->assertFailure($this->controller->displayReplyAuthorization('alice', 'abc123', $likeStamp), ItemUnknownException::class, Http::STATUS_NOT_FOUND);
	}

	public function testALikeAuthorizationIsNotDereferenceableForRestrictedPosts(): void {
		$post = $this->quotablePost();
		$post->setVisibility(Stream::TYPE_FOLLOWERS);
		$like = 'https://gts.example/users/erin/liked/01J0GTS';
		$stamp = InteractionAuthorizationService::stamp(InteractionAuthorizationService::KIND_LIKE, $like, $post->getId(), 'test-secret');

		$this->assertFailure($this->controller->displayLikeAuthorization('alice', 'abc123', $stamp), ItemUnknownException::class, Http::STATUS_NOT_FOUND);
	}

	// authorized fetch, and secure mode

	/**
	 * Signature verification ran on inbox POSTs only, so this instance could
	 * not tell one remote reader from another: every ActivityPub GET served
	 * what an anonymous reader gets, and a follower on another server saw a
	 * profile with nothing on it.
	 */
	public function testASignedFetchIsTheViewerAPostIsReadAs(): void {
		$this->acceptHeader('application/activity+json');
		$this->accountService->method('getCurrentViewer')
			->willThrowException(new AccountDoesNotExistException());
		$this->signedReader = $this->createStub(Person::class);
		$this->streamService->expects($this->once())->method('setViewer')->with($this->signedReader);
		$stream = $this->createStub(Stream::class);
		$stream->method('isLocal')->willReturn(true);
		$this->streamService->method('getStreamById')->willReturn($stream);

		$this->assertActivityPubResponse($this->controller->displayPost('alice', 'abc123'), $stream);
	}

	/** An unsigned GET is the ordinary case and gets what it always got. */
	public function testAnUnsignedFetchReadsAsNobody(): void {
		$this->acceptHeader('application/activity+json');
		$this->accountService->method('getCurrentViewer')
			->willThrowException(new AccountDoesNotExistException());
		$this->streamService->expects($this->never())->method('setViewer');
		$this->streamService->method('getStreamById')->willReturn($this->createStub(Stream::class));

		$this->controller->displayPost('alice', 'abc123');
	}

	/** A local session wins: the person at the keyboard is who is asking. */
	public function testALocalViewerIsNotReplacedByASignedFetch(): void {
		$this->acceptHeader('application/activity+json');
		$viewer = $this->createStub(Person::class);
		$this->accountService->method('getCurrentViewer')->willReturn($viewer);
		$this->signedReader = $this->createStub(Person::class);
		$this->streamService->expects($this->once())->method('setViewer')->with($viewer);
		$this->streamService->method('getStreamById')->willReturn($this->createStub(Stream::class));

		$this->controller->displayPost('alice', 'abc123');
	}

	/**
	 * Secure mode is off by default, because turning it on makes this instance
	 * invisible to every peer that does not sign its fetches.
	 */
	public function testWithoutSecureModeAnUnsignedActorFetchIsAnswered(): void {
		$this->acceptHeader('application/activity+json');
		$actor = $this->localActor('alice');

		$this->assertActivityPubResponse($this->controller->actor('alice'), $actor);
	}

	public function testInSecureModeAnUnsignedActorFetchIsRefused(): void {
		$this->acceptHeader('application/activity+json');
		$this->secureMode = true;
		$this->localActor('alice');

		$response = $this->controller->actor('alice');

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
	}

	public function testInSecureModeASignedActorFetchIsAnswered(): void {
		$this->acceptHeader('application/activity+json');
		$this->secureMode = true;
		$this->signedReader = $this->createStub(Person::class);
		$actor = $this->localActor('alice');

		$this->assertActivityPubResponse($this->controller->actor('alice'), $actor);
	}

	public function testInSecureModeAnUnsignedPostFetchIsRefused(): void {
		$this->acceptHeader('application/activity+json');
		$this->secureMode = true;
		$this->streamService->expects($this->never())->method('getStreamById');

		$response = $this->controller->displayPost('alice', 'abc123');

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
	}

	/**
	 * Secure mode was enforced on the actor route and the post route alone,
	 * while an actor's outbox, pins, followers, following and a post's replies
	 * — the routes a crawler actually walks — answered anybody.
	 *
	 * @return iterable<string, array{string}>
	 */
	public static function activityPubGetRoutes(): iterable {
		yield 'actor' => ['actor'];
		yield 'inbox' => ['getInbox'];
		yield 'outbox' => ['outbox'];
		yield 'featured' => ['featured'];
		yield 'followers' => ['followers'];
		yield 'following' => ['following'];
		yield 'replies' => ['replies'];
		yield 'post' => ['displayPost'];
	}

	#[DataProvider('activityPubGetRoutes')]
	public function testInSecureModeEveryUnsignedActivityPubFetchIsRefused(string $route): void {
		$this->acceptHeader('application/activity+json');
		$this->secureMode = true;
		$this->localActor('alice');
		$this->streamService->expects($this->never())->method('getStreamById');
		$this->followService->expects($this->never())->method('getFollowersCollection');
		$this->followService->expects($this->never())->method('getFollowingCollection');
		$this->pinService->expects($this->never())->method('getPinnedPosts');

		$response = match ($route) {
			'replies' => $this->controller->replies('alice', 'abc123'),
			'displayPost' => $this->controller->displayPost('alice', 'abc123'),
			default => $this->controller->{$route}('alice'),
		};

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
	}

	/** A browser asking for the page is not making an ActivityPub fetch. */
	public function testSecureModeDoesNotRefuseABrowser(): void {
		$this->acceptHeader('text/html');
		$this->secureMode = true;
		$this->cacheActorService->method('getFromLocalAccount')
			->willReturn($this->createStub(Person::class));
		$this->socialPubController->method('actor')
			->willReturn(new \OCP\AppFramework\Http\TemplateResponse('social', 'main'));

		$this->assertNotSame(Http::STATUS_UNAUTHORIZED, $this->controller->actor('alice')->getStatus());
	}

	// story()

	public function testStoryIsServedToAReaderWhoFollowsTheAuthor(): void {
		$this->acceptHeader('application/activity+json');
		$author = new Person();
		$author->setId('https://cloud.example/@alice');
		$this->localActor('alice', $author);
		$this->signedReader = $this->createStub(Person::class);

		$story = new ClientStory();
		$this->storyService->method('idOf')->with($author, 7)
			->willReturn('https://cloud.example/@alice/stories/7');
		$this->storyService->method('bySourceId')->with('https://cloud.example/@alice/stories/7')
			->willReturn($story);
		$this->storyService->method('mayRead')->with($story, $this->signedReader)->willReturn(true);

		$published = new ApStory();
		$published->setId('https://cloud.example/@alice/stories/7');
		$this->storyService->method('asActivityPub')->with($author, $story)->willReturn($published);

		$this->assertActivityPubResponse($this->controller->story('alice', 7), $published);
	}

	public function testStoryOfSomebodyTheReaderDoesNotFollowIsANotFound(): void {
		$this->acceptHeader('application/activity+json');
		$author = new Person();
		$author->setId('https://cloud.example/@alice');
		$this->localActor('alice', $author);
		$this->signedReader = $this->createStub(Person::class);

		$this->storyService->method('idOf')->willReturn('https://cloud.example/@alice/stories/7');
		$this->storyService->method('bySourceId')->willReturn(new ClientStory());
		$this->storyService->method('mayRead')->willReturn(false);
		$this->storyService->expects($this->never())->method('asActivityPub');

		// the same answer as a story that does not exist: whether an account
		// has one up is told to its followers and to nobody else
		$this->assertFailure(
			$this->controller->story('alice', 7), ItemNotFoundException::class, Http::STATUS_NOT_FOUND
		);
	}

	public function testStoryIsANotFoundWhenNothingSignedTheFetch(): void {
		$this->acceptHeader('application/activity+json');
		$author = new Person();
		$author->setId('https://cloud.example/@alice');
		$this->localActor('alice', $author);
		$this->signedReader = null;

		$this->storyService->method('idOf')->willReturn('https://cloud.example/@alice/stories/7');
		$this->storyService->method('bySourceId')->willReturn(new ClientStory());
		$this->storyService->expects($this->never())->method('mayRead');

		$this->assertFailure(
			$this->controller->story('alice', 7), ItemNotFoundException::class, Http::STATUS_NOT_FOUND
		);
	}

	public function testStoryThatHasExpiredIsANotFound(): void {
		$this->acceptHeader('application/activity+json');
		$this->localActor('alice');
		$this->storyService->method('idOf')->willReturn('https://cloud.example/@alice/stories/7');
		$this->storyService->method('bySourceId')
			->willThrowException(new ItemNotFoundException('gone'));

		$this->assertFailure(
			$this->controller->story('alice', 7), ItemNotFoundException::class, Http::STATUS_NOT_FOUND
		);
	}

	public function testStoryAsksTheAppForABrowser(): void {
		// a browser has nothing to be shown here: the story is in the app,
		// behind the reader's own carousel
		$this->acceptHeader('text/html');
		$page = new \OCP\AppFramework\Http\TemplateResponse('social', 'main');
		$this->socialPubController->expects($this->once())->method('actor')->with('alice')
			->willReturn($page);
		$this->storyService->expects($this->never())->method('bySourceId');

		$this->assertSame($page, $this->controller->story('alice', 7));
	}
	/**
	 * The Accept orders peers send, and the header each must get back. The
	 * dispatcher picks the responder from the first entry it knows, so
	 * GoToSocial (profiled `ld+json` first) and Mastodon (`activity+json`
	 * first) reach different responders.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function peerAcceptHeaders(): array {
		return [
			'GoToSocial' => [
				'application/ld+json; profile="https://www.w3.org/ns/activitystreams",application/activity+json',
				'application/ld+json; profile="https://www.w3.org/ns/activitystreams"; charset=utf-8',
			],
			'Mastodon' => [
				'application/activity+json, application/ld+json',
				'application/activity+json; charset=utf-8',
			],
		];
	}

	#[DataProvider('peerAcceptHeaders')]
	public function testResponderAnswersAnActivityStreamsContentType(string $accept, string $expected): void {
		$format = $this->controller->getResponderByHTTPHeader($accept);
		$built = $this->controller->buildResponse(new DataResponse(['type' => 'Person']), $format);

		$this->assertSame($expected, $built->getHeaders()['Content-Type']);
	}

	/** @return iterable<string, array{string}> the same peers, by what they ask for */
	public static function peerAccepts(): iterable {
		foreach (self::peerAcceptHeaders() as $name => [$accept]) {
			yield $name => [$accept];
		}
	}

	#[DataProvider('peerAccepts')]
	public function testResponderKeepsTheStatusAndHeaders(string $accept): void {
		$response = new DataResponse(['status' => -1], Http::STATUS_GONE);
		$response->addHeader('X-Social-Test', 'kept');

		$format = $this->controller->getResponderByHTTPHeader($accept);
		$built = $this->controller->buildResponse($response, $format);

		$this->assertSame(Http::STATUS_GONE, $built->getStatus());
		$this->assertSame('kept', $built->getHeaders()['X-Social-Test']);
	}
}
