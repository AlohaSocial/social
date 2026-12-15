<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Middleware;

use OCA\Social\Atproto\Client\ClientXrpc;
use OCA\Social\Atproto\Client\XrpcCaller;
use OCA\Social\Atproto\OAuth\DpopNonce;
use OCA\Social\Atproto\Xrpc\XrpcService;
use OCA\Social\Controller\ActivityPubController;
use OCA\Social\Controller\AtprotoXrpcController;
use OCA\Social\Controller\NavigationController;
use OCA\Social\Exceptions\ClientNotFoundException;
use OCA\Social\Middleware\AnonymousRateLimit;
use OCA\Social\Middleware\ApiRateLimitMiddleware;
use OCA\Social\Middleware\RateLimitedException;
use OCA\Social\Middleware\RateLimitHeadersMiddleware;
use OCA\Social\Model\Client\SocialClient;
use OCA\Social\Service\ClientService;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\DurableCache;
use OCA\Social\Service\RateLimitService;
use OCA\Social\Tests\Helper\InMemoryDurableCacheRequest;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Security\RateLimiting\ILimiter;
use OCP\Security\RateLimiting\IRateLimitExceededException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/** A controller with one route of each kind, for the reflection to read. */
class BudgetedController extends Controller {
	#[UserRateLimit(limit: 3, period: 60)]
	public function limited(): DataResponse {
		return new DataResponse([]);
	}

	public function unlimited(): DataResponse {
		return new DataResponse([]);
	}

	#[UserRateLimit(limit: 10, period: 60)]
	#[AnonymousRateLimit(limit: 4, period: 120)]
	public function both(): DataResponse {
		return new DataResponse([]);
	}

	#[AnonymousRateLimit(limit: 6, period: 60)]
	public function anonOnly(): DataResponse {
		return new DataResponse([]);
	}
}

/**
 * The budget for the three hundred routes nobody gave one to.
 *
 * An unauthenticated caller could page through every public timeline, profile
 * and hashtag on the instance as fast as the database would answer, and
 * nothing anywhere counted. What is asserted here is that something does now —
 * and, as carefully, everything this must not start counting.
 */
class ApiRateLimitMiddlewareTest extends TestCase {
	private IUserSession|Stub $userSession;
	private ICacheFactory|Stub $cacheFactory;
	private IRequest|Stub $request;
	private ApiRateLimitMiddleware $middleware;
	private BudgetedController $controller;
	/** @var list<array{string, int, int, string}> what Nextcloud's limiter was asked to count */
	private array $anonRequests = [];

	/** the Authorization header the request carries */
	private string $authorization = '';
	/** @var array<string, mixed> the counter */
	private array $store = [];
	/** @var array<string, string> the app's rate-limit values */
	private array $appValues = [
		ConfigService::SOCIAL_RATE_LIMIT_USER => '5',
		ConfigService::SOCIAL_RATE_LIMIT_ANON => '2',
		ConfigService::SOCIAL_RATE_LIMIT_WINDOW => '60',
	];

	protected function tearDown(): void {
		\OC::$server->reset();
		parent::tearDown();
	}

	protected function setUp(): void {
		parent::setUp();

		$this->request = $this->createStub(IRequest::class);
		$this->request->method('getRemoteAddress')->willReturn('203.0.113.7');
		$this->request->method('getId')->willReturn('test-request');
		$this->request->method('getHeader')->willReturnCallback(
			fn (string $name): string => ($name === 'Authorization') ? $this->authorization : ''
		);
		\OC::$server->register(IRequest::class, $this->request);

		$cache = $this->createStub(ICache::class);
		$cache->method('get')->willReturnCallback(fn (string $k) => $this->store[$k] ?? null);
		$cache->method('set')->willReturnCallback(function (string $k, $v): bool {
			$this->store[$k] = $v;

			return true;
		});

		$this->cacheFactory = $this->createStub(ICacheFactory::class);
		$this->cacheFactory->method('isAvailable')->willReturn(true);
		$this->cacheFactory->method('createDistributed')->willReturn($cache);

		$this->userSession = $this->createStub(IUserSession::class);
		$this->controller = new BudgetedController('social', $this->request);
		$this->middleware = $this->middleware($this->service($this->cacheFactory));
	}

	private function middleware(RateLimitService $service): ApiRateLimitMiddleware {
		$limiter = $this->createStub(ILimiter::class);
		$limiter->method('registerAnonRequest')->willReturnCallback(
			function (string $identifier, int $limit, int $period, string $ip): void {
				$this->anonRequests[] = [$identifier, $limit, $period, $ip];
			}
		);

		return new ApiRateLimitMiddleware($service, $limiter, $this->request);
	}

	private function service(ICacheFactory|MockObject $cacheFactory, ?DurableCache $durableCache = null, ?ITimeFactory $time = null): RateLimitService {
		$configService = $this->createStub(ConfigService::class);
		$configService->method('getAppValue')
			->willReturnCallback(fn (string $key): string => $this->appValues[$key] ?? '');

		$clients = $this->createStub(ClientService::class);
		$clients->method('getFromTokenOfRequest')->willReturnCallback(static function (string $token): SocialClient {
			if (!str_starts_with($token, 't-')) {
				throw new ClientNotFoundException();
			}

			return (new SocialClient())->setAuthUserId(substr($token, 2));
		});

		$xrpcCaller = $this->createStub(XrpcCaller::class);
		$xrpcCaller->method('didOf')->willReturnCallback(static fn (string $authorization): string => match ($authorization) {
			'DPoP alice.access.token' => 'did:plc:alice',
			'Bearer bob.access.token' => 'did:plc:bob',
			default => '',
		});

		return new RateLimitService($this->request, $this->userSession, $cacheFactory, $configService, $time, $clients, $durableCache, $xrpcCaller);
	}

	private function xrpc(): AtprotoXrpcController {
		return new AtprotoXrpcController($this->request, $this->createStub(XrpcService::class), $this->createStub(ClientXrpc::class), $this->createStub(DpopNonce::class), new NullLogger(), $this->createStub(\OCA\Social\Atproto\Service\AtprotoConfig::class));
	}

	private function signedInAs(string $uid): void {
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$this->userSession->method('getUser')->willReturn($user);
	}

	private function callTimes(int $times, string $method = 'unlimited', ?Controller $controller = null): void {
		for ($i = 0; $i < $times; $i++) {
			$this->middleware->beforeController($controller ?? $this->controller, $method);
		}
	}

	public function testACallerWithinItsBudgetIsLetThrough(): void {
		$this->signedInAs('alice');

		$this->callTimes(5);

		$this->expectNotToPerformAssertions();
	}

	public function testACallerPastItsBudgetIsRefused(): void {
		$this->signedInAs('alice');
		$this->callTimes(5);

		$this->expectException(RateLimitedException::class);
		$this->middleware->beforeController($this->controller, 'unlimited');
	}

	/** Anonymous callers get the smaller of the two budgets. */
	public function testAnAnonymousCallerIsHeldToTheAnonymousBudget(): void {
		$this->userSession->method('getUser')->willReturn(null);
		$this->callTimes(2);

		$this->expectException(RateLimitedException::class);
		$this->middleware->beforeController($this->controller, 'unlimited');
	}

	/** One account's spending is not another's. */
	public function testTwoAccountsHaveTwoBudgets(): void {
		$user = $this->createStub(IUser::class);
		$uid = 'alice';
		$user->method('getUID')->willReturnCallback(function () use (&$uid): string {
			return $uid;
		});
		$this->userSession->method('getUser')->willReturn($user);

		$this->callTimes(5);
		$uid = 'bob';
		$this->middleware->beforeController($this->controller, 'unlimited');

		$this->expectNotToPerformAssertions();
	}

	/**
	 * One budget for the whole API, not one per route: a caller reading the
	 * instance spends the same budget whichever route it reads through, and a
	 * per-route default would multiply the allowance by the number of routes
	 * there happen to be.
	 */
	public function testTheBudgetIsForTheApiRatherThanForEachRoute(): void {
		$this->signedInAs('alice');
		$this->callTimes(3, 'unlimited');
		$this->callTimes(2, 'alsoUnlimited', new AnotherController('social', $this->request));

		$this->expectException(RateLimitedException::class);
		$this->middleware->beforeController($this->controller, 'unlimited');
	}

	/**
	 * Nextcloud already counts a route that declares its own limit, and a
	 * second limiter over the top would refuse at a number neither publishes.
	 */
	public function testARouteWithItsOwnLimitIsLeftToNextcloud(): void {
		$this->signedInAs('alice');

		$this->callTimes(50, 'limited');

		$this->assertSame([], $this->store, 'the app counted a route Nextcloud is counting');
	}

	/**
	 * Nextcloud's limiter sees no session on a bearer-token request and
	 * never applies a route's per-account limit to it, so the app does.
	 */
	public function testARoutesOwnLimitHoldsForABearerToken(): void {
		$this->userSession->method('getUser')->willReturn(null);
		$this->authorization = 'Bearer t-alice';

		$this->callTimes(3, 'limited');

		$this->expectException(RateLimitedException::class);
		$this->middleware->beforeController($this->controller, 'limited');
	}

	/** And the token spends its account's budget for the rest of the API. */
	public function testABearerTokenHasTheAccountBudget(): void {
		$this->userSession->method('getUser')->willReturn(null);
		$this->authorization = 'Bearer t-alice';
		$this->callTimes(5);

		$this->authorization = '';
		$this->middleware = $this->middleware($this->service($this->cacheFactory));
		$this->callTimes(2);

		$this->expectException(RateLimitedException::class);
		$this->middleware->beforeController($this->controller, 'unlimited');
	}

	/**
	 * Somebody who is nobody is held to the route's anonymous limit, by
	 * Nextcloud's own limiter under the name Nextcloud gives the route, so the
	 * count and the refusal are what they were with `AnonRateLimit`.
	 */
	public function testAnAnonymousCallerIsHeldToTheRoutesAnonymousLimit(): void {
		$this->userSession->method('getUser')->willReturn(null);

		$this->callTimes(1, 'both');

		$this->assertSame([[BudgetedController::class . '::both', 4, 120, '203.0.113.7']], $this->anonRequests);
	}

	/** A token that names nobody, or nobody known, is anonymous too. */
	public function testAnInvalidTokenIsHeldToTheAnonymousLimit(): void {
		$this->userSession->method('getUser')->willReturn(null);
		$this->authorization = 'Bearer made-up';

		$this->callTimes(1, 'both');

		$this->assertCount(1, $this->anonRequests);
	}

	/**
	 * An account, by its session or its token, is held to the route's
	 * per-account limit and not to the address's, so people behind one
	 * address do not use up each other's posts.
	 */
	public function testAnAccountIsNotHeldToTheAnonymousLimitWhereTheRouteHasItsOwn(): void {
		$this->userSession->method('getUser')->willReturn(null);
		$this->authorization = 'Bearer t-alice';
		$this->callTimes(3, 'both');

		$this->authorization = '';
		$this->signedInAs('bob');
		$this->callTimes(3, 'both');

		$this->assertSame([], $this->anonRequests);
	}

	/** As Nextcloud does, a route with only an anonymous limit holds everybody to it. */
	public function testARouteWithOnlyAnAnonymousLimitHoldsEverybodyToIt(): void {
		$this->signedInAs('alice');

		$this->callTimes(1, 'anonOnly');

		$this->assertSame([[BudgetedController::class . '::anonOnly', 6, 60, '203.0.113.7']], $this->anonRequests);
	}

	/**
	 * Deliveries arrive in bursts from a handful of addresses, and one busy
	 * peer would exhaust an address budget for every other peer behind the
	 * same relay. The inbox is limited per origin host instead.
	 */
	public function testFederationIsNotMeasuredAsIfItWereAClient(): void {
		$this->userSession->method('getUser')->willReturn(null);
		$inbox = $this->createStub(ActivityPubController::class);

		$this->callTimes(20, 'sharedInbox', $inbox);

		$this->assertSame([], $this->store);
	}

	/**
	 * One public page is forty requests for pictures; counting those against
	 * a page budget would refuse the page rather than slow the caller.
	 */
	public function testServingBytesDoesNotSpendAReadersBudget(): void {
		$this->userSession->method('getUser')->willReturn(null);
		$navigation = $this->createStub(NavigationController::class);

		$this->callTimes(20, 'documentGetPublic', $navigation);

		$this->assertSame([], $this->store);
	}

	/** An instance behind its own limiter switches the default off. */
	public function testAnInstanceCanSwitchTheDefaultOff(): void {
		$this->appValues[ConfigService::SOCIAL_RATE_LIMIT_USER] = '0';
		$this->signedInAs('alice');

		$this->callTimes(50);

		$this->assertSame([], $this->store);
	}

	private function noMemcache(): ICacheFactory {
		$cacheFactory = $this->createStub(ICacheFactory::class);
		$cacheFactory->method('isAvailable')->willReturn(false);
		$cacheFactory->method('isLocalCacheAvailable')->willReturn(false);

		return $cacheFactory;
	}

	private function clock(int &$now): ITimeFactory {
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(static function () use (&$now): int {
			return $now;
		});

		return $time;
	}

	/**
	 * An instance with no memcache used to count nothing and refuse nobody,
	 * so the budget did not exist there at all. It is kept in the database.
	 */
	public function testWithoutAMemcacheTheBudgetIsCountedInTheDatabase(): void {
		$now = 1_800_000_000;
		$table = new InMemoryDurableCacheRequest();
		$time = $this->clock($now);
		$middleware = $this->middleware(
			$this->service($this->noMemcache(), new DurableCache($this->noMemcache(), $table, $time), $time)
		);
		$this->signedInAs('alice');

		for ($i = 0; $i < 5; $i++) {
			$middleware->beforeController($this->controller, 'unlimited');
		}
		$this->assertCount(1, $table->rows, 'one row per caller, budget and window');

		$this->expectException(RateLimitedException::class);
		$middleware->beforeController($this->controller, 'unlimited');
	}

	/**
	 * A refusal is answered from the read: a client hammering past its
	 * budget does not cost a write per request.
	 */
	public function testARefusedRequestIsNotWrittenToTheDatabase(): void {
		$now = 1_800_000_000;
		$table = new InMemoryDurableCacheRequest();
		$time = $this->clock($now);
		$middleware = $this->middleware(
			$this->service($this->noMemcache(), new DurableCache($this->noMemcache(), $table, $time), $time)
		);
		$this->signedInAs('alice');

		$refused = 0;
		for ($i = 0; $i < 20; $i++) {
			try {
				$middleware->beforeController($this->controller, 'unlimited');
			} catch (RateLimitedException) {
				$refused++;
			}
		}

		$this->assertSame(15, $refused);
		$this->assertSame('5', array_values($table->rows)[0]['value']);
	}

	/** The next window starts from nothing, in the database as in a memcache. */
	public function testTheNextWindowStartsAfreshInTheDatabase(): void {
		$now = 1_800_000_000;
		$table = new InMemoryDurableCacheRequest();
		$time = $this->clock($now);
		$middleware = $this->middleware(
			$this->service($this->noMemcache(), new DurableCache($this->noMemcache(), $table, $time), $time)
		);
		$this->signedInAs('alice');

		for ($i = 0; $i < 5; $i++) {
			$middleware->beforeController($this->controller, 'unlimited');
		}
		$now += 60;
		$middleware->beforeController($this->controller, 'unlimited');

		$this->assertCount(2, $table->rows);
	}

	/**
	 * The headers read the count the refusal was decided by, so the database
	 * is not asked twice and `Remaining` is what was measured.
	 */
	public function testWithoutAMemcacheTheHeadersReportTheDatabaseCount(): void {
		$now = 1_800_000_000;
		$table = new InMemoryDurableCacheRequest();
		$time = $this->clock($now);
		$service = $this->service($this->noMemcache(), new DurableCache($this->noMemcache(), $table, $time), $time);
		$middleware = $this->middleware($service);
		$headers = new RateLimitHeadersMiddleware($service);
		$this->signedInAs('alice');

		$middleware->beforeController($this->controller, 'unlimited');
		$middleware->beforeController($this->controller, 'unlimited');
		$response = $headers->afterController($this->controller, 'unlimited', new DataResponse([]));

		$this->assertSame('3', $response->getHeaders()['X-RateLimit-Remaining']);
	}

	/**
	 * A route Nextcloud enforces is counted for its headers only where that
	 * costs no query; the database is not written for a header.
	 */
	public function testWithoutAMemcacheARouteNextcloudLimitsWritesNothingForItsHeaders(): void {
		$now = 1_800_000_000;
		$table = new InMemoryDurableCacheRequest();
		$time = $this->clock($now);
		$service = $this->service($this->noMemcache(), new DurableCache($this->noMemcache(), $table, $time), $time);
		$headers = new RateLimitHeadersMiddleware($service);
		$this->signedInAs('alice');

		$response = $headers->afterController($this->controller, 'limited', new DataResponse([]));

		$this->assertArrayHasKey('X-RateLimit-Limit', $response->getHeaders());
		$this->assertArrayNotHasKey('X-RateLimit-Remaining', $response->getHeaders());
		$this->assertSame([], $table->rows);
	}

	/** What a client reads to decide when to come back. */
	public function testTheRefusalSaysWhenToTryAgain(): void {
		$reset = time() + 42;

		/** @var JSONResponse $response */
		$response = $this->middleware->afterException(
			$this->controller, 'unlimited', new RateLimitedException(5, 60, $reset)
		);
		$headers = $response->getHeaders();

		$this->assertSame(Http::STATUS_TOO_MANY_REQUESTS, $response->getStatus());
		$this->assertSame('5', $headers['X-RateLimit-Limit']);
		$this->assertSame('0', $headers['X-RateLimit-Remaining']);
		$this->assertSame((string)$reset, $headers['X-RateLimit-Reset']);
		$this->assertLessThanOrEqual(42, (int)$headers['Retry-After']);
		$this->assertGreaterThan(0, (int)$headers['Retry-After']);
	}

	/**
	 * A Bluesky app past its budget is answered as the reference PDS answers
	 * (`@atproto/xrpc-server`): an XRPC error body and the `RateLimit-*`
	 * headers, which a browser app may read.
	 */
	public function testAnXrpcCallPastItsBudgetIsAnXrpcErrorWithTheReferenceHeaders(): void {
		$reset = time() + 42;

		/** @var DataResponse $response */
		$response = $this->middleware->afterException($this->xrpc(), 'query', new RateLimitedException(600, 60, $reset));
		$headers = $response->getHeaders();

		$this->assertSame(Http::STATUS_TOO_MANY_REQUESTS, $response->getStatus());
		$this->assertSame(['error' => 'RateLimitExceeded', 'message' => 'Rate Limit Exceeded'], $response->getData());
		$this->assertSame('600', $headers['RateLimit-Limit']);
		$this->assertSame('0', $headers['RateLimit-Remaining']);
		$this->assertSame((string)$reset, $headers['RateLimit-Reset']);
		$this->assertSame('600;w=60', $headers['RateLimit-Policy']);
		$this->assertGreaterThan(0, (int)$headers['Retry-After']);
		$this->assertSame('*', $headers['Access-Control-Allow-Origin']);
		$this->assertStringContainsString('RateLimit-Remaining', $headers['Access-Control-Expose-Headers']);
	}

	/** Nextcloud's limiter refusing an address on an XRPC route says the same. */
	public function testNextcloudsRefusalOfAnXrpcCallIsAnsweredTheSameWay(): void {
		$this->userSession->method('getUser')->willReturn(null);
		$refusal = new class('Rate limit exceeded', 429) extends \Exception implements IRateLimitExceededException {
		};

		/** @var DataResponse $response */
		$response = $this->middleware->afterException($this->xrpc(), 'procedure', $refusal);

		$this->assertSame(Http::STATUS_TOO_MANY_REQUESTS, $response->getStatus());
		$this->assertSame('RateLimitExceeded', $response->getData()['error']);
		$this->assertSame('300;w=60', $response->getHeaders()['RateLimit-Policy']);
	}

	/**
	 * A Bluesky app's calls count against its account, by the DID of its
	 * token, not against the address it shares with others; a token that
	 * names nobody is held to the address's limit.
	 */
	public function testABlueskyAppIsHeldToItsAccountsBudgetAndNotToTheAddress(): void {
		$this->userSession->method('getUser')->willReturn(null);
		$this->authorization = 'DPoP alice.access.token';
		$this->middleware->beforeController($this->xrpc(), 'query');
		$this->authorization = 'Bearer bob.access.token';
		$this->middleware = $this->middleware($this->service($this->cacheFactory));
		$this->middleware->beforeController($this->xrpc(), 'procedure');

		$this->assertSame([], $this->anonRequests, 'not counted against the address');
		$this->assertSame(['u:did:plc:alice', 'u:did:plc:bob'], array_map(static fn (string $key): string => explode('/', $key)[0], array_keys($this->store)));

		$this->authorization = 'Bearer made.up.token';
		$this->middleware = $this->middleware($this->service($this->cacheFactory));
		$this->middleware->beforeController($this->xrpc(), 'query');
		$this->assertSame([[AtprotoXrpcController::class . '::query', 600, 60, '203.0.113.7']], $this->anonRequests);
	}

	/** Every other failure is somebody else's to answer. */
	public function testAnyOtherFailureIsPassedOn(): void {
		$this->expectException(RuntimeException::class);
		$this->middleware->afterException($this->controller, 'unlimited', new RuntimeException('boom'));
	}
}

/** A second controller, to show the budget is shared across routes. */
class AnotherController extends Controller {
	public function alsoUnlimited(): DataResponse {
		return new DataResponse([]);
	}
}
