<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Controller;

use OCA\Social\Controller\LocalController;
use OCA\Social\Db\CacheActorsRequest;
use OCA\Social\Exceptions\AccountAlreadyExistsException;
use OCA\Social\Exceptions\AccountDoesNotExistException;
use OCA\Social\Exceptions\ActorDoesNotExistException;
use OCA\Social\Exceptions\BlockedByException;
use OCA\Social\Exceptions\CacheActorDoesNotExistException;
use OCA\Social\Exceptions\CacheContentMimeTypeException;
use OCA\Social\Exceptions\CacheDocumentDoesNotExistException;
use OCA\Social\Exceptions\FollowLimitException;
use OCA\Social\Exceptions\FollowSameAccountException;
use OCA\Social\Exceptions\InvalidHandleException;
use OCA\Social\Exceptions\InvalidResourceException;
use OCA\Social\Exceptions\StreamNotFoundException;
use OCA\Social\Middleware\AnonymousRateLimit;
use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Document;
use OCA\Social\Model\ActivityPub\Object\Image;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Model\ActivityPub\Object\Question;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Service\AccountService;
use OCA\Social\Service\ActivityService;
use OCA\Social\Service\ActorService;
use OCA\Social\Service\BannerService;
use OCA\Social\Service\BoostService;
use OCA\Social\Service\CacheActorService;
use OCA\Social\Service\CacheDocumentService;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\DocumentService;
use OCA\Social\Service\FollowService;
use OCA\Social\Service\HashtagService;
use OCA\Social\Service\LikeService;
use OCA\Social\Service\SearchService;
use OCA\Social\Service\StreamService;
use OCA\Social\Tools\Exceptions\RequestNetworkException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\FileDisplayResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[AllowMockObjectsWithoutExpectations]
class LocalControllerTest extends TestCase {
	/** @var IRequest&Stub */
	private $request;
	/** @var BannerService&MockObject */
	private $bannerService;
	/** @var AccountService&MockObject */
	private $accountService;
	/** @var CacheActorService&MockObject */
	private $cacheActorService;
	/** @var CacheActorsRequest&Stub */
	private $cacheActorsRequest;
	/** @var HashtagService&MockObject */
	private $hashtagService;
	/** @var FollowService&MockObject */
	private $followService;
	/** @var StreamService&MockObject */
	private $streamService;
	/** @var SearchService&Stub */
	private $searchService;
	/** @var BoostService&Stub */
	private $boostService;
	/** @var LikeService&Stub */
	private $likeService;
	/** @var DocumentService&MockObject */
	private $documentService;
	/** @var ConfigService&Stub */
	private $configService;
	/** @var ActorService&Stub */
	private $actorService;
	/** @var ActivityService&Stub */
	private $activityService;
	/** @var CacheDocumentService&MockObject */
	private $cacheDocumentService;

	private array $filesBackup;

	/** @var array<string, Person> actors this instance already has cached locally */
	private array $localActors = [];
	/** @var array<string, ISimpleFile> remote urls whose bytes are already cached */
	private array $cachedRemoteFiles = [];

	protected function setUp(): void {
		$this->bannerService = $this->createMock(BannerService::class);
		$this->filesBackup = $_FILES;
		$_FILES = [];

		$this->request = $this->createStub(IRequest::class);
		$this->accountService = $this->createMock(AccountService::class);
		$this->cacheActorService = $this->createMock(CacheActorService::class);
		$this->cacheActorsRequest = $this->createStub(CacheActorsRequest::class);
		// the public routes read the local actor cache first and only resolve an
		// unknown id for a caller with a session
		$this->localActors = [];
		$this->cacheActorsRequest->method('getFromId')->willReturnCallback(
			function (string $id): Person {
				if (!array_key_exists($id, $this->localActors)) {
					throw new CacheActorDoesNotExistException('not cached');
				}

				return $this->localActors[$id];
			}
		);
		$this->hashtagService = $this->createMock(HashtagService::class);
		$this->followService = $this->createMock(FollowService::class);
		$this->streamService = $this->createMock(StreamService::class);
		$this->searchService = $this->createStub(SearchService::class);
		$this->boostService = $this->createStub(BoostService::class);
		$this->likeService = $this->createStub(LikeService::class);
		$this->documentService = $this->createMock(DocumentService::class);
		$this->cachedRemoteFiles = [];
		$this->documentService->method('getCachedFromUrl')->willReturnCallback(
			function (string $url, string &$mime) {
				if (!array_key_exists($url, $this->cachedRemoteFiles)) {
					throw new CacheDocumentDoesNotExistException('not cached');
				}
				$mime = 'image/jpeg';

				return $this->cachedRemoteFiles[$url];
			}
		);
		$this->configService = $this->createStub(ConfigService::class);
		$this->actorService = $this->createStub(ActorService::class);
		$this->activityService = $this->createStub(ActivityService::class);
		$this->cacheDocumentService = $this->createMock(CacheDocumentService::class);

		\OC::$server->register(IRequest::class, $this->request);
	}

	protected function tearDown(): void {
		$_FILES = $this->filesBackup;
		\OC::$server->reset();
	}

	private ?\OCP\IUserManager $userManager = null;
	private ?\OCP\IUserSession $userSession = null;
	private ?\OCA\Social\Service\ClientService $clientService = null;

	private function controller(?string $userId = 'alice'): LocalController {
		return new LocalController(
			$this->request,
			$userId,
			$this->accountService,
			$this->cacheActorService,
			$this->cacheActorsRequest,
			$this->hashtagService,
			$this->followService,
			$this->streamService,
			$this->documentService,
			$this->configService,
			new NullLogger(),
			$this->cacheDocumentService,
			$this->bannerService,
			$this->userManager ?? $this->createStub(\OCP\IUserManager::class),
			$this->userSession ?? $this->createStub(\OCP\IUserSession::class),
			(function () {
				$identities = $this->createStub(\OCA\Social\Atproto\Identity\IdentityService::class);
				$identities->method('getByActorId')->willThrowException(new \OCA\Social\Exceptions\AtprotoIdentityNotFoundException());

				return $identities;
			})(),
			null,
			null,
			null,
			$this->clientService,
		);
	}

	/** @return Person&MockObject */
	private function actorForUser(string $userId = 'alice'): Person {
		$actor = $this->createMock(Person::class);
		$actor->method('getId')->willReturn('https://cloud.example/apps/social/@' . $userId);
		$actor->method('getPreferredUsername')->willReturn($userId);
		$this->accountService->method('getActorFromUserId')
			->with($userId, $this->anything())
			->willReturn($actor);

		return $actor;
	}

	private function assertSuccess(DataResponse $response, $result): void {
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['result' => $result, 'status' => 1], $response->getData());
	}

	private function assertFailure(DataResponse $response, string $exceptionClass, ?string $message = null, int $status = Http::STATUS_INTERNAL_SERVER_ERROR): void {
		$this->assertSame($status, $response->getStatus());
		$data = $response->getData();
		$this->assertSame(-1, $data['status']);
		// internals ($exceptionClass, $message) must never reach the response
		$this->assertSame('request failed', $data['error']);
		$this->assertArrayNotHasKey('exception', $data);
		if ($message !== null) {
			$this->assertArrayNotHasKey('message', $data);
		}
	}

	/**
	 * A 400 that says why.
	 *
	 * `assertFailure()` asserts that nothing reaches the caller but "request
	 * failed", which is right for a route that failed on the server. These
	 * four are raised about the file the caller just sent, so the caller is
	 * the one person entitled to read them -- and without the reason, "too
	 * big" and "not an image" arrive as the same blank failure.
	 */
	private function assertRefused(DataResponse $response, ?string $message = null): void {
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$data = $response->getData();
		$this->assertSame(-1, $data['status']);
		$this->assertSame('request failed', $data['error']);
		$this->assertArrayNotHasKey('exception', $data);
		$this->assertArrayHasKey('message', $data);
		if ($message !== null) {
			$this->assertSame($message, $data['message']);
		}
	}

	private function assertNotLoggedIn(DataResponse $response): void {
		$this->assertFailure($response, AccountDoesNotExistException::class, 'User not logged in');
	}

	// the legacy POST /api/v1/post

	/** Gone: a post written here goes through POST /api/v1/statuses and its review. */
	public function testThereIsNoLegacyRouteToPostBy(): void {
		$this->assertFalse(method_exists(LocalController::class, 'postCreate'));
		foreach ((new \ReflectionClass(LocalController::class))->getMethods() as $method) {
			foreach ($method->getAttributes(\OCP\AppFramework\Http\Attribute\FrontpageRoute::class) as $route) {
				$arguments = $route->getArguments();
				$this->assertFalse(
					($arguments['verb'] ?? '') === 'POST' && ($arguments['url'] ?? '') === '/api/v1/post',
					$method->getName()
				);
			}
		}
	}

	/**
	 * Every route that acts as the reader's own account tells somebody who
	 * has not set one up where to do it: a 403 with the code, which the
	 * page says in the reader's language, rather than a bare 404.
	 */
	public function testTheOwnAccountRoutesTellAReaderWithoutOneWhereToSetItUp(): void {
		$this->accountService->method('getActorFromUserId')
			->willThrowException(new ActorDoesNotExistException('Actor not found for user: alice'));
		$this->followService->expects($this->never())->method('followAccount');
		$this->accountService->expects($this->never())->method('setFields');
		$this->bannerService->expects($this->never())->method('setFromTempFile');
		$this->cacheDocumentService->expects($this->never())->method('retrieveContent');
		$this->configService->method('isLocalNetworkAllowed')->willReturn(true);
		$_FILES['file'] = ['tmp_name' => '/tmp/php-upload-1', 'error' => UPLOAD_ERR_OK];

		foreach ([
			'postDelete' => fn () => $this->controller()->postDelete('https://cloud.example/@alice/1'),
			'actionFollow' => fn () => $this->controller()->actionFollow('bob@remote.example'),
			'actionUnfollow' => fn () => $this->controller()->actionUnfollow('bob@remote.example'),
			'accountFields' => fn () => $this->controller()->accountFields([]),
			'uploadBanner' => fn () => $this->controller()->uploadBanner(),
			'uploadBannerByUrl' => fn () => $this->controller()->uploadBannerByUrl('https://cdn.example/banner.png'),
		] as $route => $call) {
			$response = $call();
			$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus(), $route);
			$this->assertSame(-1, $response->getData()['status'], $route);
			$this->assertSame('account-not-set-up', $response->getData()['code'], $route);
			$this->assertSame('https://cloud.example.org/social.Navigation.navigate', $response->getData()['setup_url'], $route);
		}
	}

	/**
	 * A suspended account is refused every route that changes it or acts as
	 * it, before anything is stored or sent, with the client API's refusal.
	 */
	public function testTheOwnAccountRoutesRefuseASuspendedAccount(): void {
		$this->actorForUser();
		$this->clientService = $this->createStub(\OCA\Social\Service\ClientService::class);
		$this->clientService->method('isSuspendedAccount')->willReturn(true);
		$this->clientService->method('isSuspendedUser')->willReturn(true);
		$this->streamService->expects($this->never())->method('deleteLocalItem');
		$this->followService->expects($this->never())->method('followAccount');
		$this->followService->expects($this->never())->method('unfollowAccount');
		$this->accountService->expects($this->never())->method('setFields');
		$this->accountService->expects($this->never())->method('deleteOwnAccount');
		$this->bannerService->expects($this->never())->method('setFromTempFile');
		$this->cacheDocumentService->expects($this->never())->method('retrieveContent');
		$this->configService->method('isLocalNetworkAllowed')->willReturn(true);
		$_FILES['file'] = ['tmp_name' => '/tmp/php-upload-1', 'error' => UPLOAD_ERR_OK];

		foreach ([
			'postDelete' => fn () => $this->controller()->postDelete('https://cloud.example/@alice/1'),
			'actionFollow' => fn () => $this->controller()->actionFollow('bob@remote.example'),
			'actionUnfollow' => fn () => $this->controller()->actionUnfollow('bob@remote.example'),
			'accountFields' => fn () => $this->controller()->accountFields([['name' => 'a', 'value' => 'b']]),
			'uploadBanner' => fn () => $this->controller()->uploadBanner(),
			'uploadBannerByUrl' => fn () => $this->controller()->uploadBannerByUrl('https://cdn.example/banner.png'),
			'accountDelete' => fn () => $this->controller()->accountDelete('alice'),
		] as $route => $call) {
			$response = $call();
			$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus(), $route);
			$this->assertSame(
				['status' => -1, 'error' => 'Your login is currently disabled', 'code' => 'account-suspended'],
				$response->getData(),
				$route
			);
		}
	}

	// postDelete()

	public function testPostDeleteRemovesTheUsersOwnNote(): void {
		$this->actorForUser();
		$note = $this->createStub(Stream::class);
		$note->method('getAttributedTo')->willReturn('https://cloud.example/apps/social/@alice');
		$note->method('getType')->willReturn(Note::TYPE);
		$this->streamService->method('getStreamById')->with('https://x/n/1')->willReturn($note);
		$this->streamService->expects($this->once())->method('deleteLocalItem')->with($note, Note::TYPE);

		$this->assertSuccess($this->controller()->postDelete('https://x/n/1'), []);
	}

	public function testPostDeleteRemovesAPollByItsOwnType(): void {
		$this->actorForUser();
		$poll = $this->createStub(Stream::class);
		$poll->method('getAttributedTo')->willReturn('https://cloud.example/apps/social/@alice');
		$poll->method('getType')->willReturn(Question::TYPE);
		$this->streamService->method('getStreamById')->willReturn($poll);
		$this->streamService->expects($this->once())->method('deleteLocalItem')->with($poll, Question::TYPE);

		$this->assertSuccess($this->controller()->postDelete('https://x/n/1'), []);
	}

	public function testPostDeleteRefusesSomeoneElsesNote(): void {
		$this->actorForUser();
		$note = $this->createStub(Stream::class);
		$note->method('getAttributedTo')->willReturn('https://remote.example/users/bob');
		$this->streamService->method('getStreamById')->willReturn($note);
		$this->streamService->expects($this->never())->method('deleteLocalItem');

		$this->assertFailure(
			$this->controller()->postDelete('https://x/n/1'), InvalidResourceException::class, 'user have no rights',
			Http::STATUS_UNPROCESSABLE_ENTITY
		);
	}

	public function testPostDeleteOfAnUnknownPostAnswersNotFound(): void {
		$this->actorForUser();
		$this->streamService->method('getStreamById')->willThrowException(new StreamNotFoundException());
		$this->streamService->expects($this->never())->method('deleteLocalItem');

		$this->assertFailure(
			$this->controller()->postDelete('https://x/n/gone'), StreamNotFoundException::class, null, Http::STATUS_NOT_FOUND
		);
	}

	public function testPostDeleteRequiresALoggedInUser(): void {
		$this->streamService->expects($this->never())->method('getStreamById');

		$this->assertNotLoggedIn($this->controller(null)->postDelete('https://x/n/1'));
	}

	// follow / unfollow

	public function testActionFollowFollowsAndRefreshesCounters(): void {
		$actor = $this->actorForUser();
		$this->followService->expects($this->once())->method('followAccount')->with($actor, 'bob@remote.example')->willReturn(true);
		$this->accountService->expects($this->once())->method('bumpActorCount')->with($actor->getId(), 'count_following', 1);

		$this->assertSuccess($this->controller()->actionFollow('bob@remote.example'), []);
	}

	public function testActionFollowOfAnAccountAlreadyFollowedLeavesTheCountAlone(): void {
		$this->actorForUser();
		$this->followService->method('followAccount')->willReturn(false);
		$this->accountService->expects($this->never())->method('bumpActorCount');

		$this->assertSuccess($this->controller()->actionFollow('bob@remote.example'), []);
	}

	public function testActionFollowMapsServiceExceptionsToFailures(): void {
		$this->actorForUser();
		$this->followService->method('followAccount')->willThrowException(new FollowSameAccountException("Don't follow yourself, be your own lead"));
		$this->accountService->expects($this->never())->method('bumpActorCount');

		$this->assertFailure(
			$this->controller()->actionFollow('alice'), FollowSameAccountException::class, "Don't follow yourself, be your own lead",
			Http::STATUS_UNPROCESSABLE_ENTITY
		);
	}

	public function testActionFollowOfAnAccountThatHasBlockedThePersonSaysSo(): void {
		$this->actorForUser();
		$this->followService->method('followAccount')->willThrowException(new BlockedByException('This account has blocked you'));
		$this->accountService->expects($this->never())->method('bumpActorCount');

		$response = $this->controller()->actionFollow('bob.bsky.social');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertSame(['status' => -1, 'error' => 'This account has blocked you', 'blocked_by' => true], $response->getData());
	}

	public function testActionFollowOverTheLimitAnswersTooManyRequests(): void {
		$this->actorForUser();
		$this->followService->method('followAccount')->willThrowException(new FollowLimitException());

		$this->assertFailure(
			$this->controller()->actionFollow('bob@remote.example'), FollowLimitException::class, null,
			Http::STATUS_TOO_MANY_REQUESTS
		);
	}

	public function testActionFollowOfAnUnreachableServerAnswersBadGateway(): void {
		$this->actorForUser();
		$this->followService->method('followAccount')->willThrowException(new RequestNetworkException());

		$this->assertFailure(
			$this->controller()->actionFollow('bob@down.example'), RequestNetworkException::class, null, Http::STATUS_BAD_GATEWAY
		);
	}

	public function testActionFollowStillAnswersAServerFailureWithA500(): void {
		$this->actorForUser();
		$this->followService->method('followAccount')->willThrowException(new \RuntimeException('database gone'));

		$this->assertFailure($this->controller()->actionFollow('bob@remote.example'), \RuntimeException::class);
	}

	public function testActionFollowRequiresALoggedInUser(): void {
		$this->followService->expects($this->never())->method('followAccount');

		$this->assertNotLoggedIn($this->controller(null)->actionFollow('bob'));
	}

	public function testActionUnfollowUnfollowsAndRefreshesCounters(): void {
		$actor = $this->actorForUser();
		$this->followService->expects($this->once())->method('unfollowAccount')->with($actor, 'bob@remote.example')->willReturn(true);
		$this->accountService->expects($this->once())->method('bumpActorCount')->with($actor->getId(), 'count_following', -1);

		$this->assertSuccess($this->controller()->actionUnfollow('bob@remote.example'), []);
	}

	public function testActionUnfollowOfAnAccountNotFollowedLeavesTheCountAlone(): void {
		$this->actorForUser();
		$this->followService->method('unfollowAccount')->willReturn(false);
		$this->accountService->expects($this->never())->method('bumpActorCount');

		$this->assertSuccess($this->controller()->actionUnfollow('bob@remote.example'), []);
	}

	public function testActionUnfollowMapsServiceExceptionsToFailures(): void {
		$this->actorForUser();
		$this->followService->method('unfollowAccount')->willThrowException(new CacheActorDoesNotExistException());

		$this->assertFailure(
			$this->controller()->actionUnfollow('ghost'), CacheActorDoesNotExistException::class, null, Http::STATUS_NOT_FOUND
		);
	}

	// stream*()

	// accountCreate() / accountLink(): the setup screen

	public function testAccountCreateMakesTheActorWithTheChosenHandle(): void {
		$viewer = $this->createMock(Person::class);
		$this->accountService->expects($this->once())->method('assertHandleAvailable')->with('alice', 'ali_ce');
		$this->accountService->expects($this->once())->method('createActor')->with('alice', 'ali_ce');
		$this->accountService->method('getCachedLocalActor')->with('ali_ce')->willReturn($viewer);
		$viewer->expects($this->once())->method('setExportFormat')->with(ACore::FORMAT_LOCAL);

		$this->assertSuccess($this->controller()->accountCreate(' ali_ce '), ['account' => $viewer]);
	}

	public function testAccountCreateFallsBackToTheSuggestedHandle(): void {
		$this->accountService->method('generateHandleFromUserId')->with('alice')->willReturn('alice');
		$this->accountService->expects($this->once())->method('createActor')->with('alice', 'alice');
		$this->accountService->method('getCachedLocalActor')->willReturn($this->createStub(Person::class));

		$this->assertSame(Http::STATUS_OK, $this->controller()->accountCreate('')->getStatus());
	}

	public function testAccountCreateSaysWhyAHandleCannotBeHad(): void {
		// the one failure whose reason is the answer: which handle to try instead
		$this->accountService->method('assertHandleAvailable')
			->willThrowException(new AccountAlreadyExistsException('that handle is taken', 'handle-in-use-here'));
		$this->accountService->expects($this->never())->method('createActor');

		$response = $this->controller()->accountCreate('bob');

		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		$this->assertSame(['status' => -1, 'error' => 'that handle is taken', 'code' => 'handle-in-use-here'], $response->getData());
	}

	/** The limit the advice names travels beside the code. */
	public function testAHandleTooLongCarriesTheLimit(): void {
		$this->accountService->method('assertHandleAvailable')
			->willThrowException(new InvalidHandleException('a Fediverse handle must be between 1 and 64 characters', 'handle-length', null, ['max' => 64]));

		$response = $this->controller()->accountCreate(str_repeat('b', 80));

		$this->assertSame(
			['status' => -1, 'error' => 'a Fediverse handle must be between 1 and 64 characters', 'code' => 'handle-length', 'max' => 64],
			$response->getData()
		);
	}

	public function testAccountCreateRequiresALoggedInUser(): void {
		$this->accountService->expects($this->never())->method('createActor');

		$this->assertNotLoggedIn($this->controller(null)->accountCreate('alice'));
	}

	// accountDelete(): the one button on the page that cannot be taken back

	public function testAccountDeleteHandsTheTypedHandleToTheService(): void {
		$this->accountService->expects($this->once())->method('deleteOwnAccount')
			->with('alice', 'alice@cloud.example');

		$this->assertSuccess($this->controller()->accountDelete('alice@cloud.example'), ['deleted' => true]);
	}

	/**
	 * The message names the handle to type, which is the whole of the help
	 * there is — so it reaches the caller rather than being flattened into
	 * "request failed" the way a real failure is.
	 */
	public function testAccountDeleteSaysWhatToTypeWhenTheConfirmationIsWrong(): void {
		$this->accountService->method('deleteOwnAccount')->willThrowException(
			new InvalidResourceException('type alice@cloud.example to confirm that this is the account to delete')
		);

		$response = $this->controller()->accountDelete('bob');

		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		$this->assertSame(
			'type alice@cloud.example to confirm that this is the account to delete',
			$response->getData()['error']
		);
	}

	/** An external user has nothing here but Social, so their Nextcloud account goes too. */
	public function testAccountDeleteTakesAnExternalUsersNextcloudAccountWithIt(): void {
		$this->accountService->expects($this->once())->method('assertOwnAccountDeletionConfirmed')->with('alice', 'alice');
		$this->accountService->expects($this->never())->method('deleteOwnAccount');
		$this->userSession = $this->createMock(\OCP\IUserSession::class);
		$this->userSession->expects($this->once())->method('logout');
		$user = $this->createMock(\OCP\IUser::class);
		$user->method('getBackend')->willReturn($this->createStub(\OCA\Social\External\ExternalUserBackend::class));
		$user->expects($this->once())->method('delete')->willReturn(true);
		$this->userManager = $this->createStub(\OCP\IUserManager::class);
		$this->userManager->method('get')->willReturn($user);

		$this->assertSuccess($this->controller()->accountDelete('alice'), ['deleted' => true, 'userDeleted' => true]);
	}

	public function testAccountDeleteStillCompletesIfAListenerErrorsAfterTheUserWasRemoved(): void {
		$this->accountService->expects($this->once())->method('assertOwnAccountDeletionConfirmed')->with('alice', 'alice');
		$this->userSession = $this->createMock(\OCP\IUserSession::class);
		$this->userSession->expects($this->once())->method('logout');
		$user = $this->createMock(\OCP\IUser::class);
		$user->method('getBackend')->willReturn($this->createStub(\OCA\Social\External\ExternalUserBackend::class));
		$user->method('delete')->willThrowException(new \RuntimeException('a deletion listener failed after removal'));
		$this->userManager = $this->createMock(\OCP\IUserManager::class);
		$this->userManager->expects($this->exactly(2))->method('get')->with('alice')->willReturnOnConsecutiveCalls($user, null);

		$this->assertSuccess($this->controller()->accountDelete('alice'), ['deleted' => true, 'userDeleted' => true]);
	}

	public function testAccountDeleteKeepsAnInternalUsersNextcloudAccount(): void {
		$this->userSession = $this->createMock(\OCP\IUserSession::class);
		$this->userSession->expects($this->never())->method('logout');
		$user = $this->createMock(\OCP\IUser::class);
		$user->method('getBackend')->willReturn(null);
		$user->expects($this->never())->method('delete');
		$this->userManager = $this->createStub(\OCP\IUserManager::class);
		$this->userManager->method('get')->willReturn($user);

		$this->assertSuccess($this->controller()->accountDelete('alice'), ['deleted' => true]);
	}

	public function testAccountDeleteRequiresALoggedInUser(): void {
		$this->accountService->expects($this->never())->method('deleteOwnAccount');

		$this->assertNotLoggedIn($this->controller(null)->accountDelete('alice'));
	}

	public function testAccountLinkPutsTheHandleOnTheProfileAndCreatesNothing(): void {
		$this->accountService->expects($this->once())->method('linkExternalHandle')
			->with('alice', '@alice@mastodon.social')->willReturn('alice@mastodon.social');
		$this->accountService->expects($this->never())->method('createActor');

		$this->assertSuccess($this->controller()->accountLink('@alice@mastodon.social'), ['handle' => 'alice@mastodon.social']);
	}

	public function testAccountLinkSaysWhatAHandleLooksLike(): void {
		$this->accountService->method('linkExternalHandle')
			->willThrowException(new InvalidHandleException('a fediverse account is written user@server.example', 'linked-handle-invalid'));

		$response = $this->controller()->accountLink('not a handle');

		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		$this->assertSame('a fediverse account is written user@server.example', $response->getData()['error']);
		$this->assertSame('linked-handle-invalid', $response->getData()['code']);
	}

	// current* / account* / global*

	public function testAccountInfoReturnsTheCompleteLocalActor(): void {
		$actor = $this->createMock(Person::class);
		$this->accountService->method('getCachedLocalActor')->with('bob')->willReturn($actor);
		$actor->expects($this->once())->method('setCompleteDetails')->with(true);
		$actor->expects($this->once())->method('setExportFormat')->with(ACore::FORMAT_LOCAL);

		$response = $this->controller(null)->accountInfo('bob');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame($actor, $response->getData());
	}

	/**
	 * A name nobody holds is a 404, not a 500.
	 *
	 * "No such account" is the answer to the question, not a failure of this
	 * server — and the warning line a 500 wrote made a sweep through candidate
	 * usernames a way of filling somebody's disk.
	 */
	public function testAccountInfoOfUnknownUserAnswersNotFound(): void {
		$this->accountService->method('getCachedLocalActor')->willThrowException(new CacheActorDoesNotExistException());

		$this->assertFailure(
			$this->controller(null)->accountInfo('ghost'),
			CacheActorDoesNotExistException::class,
			null,
			Http::STATUS_NOT_FOUND
		);
	}

	/**
	 * Reading a profile never mints an account, not even the reader's own.
	 *
	 * This route used to create it, which meant a Fediverse identity — handle,
	 * key pair and all — appeared because a page had been opened rather than
	 * because anybody asked for one. The setup screen then offered that same
	 * handle and was told it was taken, by the reader, a second earlier.
	 */
	public function testGlobalAccountInfoNeverCreatesTheViewersOwnActor(): void {
		$actor = $this->createMock(Person::class);
		$actor->method('isLocal')->willReturn(true);
		$created = false;
		$this->accountService->method('getActorFromUserId')
			->willReturnCallback(function (string $userId, bool $create = false) use (&$created): Person {
				$this->assertSame('bob', $userId);
				$created = $created || $create;

				return $this->createMock(Person::class);
			});
		$this->accountService->expects($this->once())->method('cacheLocalActorByUsername')->with('bob');
		$this->accountService->method('getCachedLocalActor')->with('bob')->willReturn($actor);
		$this->cacheActorService->expects($this->never())->method('getFromAccount');
		$this->cacheActorService->expects($this->never())->method('addRemoteActorDetailCount');
		$actor->expects($this->once())->method('setExportFormat')->with(ACore::FORMAT_LOCAL);

		$response = $this->controller('bob')->globalAccountInfo('@bob');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame($actor, $response->getData());
		$this->assertFalse($created, 'reading a profile asked for the account to be created');
	}

	/**
	 * `source` -- the default privacy, the pending follow requests -- is the
	 * account's own and is built by the two credentials routes alone. This
	 * route is public and answers about anybody, so the local export it
	 * hands out must never grow it back.
	 */
	public function testGlobalAccountInfoOfSomebodyElseCarriesNoSourceBlock(): void {
		$bob = new Person();
		$bob->setId('https://cloud.example/apps/social/@bob');
		$bob->setPreferredUsername('bob');
		$bob->setLocal(true);
		$this->accountService->method('getCachedLocalActor')->with('bob')->willReturn($bob);

		$response = $this->controller('alice')->globalAccountInfo('@bob');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$data = json_decode((string)json_encode($response->getData()), true);
		$this->assertSame('bob', $data['username']);
		$this->assertArrayNotHasKey('source', $data);
		$this->assertArrayNotHasKey('follow_requests_count', $data);
		$this->assertArrayNotHasKey('privacy', $data);
	}

	public function testGlobalAccountInfoNeverCreatesAnActorForOtherVisitors(): void {
		// the route is public: creating here would let anonymous visitors force a
		// Fediverse identity onto any Nextcloud user, and probe which users exist
		$actor = $this->createStub(Person::class);
		$actor->method('isLocal')->willReturn(true);
		$this->accountService->expects($this->never())->method('getActorFromUserId');
		$this->accountService->method('getCachedLocalActor')->with('bob')->willReturn($actor);

		$response = $this->controller(null)->globalAccountInfo('@bob');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame($actor, $response->getData());
	}

	public function testGlobalAccountInfoFindsABlueskyHandleNobodyHereHolds(): void {
		$alice = $this->createStub(Person::class);
		$alice->method('isLocal')->willReturn(false);
		$alice->method('getId')->willReturn('https://bsky.app/profile/did:plc:ewvi7nxzyoun6zhxrhs64oiz');
		$this->accountService->method('getCachedLocalActor')->with('alice.bsky.social')->willThrowException(new CacheActorDoesNotExistException());
		$this->cacheActorService->expects($this->once())->method('getFromAccount')->with('alice.bsky.social')->willReturn($alice);

		$response = $this->controller(null)->globalAccountInfo('alice.bsky.social');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame($alice, $response->getData());
	}

	public function testGlobalAccountInfoKeepsADottedLocalUserLocal(): void {
		$john = $this->createStub(Person::class);
		$john->method('isLocal')->willReturn(true);
		$this->accountService->method('getCachedLocalActor')->with('john.doe')->willReturn($john);
		$this->cacheActorService->expects($this->never())->method('getFromAccount');

		$this->assertSame($john, $this->controller(null)->globalAccountInfo('john.doe')->getData());
	}

	public function testGlobalAccountInfoTreatsOwnDomainAsLocal(): void {
		$this->configService->method('getCloudHost')->willReturn('cloud.example');
		$this->configService->method('getSocialAddress')->willReturn('social.example');
		$actor = $this->createStub(Person::class);
		$actor->method('isLocal')->willReturn(true);
		$this->accountService->method('getCachedLocalActor')->with('bob')->willReturn($actor);
		$this->cacheActorService->expects($this->never())->method('getFromAccount');

		$this->assertSame($actor, $this->controller(null)->globalAccountInfo('bob@social.example')->getData());
	}

	public function testGlobalAccountInfoTreatsAnInternationalizedLocalDomainAsLocal(): void {
		$this->configService->method('getCloudHost')->willReturn('cloud.example');
		$this->configService->method('getSocialAddress')->willReturn('bücher.example');
		$actor = $this->createStub(Person::class);
		$actor->method('isLocal')->willReturn(true);
		$this->accountService->method('getCachedLocalActor')->with('bob')->willReturn($actor);
		$this->cacheActorService->expects($this->never())->method('getFromAccount');

		$this->assertSame(
			$actor,
			$this->controller(null)->globalAccountInfo('bob@BÜCHER.example')->getData()
		);
	}

	public function testGlobalAccountInfoFetchesRemoteActorsWithTheirCounters(): void {
		$this->request->method('passesCSRFCheck')->willReturn(true);
		$this->configService->method('getCloudHost')->willReturn('cloud.example');
		$this->configService->method('getSocialAddress')->willReturn('cloud.example');
		$actor = $this->createStub(Person::class);
		$actor->method('isLocal')->willReturn(false);
		$this->cacheActorService->method('getFromAccount')->with('bob@remote.example')->willReturn($actor);
		$this->cacheActorService->expects($this->once())->method('addRemoteActorDetailCount')->with($actor);
		// the viewer, and nobody else
		$this->accountService->expects($this->once())->method('getActorFromUserId')->with('alice');

		$this->assertSame($actor, $this->controller('alice')->globalAccountInfo('bob@remote.example')->getData());
	}

	/**
	 * The route is a GET without a CSRF check: a page on another site can send
	 * a signed-in reader's browser to it with any handle. Such a request is
	 * answered from what this server holds, and no other server is asked.
	 */
	public function testGlobalAccountInfoAsksNoOtherServerForARequestAnotherSiteCouldMake(): void {
		$this->configService->method('getCloudHost')->willReturn('cloud.example');
		$this->request->method('passesCSRFCheck')->willReturn(false);
		$this->request->method('getHeader')->willReturn('');
		$actor = $this->createStub(Person::class);
		$actor->method('isLocal')->willReturn(false);
		$this->cacheActorService->expects($this->once())->method('getFromAccount')->with('bob@remote.example', false)->willReturn($actor);
		$this->cacheActorService->expects($this->never())->method('addRemoteActorDetailCount');

		$this->assertSame($actor, $this->controller('alice')->globalAccountInfo('bob@remote.example')->getData());
	}

	/** A client's request with a bearer token that is still valid may have them asked. */
	public function testGlobalAccountInfoAsksTheAccountsServerForAValidBearerToken(): void {
		$this->configService->method('getCloudHost')->willReturn('cloud.example');
		$this->request->method('passesCSRFCheck')->willReturn(false);
		$this->request->method('getHeader')->willReturnCallback(
			static fn (string $name): string => ($name === 'Authorization') ? 'Bearer abc' : ''
		);
		$this->clientService = $this->createMock(\OCA\Social\Service\ClientService::class);
		$this->clientService->expects($this->once())->method('getFromToken')->with('abc')
			->willReturn($this->createStub(\OCA\Social\Model\Client\SocialClient::class));
		$actor = $this->createStub(Person::class);
		$actor->method('isLocal')->willReturn(false);
		$this->cacheActorService->expects($this->once())->method('getFromAccount')->with('bob@remote.example', true)->willReturn($actor);
		$this->cacheActorService->expects($this->once())->method('addRemoteActorDetailCount');

		$this->controller(null)->globalAccountInfo('bob@remote.example');
	}

	/**
	 * Any script can send a made-up bearer token, and an anonymous one can
	 * fetch a request token with a page: neither is a reason to ask another
	 * server on its behalf.
	 */
	public function testGlobalAccountInfoAsksNoOtherServerForAnInvalidBearerOrAnAnonymousRequestToken(): void {
		$this->configService->method('getCloudHost')->willReturn('cloud.example');
		$this->request->method('passesCSRFCheck')->willReturn(true);
		$this->request->method('getHeader')->willReturnCallback(
			static fn (string $name): string => ($name === 'Authorization') ? 'Bearer made-up' : ''
		);
		$this->clientService = $this->createStub(\OCA\Social\Service\ClientService::class);
		$this->clientService->method('getFromToken')
			->willThrowException(new \OCA\Social\Exceptions\ClientNotFoundException());
		$actor = $this->createStub(Person::class);
		$actor->method('isLocal')->willReturn(false);
		$this->cacheActorService->expects($this->once())->method('getFromAccount')->with('bob@remote.example', false)->willReturn($actor);
		$this->cacheActorService->expects($this->never())->method('addRemoteActorDetailCount');

		$this->assertSame($actor, $this->controller(null)->globalAccountInfo('bob@remote.example')->getData());
	}

	public function testGlobalAccountInfoToleratesCounterFailures(): void {
		$this->configService->method('getCloudHost')->willReturn('cloud.example');
		$actor = $this->createStub(Person::class);
		$actor->method('isLocal')->willReturn(false);
		$this->cacheActorService->method('getFromAccount')->willReturn($actor);
		$this->cacheActorService->method('addRemoteActorDetailCount')->willThrowException(new \RuntimeException('offline'));

		$this->assertSame(Http::STATUS_OK, $this->controller(null)->globalAccountInfo('bob@remote.example')->getStatus());
	}

	public function testGlobalAccountInfoOfUnknownRemoteAccountFails(): void {
		$this->configService->method('getCloudHost')->willReturn('cloud.example');
		$this->cacheActorService->method('getFromAccount')->willThrowException(new CacheActorDoesNotExistException());

		$this->assertFailure(
			$this->controller(null)->globalAccountInfo('ghost@remote.example'), CacheActorDoesNotExistException::class, null,
			Http::STATUS_NOT_FOUND
		);
	}

	/** A local name nobody holds is the same 404 as on `accountInfo()`. */
	public function testGlobalAccountInfoOfUnknownLocalAccountAnswersNotFound(): void {
		$this->accountService->method('getCachedLocalActor')
			->willThrowException(new ActorDoesNotExistException('Actor not found for user: nobody-here'));

		$this->assertFailure(
			$this->controller(null)->globalAccountInfo('nobody-here'), ActorDoesNotExistException::class, null,
			Http::STATUS_NOT_FOUND
		);
	}

	// knownActor(), through the one public route left on it: the avatar

	public function testAnAnonymousCallerCannotMakeTheInstanceResolveAnUnknownActor(): void {
		// resolving an id fetches whatever url it names and downloads the
		// actor's icon: not something anybody may trigger without a session
		$this->cacheActorService->expects($this->never())->method('getFromId');

		$response = $this->controller(null)->globalActorAvatar('https://evil.test/a/1');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}

	public function testALoggedInCallerStillResolvesAnUnknownActor(): void {
		$actor = $this->createStub(Person::class);
		$this->cacheActorService->expects($this->once())->method('getFromId')
			->with('https://remote.example/users/new')->willReturn($actor);

		// resolved -- and then a 404 for the avatar it does not have, which is
		// the route's answer and not a refusal to look
		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller('alice')->globalActorAvatar('https://remote.example/users/new')->getStatus());
	}

	public function testTheKeyFragmentIsNotPartOfTheActorId(): void {
		// a keyId names the actor plus `#main-key`; the actor is found by the
		// id alone, from the cache, without asking the network for the fragment
		$this->localActors['https://remote.example/users/bob'] = $this->createMock(Person::class);
		$this->cacheActorService->expects($this->never())->method('getFromId');

		$this->controller('alice')->globalActorAvatar('https://remote.example/users/bob#main-key');
		$this->addToAssertionCount(1);
	}

	// avatar / header

	public function testGlobalActorAvatarServesTheCachedIcon(): void {
		\OC::$server->register(ITimeFactory::class, $this->createStub(ITimeFactory::class));
		$icon = $this->createStub(Document::class);
		$icon->method('getId')->willReturn('https://remote.example/avatar.png');
		$actor = $this->createStub(Person::class);
		$actor->method('hasIcon')->willReturn(true);
		$actor->method('getIcon')->willReturn($icon);
		$this->localActors['https://remote.example/users/bob'] = $actor;
		$file = $this->createMock(ISimpleFile::class);
		$file->method('getName')->willReturn('avatar');
		$this->documentService->method('getFromCache')
			->willReturnCallback(function (string $id, string &$mime) use ($file): ISimpleFile {
				$this->assertSame('https://remote.example/avatar.png', $id);
				$mime = 'image/png';

				return $file;
			});

		$response = $this->controller(null)->globalActorAvatar('https://remote.example/users/bob');

		$this->assertInstanceOf(FileDisplayResponse::class, $response);
		$headers = $response->getHeaders();
		$this->assertSame('image/png', $headers['Content-Type']);
		$this->assertStringContainsString('max-age=86400', $headers['Cache-Control']);
	}

	public function testGlobalActorAvatarIs404WithoutIcon(): void {
		$actor = $this->createStub(Person::class);
		$actor->method('hasIcon')->willReturn(false);
		$this->localActors['https://x'] = $actor;

		$this->assertFailure(
			$this->controller(null)->globalActorAvatar('https://x'),
			InvalidResourceException::class, 'no avatar for this Actor', Http::STATUS_NOT_FOUND
		);
	}

	public function testGlobalActorAvatarOfAnUnknownActorIs404ForAnonymousCallers(): void {
		// the download this would start is the point: it writes attacker-chosen
		// bytes into appdata, so an anonymous caller never reaches it
		$this->cacheActorService->expects($this->never())->method('getFromId');
		$this->documentService->expects($this->never())->method('getFromCache');

		$this->assertFailure(
			$this->controller(null)->globalActorAvatar('https://evil.test/a/1'),
			CacheActorDoesNotExistException::class, 'unknown actor', Http::STATUS_NOT_FOUND
		);
	}

	// search

	public function testGlobalAccountsSearchWithEmptyTermIsEmpty(): void {
		$this->cacheActorService->expects($this->never())->method('searchCachedAccounts');

		$this->assertSuccess($this->controller()->globalAccountsSearch('@'), ['accounts' => [], 'exact' => []]);
	}

	public function testGlobalAccountsSearchStripsTheAtAndReturnsExactMatch(): void {
		$this->actorForUser();
		$exact = $this->createMock(Person::class);
		$exact->expects($this->once())->method('setExportFormat')->with(ACore::FORMAT_LOCAL);
		$this->cacheActorService->method('getFromAccount')->with('bob@remote.example', false)->willReturn($exact);
		$this->cacheActorService->method('searchCachedAccounts')->with('bob@remote.example')->willReturn([]);

		$this->assertSuccess(
			$this->controller()->globalAccountsSearch('@bob@remote.example'),
			['accounts' => [], 'exact' => $exact]
		);
	}

	/** A cached remote actor, as its row comes back from the database. */
	private function cachedRemoteActor(): Person {
		$person = new Person();
		$person->importFromDatabase([
			'nid' => '42',
			'id' => 'https://remote.example/users/bob',
			'type' => 'Person',
			'preferred_username' => 'bob',
			'account' => 'bob@remote.example',
			'name' => 'Bob',
			'summary' => '<p>Hi<img src="x" onerror="alert(1)"></p>',
			'source' => '{"type":"Person","id":"https://remote.example/users/bob","endpoints":{"sharedInbox":"https://remote.example/inbox"}}',
		]);

		return $person;
	}

	/**
	 * The search answers with Account entities, the shape every other route
	 * serves an account in: a remote bio is the sanitised one, and the actor
	 * document the account was cached from is not part of the answer.
	 */
	public function testGlobalAccountsSearchServesAccountEntities(): void {
		$urlGenerator = $this->createStub(\OCP\IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')->willReturn('https://cloud.example/route');
		$urlGenerator->method('imagePath')->willReturn('/apps/social/img/placeholder.png');
		$urlGenerator->method('getAbsoluteURL')->willReturnArgument(0);
		\OC::$server->register(\OCP\IURLGenerator::class, $urlGenerator);
		$this->actorForUser();
		$this->cacheActorService->method('getFromAccount')->willReturn($this->cachedRemoteActor());
		$this->cacheActorService->method('searchCachedAccounts')->willReturn([$this->cachedRemoteActor()]);

		$response = $this->controller()->globalAccountsSearch('bob@remote.example');
		$result = json_decode((string)json_encode($response->getData()), true)['result'];

		foreach (['found' => $result['accounts'][0], 'exact' => $result['exact']] as $which => $account) {
			$this->assertSame('42', $account['id'], $which);
			$this->assertSame('bob@remote.example', $account['acct'], $which);
			$this->assertSame('bob', $account['username'], $which);
			$this->assertStringContainsString('Hi', $account['note'], $which);
			$this->assertStringNotContainsString('onerror', (string)json_encode($account), $which);
			$this->assertArrayNotHasKey('source', $account, $which);
			$this->assertStringNotContainsString('sharedInbox', (string)json_encode($account), $which);
		}
	}

	public function testGlobalAccountsSearchWithoutExactMatch(): void {
		$this->cacheActorService->method('getFromAccount')->willThrowException(new CacheActorDoesNotExistException());
		$this->cacheActorService->method('searchCachedAccounts')->willReturn([]);

		$this->assertSuccess($this->controller(null)->globalAccountsSearch('nobody'), ['accounts' => [], 'exact' => null]);
	}

	public function testGlobalTagsSearchWithEmptyTermIsEmpty(): void {
		$this->hashtagService->expects($this->never())->method('searchHashtags');

		$this->assertSuccess($this->controller(null)->globalTagsSearch('#'), ['tags' => [], 'exact' => []]);
	}

	public function testGlobalTagsSearchStripsTheHashAndReturnsExactMatch(): void {
		$this->hashtagService->method('getHashtag')->with('nextcloud')->willReturn(['hashtag' => 'nextcloud']);
		$this->hashtagService->method('searchHashtags')->with('nextcloud', false)->willReturn(['t1']);

		$this->assertSuccess(
			$this->controller(null)->globalTagsSearch('#nextcloud'),
			['tags' => ['t1'], 'exact' => ['hashtag' => 'nextcloud']]
		);
	}

	// documents / uploads

	public function testUploadBannerRequiresALoggedInUser(): void {
		$this->cacheDocumentService->expects($this->never())->method('saveFromTempToCache');

		$this->assertNotLoggedIn($this->controller(null)->uploadBanner());
	}

	public function testUploadBannerRequiresAFile(): void {
		$this->cacheDocumentService->expects($this->never())->method('saveFromTempToCache');

		$this->assertRefused($this->controller()->uploadBanner(), 'No file was sent.');
	}

	public function testUploadBannerRejectsFailedUploads(): void {
		$_FILES['file'] = ['tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE];
		$this->accountService->expects($this->never())->method('getActorFromUserId');

		$response = $this->controller()->uploadBanner();

		$this->assertRefused($response, 'No file was sent.');
		$this->assertSame('no-file', $response->getData()['code']);
	}

	public function testAnUnfinishedBannerUploadSaysToTryAgain(): void {
		$_FILES['file'] = ['tmp_name' => '', 'error' => UPLOAD_ERR_PARTIAL];

		$response = $this->controller()->uploadBanner();

		$this->assertRefused($response, 'The upload did not finish. Try again.');
		$this->assertSame('upload-interrupted', $response->getData()['code']);
	}

	/**
	 * A photo off a phone is bigger than `upload_max_filesize` on a stock PHP,
	 * and this used to be a 500 reading "request failed": the reader was told
	 * the server had broken, about something only they could fix.
	 */
	#[DataProvider('provideOversizedUploads')]
	public function testUploadBannerSaysWhenThePictureIsTooBig(int $error): void {
		$_FILES['file'] = ['tmp_name' => '/tmp/whatever', 'error' => $error];
		$this->accountService->expects($this->never())->method('getActorFromUserId');

		$response = $this->controller()->uploadBanner();

		$this->assertRefused($response);
		$this->assertStringContainsString(
			'larger than this server accepts', $response->getData()['message']
		);
		$this->assertSame('banner-too-large', $response->getData()['code']);
		$this->assertStringContainsString($response->getData()['limit'], $response->getData()['message']);
	}

	/** @return array<string, array{int}> */
	public static function provideOversizedUploads(): array {
		return [
			'over upload_max_filesize' => [UPLOAD_ERR_INI_SIZE],
			'over the form\'s own limit' => [UPLOAD_ERR_FORM_SIZE],
		];
	}

	/**
	 * PHP discards the whole body when it is over `post_max_size` -- `$_FILES`
	 * and `$_POST` both arrive empty -- so a file too big by a factor of five
	 * is indistinguishable from no file at all except by what was sent.
	 */
	public function testUploadBannerSaysWhenThePostWasDiscardedWhole(): void {
		$this->request->method('getHeader')->willReturnCallback(
			static fn (string $header): string
				=> ($header === 'Content-Length') ? (string)(PHP_INT_MAX - 1) : ''
		);
		$this->accountService->expects($this->never())->method('getActorFromUserId');

		$response = $this->controller()->uploadBanner();

		$this->assertRefused($response);
		$this->assertStringContainsString(
			'larger than this server accepts', $response->getData()['message']
		);
	}

	/**
	 * No temporary directory is this side's problem and the reader can do
	 * nothing about it, so it stays a 500 and says nothing.
	 */
	public function testUploadBannerKeepsTheServersOwnFailuresToItself(): void {
		$_FILES['file'] = ['tmp_name' => '', 'error' => UPLOAD_ERR_NO_TMP_DIR];
		$this->accountService->expects($this->never())->method('getActorFromUserId');

		$response = $this->controller()->uploadBanner();

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$this->assertArrayNotHasKey('message', $response->getData());
	}

	public function testUploadBannerHandsTheTempFileToTheService(): void {
		$_FILES['file'] = ['tmp_name' => '/tmp/php-upload-1', 'error' => UPLOAD_ERR_OK];
		$image = new Image();
		$image->setId('https://cloud.example/documents/header/1');
		$image->setUrl('https://cloud.example/media/1.png');
		$this->bannerService->expects($this->once())
			->method('setFromTempFile')
			->with('alice', '/tmp/php-upload-1')
			->willReturn($image);

		$response = $this->controller()->uploadBanner();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('https://cloud.example/media/1.png', $response->getData()['result']['url']);
	}

	public function testAFileThatIsNoPictureIsRefusedWithItsCode(): void {
		$_FILES['file'] = ['tmp_name' => '/tmp/php-upload-1', 'error' => UPLOAD_ERR_OK];
		$this->bannerService->method('setFromTempFile')->willThrowException(new CacheContentMimeTypeException());

		$response = $this->controller()->uploadBanner();

		$this->assertRefused($response, 'That file cannot be used as a banner.');
		$this->assertSame('banner-unusable', $response->getData()['code']);
	}

	public function testUploadBannerByUrlRequiresALoggedInUser(): void {
		$this->assertNotLoggedIn($this->controller(null)->uploadBannerByUrl('https://example.org/banner.png'));
	}

	public function testUploadBannerByUrlRequiresAUrl(): void {
		$this->accountService->expects($this->never())->method('getActorFromUserId');

		$this->assertFailure($this->controller()->uploadBannerByUrl(''), \Exception::class, 'No URL provided');
	}

	public function testUploadBannerByUrlDownloadsThroughTheAppsHttpClient(): void {
		// the hand-rolled curl this replaces followed redirects itself and
		// checked only the first host, so a 302 to a local address was fetched
		// unchecked; the app's client re-checks every hop
		// the host check itself needs no network here: the admin has opted in,
		// which is exactly the case where the per-redirect check has to hold
		$this->configService->method('isLocalNetworkAllowed')->willReturn(true);
		$this->cacheDocumentService->expects($this->once())->method('retrieveContent')
			->with('https://cdn.example/banner.png')
			->willThrowException(new \RuntimeException('refused by the client'));

		$this->assertFailure(
			$this->controller()->uploadBannerByUrl('https://cdn.example/banner.png'),
			\RuntimeException::class
		);
	}

	#[DataProvider('provideRefusedBannerUrls')]
	public function testUploadBannerByUrlRefusesWhatIsNotAPublicWebAddress(string $url): void {
		$this->configService->method('isLocalNetworkAllowed')->willReturn(false);
		$this->cacheDocumentService->expects($this->never())->method('retrieveContent');

		$this->assertFailure(
			$this->controller()->uploadBannerByUrl($url), \Exception::class, 'Unsupported banner URL'
		);
	}

	public static function provideRefusedBannerUrls(): iterable {
		yield 'loopback' => ['http://127.0.0.1/x.png'];
		yield 'localhost' => ['http://localhost/x.png'];
		yield 'link-local metadata' => ['http://169.254.169.254/latest/meta-data/'];
		yield 'file' => ['file:///etc/passwd'];
		yield 'gopher' => ['gopher://evil.test/1'];
		yield 'no host' => ['https:///x.png'];
	}

	public function testUploadBannerByUrlRefusesAnOversizedDownload(): void {
		$this->configService->method('isLocalNetworkAllowed')->willReturn(true);
		$this->cacheDocumentService->method('retrieveContent')
			->willReturn(str_repeat('A', 10 * 1024 * 1024 + 1));
		$this->cacheDocumentService->expects($this->never())->method('saveFromTempToCache');

		$this->assertFailure(
			$this->controller()->uploadBannerByUrl('https://cdn.example/banner.png'),
			\Exception::class, 'Banner image is too large'
		);
	}

	/**
	 * Every route of this controller that answers without a session carries a
	 * ceiling.
	 *
	 * Discovered rather than listed: the list said `globalAccountInfo` and
	 * nothing else, so `accountInfo` — added later, `#[PublicPage]`, and a
	 * username oracle without one — passed it. `globalActorAvatar` passed it
	 * too, while serving stored bytes to anybody holding the address.
	 *
	 * What each of them costs differs, so the numbers differ; that any of them
	 * has one does not.
	 */
	public function testEveryPublicRouteIsRateLimited(): void {
		$bare = [];

		foreach ($this->publicRoutes() as $route) {
			$attributes = $this->attributesOf($route);
			if (!in_array(AnonymousRateLimit::class, $attributes, true)
				|| !in_array(UserRateLimit::class, $attributes, true)) {
				$bare[] = $route;
			}
		}

		$this->assertSame([], $bare, 'these routes answer anybody, as often as they care to ask');
	}

	/**
	 * A local read is not throttled like a remote one.
	 *
	 * `globalAccountInfo` is strict because a handle this instance has never
	 * seen costs a host-meta, a WebFinger and four signed actor fetches.
	 * `accountInfo` reads one row and is asked for once per profile somebody
	 * opens, so copying that ceiling onto it would have stopped the reader
	 * rather than the enumerator.
	 */
	public function testTheLocalProfileReadIsNotThrottledLikeTheRemoteOne(): void {
		$this->assertGreaterThan(
			$this->anonRequestsPerMinute('globalAccountInfo'),
			$this->anonRequestsPerMinute('accountInfo'),
			'reading a local profile costs less than resolving a remote handle and may be asked for more often'
		);
	}

	/**
	 * The methods of this controller declared `#[PublicPage]`.
	 *
	 * @return string[] method names
	 */
	private function publicRoutes(): array {
		$routes = [];

		foreach ((new \ReflectionClass(LocalController::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
			if ($method->getAttributes(PublicPage::class) !== []) {
				$routes[] = $method->getName();
			}
		}

		return $routes;
	}

	/**
	 * @param string $route the method
	 * @return string[] the names of the attributes declared on it
	 */
	private function attributesOf(string $route): array {
		return array_map(
			fn (\ReflectionAttribute $attribute): string => $attribute->getName(),
			(new \ReflectionClass(LocalController::class))->getMethod($route)->getAttributes()
		);
	}

	/** How many anonymous requests a minute a route allows. */
	private function anonRequestsPerMinute(string $route): float {
		$attributes = (new \ReflectionClass(LocalController::class))
			->getMethod($route)->getAttributes(AnonymousRateLimit::class);
		$this->assertNotEmpty($attributes, $route . ' carries no AnonymousRateLimit');

		$arguments = $attributes[0]->getArguments();
		$limit = (int)($arguments['limit'] ?? $arguments[0] ?? 0);
		$period = (int)($arguments['period'] ?? $arguments[1] ?? 0);

		return $period > 0 ? $limit * 60 / $period : 0.0;
	}

	public function testPublicAccountInfoRoutesDoNotRequireCsrf(): void {
		$reflection = new \ReflectionClass(LocalController::class);

		foreach (['accountInfo', 'globalAccountInfo'] as $route) {
			$attributes = array_map(
				fn (\ReflectionAttribute $attribute): string => $attribute->getName(),
				$reflection->getMethod($route)->getAttributes()
			);

			$this->assertContains(NoCSRFRequired::class, $attributes, $route . ' must be callable by public profile visitors');
			$this->assertContains(PublicPage::class, $attributes, $route . ' is expected to stay public');
		}
	}
}
