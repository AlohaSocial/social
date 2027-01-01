<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use Exception;
use OCA\Social\AppInfo\RootRoutes;
use OCA\Social\Db\ActorsRequest;
use OCA\Social\Db\CacheActorsRequest;
use OCA\Social\Db\FollowsRequest;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Exceptions\ActorDoesNotExistException;
use OCA\Social\Exceptions\SocialAppConfigException;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Follow;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Service\AccountService;
use OCA\Social\Service\CheckService;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\CurlService;
use OCA\Social\Service\MiscService;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IResponse;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class CheckServiceTest extends TestCase {
	private IUserManager|MockObject $userManager;
	private ICache|MockObject $cache;
	private IConfig|Stub $config;
	private IClient|MockObject $client;
	private IRequest|Stub $request;
	private IURLGenerator|Stub $urlGenerator;
	private FollowsRequest|MockObject $followRequest;
	private ActorsRequest|MockObject $actorsRequest;
	private CacheActorsRequest|Stub $cacheActorsRequest;
	private StreamRequest|MockObject $streamRequest;
	private AccountService|Stub $accountService;
	private MiscService|MockObject $miscService;
	private ConfigService|Stub $configService;
	private CheckService $service;
	private ICacheFactory|MockObject $cacheFactory;
	private CurlService|MockObject $curl;

	protected function setUp(): void {
		$this->userManager = $this->createMock(IUserManager::class);
		$this->cache = $this->createMock(ICache::class);
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($this->cache);
		$this->config = $this->createStub(IConfig::class);
		$this->client = $this->createMock(IClient::class);
		// every probe goes out through the app's own client; what it is
		// asked, and with which guard options, is recorded on the transport
		// double the test configures
		$curl = $this->createMock(CurlService::class);
		$curl->method('doRequest')->willReturnCallback(
			function (string $method, string $url, array $options, &$contentType = null, &$status = null): string {
				$this->assertSame('get', $method);
				$this->assertTrue($options['accept_errors'], 'the status is the probe\'s to judge');
				$response = $this->client->get($url, [
					'nextcloud' => ['allow_local_address' => $options['allow_local_address'] ?? false],
					'verify' => $options['verify'] ?? true,
				]);
				$status = $response->getStatusCode();
				$contentType = '';

				return (string)$response->getBody();
			}
		);
		$this->request = $this->createStub(IRequest::class);
		$this->urlGenerator = $this->createStub(IURLGenerator::class);
		$this->followRequest = $this->createMock(FollowsRequest::class);
		// The instance has one account, whose handle is deliberately not the
		// user id the service below is built for: a handle is chosen at setup
		// and the two need not match. Tests that want an instance with no
		// account at all rebuild this.
		$this->actorsRequest = $this->actorsHolding('wanderer');
		$this->cacheActorsRequest = $this->createStub(CacheActorsRequest::class);
		$this->streamRequest = $this->createMock(StreamRequest::class);
		$this->accountService = $this->createStub(AccountService::class);
		$this->miscService = $this->createMock(MiscService::class);
		$this->configService = $this->createStub(ConfigService::class);
		$this->cacheFactory = $cacheFactory;
		$this->curl = $curl;

		$this->buildService();
	}

	public function testAnAccountDomainOfItsOwnHasToAnswerItself(): void {
		$this->configService->method('getSocialAddress')->willReturn('example.org');
		$this->configService->method('getCloudHost')->willReturn('cloud.example.org');
		$this->configService->method('getCloudUrl')->willReturn('https://cloud.example.org');
		$this->config->method('getSystemValue')->willReturnArgument(1);
		$status = 404;
		$this->client->expects($this->exactly(2))->method('get')
			->with('https://example.org/.well-known/webfinger?resource=acct:alice@example.org')
			->willReturnCallback(function () use (&$status): IResponse {
				return $this->response($status);
			});

		$this->assertSame('example.org', $this->service->separateAccountDomain());
		$this->assertFalse($this->service->checkAccountDomain('alice'));
		$status = 200;
		$this->assertTrue($this->service->checkAccountDomain('alice'));
	}

	public function testWithoutAnAccountDomainOfItsOwnNothingIsProbed(): void {
		$this->configService->method('getSocialAddress')->willReturn('Cloud.example.org');
		$this->configService->method('getCloudHost')->willReturn('cloud.example.org');
		$this->client->expects($this->never())->method('get');

		$this->assertSame('', $this->service->separateAccountDomain());
		$this->assertTrue($this->service->checkAccountDomain('alice'));
	}

	/** An actors table holding one account with that handle, or none. */
	private function actorsHolding(?string $handle): ActorsRequest|MockObject {
		$actors = $this->createMock(ActorsRequest::class);
		$actor = null;
		if ($handle !== null) {
			$actor = new Person();
			$actor->setPreferredUsername($handle);
		}
		$actors->method('getAny')->willReturn($actor);

		return $actors;
	}

	private function buildService(): void {
		$this->service = new CheckService(
			$this->userManager,
			'alice',
			$this->cacheFactory,
			$this->config,
			$this->curl,
			$this->request,
			$this->urlGenerator,
			$this->followRequest,
			$this->actorsRequest,
			$this->cacheActorsRequest,
			$this->streamRequest,
			$this->accountService,
			$this->configService,
			$this->miscService,
		);
	}

	private function response(int $status): IResponse|MockObject {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);

		return $response;
	}

	/**
	 * A setup check runs with nobody logged in, and the cache the server hands
	 * out for `ICache` is the *user's* file cache: it throws
	 * `ForbiddenException` without a session. The WebFinger check crashed in
	 * exactly the place it exists to report from, so the cache has to be one
	 * that belongs to the instance.
	 */
	public function testTheWellKnownAnswerIsRememberedInstanceWideNotPerUser(): void {
		$factory = $this->createMock(ICacheFactory::class);
		$factory->expects($this->once())->method('createDistributed')
			->with($this->stringContains('social'))
			->willReturn($this->createStub(ICache::class));

		new CheckService(
			$this->userManager,
			'alice',
			$factory,
			$this->config,
			$this->createStub(CurlService::class),
			$this->request,
			$this->urlGenerator,
			$this->followRequest,
			$this->actorsRequest,
			$this->cacheActorsRequest,
			$this->streamRequest,
			$this->accountService,
			$this->configService,
			$this->miscService,
		);
	}

	public function testCheckWellKnownTrustsTheCache(): void {
		$this->cache->method('get')->with(CheckService::CACHE_PREFIX . 'wellknown')->willReturn('true');
		$this->client->expects($this->never())->method('get');

		$this->assertTrue($this->service->checkWellKnown());
	}

	public function testCheckWellKnownProbesTheConfiguredAddressFirstAndCachesSuccess(): void {
		$this->cache->method('get')->willReturn(null);
		$this->configService->method('getSocialAddress')->willReturn('https://social.example.com');
		$this->config->method('getSystemValue')->willReturnCallback(
			fn (string $key, $default = null) => $key === 'social.checkssl' ? false : $default
		);
		$this->client->expects($this->once())
			->method('get')
			->with(
				'https://social.example.com/.well-known/webfinger?resource=acct:alice@social.example.com',
				['nextcloud' => ['allow_local_address' => false], 'verify' => false],
			)
			->willReturn($this->response(200));
		$this->cache->expects($this->once())->method('set')->with(CheckService::CACHE_PREFIX . 'wellknown', 'true', 3600);

		$this->assertTrue($this->service->checkWellKnown());
	}

	/**
	 * The probe used to read an app value named `address`, which nothing ever
	 * wrote — the app stores `social_address` — so the branch was dead and
	 * every probe started from the request's own Host header, which is not
	 * where a remote server looks.
	 */
	public function testTheProbeStartsAtTheAddressTheAppIsSetUpFor(): void {
		$this->cache->method('get')->willReturn(null);
		// a bare host, which is what social_address holds
		$this->configService->method('getSocialAddress')->willReturn('social.example.com');
		$this->configService->method('getCloudUrl')->willReturn('https://cloud.example.com/index.php');
		$this->config->method('getSystemValue')->willReturnCallback(
			fn (string $key, $default = null) => $key === 'social.checkssl' ? false : $default
		);
		$this->client->expects($this->once())
			->method('get')
			->with(
				'https://social.example.com/.well-known/webfinger?resource=acct:alice@social.example.com',
				['nextcloud' => ['allow_local_address' => false], 'verify' => false],
			)
			->willReturn($this->response(200));

		$this->assertTrue($this->service->checkWellKnown());
	}

	/**
	 * A setup check runs for an administrator who may never have opened the
	 * app, so it passes an account that is known to exist rather than the
	 * viewer's — a probe for a username with no actor answers 404 however
	 * well the redirects are set up.
	 */
	public function testTheProbeCanBeAskedAboutAnAccountOtherThanTheViewers(): void {
		$this->cache->method('get')->willReturn(null);
		$this->configService->method('getSocialAddress')->willReturn('https://social.example.com');
		$this->config->method('getSystemValue')->willReturnCallback(
			fn (string $key, $default = null) => $default
		);
		$this->client->expects($this->once())
			->method('get')
			->with($this->stringContains('resource=acct:bob@social.example.com'))
			->willReturn($this->response(200));

		$this->assertTrue($this->service->checkWellKnown('bob'));
	}

	public function testOnlyTheAdminsOwnAddressMayResolveLocally(): void {
		// one of the candidates is built from the Host header, so reaching a
		// local address must be limited to the URL the admin configured
		$this->cache->method('get')->willReturn(null);
		$this->configService->method('getSocialAddress')->willReturn('http://localhost');
		$this->config->method('getSystemValue')->willReturnCallback(
			fn (string $key, $default = null) => match ($key) {
				'overwrite.cli.url' => 'http://localhost',
				'social.checkssl' => false,
				default => $default,
			}
		);
		$this->client->expects($this->once())
			->method('get')
			->with(
				'http://localhost/.well-known/webfinger?resource=acct:alice@localhost',
				['nextcloud' => ['allow_local_address' => true], 'verify' => false],
			)
			->willReturn($this->response(200));

		$this->assertTrue($this->service->checkWellKnown());
	}

	public function testTheHostHeaderCandidateNeverReachesALocalAddress(): void {
		$this->cache->method('get')->willReturn(null);
		$this->configService->method('getSocialAddress')->willReturn('');
		$this->config->method('getSystemValue')->willReturnCallback(
			fn (string $key, $default = null) => match ($key) {
				'overwrite.cli.url' => 'https://cloud.example.com',
				'social.checkssl' => false,
				default => $default,
			}
		);
		$this->request->method('getServerProtocol')->willReturn('http');
		$this->request->method('getServerHost')->willReturn('127.0.0.1');
		$this->urlGenerator->method('getBaseUrl')->willReturn('http://127.0.0.1');
		$this->client->method('get')->willReturnCallback(
			function (string $url, array $options): IResponse {
				$this->assertFalse($options['nextcloud']['allow_local_address']);

				return $this->response(404);
			}
		);

		$this->assertFalse($this->service->checkWellKnown());
	}

	public function testANonWebAddressIsNotProbedAtAll(): void {
		$this->cache->method('get')->willReturn(null);
		$this->configService->method('getSocialAddress')->willReturn('file:///etc');
		$this->config->method('getSystemValue')->willReturnCallback(
			fn (string $key, $default = null) => $default
		);
		$this->request->method('getServerProtocol')->willReturn('https');
		$this->request->method('getServerHost')->willReturn('cloud.example.com');
		$this->urlGenerator->method('getBaseUrl')->willReturn('https://cloud.example.com');
		$this->client->expects($this->exactly(2))->method('get')->willReturn($this->response(404));

		$this->assertFalse($this->service->checkWellKnown());
	}

	public function testCheckWellKnownFallsBackToTheRequestHostThenTheBaseUrl(): void {
		$this->cache->method('get')->willReturn(null);
		$this->configService->method('getSocialAddress')->willReturn('');
		$this->config->method('getSystemValue')->willReturn(true);
		$this->request->method('getServerProtocol')->willReturn('https');
		$this->request->method('getServerHost')->willReturn('cloud.example.com');
		$this->urlGenerator->method('getBaseUrl')->willReturn('https://cloud.example.com/nextcloud');
		$probed = [];
		$this->client->expects($this->exactly(2))
			->method('get')
			->willReturnCallback(function (string $url) use (&$probed) {
				$probed[] = $url;

				return $this->response(count($probed) === 1 ? 404 : 200);
			});

		$this->assertTrue($this->service->checkWellKnown());
		$this->assertSame([
			'https://cloud.example.com/.well-known/webfinger?resource=acct:alice@cloud.example.com',
			'https://cloud.example.com/nextcloud/.well-known/webfinger?resource=acct:alice@cloud.example.com',
		], $probed);
	}

	public function testCheckWellKnownFailsWhenEveryProbeFails(): void {
		$this->cache->method('get')->willReturn(null);
		$this->configService->method('getSocialAddress')->willReturn('');
		$this->request->method('getServerProtocol')->willReturn('http');
		$this->request->method('getServerHost')->willReturn('localhost');
		$this->urlGenerator->method('getBaseUrl')->willReturn('http://localhost');
		$this->client->expects($this->exactly(2))
			->method('get')
			->willReturnCallback(function (string $url) {
				if (str_contains($url, '?resource=acct:alice@localhost') && $url === 'http://localhost/.well-known/webfinger?resource=acct:alice@localhost') {
					throw new Exception('connection refused');
				}

				return $this->response(500);
			});
		$this->cache->expects($this->never())->method('set');

		$this->assertFalse($this->service->checkWellKnown());
	}

	/** The server declares a URL and the app agrees with it. */
	private function addressesAgree(): void {
		$this->config->method('getSystemValue')->willReturnCallback(
			fn (string $key, $default = null) => $key === 'overwrite.cli.url' ? 'https://cloud.example' : $default
		);
		$this->configService->method('getCloudUrl')->willReturn('https://cloud.example/index.php');
	}

	public function testCheckDefaultReportsTheWellKnownCheck(): void {
		$this->cache->method('get')->willReturn('true');
		$this->addressesAgree();

		$this->assertSame(
			[
				'success' => true,
				'checks' => ['wellknown' => true, 'cloudAddress' => true, 'clientApi' => true],
				'addresses' => [
					'configured' => 'https://cloud.example/index.php',
					'expected' => 'https://cloud.example/index.php',
				],
				// nothing to explain while the check passes
				'clientApi' => [],
				'aio' => false,
				'rootRoutes' => false,
			],
			$this->service->checkDefault()
		);
	}

	public function testNextcloudAioIsRecognisedByTheLinkItWrites(): void {
		$this->config->method('getSystemValueString')->willReturnCallback(
			static fn (string $key): string => $key === 'one-click-instance.link' ? 'https://nextcloud.com/all-in-one/' : ''
		);

		$this->assertTrue($this->service->isAllInOne());
	}

	public function testCheckDefaultFailsWhenACheckFails(): void {
		$this->cache->method('get')->willReturn(null);
		$this->configService->method('getSocialAddress')->willReturn('');
		$this->addressesAgree();
		$this->client->method('get')->willReturn($this->response(404));

		$result = $this->service->checkDefault();

		$this->assertFalse($result['success']);
		$this->assertFalse($result['checks']['wellknown']);
	}

	// which account the WebFinger probe asks about

	/**
	 * An account that exists, not the reader's Nextcloud user id.
	 *
	 * A handle is chosen when the account is set up and need not match the
	 * user id, and an administrator who has never answered the setup screen
	 * has no account at all — so the probe asked about somebody who does not
	 * exist, and the app told them .well-known was misconfigured when it was
	 * fine. It is the account the WebFinger setup check asks about, so the two
	 * now agree.
	 */
	public function testTheProbeAsksAboutAnAccountThatExists(): void {
		$this->cache->method('get')->willReturn(null);
		$this->configService->method('getSocialAddress')->willReturn('https://social.example.com');
		$asked = [];
		$this->client->method('get')->willReturnCallback(
			function (string $url) use (&$asked): IResponse {
				$asked[] = $url;

				return $this->response(404);
			}
		);

		$this->service->checkDefault();

		$webfinger = array_values(array_filter(
			$asked,
			static fn (string $url): bool => str_contains($url, 'webfinger')
		));
		$this->assertNotEmpty($webfinger);
		// the handle of the account the instance holds, not 'alice', which is
		// the user id the service was built for — see setUp()
		foreach ($webfinger as $url) {
			$this->assertStringContainsString('acct:wanderer@', $url);
			$this->assertStringNotContainsString('acct:alice@', $url);
		}
	}

	public function testAnInstanceWithNoAccountClaimsNothingAboutWebFinger(): void {
		$this->actorsRequest = $this->actorsHolding(null);
		$this->buildService();
		$this->cache->method('get')->willReturn('true');
		$this->addressesAgree();

		$checks = $this->service->checkDefault();

		// null, not false: nobody has an account yet, so nothing was checked,
		// and an untested check must not report the instance as broken
		$this->assertNull($checks['checks']['wellknown']);
		$this->assertTrue($checks['success']);
	}

	// whether a Mastodon app can reach this instance at all

	public function testTheClientApiCheckTrustsARememberedSuccess(): void {
		$this->cache->method('get')->willReturnCallback(
			static fn (string $key): ?string
				=> $key === CheckService::CACHE_PREFIX . 'clientapi' ? 'true' : null
		);
		$this->client->expects($this->never())->method('get');

		$this->assertTrue($this->service->checkClientApiRoot());
	}

	/**
	 * This check runs on every page of the app an administrator opens, and a
	 * failing one has three addresses to try. Without a remembered answer,
	 * every one of those page loads waits for three HTTP requests that are all
	 * going to fail.
	 */
	public function testTheClientApiCheckTrustsARememberedFailureToo(): void {
		$this->cache->method('get')->willReturnCallback(
			static fn (string $key): ?string
				=> $key === CheckService::CACHE_PREFIX . 'clientapi' ? 'false' : null
		);
		$this->client->expects($this->never())->method('get');

		$this->assertFalse($this->service->checkClientApiRoot());
	}

	public function testAFailingClientApiIsRememberedForFiveMinutes(): void {
		// much shorter than the hour a success is kept: an administrator who
		// has just edited the web server should see the warning go
		$this->cache->method('get')->willReturn(null);
		$this->configService->method('getSocialAddress')->willReturn('');
		$this->client->method('get')->willReturn($this->response(404));

		// two writes now: what the probe saw, then the failure itself
		$written = [];
		$this->cache->method('set')
			->willReturnCallback(function (string $key, $value, int $ttl) use (&$written): bool {
				$written[$key] = [$value, $ttl];

				return true;
			});

		$this->assertFalse($this->service->checkClientApiRoot());
		$this->assertSame(['false', 300], $written[CheckService::CACHE_PREFIX . 'clientapi']);
	}

	/**
	 * A 200 is not enough. A server that answers the root with the Nextcloud
	 * login page, or with a catch-all index, would otherwise read as a working
	 * client API and the check would say apps can connect when they cannot.
	 */
	public function testAnAnswerThatIsNotAnInstanceDocumentDoesNotCount(): void {
		$this->cache->method('get')->willReturn(null);
		$this->configService->method('getSocialAddress')->willReturn('https://social.example.com');
		$response = $this->response(200);
		$response->method('getBody')->willReturn('<!DOCTYPE html><title>Log in</title>');
		$this->client->method('get')->willReturn($response);

		$this->assertFalse($this->service->checkClientApiRoot());
	}

	public function testAnInstanceDocumentAtTheRootMeansAppsCanConnect(): void {
		$this->cache->method('get')->willReturn(null);
		$this->configService->method('getSocialAddress')->willReturn('https://social.example.com');
		$response = $this->response(200);
		$response->method('getBody')->willReturn('{"uri":"social.example.com","title":"Nextcloud Social"}');
		$this->client->expects($this->once())
			->method('get')
			->with('https://social.example.com/api/v1/instance', $this->anything())
			->willReturn($response);
		$this->cache->expects($this->once())
			->method('set')
			->with(CheckService::CACHE_PREFIX . 'clientapi', 'true', 3600);

		$this->assertTrue($this->service->checkClientApiRoot());
	}

	/**
	 * The reason any of this is recorded: rules that are absent and rules whose
	 * proxy target is not this Nextcloud both answer 404 here, and an
	 * administrator who has just pasted the rules cannot tell which they have.
	 */
	public function testAFailedProbeRecordsWhatItSaw(): void {
		$this->cache->method('get')->willReturn(null);
		$this->configService->method('getSocialAddress')->willReturn('https://social.example.com');
		$this->client->method('get')->willReturn($this->response(404));

		$this->service->checkClientApiRoot();
		$seen = $this->service->clientApiDiagnosis();

		$this->assertNotSame([], $seen);
		$this->assertSame('https://social.example.com', $seen[0]['base']);
		$this->assertSame(404, $seen[0]['status']);
		$this->assertSame('status', $seen[0]['reason']);
	}

	public function testAnAnswerFromSomethingOtherThanThisAppIsRecordedAsSuch(): void {
		$this->cache->method('get')->willReturn(null);
		$this->configService->method('getSocialAddress')->willReturn('https://social.example.com');
		$response = $this->response(200);
		$response->method('getBody')->willReturn('<!DOCTYPE html><title>Log in</title>');
		$this->client->method('get')->willReturn($response);

		$this->service->checkClientApiRoot();
		$seen = $this->service->clientApiDiagnosis();

		$this->assertSame('not-social', $seen[0]['reason']);
	}

	public function testAServerThatCannotBeReachedAtAllIsRecordedAsThat(): void {
		$this->cache->method('get')->willReturn(null);
		$this->configService->method('getSocialAddress')->willReturn('https://social.example.com');
		$this->client->method('get')->willThrowException(new \Exception('refused'));

		$this->service->checkClientApiRoot();
		$seen = $this->service->clientApiDiagnosis();

		$this->assertSame('unreachable', $seen[0]['reason']);
		$this->assertSame(0, $seen[0]['status']);
	}

	public function testACertificateIsNotMistakenForAServerThatCannotOpenItself(): void {
		$this->cache->method('get')->willReturn(null);
		$this->configService->method('getSocialAddress')->willReturn('https://social.example.com');
		// Nextcloud answers at the root itself, and clients refuse the certificate all the same
		$this->urlGenerator->method('linkToRoute')->willReturn(RootRoutes::MARKER_URL);
		$this->client->method('get')->willThrowException(new \Exception('cURL error 60: SSL certificate problem: certificate has expired'));

		$this->assertFalse($this->service->checkClientApiRoot());
		$this->assertSame('certificate', $this->service->clientApiDiagnosis()[0]['reason']);
	}

	/** The diagnosis is kept with the failure, so a later page load can show it. */
	public function testWhatTheProbeSawIsRememberedAlongsideTheFailure(): void {
		$held = [];
		$this->cache->method('get')
			->willReturnCallback(function (string $key) use (&$held) {
				return $held[$key] ?? null;
			});
		$this->cache->method('set')
			->willReturnCallback(function (string $key, $value) use (&$held): bool {
				$held[$key] = $value;

				return true;
			});
		$this->configService->method('getSocialAddress')->willReturn('https://social.example.com');
		$this->client->method('get')->willReturn($this->response(404));

		$this->service->checkClientApiRoot();

		$this->assertStringContainsString(
			'"reason":"status"', (string)$held[CheckService::CACHE_PREFIX . 'clientapi_why']
		);
	}

	public function testASuccessfulCheckExplainsNothing(): void {
		$this->cache->method('get')->willReturn(null);
		$this->configService->method('getSocialAddress')->willReturn('https://social.example.com');
		$response = $this->response(200);
		$response->method('getBody')->willReturn('{"uri":"social.example.com"}');
		$this->client->method('get')->willReturn($response);
		$this->addressesAgree();

		$this->assertSame([], $this->service->checkDefault()['clientApi']);
	}

	/**
	 * The discovery document asks this, and it must never be the thing that
	 * makes an unauthenticated route go and fetch three URLs.
	 */
	public function testAskingWhetherTheRootWorksNeverProbes(): void {
		$this->cache->method('get')->willReturn(null);
		$this->client->expects($this->never())->method('get');

		$this->assertFalse($this->service->clientApiRootIsKnownGood());
	}

	/**
	 * Written down, not only cached: the cache is `createDistributed()`, which
	 * on an instance with none configured is APCu, which the web server and
	 * `occ` do not share -- so the answer used to depend on which process had
	 * last run the check.
	 */
	public function testTheRootIsKnownGoodOnlyWhenTheProbeWroteItDown(): void {
		$stored = '';
		$this->configService->method('getAppValue')
			->willReturnCallback(function (string $key) use (&$stored) {
				return $key === ConfigService::CLIENT_API_ROOT ? $stored : '';
			});

		foreach (['1' => true, '0' => false, '' => false] as $value => $expected) {
			$stored = (string)$value;
			$this->assertSame(
				$expected, $this->service->clientApiRootIsKnownGood(), 'stored: ' . $value
			);
		}
	}

	public function testTheProbeWritesDownWhatItConcluded(): void {
		$written = [];
		$this->configService->method('setAppValue')
			->willReturnCallback(function (string $key, $value) use (&$written): void {
				$written[$key] = (string)$value;
			});
		$this->cache->method('get')->willReturn(null);
		$this->configService->method('getSocialAddress')->willReturn('https://social.example.com');
		$response = $this->response(200);
		$response->method('getBody')->willReturn('{"uri":"social.example.com"}');
		$this->client->method('get')->willReturn($response);

		$this->service->checkClientApiRoot();

		$this->assertSame('1', $written[ConfigService::CLIENT_API_ROOT]);
	}

	public function testAFailedProbeWritesThatDownToo(): void {
		$written = [];
		$this->configService->method('setAppValue')
			->willReturnCallback(function (string $key, $value) use (&$written): void {
				$written[$key] = (string)$value;
			});
		$this->cache->method('get')->willReturn(null);
		$this->configService->method('getSocialAddress')->willReturn('https://social.example.com');
		$this->client->method('get')->willReturn($this->response(404));

		$this->service->checkClientApiRoot();

		$this->assertSame('0', $written[ConfigService::CLIENT_API_ROOT]);
	}

	// a Nextcloud that lets the app answer at the root of the domain

	/** @return array<string, array{string, bool}> */
	public static function markerAddresses(): array {
		return [
			'allowed, pretty URLs' => ['/api/v2/instance', true],
			'allowed, index.php' => ['/index.php/api/v2/instance', true],
			'not allowed' => ['/apps/social/api/v2/instance', false],
			'not allowed, index.php' => ['/index.php/apps/social/api/v2/instance', false],
			'allowed, but Nextcloud is in a folder' => ['/nextcloud/api/v2/instance', false],
			'no such route' => ['', false],
		];
	}

	#[DataProvider('markerAddresses')]
	public function testTheServerIsRecognisedByTheAddressItGivesTheRoute(string $address, bool $allowed): void {
		$this->urlGenerator->method('linkToRoute')->willReturnMap([[RootRoutes::MARKER, [], $address]]);

		$this->assertSame($allowed, $this->service->serverRoutesAtRoot());
	}

	/** @return array<string, array{string, ?int, bool}> */
	public static function failedProbes(): array {
		return [
			'Nextcloud answers there, and cannot open its own address' => ['/api/v2/instance', null, true],
			'Nextcloud answers there, and something else is in the way' => ['/api/v2/instance', 404, false],
			'the address needs index.php, which no client sends' => ['/index.php/api/v2/instance', null, false],
			'the web server needs rules' => ['/apps/social/api/v2/instance', null, false],
		];
	}

	#[DataProvider('failedProbes')]
	public function testNothingIsReportedWhereNextcloudAnswersAndNothingSaysOtherwise(string $address, ?int $status, bool $passes): void {
		$this->cache->method('get')->willReturn(null);
		$this->configService->method('getSocialAddress')->willReturn('https://social.example.com');
		$this->urlGenerator->method('linkToRoute')->willReturn($address);
		if ($status === null) {
			$this->client->method('get')->willThrowException(new \Exception('refused'));
		} else {
			$this->client->method('get')->willReturn($this->response($status));
		}

		$this->assertSame($passes, $this->service->checkClientApiRoot());
	}

	/** @return array<string, array{string, string, bool}> */
	public static function requests(): array {
		return [
			'Nextcloud was asked at the root' => ['/.well-known/oauth-authorization-server', '/api/v2/instance', true],
			'the app was asked at its own path' => ['/apps/social/.well-known/oauth-authorization-server', '/api/v2/instance', false],
			'only this one address works without index.php' => ['/.well-known/oauth-authorization-server', '/index.php/api/v2/instance', false],
		];
	}

	#[DataProvider('requests')]
	public function testARequestAtTheRootProvesThatTheRootWorks(string $path, string $address, bool $good): void {
		$this->request->method('getPathInfo')->willReturn($path);
		$this->urlGenerator->method('linkToRoute')->willReturn($address);
		$this->client->expects($this->never())->method('get');

		$this->assertSame($good, $this->service->clientApiRootIsKnownGood());
	}

	// the address the app builds ids from vs. the one the server says it has

	public function testTheAddressCheckPassesWhenTheServerAndTheAppAgree(): void {
		$this->addressesAgree();

		$this->assertTrue($this->service->checkCloudAddress());
	}

	/** @param string $socialUrl what social_url holds */
	private function socialUrlIs(string $socialUrl, string $cloudUrl = 'https://social.example/index.php'): void {
		$this->configService->method('getCloudUrl')->willReturn($cloudUrl);
		$this->configService->method('getAppValue')->willReturnCallback(
			fn (string $key): string => $key === ConfigService::SOCIAL_URL ? $socialUrl : ''
		);
	}

	/**
	 * Ids are minted from `social_url`, which used to be the absolute URL of
	 * the first request that opened the app: behind a proxy that does not
	 * pass the scheme on, or opened through an internal name, it disagrees
	 * with `cloud_url` for good and nothing said so.
	 */
	public function testIdsMintedUnderAnotherHostThanTheCloudAddressAreReported(): void {
		$this->socialUrlIs('http://internal-host:8080/index.php/apps/social/');

		$this->assertFalse($this->service->checkSocialUrl());
	}

	public function testIdsMintedOverAnotherSchemeAreReportedToo(): void {
		$this->socialUrlIs('http://social.example/index.php/apps/social/');

		$this->assertFalse($this->service->checkSocialUrl());
	}

	public function testASocialUrlOnTheCloudAddressIsQuietWhateverItsPath(): void {
		// pretty URLs or not, a web root or not: the path is not what other
		// servers resolve an id's host by
		$this->socialUrlIs('https://SOCIAL.example:443/apps/social/');

		$this->assertTrue($this->service->checkSocialUrl());
	}

	public function testNoSocialUrlYetIsNotADisagreement(): void {
		$this->socialUrlIs('');

		$this->assertTrue($this->service->checkSocialUrl());
	}

	public function testTheAddressCheckFailsOnceTheServersUrlHasMovedOn(): void {
		$this->config->method('getSystemValue')->willReturnCallback(
			fn (string $key, $default = null) => $key === 'overwrite.cli.url' ? 'https://new.example' : $default
		);
		// what the app was set up with, and still builds every id from
		$this->configService->method('getCloudUrl')->willReturn('https://old.example/index.php');

		$this->assertFalse($this->service->checkCloudAddress());
	}

	public function testATrailingSlashIsNotADisagreement(): void {
		$this->config->method('getSystemValue')->willReturnCallback(
			fn (string $key, $default = null) => $key === 'overwrite.cli.url' ? 'https://cloud.example/' : $default
		);
		$this->configService->method('getCloudUrl')->willReturn('https://cloud.example/index.php/');

		$this->assertTrue($this->service->checkCloudAddress());
	}

	/**
	 * Pretty URLs turned on after the setup: the server now reports the
	 * address without `/index.php`, and the ids with it still resolve. This
	 * used to be an error whose remedy deleted everything.
	 */
	public function testTurningPrettyUrlsOnLaterIsNotADisagreement(): void {
		$this->config->method('getSystemValue')->willReturnCallback(
			fn (string $key, $default = null) => match ($key) {
				'overwrite.cli.url' => 'https://cloud.example',
				'htaccess.IgnoreFrontController' => true,
				default => $default,
			}
		);
		$this->configService->method('getCloudUrl')->willReturn('https://cloud.example/index.php');

		$this->assertTrue($this->service->checkCloudAddress());
	}

	public function testAServerThatDeclaresNoUrlIsNotADisagreement(): void {
		$this->config->method('getSystemValue')->willReturnCallback(
			fn (string $key, $default = null) => $default
		);
		$this->configService->method('getCloudUrl')->willReturn('https://cloud.example/index.php');

		// nothing to compare against; this is not the app's problem to report
		$this->assertTrue($this->service->checkCloudAddress());
	}

	public function testAnAppThatWasNeverSetUpIsNotADisagreement(): void {
		$this->config->method('getSystemValue')->willReturnCallback(
			fn (string $key, $default = null) => $key === 'overwrite.cli.url' ? 'https://cloud.example' : $default
		);
		$this->configService->method('getCloudUrl')
			->willThrowException(new SocialAppConfigException());

		// the setup screen handles this one; it is not a mismatch
		$this->assertTrue($this->service->checkCloudAddress());
	}

	public function testTheIndexPhpSuffixFollowsTheFrontController(): void {
		$this->config->method('getSystemValue')->willReturnCallback(
			fn (string $key, $default = null) => match ($key) {
				'overwrite.cli.url' => 'https://cloud.example',
				'htaccess.IgnoreFrontController' => true,
				default => $default,
			}
		);

		$this->assertSame('https://cloud.example', $this->service->derivedCloudAddress());
	}

	/** Without `overwrite.cli.url` there is only the address the administrator opened the page at. */
	public function testWithoutAConfiguredAddressTheOneOfTheRequestIsProposed(): void {
		$this->urlGenerator->method('getBaseUrl')->willReturn('https://cloud.example/');
		$this->config->method('getSystemValue')->willReturnCallback(static fn (string $key, $default = null) => $default);

		$this->assertSame(['address' => 'https://cloud.example/index.php', 'from' => 'request'], $this->service->proposedCloudAddress());
	}

	/** @return array{id: string, actor_id: string, object_id: string} */
	private function follow(string $id, string $actorId, string $objectId): array {
		return ['id' => $id, 'actor_id' => $actorId, 'object_id' => $objectId];
	}

	/**
	 * The cached actors among `$ids`, as `getFromIds()` answers: keyed by id,
	 * the unknown ones absent.
	 *
	 * @param string[] $ids
	 *
	 * @return array<string, Person>
	 */
	private static function cachedUnlessGone(array $ids): array {
		$cached = [];
		foreach ($ids as $id) {
			if (!str_starts_with($id, 'https://gone.example/')) {
				$cached[$id] = new Person();
			}
		}

		return $cached;
	}

	public function testRemoveInvalidFollowsDropsFollowsWithAnUnknownActorOrObject(): void {
		$known = 'https://cloud.example.com/apps/social/@alice';
		$this->followRequest->method('getKeyPage')->willReturn([
			'p1' => $this->follow('f1', $known, 'https://remote.example/users/bob'),
			'p2' => $this->follow('f2', $known, 'https://gone.example/users/x'),
			'p3' => $this->follow('f3', 'https://gone.example/users/y', $known),
		]);
		$this->cacheActorsRequest->method('getFromIds')
			->willReturnCallback(static fn (array $ids): array => self::cachedUnlessGone($ids));
		$deleted = [];
		$this->followRequest->expects($this->exactly(2))
			->method('deleteById')
			->willReturnCallback(function (string $id) use (&$deleted): void {
				$deleted[] = $id;
			});
		$this->miscService->expects($this->once())->method('log')->with('removeInvalidFollows removed 2 entries', 1);

		$this->assertSame(2, $this->service->removeInvalidFollows());
		$this->assertSame(['f2', 'f3'], $deleted);
	}

	public function testRemoveInvalidNotesDropsNotesFromUnknownAuthors(): void {
		$this->streamRequest->method('getAuthorPage')->with(Note::TYPE)->willReturn([
			'p1' => ['id' => 'https://remote.example/notes/1', 'attributed_to' => 'https://remote.example/users/bob'],
			'p2' => ['id' => 'https://gone.example/notes/2', 'attributed_to' => 'https://gone.example/users/x'],
		]);
		$this->cacheActorsRequest->method('getFromIds')
			->willReturnCallback(static fn (array $ids): array => self::cachedUnlessGone($ids));
		$this->streamRequest->expects($this->once())->method('deleteById')->with('https://gone.example/notes/2', Note::TYPE);
		$this->miscService->expects($this->once())->method('log')->with('removeInvalidNotes removed 1 entries', 1);

		$this->assertSame(1, $this->service->removeInvalidNotes());
	}

	/** What `occ social:check:install` shows without --repair: a count, and nothing deleted. */
	public function testADryRunCountsTheInvalidFollowsAndNotesWithoutDeletingThem(): void {
		$known = 'https://cloud.example.com/apps/social/@alice';
		$this->followRequest->method('getKeyPage')->willReturn([
			'p1' => $this->follow('f1', $known, 'https://remote.example/users/bob'),
			'p2' => $this->follow('f2', $known, 'https://gone.example/users/x'),
		]);
		$this->streamRequest->method('getAuthorPage')->with(Note::TYPE)->willReturn([
			'p1' => ['id' => 'https://gone.example/notes/2', 'attributed_to' => 'https://gone.example/users/x'],
		]);
		$this->cacheActorsRequest->method('getFromIds')
			->willReturnCallback(static fn (array $ids): array => self::cachedUnlessGone($ids));
		$this->followRequest->expects($this->never())->method('deleteById');
		$this->streamRequest->expects($this->never())->method('deleteById');
		$this->miscService->expects($this->never())->method('log');

		$this->assertSame(1, $this->service->removeInvalidFollows(true));
		$this->assertSame(1, $this->service->removeInvalidNotes(true));
	}

	/**
	 * A page at a time from where the last one ended, with the authors of a
	 * whole page looked up at once: two queries a page, never the table in
	 * memory and never a query per post.
	 */
	public function testRemoveInvalidNotesWalksTheTableAPageAtATime(): void {
		$full = [];
		for ($i = 0; $i < CheckService::REPAIR_PAGE; $i++) {
			$full[sprintf('a%04d', $i)] = ['id' => 'https://remote.example/notes/' . $i, 'attributed_to' => 'https://remote.example/users/bob'];
		}
		$last = ['b0000' => ['id' => 'https://gone.example/notes/last', 'attributed_to' => 'https://gone.example/users/x']];
		$asked = [];
		$this->streamRequest->expects($this->exactly(2))->method('getAuthorPage')
			->willReturnCallback(function (string $type, int $limit, string $after) use (&$asked, $full, $last): array {
				$asked[] = [$limit, $after];

				return $after === '' ? $full : $last;
			});
		$lookups = 0;
		$this->cacheActorsRequest->method('getFromIds')
			->willReturnCallback(static function (array $ids) use (&$lookups): array {
				$lookups++;

				return self::cachedUnlessGone($ids);
			});
		$this->streamRequest->expects($this->once())->method('deleteById')->with('https://gone.example/notes/last', Note::TYPE);

		$this->assertSame(1, $this->service->removeInvalidNotes());
		$this->assertSame([[CheckService::REPAIR_PAGE, ''], [CheckService::REPAIR_PAGE, sprintf('a%04d', CheckService::REPAIR_PAGE - 1)]], $asked);
		$this->assertSame(2, $lookups, 'one lookup of the cached authors a page');
	}

	public function testCheckInstallationStatusRunsRepairsAndLoopbackFollows(): void {
		$this->followRequest->method('getKeyPage')->willReturn([]);
		$this->streamRequest->method('getAuthorPage')->willReturn([]);
		$alice = $this->createStub(IUser::class);
		$alice->method('getUID')->willReturn('alice');
		$bob = $this->createStub(IUser::class);
		$bob->method('getUID')->willReturn('bob');
		$this->userManager->method('search')->with('')->willReturn([$alice, $bob]);
		$actor = new Person();
		$this->accountService->method('getActorFromUserId')->willReturnCallback(function (string $uid) use ($actor) {
			if ($uid === 'bob') {
				throw new ActorDoesNotExistException();
			}

			return $actor;
		});
		$this->followRequest->expects($this->once())->method('generateLoopbackAccount')->with($this->identicalTo($actor));

		$result = $this->service->checkInstallationStatus();

		$this->assertSame(['invalidFollows' => 0, 'invalidNotes' => 0], $result);
	}

	public function testLightInstallationStatusSkipsTheRepairs(): void {
		$this->followRequest->expects($this->never())->method('getKeyPage');
		$this->streamRequest->expects($this->never())->method('getAuthorPage');
		$this->userManager->method('search')->willReturn([]);

		$this->assertSame([], $this->service->checkInstallationStatus(true));
	}

	public function testCheckInstallationStatusSurvivesLoopbackFailures(): void {
		$this->userManager->method('search')->willThrowException(new Exception('ldap down'));

		$this->assertSame([], $this->service->checkInstallationStatus(true));
	}

	public function testCheckStatusTableFollowsSeedsAPlaceholderWhenEmpty(): void {
		$this->followRequest->method('countFollows')->willReturn(0);
		$this->followRequest->expects($this->once())
			->method('save')
			->with($this->callback(function (Follow $follow) {
				$this->assertSame('Unknown', $follow->getType());
				$this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $follow->getId());
				$this->assertNotSame($follow->getActorId(), $follow->getObjectId());

				return true;
			}));

		$this->service->checkStatusTableFollows();
	}

	public function testCheckStatusTableFollowsLeavesAPopulatedTableAlone(): void {
		$this->followRequest->method('countFollows')->willReturn(5);
		$this->followRequest->expects($this->never())->method('save');

		$this->service->checkStatusTableFollows();
	}
}
