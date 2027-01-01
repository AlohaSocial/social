<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Controller;

use OCA\Social\Controller\OStatusController;
use OCA\Social\Exceptions\AccountDoesNotExistException;
use OCA\Social\Exceptions\CacheActorDoesNotExistException;
use OCA\Social\Exceptions\RetrieveAccountFormatException;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Security\AsyncRequestSigner;
use OCA\Social\Security\RemoteAddress;
use OCA\Social\Service\AccountService;
use OCA\Social\Service\CacheActorService;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\CurlService;
use OCA\Social\Service\FediverseService;
use OCA\Social\Service\HttpSignatureService;
use OCA\Social\Service\MiscService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[AllowMockObjectsWithoutExpectations]
class OStatusControllerTest extends TestCase {
	/** @var IInitialState&Stub */
	private $initialState;
	/** @var CacheActorService&MockObject */
	private $cacheActorService;
	/** @var AccountService&MockObject */
	private $accountService;
	/** @var CurlService&Stub */
	private $curlService;
	/** @var IUserSession&Stub */
	private $userSession;
	private OStatusController $controller;
	private array $states = [];

	protected function setUp(): void {
		$this->initialState = $this->createStub(IInitialState::class);
		$this->cacheActorService = $this->createMock(CacheActorService::class);
		$this->accountService = $this->createMock(AccountService::class);
		$this->curlService = $this->createStub(CurlService::class);
		$this->userSession = $this->createStub(IUserSession::class);

		$this->initialState->method('provideInitialState')
			->willReturnCallback(function (string $key, $data): void {
				$this->states['social'][$key] = $data;
			});

		$this->controller = new OStatusController(
			$this->createStub(IRequest::class),
			$this->initialState,
			$this->cacheActorService,
			$this->accountService,
			$this->curlService,
			$this->createStub(MiscService::class),
			$this->userSession
		);
	}

	protected function tearDown(): void {
		\OC::$server->reset();
	}

	private function loggedIn(string $uid, string $displayName): void {
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$user->method('getDisplayName')->willReturn($displayName);
		$this->userSession->method('getUser')->willReturn($user);
	}

	/** @return Person&MockObject */
	private function actorWithAccount(string $account): Person {
		$actor = $this->createMock(Person::class);
		$actor->method('getAccount')->willReturn($account);

		return $actor;
	}

	private function assertFailure(DataResponse $response, string $exceptionClass, int $status = Http::STATUS_INTERNAL_SERVER_ERROR): void {
		$this->assertSame($status, $response->getStatus());
		$this->assertSame(-1, $response->getData()['status']);
		// internals ($exceptionClass) must never reach the response
		$this->assertSame('request failed', $response->getData()['error']);
		$this->assertArrayNotHasKey('exception', $response->getData());
	}

	public function testSubscribeRendersTheAppWithTargetAccountAndCurrentUser(): void {
		$this->loggedIn('alice', 'Alice A.');
		$this->cacheActorService->method('resolve')->with('bob@remote.example', false)
			->willReturn($this->actorWithAccount('bob@remote.example'));

		$response = $this->controller->subscribe('bob@remote.example');

		$this->assertInstanceOf(TemplateResponse::class, $response);
		$this->assertSame('main', $response->getTemplateName());
		$this->assertSame([
			'account' => 'bob@remote.example',
			'resolve' => '',
			'currentUser' => ['uid' => 'alice', 'displayName' => 'Alice A.'],
		], $this->states['social']['serverData']);
	}

	public function testSubscribeFindsAHeldAccountByItsActorUrlOrItsAcctUri(): void {
		$this->loggedIn('alice', 'Alice');
		$this->cacheActorService->expects($this->once())->method('getCachedFromId')
			->with('https://remote.example/users/bob')->willReturn($this->actorWithAccount('bob@remote.example'));
		$this->cacheActorService->expects($this->once())->method('resolve')
			->with('bob@remote.example', false)->willReturn($this->actorWithAccount('bob@remote.example'));

		$this->controller->subscribe('https://remote.example/users/bob');
		$this->assertSame('bob@remote.example', $this->states['social']['serverData']['account']);
		$this->controller->subscribe('acct:bob@remote.example');
		$this->assertSame('bob@remote.example', $this->states['social']['serverData']['account']);
	}

	/**
	 * Anybody can write the link, and the reader who opens it is signed in:
	 * the page is drawn without asking any other server, and an account not
	 * held here is left for the page to look up.
	 */
	public function testSubscribeNeverFetchesAnAccountItDoesNotHold(): void {
		$this->loggedIn('alice', 'Alice');
		$this->cacheActorService->expects($this->once())->method('resolve')->with('ghost@remote.example', false)
			->willThrowException(new CacheActorDoesNotExistException());
		$this->cacheActorService->expects($this->never())->method('getFromAccount');
		$this->cacheActorService->expects($this->never())->method('getFromId');

		$response = $this->controller->subscribe('ghost@remote.example');

		$this->assertInstanceOf(TemplateResponse::class, $response);
		$this->assertSame('', $this->states['social']['serverData']['account']);
		$this->assertSame('ghost@remote.example', $this->states['social']['serverData']['resolve']);
	}

	public function testSavedProfileWebDomainIsPreservedUntilExplicitLookup(): void {
		$this->loggedIn('alice', 'Alice');
		$url = 'https://web.remote.example/@bob';
		$this->cacheActorService->expects($this->once())->method('getCachedFromId')
			->with($url)->willThrowException(new CacheActorDoesNotExistException());
		$this->cacheActorService->expects($this->once())->method('resolve')
			->with($url, true)->willReturn($this->actorWithAccount('bob@remote.example'));
		$this->assertInstanceOf(TemplateResponse::class, $this->controller->subscribe($url));
		$this->assertSame($url, $this->states['social']['serverData']['resolve']);

		$response = $this->controller->resolve($url);
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('bob@remote.example', $response->getData()['result']['account']);
	}

	public function testSavedProfileOpensFromAnAlreadyVerifiedAliasWithoutAnotherLookup(): void {
		$this->loggedIn('alice', 'Alice');
		$url = 'https://web.remote.example/@bob';
		$this->cacheActorService->expects($this->once())->method('getCachedFromId')
			->with($url)->willReturn($this->actorWithAccount('bob@remote.example'));
		$this->cacheActorService->expects($this->never())->method('resolve');
		$this->cacheActorService->expects($this->never())->method('getFromId');
		$this->assertInstanceOf(TemplateResponse::class, $this->controller->subscribe($url));
		$this->assertSame('bob@remote.example', $this->states['social']['serverData']['account']);
		$this->assertSame('', $this->states['social']['serverData']['resolve']);
	}

	public function testSubscribeFailsWithoutASessionUser(): void {
		$this->userSession->method('getUser')->willReturn(null);
		$this->cacheActorService->method('resolve')->willReturn($this->actorWithAccount('bob@remote.example'));

		$response = $this->controller->subscribe('bob@remote.example');

		$this->assertFailure($response, \Exception::class);
	}

	public function testResolveLooksTheAccountUpOnItsOwnServer(): void {
		$this->cacheActorService->expects($this->once())->method('resolve')->with('https://remote.example/users/bob', true)
			->willReturn($this->actorWithAccount('bob@remote.example'));

		$response = $this->controller->resolve(' https://remote.example/users/bob');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('bob@remote.example', $response->getData()['result']['account']);
	}

	public function testResolveSaysSoForAnAccountNobodyHas(): void {
		$this->cacheActorService->method('resolve')->willThrowException(new CacheActorDoesNotExistException());

		$this->assertFailure(
			$this->controller->resolve('ghost@remote.example'), CacheActorDoesNotExistException::class, Http::STATUS_NOT_FOUND
		);
	}

	/** It runs a lookup on another server: only the page, with its request token, may ask. */
	public function testResolveIsChecked(): void {
		$method = new \ReflectionMethod(OStatusController::class, 'resolve');

		$this->assertSame([], $method->getAttributes(\OCP\AppFramework\Http\Attribute\NoCSRFRequired::class));
		$this->assertSame([], $method->getAttributes(\OCP\AppFramework\Http\Attribute\PublicPage::class));
	}

	public function testFollowRemoteRendersAGuestPageForTheLocalAccount(): void {
		$this->accountService->method('getActor')->with('alice')->willReturn($this->actorWithAccount('alice@cloud.example'));

		$response = $this->controller->followRemote('alice');

		$this->assertInstanceOf(TemplateResponse::class, $response);
		$this->assertSame('guest', $response->getRenderAs());
		$this->assertSame(['local' => 'alice', 'account' => 'alice@cloud.example'], $this->states['social']['serverData']);
	}

	public function testFollowRemoteFailsForUnknownLocalAccount(): void {
		$this->accountService->method('getActor')->willThrowException(new AccountDoesNotExistException());

		$this->assertFailure($this->controller->followRemote('ghost'), AccountDoesNotExistException::class);
	}

	public function testGetLinkBuildsTheRemoteSubscribeUrlFromWebfinger(): void {
		$this->accountService->method('getActor')->with('alice')->willReturn($this->actorWithAccount('alice@cloud.example'));
		$this->curlService->method('webfingerAccount')->willReturn([
			'links' => [
				['rel' => 'self', 'href' => 'https://remote.example/users/bob'],
				['rel' => 'http://ostatus.org/schema/1.0/subscribe', 'template' => 'https://remote.example/authorize_interaction?uri={uri}'],
			],
		]);

		$response = $this->controller->getLink('alice', 'bob@remote.example');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(
			['result' => ['url' => 'https://remote.example/authorize_interaction?uri=alice@cloud.example'], 'status' => 1],
			$response->getData()
		);
	}

	/** @return iterable<string, array{array, int}> */
	public static function standardWebfingerSubscribeLinks(): iterable {
		yield 'modern' => [[['rel' => 'http://ostatus.org/schema/1.0/subscribe', 'template' => 'https://remote.example/subscribe?uri={uri}']], 1];
		yield 'malformed unrelated entry with a valid template' => [['not a link', ['rel' => 'http://ostatus.org/schema/1.0/subscribe', 'template' => 'https://remote.example/subscribe?uri={uri}']], 1];
		yield 'missing subscribe relation' => [[['rel' => 'self', 'href' => 'https://remote.example/users/bob']], 3];
		yield 'malformed links' => [['not a link', ['rel' => 'self', 'href' => 'https://remote.example/users/bob']], 3];
		yield 'non-web subscribe template' => [[['rel' => 'http://ostatus.org/schema/1.0/subscribe', 'template' => 'javascript:alert(1)']], 3];
	}

	/** Exercise the controller and guarded HTTP implementation, not a WebFinger stub. */
	#[DataProvider('standardWebfingerSubscribeLinks')]
	public function testGetLinkUsesLegacyDelegationOnlyWhenStandardCannotSubscribe(array $links, int $count): void {
		$this->accountService->method('getActor')->willReturn($this->actorWithAccount('alice@cloud.example'));
		$config = $this->createStub(ConfigService::class);
		$config->method('getAppValue')->willReturn('10');
		$config->method('requestOptions')->willReturn(['timeout' => 10, 'nextcloud' => ['allow_local_address' => false]]);
		$fediverse = $this->createStub(FediverseService::class);
		$fediverse->method('authorized')->willReturn(true);
		$client = $this->createStub(IClient::class);
		$asked = [];
		$client->method('request')->willReturnCallback(function (string $method, string $url, array $options) use (&$asked, $links): IResponse {
			$asked[] = $url;
			$this->assertSame('get', $method);
			$this->assertFalse($options['allow_redirects']);
			$this->assertArrayHasKey(CURLOPT_RESOLVE, $options['curl']);
			$body = match (parse_url($url, PHP_URL_PATH)) {
				'/.well-known/webfinger' => ['subject' => 'acct:bob@remote.example', 'links' => $links],
				'/.well-known/host-meta' => ['Link' => ['@attributes' => ['rel' => 'lrdd', 'template' => 'https://remote.example/legacy-webfinger?resource={uri}']]],
				'/legacy-webfinger' => ['subject' => 'acct:bob@remote.example', 'links' => [['rel' => 'http://ostatus.org/schema/1.0/subscribe', 'template' => 'https://remote.example/subscribe?uri={uri}']]],
				default => [],
			};
			$response = $this->createStub(IResponse::class);
			$response->method('getStatusCode')->willReturn(200);
			$response->method('getHeader')->willReturnCallback(static fn (string $name): string => strtolower($name) === 'content-type' ? 'application/json' : '');
			$response->method('getBody')->willReturn((string)json_encode($body));

			return $response;
		});
		$clientService = $this->createStub(IClientService::class);
		$clientService->method('newClient')->willReturn($client);
		$curl = new CurlService($config, $fediverse, $clientService, $this->createStub(HttpSignatureService::class), new NullLogger(), $this->createStub(AsyncRequestSigner::class));
		$controller = new OStatusController(
			$this->createStub(IRequest::class), $this->initialState, $this->cacheActorService,
			$this->accountService, $curl, $this->createStub(MiscService::class), $this->userSession
		);
		RemoteAddress::resolveWith(static fn (): array => ['93.184.216.34']);
		try {
			$result = $controller->getLink('alice', 'bob@remote.example');
		} finally {
			RemoteAddress::resolveWith(null);
		}
		$this->assertSame(Http::STATUS_OK, $result->getStatus());
		$this->assertSame('https://remote.example/subscribe?uri=alice@cloud.example', $result->getData()['result']['url']);
		$expected = ['https://remote.example/.well-known/webfinger?resource=acct%3Abob%40remote.example'];
		if ($count > 1) {
			$expected[] = 'https://remote.example/.well-known/host-meta';
			$expected[] = 'https://remote.example/legacy-webfinger?resource=acct%3Abob%40remote.example';
		}
		$this->assertSame($expected, $asked);
	}

	public function testGetLinkFailsWhenRemoteHasNoSubscribeTemplate(): void {
		$this->accountService->method('getActor')->willReturn($this->actorWithAccount('alice@cloud.example'));
		$this->curlService->method('webfingerAccount')->willReturn(['links' => [['rel' => 'self', 'href' => 'x']]]);

		$this->assertFailure(
			$this->controller->getLink('alice', 'bob@remote.example'), RetrieveAccountFormatException::class,
			Http::STATUS_UNPROCESSABLE_ENTITY
		);
	}

	/**
	 * The template is the remote server's to write and the browser is sent
	 * to the result, so a result that is not a web address is refused the way
	 * a missing template is.
	 */
	public function testGetLinkRefusesATemplateWhoseResultIsNotAWebAddress(): void {
		$this->accountService->method('getActor')->willReturn($this->actorWithAccount('alice@cloud.example'));

		foreach (['javascript:alert(1)//{uri}', 'data:text/html,{uri}', 'ftp://remote.example/{uri}', '//remote.example/{uri}'] as $template) {
			$this->curlService = $this->createStub(CurlService::class);
			$this->curlService->method('webfingerAccount')->willReturn([
				'links' => [['rel' => 'http://ostatus.org/schema/1.0/subscribe', 'template' => $template]],
			]);
			$controller = new OStatusController(
				$this->createStub(IRequest::class), $this->initialState, $this->cacheActorService,
				$this->accountService, $this->curlService, $this->createStub(MiscService::class), $this->userSession
			);

			$this->assertFailure(
				$controller->getLink('alice', 'bob@remote.example'), RetrieveAccountFormatException::class,
				Http::STATUS_UNPROCESSABLE_ENTITY
			);
		}
	}

	public function testGetLinkFailsWhenWebfingerFails(): void {
		$this->accountService->method('getActor')->willReturn($this->actorWithAccount('alice@cloud.example'));
		$this->curlService->method('webfingerAccount')->willThrowException(new \RuntimeException('unreachable'));

		$this->assertFailure($this->controller->getLink('alice', 'bob@remote.example'), \RuntimeException::class);
	}
}
