<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use Exception;
use GuzzleHttp\Psr7\Response;
use OCA\Social\AP;
use OCA\Social\Exceptions\HostMetaException;
use OCA\Social\Exceptions\InvalidOriginException;
use OCA\Social\Exceptions\InvalidResourceException;
use OCA\Social\Exceptions\ItemUnknownException;
use OCA\Social\Exceptions\RetrieveAccountFormatException;
use OCA\Social\Exceptions\UnauthorizedFediverseException;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Security\AsyncRequestSigner;
use OCA\Social\Security\RemoteAddress;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\CurlService;
use OCA\Social\Service\FediverseService;
use OCA\Social\Service\HttpSignatureService;
use OCA\Social\Tests\Helper\EndlessStream;
use OCA\Social\Tools\Exceptions\MalformedArrayException;
use OCA\Social\Tools\Exceptions\RequestContentException;
use OCA\Social\Tools\Exceptions\RequestNetworkException;
use OCA\Social\Tools\Exceptions\RequestResultNotJsonException;
use OCA\Social\Tools\Exceptions\RequestResultSizeException;
use OCA\Social\Tools\Exceptions\RequestServerException;
use OCA\Social\Tools\Http\BoundedSink;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IPromise;
use OCP\Http\Client\IResponse;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Log\NullLogger;

#[AllowMockObjectsWithoutExpectations]
class CurlServiceTest extends TestCase {
	private const BOB = 'https://mastodon.example/users/bob';

	private ConfigService|Stub $configService;
	private FediverseService|MockObject $fediverseService;
	private CurlService|MockObject $service;

	/** A literal public address, so the classifier answers without asking DNS; the HTTP client is a double and nothing is sent */
	private const PUBLIC_IP = '1.2.3.4';

	/** @var list<array{method: string, url: string, options: array}> every request handed to the (mocked) transport */
	private array $requests = [];
	private IClientService|Stub $clientService;
	private IClient|MockObject $client;
	private HttpSignatureService|MockObject $httpSignatureService;

	protected function setUp(): void {
		$this->configService = $this->createStub(ConfigService::class);
		$this->configService->method('getAppValue')
			->willReturnCallback(fn (string $key) => match ($key) {
				ConfigService::SOCIAL_MAX_SIZE => '10',
				'installed_version' => '0.9.1',
				default => '',
			});
		$this->configService->method('requestOptions')
			->willReturnCallback(static fn (int $timeout = ConfigService::DEFAULT_REQUEST_TIMEOUT): array => [
				'timeout' => $timeout,
				'connect_timeout' => $timeout,
				'nextcloud' => ['allow_local_address' => false],
			]);
		$this->configService->method('activityPubHeaders')->willReturn([]);
		$this->fediverseService = $this->createMock(FediverseService::class);
		$this->clientService = $this->createStub(IClientService::class);
		$this->client = $this->createMock(IClient::class);
		$this->clientService->method('newClient')->willReturn($this->client);
		// by default this instance has no key to sign a fetch with, so requests
		// go out exactly as they did before signed fetches existed
		$this->httpSignatureService = $this->createMock(HttpSignatureService::class);
		$this->httpSignatureService->method('signFetch')->willReturn([]);
	}

	protected function tearDown(): void {
		AP::set(null);
		RemoteAddress::resolveWith(null);
	}

	/**
	 * CurlService with the network layer replaced: $mocked is answered by
	 * $responder(string $method, array $urls, array $options): string, and
	 * every answer carries $contentType.
	 */
	private function serviceAnsweringWith(callable $responder, string $mocked = 'doRequestOverUrls', string $contentType = ''): CurlService {
		$this->service = $this->getMockBuilder(CurlService::class)
			->setConstructorArgs([
				$this->configService, $this->fediverseService, $this->clientService,
				$this->httpSignatureService, new NullLogger(), $this->signer()
			])
			->onlyMethods([$mocked])
			->getMock();
		$this->service->method($mocked)->willReturnCallback(
			function (string $method, $urls, array $options = [], &$answeredType = null) use ($responder, $contentType) {
				if ($contentType !== '') {
					$answeredType = $contentType;
				}
				$urls = is_array($urls) ? $urls : [$urls];
				$this->requests[] = ['method' => $method, 'url' => $urls[0], 'urls' => $urls, 'options' => $options];

				return $responder($method, $urls, $options);
			}
		);

		return $this->service;
	}

	private function hostMetaJson(string $template = 'https://mastodon.example/.well-known/webfinger?resource={uri}'): string {
		return json_encode(['Link' => ['@attributes' => ['rel' => 'lrdd', 'template' => $template]]]);
	}

	private function jrd(string $subject = 'acct:bob@mastodon.example', ?string $self = self::BOB): string {
		$links = [['rel' => 'http://webfinger.net/rel/profile-page', 'type' => 'text/html', 'href' => 'https://mastodon.example/@bob']];
		if ($self !== null) {
			$links[] = ['rel' => 'self', 'type' => 'application/activity+json', 'href' => $self];
		}

		return json_encode(['subject' => $subject, 'links' => $links]);
	}

	public function testConstructorConvertsTheMaxSizeToBytes(): void {
		$service = new CurlService($this->configService, $this->fediverseService, $this->clientService,
			$this->httpSignatureService, new NullLogger(), $this->signer());
		$property = new \ReflectionProperty(CurlService::class, 'maxDownloadSize');

		$this->assertSame(10 * 1048576, $property->getValue($service));
	}

	public function testTheUserAgentNamesTheInstalledVersion(): void {
		$service = new CurlService($this->configService, $this->fediverseService, $this->clientService,
			$this->httpSignatureService, new NullLogger(), $this->signer());

		$this->assertSame('Aloha Social 0.9.1', $service->userAgent());
	}

	/**
	 * CRS 942200 at paranoia level 2 treats a comma in a user agent as a SQL
	 * injection attempt. The version is reduced to one product token, and no
	 * second User-Agent (Nextcloud's own crawler) can be comma-joined to it.
	 */
	public function testTheUserAgentHasNoCommaAndIsTheOnlyUserAgentSent(): void {
		$config = $this->createStub(ConfigService::class);
		$config->method('getAppValue')->willReturnCallback(static fn (string $key): string => match ($key) {
			ConfigService::SOCIAL_MAX_SIZE => '10',
			'installed_version' => '1.0.0, Nextcloud-Server-Crawler/35.0.4',
			default => '',
		});
		$config->method('requestOptions')->willReturn(['headers' => []]);
		$config->method('activityPubHeaders')->willReturn([]);
		$sent = $this->captureRequest($this->answer('{}'));
		$service = new CurlService($config, $this->fediverseService, $this->clientService,
			$this->httpSignatureService, new NullLogger(), $this->signer());

		$service->doRequest('get', 'https://' . self::PUBLIC_IP . '/users/bob');

		$headers = $sent()['options']['headers'];
		$this->assertArrayHasKey('User-Agent', $headers);
		$this->assertArrayNotHasKey('user-agent', $headers);
		$this->assertSame('Aloha Social 1.0.0', $headers['User-Agent']);
		$this->assertStringNotContainsString(',', $headers['User-Agent']);
		$this->assertStringNotContainsString('Nextcloud-Server-Crawler', $headers['User-Agent']);
	}

	/** A caller's own User-Agent replaces the default instead of joining it with a comma. */
	public function testACustomUserAgentReplacesTheDefault(): void {
		$sent = $this->captureRequest($this->answer('{}'));

		$this->service()->doRequest('get', 'https://' . self::PUBLIC_IP . '/users/bob', [
			'headers' => ['user-agent' => 'CustomAgent/1.0'],
		]);

		$headers = $sent()['options']['headers'];
		$this->assertSame('CustomAgent/1.0', $headers['User-Agent']);
		$this->assertArrayNotHasKey('user-agent', $headers);
	}

	public function testNothingIsSentToABlockedInstance(): void {
		$this->fediverseService->method('authorized')->willThrowException(new UnauthorizedFediverseException());
		$this->client->expects($this->never())->method('request');
		$service = new CurlService($this->configService, $this->fediverseService, $this->clientService,
			$this->httpSignatureService, new NullLogger(), $this->signer());

		$this->expectException(UnauthorizedFediverseException::class);
		$service->doRequest('get', 'https://blocked.example/users/bob');
	}

	public function testTheInstanceIsAskedAboutTheHostBeforeAnythingIsSent(): void {
		$this->fediverseService->expects($this->once())->method('authorized')
			->with(self::PUBLIC_IP)->willReturn(true);
		$sent = $this->captureRequest($this->answer('{}'));

		$this->service()->doRequest('get', 'https://' . self::PUBLIC_IP . '/users/bob');

		$this->assertNotNull($sent());
	}

	public function testHostMetaRedirectsToTheWebfingerTemplate(): void {
		$service = $this->serviceAnsweringWith(fn () => $this->hostMetaJson('http://api.mastodon.example/wf?resource={uri}'));
		$host = 'mastodon.example';
		$protocols = ['https', 'http'];

		$path = $service->hostMeta($host, $protocols);

		$this->assertSame('/wf', $path);
		$this->assertSame('api.mastodon.example', $host);
		$this->assertSame(['http'], $protocols);
		$this->assertSame([
			'https://mastodon.example/.well-known/host-meta',
			'http://mastodon.example/.well-known/host-meta',
		], $this->requests[0]['urls']);
		$this->assertFalse($this->requests[0]['options']['json_headers']);
	}

	public function testHostMetaParsesTheXrdDocument(): void {
		$this->client->method('request')->willReturn($this->answer(
			'<?xml version="1.0" encoding="UTF-8"?><XRD xmlns="http://docs.oasis-open.org/ns/xri/xrd-1.0">'
			. '<Link rel="lrdd" template="https://mastodon.example/.well-known/webfinger?resource={uri}"/></XRD>',
			200,
			'application/xrd+xml; charset=utf-8'
		));
		$host = self::PUBLIC_IP;
		$protocols = ['https'];

		$this->assertSame('/.well-known/webfinger', $this->service()->hostMeta($host, $protocols));
		$this->assertSame(['https'], $protocols);
	}

	public function testHostMetaFailsWhenTheDocumentHasNoTemplate(): void {
		$service = $this->serviceAnsweringWith(fn () => '{"Link":{}}');
		$host = 'mastodon.example';
		$protocols = ['https'];

		$this->expectException(HostMetaException::class);
		$this->expectExceptionMessage('Failed to get URL');
		$service->hostMeta($host, $protocols);
	}

	public function testHostMetaWrapsTransportErrors(): void {
		$service = $this->serviceAnsweringWith(function () {
			throw new RequestNetworkException('timeout');
		});
		$host = 'mastodon.example';
		$protocols = ['https'];

		$this->expectException(HostMetaException::class);
		$this->expectExceptionMessage('RequestNetworkException - timeout');
		$service->hostMeta($host, $protocols);
	}

	public function testWebfingerAccountFollowsHostMetaAndCanonicalisesTheAccount(): void {
		$service = $this->serviceAnsweringWith(function (string $method, array $urls): string {
			if (str_contains($urls[0], 'host-meta')) {
				return $this->hostMetaJson('https://wf.mastodon.example:8443/finger?resource={uri}');
			}
			if (str_contains($urls[0], 'wf.mastodon.example:8443')) {
				return $this->jrd('acct:Bob@mastodon.example');
			}
			throw new RequestContentException($urls[0], 404);
		});
		$account = '@bob@mastodon.example';
		$result = $service->webfingerAccount($account);
		$this->assertSame('Bob@mastodon.example', $account, 'the subject of the JRD wins');
		$this->assertSame('acct:Bob@mastodon.example', $result['subject']);
		$this->assertSame([
			'https://mastodon.example/.well-known/webfinger?resource=acct%3Abob%40mastodon.example',
			'https://mastodon.example/.well-known/host-meta',
			'https://wf.mastodon.example:8443/finger?resource=acct%3Abob%40mastodon.example',
		], array_column($this->requests, 'url'));
		$this->assertFalse($this->requests[2]['options']['json_headers']);
	}

	/**
	 * The subject names the canonical spelling of the handle, and only ever a
	 * handle on the host that was asked: without that, `bob@evil.example`
	 * answers `acct:Gargron@mastodon.social` and the actor behind it is stored
	 * as the account for that handle.
	 */
	public function testWebfingerAccountIgnoresASubjectOnAnotherHost(): void {
		$service = $this->serviceAnsweringWith(fn (string $method, array $urls) => str_contains($urls[0], 'host-meta')
			? $this->hostMetaJson()
			: $this->jrd('acct:Gargron@mastodon.social'));
		$account = 'bob@mastodon.example';

		$service->webfingerAccount($account);

		$this->assertSame('bob@mastodon.example', $account);
	}

	/** A JRD without an `acct:` subject leaves the account as it was asked for. */
	public function testWebfingerAccountKeepsTheAccountWhenTheSubjectIsNotAnAcctUri(): void {
		$service = $this->serviceAnsweringWith(fn (string $method, array $urls) => str_contains($urls[0], 'host-meta')
			? $this->hostMetaJson()
			: json_encode(['subject' => 'https://mastodon.example/@bob', 'links' => []]));
		$account = 'bob@mastodon.example';

		$service->webfingerAccount($account);

		$this->assertSame('bob@mastodon.example', $account);
	}

	public function testSuccessfulStandardWebfingerDoesNotAskForHostMeta(): void {
		$service = $this->serviceAnsweringWith(function (string $method, array $urls): string {
			$this->assertStringNotContainsString('host-meta', $urls[0]);
			return $this->jrd();
		});
		$account = 'bob@mastodon.example';
		$service->webfingerAccount($account);
		$this->assertSame(['https://mastodon.example/.well-known/webfinger?resource=acct%3Abob%40mastodon.example'], array_column($this->requests, 'url'));
		$this->assertFalse($this->requests[0]['options']['json_headers']);
	}

	public function testANonJsonStandardEndpointCanUseADifferentLegacyEndpoint(): void {
		$service = $this->serviceAnsweringWith(function (string $method, array $urls): string {
			if (str_contains($urls[0], 'host-meta')) {
				return $this->hostMetaJson('https://wf.mastodon.example/finger?resource={uri}');
			}
			return str_contains($urls[0], 'wf.mastodon.example') ? $this->jrd() : '<html>';
		});
		$account = 'bob@mastodon.example';
		$this->assertSame('acct:bob@mastodon.example', $service->webfingerAccount($account)['subject']);
		$this->assertCount(3, $this->requests);
	}

	public function testOnlyActorResolutionNeedsALegacySelfLinkWhenTheStandardJrdHasNone(): void {
		$service = $this->serviceAnsweringWith(function (string $method, array $urls): string {
			if (str_contains($urls[0], 'host-meta')) {
				return $this->hostMetaJson('https://wf.mastodon.example/finger?resource={uri}');
			}
			return str_contains($urls[0], 'wf.mastodon.example') ? $this->jrd() : $this->jrd(self: null);
		});
		$account = 'bob@mastodon.example';
		$this->assertCount(1, $service->webfingerAccount($account)['links']);
		$this->assertCount(1, $this->requests);
		$this->assertCount(2, $service->webfingerAccount($account, true)['links']);
		$this->assertCount(4, $this->requests);
	}

	/** @return array<string, array{int, string}> */
	public static function webfingerTerminalStatuses(): array {
		return [
			'unauthorized' => [401, ''], 'forbidden' => [403, ''], 'gone' => [410, ''],
			'rate limited' => [429, '120'], 'server failure' => [500, ''], 'unavailable' => [503, ''],
			'not found with backoff' => [404, '120'],
		];
	}

	#[DataProvider('webfingerTerminalStatuses')]
	public function testWebfingerDoesNotProbeHostMetaAfterATerminalAnswer(int $status, string $retryAfter): void {
		$this->client->expects($this->once())->method('request')
			->with('get', 'https://' . self::PUBLIC_IP . '/.well-known/webfinger?resource=acct%3Abob%40' . self::PUBLIC_IP, $this->anything())
			->willReturn($this->answer('refused', $status, 'text/plain', ['retry-after' => $retryAfter]));
		$account = 'bob@' . self::PUBLIC_IP;
		try {
			$this->service()->webfingerAccount($account);
			$this->fail('A terminal response was accepted');
		} catch (RequestContentException $e) {
			$this->assertSame($status, $e->getCode());
			$this->assertSame((int)$retryAfter, $e->getRetryAfter());
		}
	}

	public function testWebfingerDoesNotProbeABlockedHost(): void {
		$this->client->expects($this->never())->method('request');
		$this->fediverseService->expects($this->once())->method('authorized')->willThrowException(new UnauthorizedFediverseException('blocked'));
		$account = 'bob@' . self::PUBLIC_IP;
		$this->expectException(UnauthorizedFediverseException::class);
		$this->service()->webfingerAccount($account);
	}

	public function testWebfingerRefusesALocalAddressWithoutAttemptingAnotherPath(): void {
		$this->client->expects($this->never())->method('request');
		$account = 'bob@127.0.0.1';
		$this->expectException(RequestServerException::class);
		$this->service()->webfingerAccount($account);
	}

	public function testBothTransportFailuresDoNotLeadToAnotherHostMetaTimeout(): void {
		$asked = [];
		$this->client->expects($this->exactly(2))->method('request')->willReturnCallback(
			function (string $method, string $url, array $options) use (&$asked): IResponse {
				$asked[] = $url;
				$this->assertSame(ConfigService::DEFAULT_REQUEST_TIMEOUT, $options['timeout']);
				throw new Exception('timeout');
			}
		);
		$account = 'bob@' . self::PUBLIC_IP;
		$this->expectException(RequestNetworkException::class);
		try {
			$this->service()->webfingerAccount($account);
		} finally {
			$this->assertSame([
				'https://' . self::PUBLIC_IP . '/.well-known/webfinger?resource=acct%3Abob%40' . self::PUBLIC_IP,
				'http://' . self::PUBLIC_IP . '/.well-known/webfinger?resource=acct%3Abob%40' . self::PUBLIC_IP,
			], $asked);
		}
	}

	public function testARateLimitedHostMetaAnswerIsNotSwallowed(): void {
		$this->client->expects($this->exactly(2))->method('request')->willReturnCallback(
			fn (string $method, string $url): IResponse => str_contains($url, 'host-meta')
				? $this->answer('limited', 429, 'text/plain', ['retry-after' => '60'])
				: $this->answer('missing', 404, 'text/plain')
		);
		$account = 'bob@' . self::PUBLIC_IP;
		try {
			$this->service()->webfingerAccount($account);
			$this->fail('The rate-limited host was treated as available');
		} catch (RequestContentException $e) {
			$this->assertSame(429, $e->getCode());
			$this->assertSame(60, $e->getRetryAfter());
		}
	}

	public function testHostMetaNamingTheSameFailedEndpointDoesNotRepeatIt(): void {
		$service = $this->serviceAnsweringWith(function (string $method, array $urls): string {
			if (str_contains($urls[0], 'host-meta')) {
				return $this->hostMetaJson();
			}
			throw new RequestContentException($urls[0], 404);
		});
		$account = 'bob@mastodon.example';
		$this->expectException(RequestContentException::class);
		try {
			$service->webfingerAccount($account);
		} finally {
			$this->assertCount(2, $this->requests);
		}
	}

	public function testWebfingerAccountRequiresAHost(): void {
		$service = $this->serviceAnsweringWith(fn () => '{}');
		$account = 'bob';

		$this->expectException(InvalidResourceException::class);
		$service->webfingerAccount($account);
		$this->assertSame([], $this->requests);
	}

	public function testWebfingerAccountRejectsNonJsonAnswers(): void {
		$service = $this->serviceAnsweringWith(fn (string $method, array $urls) => str_contains($urls[0], 'host-meta') ? $this->hostMetaJson() : '<html>');
		$account = 'bob@mastodon.example';

		$this->expectException(RequestResultNotJsonException::class);
		$service->webfingerAccount($account);
	}

	public function testRetrieveObjectFetchesActivityJsonAndAnnotatesTheResult(): void {
		$sent = $this->captureRequest($this->answer(json_encode(['id' => self::BOB, 'type' => 'Person'])));

		$result = $this->service()->retrieveObject('https://' . self::PUBLIC_IP . '/users/bob?page=2&min_id=7');

		$this->assertSame(
			[
				'id' => self::BOB, 'type' => 'Person', '_host' => self::PUBLIC_IP,
				'_resultCode' => 200, '_contentType' => 'application/json',
			],
			$result
		);
		$this->assertSame('get', $sent()['method']);
		// the id is requested as it is written; it is also what the signature covers
		$this->assertSame('https://' . self::PUBLIC_IP . '/users/bob?page=2&min_id=7', $sent()['url']);
		$this->assertSame('application/activity+json', $sent()['options']['headers']['Accept']);
	}

	/**
	 * An ActivityPub GET is signed: unsigned, a peer running Mastodon's
	 * AUTHORIZED_FETCH or GoToSocial's secure mode answers 401 to every actor,
	 * object and collection fetch.
	 */
	public function testAnActivityPubFetchIsSigned(): void {
		$this->httpSignatureService = $this->createMock(HttpSignatureService::class);
		$this->httpSignatureService->expects($this->once())
			->method('signFetch')
			->with(self::BOB)
			->willReturn(['Signature' => 'keyId="k"']);
		$service = $this->serviceAnsweringWith(fn () => '{"id":"x"}');

		$service->retrieveObject(self::BOB);

		$this->assertSame('keyId="k"', $this->requests[0]['options']['headers']['Signature']);
	}

	/** A request that is not asking for ActivityPub is nobody's business to sign. */
	public function testANonActivityPubFetchIsNotSigned(): void {
		$this->httpSignatureService = $this->createMock(HttpSignatureService::class);
		$this->httpSignatureService->expects($this->never())->method('signFetch');
		$service = $this->serviceAnsweringWith(fn () => '{}');

		$service->retrieveObject(self::BOB, false);
	}

	/**
	 * A signature is an addition to a request that used to go out without one,
	 * and a peer is entitled not to expect it. One unsigned retry keeps those
	 * peers reachable.
	 */
	public function testASignedFetchRefusedWithA401IsRetriedUnsigned(): void {
		$this->httpSignatureService = $this->createMock(HttpSignatureService::class);
		$this->httpSignatureService->method('signFetch')->willReturn(['Signature' => 'keyId="k"']);

		$service = $this->serviceAnsweringWith(function (string $method, array $urls, array $options) {
			if (array_key_exists('Signature', $options['headers'])) {
				throw new RequestContentException('nope', 401);
			}

			return json_encode(['id' => self::BOB, 'type' => 'Person']);
		});

		$result = $service->retrieveObject(self::BOB);

		$this->assertSame(self::BOB, $result['id']);
		$this->assertCount(2, $this->requests);
		$this->assertArrayNotHasKey('Signature', $this->requests[1]['options']['headers']);
	}

	public function testASignedFetchThatIsAnswered404IsNotRetried(): void {
		$this->httpSignatureService = $this->createMock(HttpSignatureService::class);
		$this->httpSignatureService->method('signFetch')->willReturn(['Signature' => 'keyId="k"']);
		$service = $this->serviceAnsweringWith(function () {
			throw new RequestContentException('gone', 404);
		});

		try {
			$service->retrieveObject(self::BOB);
			$this->fail('expected a RequestContentException');
		} catch (RequestContentException $e) {
			$this->assertSame(404, $e->getCode());
		}

		$this->assertCount(1, $this->requests);
	}

	public function testAnUnsignedFetchRefusedWithA401IsNotRetried(): void {
		$service = $this->serviceAnsweringWith(function () {
			throw new RequestContentException('nope', 401);
		});

		$this->expectException(RequestContentException::class);
		try {
			$service->retrieveObject(self::BOB);
		} finally {
			$this->assertCount(1, $this->requests);
		}
	}

	public function testRetrieveObjectCanSkipTheActivityJsonAcceptHeader(): void {
		$service = $this->serviceAnsweringWith(fn () => '{}');

		$service->retrieveObject(self::BOB, false);

		$this->assertSame([], $this->requests[0]['options']['headers']);
	}

	public function testRetrieveObjectRejectsRelativeIds(): void {
		$service = $this->serviceAnsweringWith(fn () => '{}');

		$this->expectException(MalformedArrayException::class);
		$service->retrieveObject('/users/bob');
	}

	private function useActivityPubReturning(?Person $actor): void {
		$ap = $this->createStub(AP::class);
		$ap->method('getItemFromData')->willReturn($actor ?? new Note());
		$ap->method('isActor')->willReturnCallback(fn ($item) => $item instanceof Person);
		AP::set($ap);
	}

	private function webfingerThenActor(array $actorData, string $contentType = 'application/activity+json; charset=utf-8'): CurlService {
		return $this->serviceAnsweringWith(function (string $method, array $urls) use ($actorData) {
			if (str_contains($urls[0], 'host-meta')) {
				return $this->hostMetaJson();
			}
			if (str_contains($urls[0], 'webfinger')) {
				return $this->jrd();
			}

			return json_encode($actorData);
		}, 'doRequestOverUrls', $contentType);
	}

	public function testRetrieveAccountResolvesTheSelfLinkToAnActor(): void {
		$service = $this->webfingerThenActor(['id' => self::BOB, 'type' => 'Person']);
		$bob = new Person();
		$bob->setId(self::BOB);
		$bob->setPreferredUsername('bob');
		$this->useActivityPubReturning($bob);
		$account = 'bob@mastodon.example';

		$this->assertSame($bob, $service->retrieveAccount($account));
		$this->assertSame('bob@mastodon.example', $account);
		$this->assertSame(self::BOB, end($this->requests)['url']);
		$this->assertCount(2, $this->requests, 'WebFinger and the actor document');
	}

	public function testRetrieveAccountAcceptsCaseDifferencesInTheActorId(): void {
		$service = $this->webfingerThenActor(['id' => strtoupper(self::BOB)]);
		$bob = new Person();
		$bob->setId(strtoupper(self::BOB));
		$bob->setPreferredUsername('bob');
		$this->useActivityPubReturning($bob);
		$account = 'bob@mastodon.example';

		$this->assertSame($bob, $service->retrieveAccount($account));
	}

	/**
	 * WordPress in a subdirectory can name its profile URL in WebFinger while
	 * the actor document's own id is its `?author=` URL (or the other way
	 * around). Both are on the same host; the claimed id is fetched and must
	 * serve that actor.
	 */
	public function testRetrieveAccountFollowsASameHostCanonicalActorId(): void {
		$profile = 'https://blog.example/blog/author/author/';
		$canonical = 'https://blog.example/blog/?author=1';
		$service = $this->answeringByUrl([
			'https://blog.example/.well-known/webfinger' => $this->jrd('acct:author@blog.example', $profile),
			$profile => json_encode(['id' => $canonical, 'type' => 'Person', 'url' => $profile]),
			$canonical => json_encode(['id' => $canonical, 'type' => 'Person', 'url' => $profile]),
		]);
		$ap = $this->createStub(AP::class);
		$ap->method('getItemFromData')->willReturnCallback(static function (array $data): Person {
			$actor = new Person();
			$actor->setId($data['id'])->setUrl($data['url'] ?? '')->setPreferredUsername('author');

			return $actor;
		});
		$ap->method('isActor')->willReturn(true);
		AP::set($ap);
		$account = 'author@blog.example';

		$actor = $service->retrieveAccount($account);

		$this->assertSame($canonical, $actor->getId());
		$this->assertSame($profile, $actor->getUrl());
		$this->assertSame('author@blog.example', $account);
		$this->assertSame($canonical, end($this->requests)['url']);
	}

	/**
	 * Some servers list an HTML profile `self` link before the ActivityPub
	 * one. The actor document is the ActivityPub link, not the first `self`.
	 */
	public function testRetrieveAccountSelectsTheActivityPubSelfLink(): void {
		$service = $this->answeringByUrl([
			'https://mastodon.example/.well-known/webfinger' => json_encode([
				'subject' => 'acct:bob@mastodon.example',
				'links' => [
					['rel' => 'self', 'type' => 'text/html', 'href' => 'https://mastodon.example/@bob'],
					['rel' => 'self', 'type' => 'application/activity+json', 'href' => self::BOB],
				],
			]),
			self::BOB => json_encode(['id' => self::BOB, 'type' => 'Person']),
		]);
		$bob = new Person();
		$bob->setId(self::BOB)->setPreferredUsername('bob');
		$this->useActivityPubReturning($bob);
		$account = 'bob@mastodon.example';

		$this->assertSame($bob, $service->retrieveAccount($account));
		$this->assertSame(self::BOB, end($this->requests)['url']);
	}

	public function testRetrieveAccountRejectsAnActorClaimingAnotherId(): void {
		$service = $this->webfingerThenActor(['id' => 'https://evil.example/users/bob']);
		$impostor = new Person();
		$impostor->setId('https://evil.example/users/bob');
		$this->useActivityPubReturning($impostor);
		$account = 'bob@mastodon.example';

		$this->expectException(InvalidOriginException::class);
		$service->retrieveAccount($account);
	}

	/**
	 * The self link of a WebFinger answer names any URL, and only a document
	 * served as ActivityPub is an actor's: a JSON file on a share link of the
	 * same host is not.
	 */
	public function testRetrieveAccountRejectsAnActorNotServedAsActivityPub(): void {
		$service = $this->webfingerThenActor(['id' => self::BOB, 'type' => 'Person'], 'application/json');
		$bob = new Person();
		$bob->setId(self::BOB);
		$bob->setPreferredUsername('bob');
		$this->useActivityPubReturning($bob);
		$account = 'bob@mastodon.example';

		$this->expectException(InvalidOriginException::class);
		$service->retrieveAccount($account);
	}

	/** @return iterable<string, array{string, bool}> */
	public static function servedTypes(): iterable {
		yield 'Mastodon, Misskey, PeerTube' => ['application/activity+json; charset=utf-8', true];
		yield 'Pixelfed, GoToSocial' => ['application/activity+json', true];
		yield 'JSON-LD with the ActivityStreams profile' => ['application/ld+json; profile="https://www.w3.org/ns/activitystreams"', true];
		yield 'JSON-LD without it' => ['application/ld+json', false];
		yield 'plain JSON' => ['application/json', false];
		yield 'a file download' => ['application/octet-stream', false];
		yield 'nothing' => ['', false];
	}

	#[DataProvider('servedTypes')]
	public function testOnlyADocumentServedAsActivityPubIsTakenAsOne(string $contentType, bool $taken): void {
		$document = ['id' => self::BOB, '_contentType' => $contentType];
		if (!$taken) {
			$this->expectException(InvalidOriginException::class);
		}

		$this->assertSame($document, CurlService::servedAsActivityPub($document, self::BOB));
	}

	/**
	 * A server answering WebFinger by URL: each request is answered with the
	 * body of the first URL prefix it starts with, and nothing has a
	 * host-meta, so the default WebFinger path is asked.
	 *
	 * @param array<string, string> $answers
	 */
	private function answeringByUrl(array $answers): CurlService {
		return $this->serviceAnsweringWith(function (string $method, array $urls) use ($answers) {
			foreach ($answers as $prefix => $body) {
				if (str_starts_with($urls[0], $prefix)) {
					return $body;
				}
			}

			throw new RequestNetworkException('unreachable: ' . $urls[0]);
		}, 'doRequestOverUrls', 'application/activity+json');
	}

	private function actorWithHandle(string $id, string $username): Person {
		$actor = new Person();
		$actor->setId($id);
		$actor->setPreferredUsername($username);
		$this->useActivityPubReturning($actor);

		return $actor;
	}

	/**
	 * The `self` link of a WebFinger answer may name an actor on any server:
	 * `scammer@evil.example` pointing at an account on mastodon.example does
	 * not make that account `scammer@evil.example`. Its own server says what
	 * it is called.
	 */
	public function testRetrieveAccountKeepsTheActorsOwnHandleForAHandleOnAnotherServer(): void {
		$victim = 'https://mastodon.example/users/victim';
		$service = $this->answeringByUrl([
			'https://evil.example/.well-known/webfinger' => $this->jrd('acct:scammer@evil.example', $victim),
			'https://mastodon.example/.well-known/webfinger' => $this->jrd('acct:victim@mastodon.example', $victim),
			$victim => json_encode(['id' => $victim, 'type' => 'Person']),
		]);
		$actor = $this->actorWithHandle($victim, 'victim');
		$account = 'scammer@evil.example';

		$this->assertSame($actor, $service->retrieveAccount($account));
		$this->assertSame('victim@mastodon.example', $account);
	}

	/**
	 * A server on a port of its own, as PeerTube in the interop setup: its
	 * handles carry the port, and the actor's own handle is the one asked for.
	 */
	public function testRetrieveAccountKeepsTheHandleOfAServerOnItsOwnPort(): void {
		$channel = 'http://localhost:9000/video-channels/interop_channel';
		$service = $this->answeringByUrl([
			'https://localhost:9000/.well-known/webfinger' => $this->jrd('acct:interop_channel@localhost:9000', $channel),
			$channel => json_encode(['id' => $channel, 'type' => 'Group']),
		]);
		$this->actorWithHandle($channel, 'interop_channel');
		$account = 'interop_channel@localhost:9000';

		$service->retrieveAccount($account);

		$this->assertSame('interop_channel@localhost:9000', $account);
	}

	/**
	 * Mastodon's `WEB_DOMAIN`: handles on example.com, actors on
	 * social.example.com. The actor's own server confirms the handle when
	 * asked about `preferredUsername@` its own host.
	 */
	public function testRetrieveAccountKeepsAHandleTheActorsServerConfirms(): void {
		$alice = 'https://social.example.com/users/alice';
		$service = $this->answeringByUrl([
			'https://example.com/.well-known/webfinger' => $this->jrd('acct:alice@example.com', $alice),
			'https://social.example.com/.well-known/webfinger' => $this->jrd('acct:alice@example.com', $alice),
			$alice => json_encode(['id' => $alice, 'type' => 'Person']),
		]);
		$this->actorWithHandle($alice, 'alice');
		$account = 'alice@example.com';

		$service->retrieveAccount($account);

		$this->assertSame('alice@example.com', $account);
		$this->assertStringContainsString(
			'resource=acct%3Aalice%40social.example.com',
			end($this->requests)['url']
		);
	}

	/** The actor's server naming the handle but not this actor confirms nothing. */
	public function testRetrieveAccountDoesNotTakeAConfirmationOfAnotherActor(): void {
		$alice = 'https://social.example.com/users/alice';
		$service = $this->answeringByUrl([
			'https://example.com/.well-known/webfinger' => $this->jrd('acct:alice@example.com', $alice),
			'https://social.example.com/.well-known/webfinger' => $this->jrd('acct:alice@example.com', 'https://social.example.com/users/other'),
			$alice => json_encode(['id' => $alice, 'type' => 'Person']),
		]);
		$this->actorWithHandle($alice, 'alice');
		$account = 'alice@example.com';

		$service->retrieveAccount($account);

		$this->assertSame('alice@social.example.com', $account);
	}

	public function testRetrieveAccountKeepsTheActorsOwnHandleWhenItsServerCannotBeAsked(): void {
		$victim = 'https://mastodon.example/users/victim';
		$service = $this->answeringByUrl([
			'https://evil.example/.well-known/webfinger' => $this->jrd('acct:scammer@evil.example', $victim),
			$victim => json_encode(['id' => $victim, 'type' => 'Person']),
		]);
		$this->actorWithHandle($victim, 'victim');
		$account = 'scammer@evil.example';

		$service->retrieveAccount($account);

		$this->assertSame('victim@mastodon.example', $account);
	}

	/** Without a `preferredUsername` the actor has no handle to check one against. */
	public function testRetrieveAccountRefusesAnActorWithoutAHandle(): void {
		$service = $this->webfingerThenActor(['id' => self::BOB, 'type' => 'Person']);
		$bob = new Person();
		$bob->setId(self::BOB);
		$this->useActivityPubReturning($bob);
		$account = 'bob@mastodon.example';

		$this->expectException(InvalidOriginException::class);
		$service->retrieveAccount($account);
	}

	public function testRetrieveAccountRejectsANonActorDocument(): void {
		$service = $this->webfingerThenActor(['type' => 'Note']);
		$this->useActivityPubReturning(null);
		$account = 'bob@mastodon.example';

		$this->expectException(ItemUnknownException::class);
		$service->retrieveAccount($account);
	}

	public function testRetrieveAccountRequiresASelfLink(): void {
		$service = $this->serviceAnsweringWith(fn (string $method, array $urls) => str_contains($urls[0], 'host-meta')
			? $this->hostMetaJson()
			: $this->jrd('acct:bob@mastodon.example', null));
		$account = 'bob@mastodon.example';

		$this->expectException(RetrieveAccountFormatException::class);
		$service->retrieveAccount($account);
	}

	public function testRetrieveJsonRejectsEmptyBodies(): void {
		$service = $this->serviceAnsweringWith(fn () => '');

		$this->expectException(RequestResultNotJsonException::class);
		$service->retrieveJson('get', self::BOB);
	}

	public function testAsyncWithTokenPostsToTheLocalAsyncEndpoint(): void {
		$this->configService->method('getSocialUrl')->willReturn('https://cloud.example.com/nextcloud/apps/social/');
		$this->configService->method('getCloudHost')->willReturn('cloud.example.com');
		$service = $this->serviceAnsweringWith(fn () => 'not json');

		$service->asyncWithToken('abc-123');

		$this->assertSame('post', $this->requests[0]['method']);
		$this->assertSame(
			'https://cloud.example.com/nextcloud/apps/social/async/request/abc-123',
			$this->requests[0]['url']
		);
	}

	public function testAsyncWithTokenSwallowsTransportErrors(): void {
		$this->configService->method('getSocialUrl')->willReturn('https://cloud.example.com/apps/social/');
		$service = $this->serviceAnsweringWith(function () {
			throw new RequestNetworkException('refused');
		});

		$service->asyncWithToken('abc-123');
		$this->assertCount(1, $this->requests);
	}

	// --- the transport itself (the OCP http client)

	/** An IResponse double; the body is streamed the way the real client does. */
	private function answer(string $body, int $code = 200, string $contentType = 'application/json', array $headers = []): IResponse {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn($code);
		$response->method('getHeader')->willReturnCallback(
			static fn (string $key): string => (strtolower($key) === 'content-type') ? $contentType : (string)($headers[strtolower($key)] ?? '')
		);
		$response->method('getBody')->willReturnCallback(static function () use ($body) {
			$stream = fopen('php://memory', 'r+');
			fwrite($stream, $body);
			rewind($stream);

			return $stream;
		});

		return $response;
	}

	/**
	 * @return iterable<string, array{0: string, 1: int, 2: int}> a `Retry-After` (`@+300` an HTTP date that far
	 *                                                            from when the test runs), and the seconds it means, with the slack a date needs
	 */
	public static function retryAfters(): iterable {
		yield 'seconds' => ['120', 120, 0];
		yield 'an HTTP date' => ['@+300', 300, 2];
		yield 'a date already past' => ['@-300', 0, 0];
		yield 'none' => ['', 0, 0];
		yield 'not a number or a date' => ['soon', 0, 0];
		yield 'a negative number' => ['-5', 0, 0];
	}

	/** RFC 9110 §10.2.3: a number of seconds, or an HTTP date. */
	#[DataProvider('retryAfters')]
	public function testRetryAfterIsReadAsSecondsOrADate(string $header, int $seconds, int $slack): void {
		if (str_starts_with($header, '@')) {
			$header = gmdate('D, d M Y H:i:s \\G\\M\\T', time() + (int)substr($header, 1));
		}
		$response = $this->createStub(IResponse::class);
		$response->method('getHeader')->willReturnCallback(
			static fn (string $name): string => (strtolower($name) === 'retry-after') ? $header : ''
		);

		$this->assertEqualsWithDelta($seconds, CurlService::retryAfter($response), $slack);
	}

	/** A 429's Retry-After travels with the refusal, for the breaker to read. */
	public function testARefusalCarriesThePeersRetryAfter(): void {
		$response = $this->createStub(IResponse::class);
		$response->method('getStatusCode')->willReturn(429);
		$response->method('getHeader')->willReturnCallback(
			static fn (string $name): string => (strtolower($name) === 'retry-after') ? '90' : ''
		);
		$response->method('getBody')->willReturnCallback(static function () {
			$stream = fopen('php://memory', 'r+');
			rewind($stream);

			return $stream;
		});
		$this->configService = $this->createStub(ConfigService::class);
		$this->configService->method('getAppValue')->willReturn('10');
		$this->configService->method('requestOptions')->willReturn([
			'timeout' => 10,
			'connect_timeout' => 10,
			'nextcloud' => ['allow_local_address' => true],
		]);
		$this->configService->method('activityPubHeaders')->willReturn([]);
		$this->client->method('request')->willReturn($response);

		try {
			$this->service()->doRequest('post', 'http://localhost/inbox');
			$this->fail('a 429 was taken as an answer');
		} catch (RequestContentException $e) {
			$this->assertSame(429, $e->getCode());
			$this->assertSame(90, $e->getRetryAfter());
		}
	}

	/** Captures what the client was asked to send. */
	private function captureRequest(IResponse $response): callable {
		$captured = null;
		$this->client->method('request')->willReturnCallback(
			function (string $method, string $url, array $options) use ($response, &$captured): IResponse {
				$captured = ['method' => $method, 'url' => $url, 'options' => $options];

				return $response;
			}
		);

		return static function () use (&$captured): ?array {
			return $captured;
		};
	}

	/**
	 * Answers each URL with what $answers holds for it, and records the order
	 * they were asked for in.
	 *
	 * @param array<string, IResponse> $answers
	 *
	 * @return callable(): list<string>
	 */
	private function answerPerUrl(array $answers): callable {
		$asked = [];
		$this->client->method('request')->willReturnCallback(
			function (string $method, string $url) use ($answers, &$asked): IResponse {
				$asked[] = $url;

				return $answers[$url] ?? $this->answer('{}', 404);
			}
		);

		return static function () use (&$asked): array {
			return $asked;
		};
	}

	private function redirect(string $location, int $code = 302): IResponse {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn($code);
		$response->method('getHeader')->willReturnCallback(
			static fn (string $key): string => (strtolower($key) === 'location') ? $location : ''
		);
		$response->method('getBody')->willReturn('');

		return $response;
	}

	/** The headers a caller names come back with the answer, the missing ones left out. */
	public function testTheHeadersACallerNamesAreHandedBack(): void {
		$url = 'https://' . self::PUBLIC_IP . '/xrpc/app.bsky.feed.getTimeline';
		$this->answerPerUrl([$url => $this->answer('{"feed":[]}', 200, 'application/json', ['atproto-content-labelers' => 'did:plc:labeler', 'x-other' => 'no'])]);

		$body = $this->service()->doRequest('get', $url, ['response_headers' => ['atproto-content-labelers', 'atproto-repo-rev']], $type, $status, $headers);

		$this->assertSame('{"feed":[]}', $body);
		$this->assertSame(['atproto-content-labelers' => 'did:plc:labeler'], $headers);
	}

	public function testARedirectIsFollowedAndItsAnswerReturned(): void {
		$from = 'https://' . self::PUBLIC_IP . '/@bob';
		$to = 'https://' . self::PUBLIC_IP . '/users/bob';
		$asked = $this->answerPerUrl([
			$from => $this->redirect('/users/bob'),
			$to => $this->answer('{"id":"bob"}'),
		]);

		$this->assertSame('{"id":"bob"}', $this->service()->doRequest('get', $from));
		$this->assertSame([$from, $to], $asked());
	}

	/**
	 * Redirects used to be followed by the HTTP client, which knows nothing
	 * about which instances this one federates with — so a host on the allow
	 * list could hand every request on to a blocked one.
	 */
	public function testARedirectToABlockedInstanceIsRefused(): void {
		$from = 'https://' . self::PUBLIC_IP . '/@bob';
		$this->fediverseService->method('authorized')->willReturnCallback(
			static function (string $host): bool {
				if ($host === 'blocked.example') {
					throw new UnauthorizedFediverseException($host);
				}

				return true;
			}
		);
		$asked = $this->answerPerUrl([$from => $this->redirect('https://blocked.example/users/bob')]);

		$this->expectException(UnauthorizedFediverseException::class);

		try {
			$this->service()->doRequest('get', $from);
		} finally {
			$this->assertSame([$from], $asked(), 'the blocked hop is never requested');
		}
	}

	public function testARedirectToALocalAddressIsRefused(): void {
		$from = 'https://' . self::PUBLIC_IP . '/@bob';
		$this->answerPerUrl([$from => $this->redirect('https://127.0.0.1/users/bob')]);

		$this->expectException(RequestServerException::class);

		$this->service()->doRequest('get', $from);
	}

	/**
	 * A local address is refused when the request options say nothing about
	 * one, not only when they say no: being allowed to reach this server's
	 * own network has to be asked for.
	 */
	public function testALocalAddressIsRefusedWhenTheOptionsSayNothingAboutIt(): void {
		$this->configService = $this->createStub(ConfigService::class);
		$this->configService->method('getAppValue')->willReturnCallback(
			static fn (string $key): string => ($key === ConfigService::SOCIAL_MAX_SIZE) ? '10' : ''
		);
		$this->configService->method('requestOptions')->willReturn(['timeout' => 5]);
		$this->configService->method('activityPubHeaders')->willReturn([]);
		$asked = $this->answerPerUrl([]);

		try {
			$this->service()->doRequest('get', 'https://127.0.0.1/users/bob');
			$this->fail('a request to a local address was sent');
		} catch (RequestServerException $e) {
			$this->assertStringContainsString('public address', $e->getMessage());
		}
		$this->assertSame([], $asked());
	}

	public function testARedirectLoopIsGivenUpOn(): void {
		$url = 'https://' . self::PUBLIC_IP . '/@bob';
		$this->answerPerUrl([$url => $this->redirect($url)]);

		$this->expectException(RequestServerException::class);

		$this->service()->doRequest('get', $url);
	}

	// --- the addresses a request is pinned to

	/**
	 * The guard resolves the host and checks every address; the request is
	 * then sent to exactly those, so what the client resolves on its own
	 * cannot differ from what was checked.
	 */
	public function testARequestIsPinnedToTheAddressesTheGuardChecked(): void {
		RemoteAddress::resolveWith(static fn (string $host): array => ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946']);
		$sent = $this->captureRequest($this->answer('{}'));

		$this->service()->doRequest('get', 'https://mastodon.example/users/bob');

		$this->assertSame(
			['mastodon.example:443:93.184.216.34,2606:2800:220:1:248:1893:25c8:1946'],
			$sent()['options']['curl'][CURLOPT_RESOLVE]
		);
		$this->assertSame(CURL_HTTP_VERSION_2TLS, $sent()['options']['curl'][CURLOPT_HTTP_VERSION]);
	}

	public function testThePinNamesThePortOfTheUrl(): void {
		RemoteAddress::resolveWith(static fn (): array => ['93.184.216.34']);
		$sent = $this->captureRequest($this->answer('{}'));

		$this->service()->doRequest('get', 'http://mastodon.example:8080/users/bob');

		$this->assertSame(['mastodon.example:8080:93.184.216.34'], $sent()['options']['curl'][CURLOPT_RESOLVE]);
	}

	public function testALiteralAddressNeedsNoPin(): void {
		$sent = $this->captureRequest($this->answer('{}'));

		$this->service()->doRequest('get', 'https://' . self::PUBLIC_IP . '/users/bob');

		$this->assertArrayNotHasKey('curl', $sent()['options']);
	}

	public function testAHostThatResolvesToNothingIsRefusedBeforeAnythingIsSent(): void {
		RemoteAddress::resolveWith(static fn (): array => []);
		$asked = $this->answerPerUrl([]);

		try {
			$this->service()->doRequest('get', 'https://gone.example/users/bob');
			$this->fail('a request to an unresolvable host was sent');
		} catch (RequestServerException $e) {
			$this->assertStringContainsString('public address', $e->getMessage());
		}
		$this->assertSame([], $asked());
	}

	public function testAHostWithOneLocalAddressAmongPublicOnesIsRefused(): void {
		RemoteAddress::resolveWith(static fn (): array => ['93.184.216.34', '10.0.0.5']);
		$asked = $this->answerPerUrl([]);

		$this->expectException(RequestServerException::class);

		try {
			$this->service()->doRequest('get', 'https://mixed.example/users/bob');
		} finally {
			$this->assertSame([], $asked());
		}
	}

	/** Each hop is resolved, checked and pinned on its own. */
	public function testARedirectHopIsPinnedToItsOwnAddresses(): void {
		RemoteAddress::resolveWith(static fn (string $host): array => match ($host) {
			'a.example' => ['93.184.216.34'],
			'b.example' => ['198.41.0.4'],
			default => [],
		});
		$from = 'https://a.example/@bob';
		$to = 'https://b.example/users/bob';
		$pins = [];
		$this->client->method('request')->willReturnCallback(
			function (string $method, string $url, array $options) use ($from, $to, &$pins): IResponse {
				$pins[$url] = $options['curl'][CURLOPT_RESOLVE] ?? null;

				return ($url === $from) ? $this->redirect($to) : $this->answer('{"id":"bob"}');
			}
		);

		$this->assertSame('{"id":"bob"}', $this->service()->doRequest('get', $from));
		$this->assertSame([
			$from => ['a.example:443:93.184.216.34'],
			$to => ['b.example:443:198.41.0.4'],
		], $pins);
	}

	/**
	 * Resolves the punycode names only: `dns_get_record()` finds nothing for
	 * a name in Unicode.
	 */
	private function internationalHosts(): void {
		RemoteAddress::resolveWith(static fn (string $host): array => match ($host) {
			'xn--bcher-kva.example' => ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946'],
			'media.xn--bcher-kva.example' => ['198.41.0.4'],
			default => [],
		});
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('internationalSpellings')]
	public function testAnInternationalHostIsAskedAndPinnedInPunycode(string $host): void {
		$this->internationalHosts();
		$sent = $this->captureRequest($this->answer('{"id":"bob"}', 200, 'application/activity+json'));

		$this->service()->retrieveObject('https://' . $host . '/users/bob');

		$this->assertSame('https://xn--bcher-kva.example/users/bob', $sent()['url']);
		$this->assertSame(
			['xn--bcher-kva.example:443:93.184.216.34,2606:2800:220:1:248:1893:25c8:1946'],
			$sent()['options']['curl'][CURLOPT_RESOLVE]
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('internationalSpellings')]
	public function testAHandleOnAnInternationalHostIsLookedUpInPunycode(string $host): void {
		$this->internationalHosts();
		$webfinger = 'https://xn--bcher-kva.example/.well-known/webfinger?resource=acct%3Abob%40xn--bcher-kva.example';
		$asked = $this->answerPerUrl([
			$webfinger => $this->answer('{"subject":"acct:bob@xn--bcher-kva.example","links":[]}'),
		]);

		$account = 'bob@' . $host;
		$this->service()->webfingerAccount($account);

		$this->assertContains($webfinger, $asked());
		$this->assertSame('bob@xn--bcher-kva.example', $account);
	}

	/** @return array<string, array{string}> */
	public static function internationalSpellings(): array {
		return ['unicode' => ['bücher.example'], 'punycode' => ['xn--bcher-kva.example']];
	}

	public function testARedirectToAnInternationalHostIsFollowedInPunycode(): void {
		$this->internationalHosts();
		$to = 'https://media.xn--bcher-kva.example/users/bob';
		$asked = $this->answerPerUrl([
			'https://xn--bcher-kva.example/@bob' => $this->redirect('https://media.bücher.example/users/bob'),
			$to => $this->answer('{"id":"bob"}'),
		]);

		$this->assertSame('{"id":"bob"}', $this->service()->doRequest('get', 'https://xn--bcher-kva.example/@bob'));
		$this->assertSame(['https://xn--bcher-kva.example/@bob', $to], $asked());
	}

	/** The spelling of a name does not get it past the local-address guard. */
	public function testAnInternationalHostWithALocalAddressIsRefused(): void {
		RemoteAddress::resolveWith(static fn (): array => ['10.0.0.5']);
		$asked = $this->answerPerUrl([]);

		$this->expectException(RequestServerException::class);

		try {
			$this->service()->retrieveObject('https://bücher.example/users/bob');
		} finally {
			$this->assertSame([], $asked());
		}
	}

	/** The answers of a batch are still found under the ids that were asked for. */
	public function testABatchFromAnInternationalHostIsSignedAndAskedInPunycode(): void {
		$this->internationalHosts();
		$url = 'https://xn--bcher-kva.example/users/bob';
		$this->httpSignatureService->expects($this->once())->method('signFetch')->with($url);
		$promise = $this->createStub(IPromise::class);
		$promise->method('wait')->willReturn($this->answer('{"id":"bob"}', 200, 'application/activity+json'));
		$this->client->expects($this->once())->method('getAsync')->with($url)->willReturn($promise);

		$documents = $this->service()->retrieveObjectsMany(['https://bücher.example/users/bob']);

		$this->assertSame('bob', $documents['https://bücher.example/users/bob']['id'] ?? null);
	}

	public function testAFileOnAnInternationalHostIsOpenedInPunycode(): void {
		$this->internationalHosts();
		$pins = [];
		$this->client->method('get')->willReturnCallback(
			function (string $url, array $options) use (&$pins): IResponse {
				$pins[$url] = $options['curl'][CURLOPT_RESOLVE] ?? null;

				return $this->answer('bytes', 200, 'image/png');
			}
		);

		$this->service()->openStream('https://media.bücher.example/a.png');

		$this->assertSame(
			['https://media.xn--bcher-kva.example/a.png' => ['media.xn--bcher-kva.example:443:198.41.0.4']],
			$pins
		);
	}

	public function testARedirectToAHostWithALocalAddressIsRefused(): void {
		RemoteAddress::resolveWith(static fn (string $host): array => match ($host) {
			'a.example' => ['93.184.216.34'],
			default => ['169.254.169.254'],
		});
		$from = 'https://a.example/@bob';
		$asked = $this->answerPerUrl([$from => $this->redirect('https://inside.example/users/bob')]);

		$this->expectException(RequestServerException::class);

		try {
			$this->service()->doRequest('get', $from);
		} finally {
			$this->assertSame([$from], $asked(), 'the hop is never requested');
		}
	}

	public function testAStreamIsPinnedOnEveryHop(): void {
		RemoteAddress::resolveWith(static fn (string $host): array => match ($host) {
			'a.example' => ['93.184.216.34'],
			'b.example' => ['198.41.0.4'],
			default => [],
		});
		$from = 'https://a.example/media/1';
		$to = 'https://b.example/media/1';
		$pins = [];
		$this->client->method('get')->willReturnCallback(
			function (string $url, array $options) use ($from, $to, &$pins): IResponse {
				$pins[$url] = $options['curl'][CURLOPT_RESOLVE] ?? null;

				return ($url === $from) ? $this->redirect($to) : $this->answer('bytes', 200, 'image/png');
			}
		);

		$this->service()->openStream($from);

		$this->assertSame([
			$from => ['a.example:443:93.184.216.34'],
			$to => ['b.example:443:198.41.0.4'],
		], $pins);
	}

	public function testABatchIsPinnedPerUrl(): void {
		RemoteAddress::resolveWith(static fn (string $host): array => match ($host) {
			'a.example' => ['93.184.216.34'],
			default => [],
		});
		$pins = [];
		$this->client->method('getAsync')->willReturnCallback(
			function (string $url, array $options) use (&$pins) {
				$pins[$url] = $options['curl'][CURLOPT_RESOLVE] ?? null;

				return $this->promiseOf($this->answer('{"id":"x"}'));
			}
		);

		$answers = $this->service()->retrieveJsonMany(['https://a.example/x', 'https://gone.example/x']);

		$this->assertSame(['https://a.example/x' => ['a.example:443:93.184.216.34']], $pins, 'the unresolvable one is never asked');
		$this->assertSame(['id' => 'x'], $answers['https://a.example/x']);
		$this->assertNull($answers['https://gone.example/x']);
	}

	/**
	 * This instance's own address, which behind a reverse proxy or in a
	 * container resolves to a private address like any other internal service.
	 * Refusing it left every fan-out after the first inline delivery waiting
	 * for the cron.
	 */
	public function testTheSelfCallMayReachALocalAddress(): void {
		$this->configService->method('getSocialUrl')->willReturn('https://cloud.example/apps/social/');
		$this->configService->method('getCloudHost')->willReturn('127.0.0.1');
		$sent = $this->captureRequest($this->answer('{}'));

		$this->service()->asyncWithToken('tok-1');

		$this->assertSame('post', $sent()['method']);
		$this->assertSame('https://127.0.0.1/apps/social/async/request/tok-1', $sent()['url']);
		$this->assertTrue($sent()['options']['nextcloud']['allow_local_address']);
	}

	/** A failed self-call is logged with a fingerprint of the token, not the token. */
	public function testAFailedSelfCallLogsOnlyAFingerprintOfTheToken(): void {
		$this->configService->method('getSocialUrl')->willReturn('https://cloud.example/apps/social/');
		$this->configService->method('getCloudHost')->willReturn('cloud.example');
		$this->client->method('request')->willThrowException(new Exception('refused'));
		$logged = null;
		$logger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$logger->method('error')->willReturnCallback(static function (string $message, array $context) use (&$logged): void {
			$logged = $context;
		});
		$service = new CurlService($this->configService, $this->fediverseService, $this->clientService,
			$this->httpSignatureService, $logger, $this->signer());

		$service->asyncWithToken('tok-1');

		$this->assertSame(AsyncRequestSigner::fingerprint('tok-1'), $logged['token']);
		$this->assertStringNotContainsString('tok-1', json_encode($logged['token']));
	}

	/** The route refuses a call this server did not sign. */
	public function testTheSelfCallCarriesItsSignature(): void {
		$this->configService->method('getSocialUrl')->willReturn('https://cloud.example/apps/social/');
		$this->configService->method('getCloudHost')->willReturn('cloud.example');
		$sent = $this->captureRequest($this->answer('{}'));

		$this->service()->asyncWithToken('tok-1');

		$this->assertTrue($this->signer()->verify('tok-1', $sent()['options']['headers'][AsyncRequestSigner::HEADER]));
	}

	/** The first round names no round; a follow-up names and signs its own. */
	public function testAFollowUpRoundNamesAndSignsItsNumber(): void {
		$this->configService->method('getSocialUrl')->willReturn('https://cloud.example/apps/social/');
		$this->configService->method('getCloudHost')->willReturn('cloud.example');
		$sent = $this->captureRequest($this->answer('{}'));

		$this->service()->asyncWithToken('tok-1');
		$this->assertArrayNotHasKey(AsyncRequestSigner::ROUND_HEADER, $sent()['options']['headers']);

		$this->service()->asyncWithToken('tok-1', 3);
		$headers = $sent()['options']['headers'];
		$this->assertSame('3', $headers[AsyncRequestSigner::ROUND_HEADER]);
		$this->assertTrue($this->signer()->verify('tok-1', $headers[AsyncRequestSigner::HEADER], 3));
		$this->assertFalse($this->signer()->verify('tok-1', $headers[AsyncRequestSigner::HEADER]));
	}

	/** A signer under a fixed secret, as the instance's own would be. */
	private function signer(): AsyncRequestSigner {
		$crypto = $this->createStub(ICrypto::class);
		$crypto->method('calculateHMAC')
			->willReturnCallback(static fn (string $message): string => hash_hmac('sha512', $message, 'secret', true));

		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(1760000000);

		return new AsyncRequestSigner($crypto, $time);
	}

	private function service(): CurlService {
		return new CurlService(
			$this->configService, $this->fediverseService, $this->clientService,
			$this->httpSignatureService, new NullLogger(), $this->signer()
		);
	}

	public function testTheRequestIsSentThroughTheServersHttpClient(): void {
		$sent = $this->captureRequest($this->answer('{"ok":true}'));

		$this->assertSame('{"ok":true}', $this->service()->doRequest(
			'get',
			'https://' . self::PUBLIC_IP . '/users/bob?page=2',
			['headers' => ['Accept' => 'application/activity+json'], 'timeout' => 7]
		));

		$this->assertSame('get', $sent()['method']);
		$this->assertSame('https://' . self::PUBLIC_IP . '/users/bob?page=2', $sent()['url']);
		$this->assertSame('application/activity+json', $sent()['options']['headers']['Accept']);
		$this->assertSame('Aloha Social 0.9.1', $sent()['options']['headers']['User-Agent']);
		$this->assertSame(7, $sent()['options']['timeout']);
	}

	/**
	 * A client that never returns from an accepted upgrade, as the real one:
	 * the stream has no end, so all there is to go by is `on_headers`.
	 *
	 * @param callable(string): string $accept the accept header for a key
	 */
	private function upgradingClient(?array &$sent, callable $accept): void {
		$this->client->method('request')->willReturnCallback(static function (string $method, string $url, array $options) use (&$sent, $accept): IResponse {
			$sent = ['method' => $method, 'url' => $url, 'options' => $options];
			try {
				($options['on_headers'])(new Response(101, [
					'Upgrade' => 'websocket',
					'Connection' => 'keep-alive, Upgrade',
					'Sec-WebSocket-Accept' => $accept($options['headers']['Sec-WebSocket-Key']),
				]));
			} catch (Exception $e) {
				throw new Exception('An error was encountered during the on_headers event', 0, $e);
			}
			throw new Exception('cURL error 28: Operation timed out');
		});
	}

	public function testWebSocketHandshakeUsesHttp11AndValidatesTheAcceptHeader(): void {
		$sent = null;
		$this->upgradingClient($sent, static fn (string $key): string => base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true)));
		$status = 0;

		$this->assertTrue($this->service()->doWebSocketHandshake('https://' . self::PUBLIC_IP . '/xrpc/com.atproto.sync.subscribeRepos', $status));
		$this->assertSame(101, $status);
		$this->assertSame('get', $sent['method']);
		$this->assertSame(CURL_HTTP_VERSION_1_1, $sent['options']['curl'][CURLOPT_HTTP_VERSION]);
		$this->assertFalse($sent['options']['allow_redirects']);
	}

	public function testAWebSocketUpgradeWithTheWrongAcceptHeaderIsNotOne(): void {
		$sent = null;
		$this->upgradingClient($sent, static fn (string $key): string => 'something else');
		$status = 0;

		$this->assertFalse($this->service()->doWebSocketHandshake('https://' . self::PUBLIC_IP . '/xrpc/com.atproto.sync.subscribeRepos', $status));
		$this->assertSame(101, $status);
	}

	public function testARefusedWebSocketUpgradeHandsBackItsStatus(): void {
		$this->captureRequest($this->answer('Service Unavailable', 503, 'text/plain'));
		$status = 0;

		$this->assertFalse($this->service()->doWebSocketHandshake('https://' . self::PUBLIC_IP . '/xrpc/com.atproto.sync.subscribeRepos', $status));
		$this->assertSame(503, $status);
	}

	public function testTheStatusAndContentTypeAreHandedBackToTheCaller(): void {
		$this->captureRequest($this->answer('{}', 200, 'application/json'));
		$contentType = '';
		$status = 0;

		$this->service()->doRequest('get', 'https://' . self::PUBLIC_IP . '/users/bob', [], $contentType, $status);

		$this->assertSame(200, $status);
		$this->assertSame('application/json', $contentType);
	}

	public function testTheClientIsToldNotToReachLocalAddresses(): void {
		$sent = $this->captureRequest($this->answer('{}'));

		$this->service()->doRequest('get', 'https://' . self::PUBLIC_IP . '/users/bob');

		$this->assertFalse($sent()['options']['nextcloud']['allow_local_address']);
		// followed here instead, so the block list is applied to every hop
		$this->assertFalse($sent()['options']['allow_redirects']);
		$this->assertTrue($sent()['options']['stream'], 'an endless body must not fill memory');
		$this->assertFalse($sent()['options']['http_errors'], 'the status code belongs to the caller');
	}

	public function testARequestThatMayReachLocalAddressesSaysSo(): void {
		$this->configService = $this->createStub(ConfigService::class);
		$this->configService->method('getAppValue')->willReturn('10');
		$this->configService->method('requestOptions')->willReturn([
			'timeout' => 10,
			'connect_timeout' => 10,
			'nextcloud' => ['allow_local_address' => true],
		]);
		$this->configService->method('activityPubHeaders')->willReturn([]);
		$sent = $this->captureRequest($this->answer('{}'));

		$this->service()->doRequest('post', 'http://localhost/inbox');

		$this->assertTrue($sent()['options']['nextcloud']['allow_local_address']);
	}

	#[DataProvider('refusedHostProvider')]
	public function testALocalHostIsRefusedBeforeAnythingIsSent(string $host): void {
		$this->client->expects($this->never())->method('request');

		$this->expectException(RequestServerException::class);
		$this->service()->doRequest('get', 'http://' . $host . '/users/bob');
	}

	/** @return array<string, array{string}> */
	public static function refusedHostProvider(): array {
		return [
			'loopback' => ['127.0.0.1'],
			'private range' => ['10.0.0.5'],
			'cloud metadata' => ['169.254.169.254'],
			// a name that resolves to nothing is no legitimate peer either
			'unresolvable' => ['mastodon.invalid'],
		];
	}

	public function testABodyIsSentWithAWritingRequest(): void {
		$sent = $this->captureRequest($this->answer('{}'));

		$this->service()->doRequest(
			'post',
			'https://' . self::PUBLIC_IP . '/inbox',
			['body' => '{"type":"Create"}']
		);

		$this->assertSame('post', $sent()['method']);
		$this->assertSame('{"type":"Create"}', $sent()['options']['body']);
		$this->assertSame('https://' . self::PUBLIC_IP . '/inbox', $sent()['url']);
	}

	/** A GET has no body, whatever the caller passes. */
	public function testNoBodyIsSentWithAGet(): void {
		$sent = $this->captureRequest($this->answer('{}'));

		$this->service()->doRequest('get', 'https://' . self::PUBLIC_IP . '/users/bob', ['body' => 'ignored']);

		$this->assertArrayNotHasKey('body', $sent()['options']);
	}

	public function testAnErrorStatusBecomesAContentException(): void {
		$this->client->method('request')->willReturn($this->answer('gone', 410, 'text/plain'));
		$status = 0;

		try {
			$this->service()->doRequest('get', 'https://' . self::PUBLIC_IP . '/users/bob', [], $contentType, $status);
			$this->fail('an error status has to be raised');
		} catch (RequestContentException $e) {
			$this->assertSame(410, $e->getCode());
			$this->assertSame(410, $status);
		}
	}

	public function testATransportFailureBecomesANetworkException(): void {
		$this->client->method('request')->willThrowException(new Exception('connection refused'));

		$this->expectException(RequestNetworkException::class);
		$this->service()->doRequest('get', 'https://' . self::PUBLIC_IP . '/users/bob');
	}

	public function testTheNextUrlIsTriedWhenOneCannotConnect(): void {
		$attempts = [];
		$this->client->method('request')->willReturnCallback(
			function (string $method, string $url) use (&$attempts): IResponse {
				$attempts[] = $url;
				if (str_starts_with($url, 'https://')) {
					throw new Exception('TLS handshake failed');
				}

				return $this->answer('{"ok":true}');
			}
		);

		$this->assertSame('{"ok":true}', $this->service()->doRequestOverUrls('get', [
			'https://' . self::PUBLIC_IP . '/.well-known/host-meta',
			'http://' . self::PUBLIC_IP . '/.well-known/host-meta',
		]));
		$this->assertSame(
			[
				'https://' . self::PUBLIC_IP . '/.well-known/host-meta',
				'http://' . self::PUBLIC_IP . '/.well-known/host-meta',
			],
			$attempts
		);
	}

	public function testAnErrorStatusEndsTheAttemptInsteadOfTryingTheNextUrl(): void {
		$attempts = 0;
		$this->client->method('request')->willReturnCallback(
			function () use (&$attempts): IResponse {
				$attempts++;

				return $this->answer('nope', 404, 'text/plain');
			}
		);

		$this->expectException(RequestContentException::class);
		try {
			$this->service()->doRequestOverUrls('get', [
				'https://' . self::PUBLIC_IP . '/users/bob',
				'http://' . self::PUBLIC_IP . '/users/bob',
			]);
		} finally {
			$this->assertSame(1, $attempts, 'an answer is an answer, whatever its status');
		}
	}

	/** The instance is asked about the host once, not once per scheme. */
	public function testTheFallbackListIsAuthorizedOnce(): void {
		$this->fediverseService->expects($this->once())->method('authorized')
			->with(self::PUBLIC_IP)->willReturn(true);
		$this->client->method('request')->willReturn($this->answer('{}'));

		$this->service()->doRequestOverUrls('get', [
			'https://' . self::PUBLIC_IP . '/x',
			'http://' . self::PUBLIC_IP . '/x',
		]);
	}

	public function testABodyOverTheSizeLimitIsRefused(): void {
		// the limit comes from the max_size app setting (10 MB here)
		$this->client->method('request')->willReturn($this->answer(str_repeat('a', 10 * 1048576 + 1)));

		$this->expectException(RequestResultSizeException::class);
		$this->service()->doRequest('get', 'https://' . self::PUBLIC_IP . '/users/bob');
	}

	public function testABodyAtTheSizeLimitIsKept(): void {
		$this->client->method('request')->willReturn($this->answer(str_repeat('a', 1024)));

		$this->assertSame(1024, strlen($this->service()->doRequest('get', 'https://' . self::PUBLIC_IP . '/users/bob')));
	}

	/**
	 * A promise double: the batch waits on each in turn, and `wait()` answers
	 * with what Nextcloud's client really hands over, Guzzle's PSR-7 response
	 * rather than an `IResponse`. The double used to return the `IResponse`,
	 * which is why no test noticed that every real answer was read as none.
	 */
	private function promiseOf(IResponse|\Throwable $answer): \OCP\Http\Client\IPromise {
		$promise = $this->createMock(\OCP\Http\Client\IPromise::class);
		$settled = ($answer instanceof IResponse) ? $this->psrResponseOf($answer) : $answer;
		$promise->method('wait')->willReturnCallback(static function () use ($settled) {
			if ($settled instanceof \Throwable) {
				throw $settled;
			}

			return $settled;
		});

		return $promise;
	}

	/** The same answer as Guzzle hands it to `IPromise::wait()`. */
	private function psrResponseOf(IResponse $answer): ResponseInterface {
		$stream = $this->createMock(StreamInterface::class);
		$stream->method('detach')->willReturnCallback(static fn () => $answer->getBody());

		$response = $this->createMock(ResponseInterface::class);
		$response->method('getStatusCode')->willReturn($answer->getStatusCode());
		$response->method('getHeader')->willReturnCallback(static function (string $key) use ($answer): array {
			$value = $answer->getHeader($key);

			return ($value === '') ? [] : [$value];
		});
		$response->method('getHeaders')->willReturn([]);
		$response->method('getBody')->willReturn($stream);

		return $response;
	}

	/**
	 * Mastodon answers a delivery 202 with an empty body. Read through the
	 * promise as Nextcloud hands it over, that is a delivered post; it used to
	 * be "no response", so every delivery was retried and every host put
	 * behind the circuit breaker.
	 */
	public function testAnAcceptedDeliveryIsDeliveredAndNotRetried(): void {
		$this->client->method('postAsync')->willReturn($this->promiseOf($this->answer('', 202, 'text/html')));

		$outcomes = $this->service()->sendMany(['a' => $this->delivery('/inbox')]);

		$this->assertNull($outcomes['a']);
	}

	/**
	 * The follow-graph walk asks twenty servers a question each, and asked
	 * them one after another: twenty round trips end to end, with the slowest
	 * peer setting the pace for a page somebody is waiting in front of.
	 */
	public function testSeveralDocumentsAreAskedForAtOnce(): void {
		$asked = [];
		$this->client->method('getAsync')->willReturnCallback(
			function (string $url, array $options) use (&$asked) {
				$asked[] = $url;

				return $this->promiseOf($this->answer('{"orderedItems":["' . $url . '"]}'));
			}
		);

		$answers = $this->service()->retrieveJsonMany([
			'https://' . self::PUBLIC_IP . '/a/following',
			'https://' . self::PUBLIC_IP . '/b/following',
		]);

		$this->assertCount(2, $asked);
		$this->assertSame(
			['https://' . self::PUBLIC_IP . '/a/following'],
			$answers['https://' . self::PUBLIC_IP . '/a/following']['orderedItems']
		);
	}

	/**
	 * A peer that is down, blocked or talking nonsense is `null` in its place:
	 * a caller asking twenty servers a question has to cope with that anyway,
	 * and one failure must not lose the other nineteen answers.
	 */
	public function testOneServerFailingDoesNotLoseTheOthers(): void {
		$this->client->method('getAsync')->willReturnCallback(
			function (string $url, array $options) {
				return str_contains($url, '/b/')
					? $this->promiseOf(new \RuntimeException('down'))
					: $this->promiseOf($this->answer('{"ok":true}'));
			}
		);

		$answers = $this->service()->retrieveJsonMany([
			'https://' . self::PUBLIC_IP . '/a/following',
			'https://' . self::PUBLIC_IP . '/b/following',
		]);

		$this->assertSame(['ok' => true], $answers['https://' . self::PUBLIC_IP . '/a/following']);
		$this->assertNull($answers['https://' . self::PUBLIC_IP . '/b/following']);
	}

	/**
	 * A request to a blocked host is one this instance must not make at all,
	 * so the check runs before anything is sent — exactly as it does for a
	 * single fetch.
	 */
	public function testABlockedHostIsNotAskedAtAll(): void {
		$this->fediverseService->method('authorized')->willReturnCallback(
			static function (string $host): void {
				throw new UnauthorizedFediverseException($host);
			}
		);
		$this->client->expects($this->never())->method('getAsync');

		$answers = $this->service()->retrieveJsonMany(['https://' . self::PUBLIC_IP . '/a/following']);

		$this->assertNull($answers['https://' . self::PUBLIC_IP . '/a/following']);
	}

	/**
	 * What each server answered, beside the documents: a caller has to tell a
	 * post that is gone (404, 410) from a server that did not answer at all,
	 * which both are `null` among the documents.
	 */
	public function testTheStatusOfEachAnswerIsReported(): void {
		$this->client->method('getAsync')->willReturnCallback(
			function (string $url, array $options) {
				return match (true) {
					str_contains($url, '/gone') => $this->promiseOf($this->answer('{"error":"Gone"}', 410)),
					str_contains($url, '/down') => $this->promiseOf(new \RuntimeException('down')),
					default => $this->promiseOf($this->answer('{"id":"x"}')),
				};
			}
		);

		$statuses = null;
		$answers = $this->service()->retrieveObjectsMany([
			'https://' . self::PUBLIC_IP . '/notes/gone',
			'https://' . self::PUBLIC_IP . '/notes/down',
			'https://' . self::PUBLIC_IP . '/notes/here',
		], [], $statuses);

		$this->assertNull($answers['https://' . self::PUBLIC_IP . '/notes/gone']);
		$this->assertSame([
			'https://' . self::PUBLIC_IP . '/notes/gone' => 410,
			'https://' . self::PUBLIC_IP . '/notes/here' => 200,
		], $statuses, 'a server that did not answer has no status');
	}

	/**
	 * Each document of a batch carries the media type it was served as, as
	 * `retrieveObject()`'s do, so that `servedAsActivityPub()` and
	 * `isActivityPubMediaType()` can be asked about it.
	 */
	public function testEachDocumentOfABatchCarriesItsMediaType(): void {
		$base = 'https://' . self::PUBLIC_IP;
		$this->client->method('getAsync')->willReturnCallback(
			fn (string $url, array $options) => match (true) {
				str_contains($url, '/upload') => $this->promiseOf($this->answer('{"id":"x"}')),
				str_contains($url, '/gone') => $this->promiseOf($this->answer('{}', 404)),
				default => $this->promiseOf($this->answer('{"id":"y"}', 200, 'application/activity+json')),
			}
		);

		$answers = $this->service()->retrieveObjectsMany([$base . '/upload', $base . '/gone', $base . '/consent']);

		$this->assertSame(['id' => 'x', '_contentType' => 'application/json'], $answers[$base . '/upload']);
		$this->assertNull($answers[$base . '/gone']);
		$this->assertSame(['id' => 'y', '_contentType' => 'application/activity+json'], $answers[$base . '/consent']);
	}

	/**
	 * A caller that has to tell "there is no such document" from "the server
	 * did not answer" is told which URLs got no answer: a server that is down,
	 * one that asks to be left alone, one that fails. A 404 is an answer, and
	 * so is a host the federation policy refuses.
	 */
	public function testTheUrlsThatGotNoAnswerAreReported(): void {
		$base = 'https://' . self::PUBLIC_IP;
		$this->client->method('getAsync')->willReturnCallback(
			fn (string $url, array $options) => match (true) {
				str_contains($url, '/down') => $this->promiseOf(new \RuntimeException('down')),
				str_contains($url, '/busy') => $this->promiseOf($this->answer('{}', 429)),
				str_contains($url, '/broken') => $this->promiseOf($this->answer('{}', 502)),
				str_contains($url, '/missing') => $this->promiseOf($this->answer('{}', 404)),
				default => $this->promiseOf($this->answer('{"ok":true}')),
			}
		);

		$failed = null;
		$answers = $this->service()->retrieveJsonMany(
			[$base . '/ok', $base . '/down', $base . '/busy', $base . '/broken', $base . '/missing'], [], [], failed: $failed
		);

		$this->assertSame(['ok' => true], $answers[$base . '/ok']);
		$this->assertNull($answers[$base . '/missing']);
		$this->assertSame([$base . '/down', $base . '/busy', $base . '/broken'], $failed);
	}

	public function testBatchReportsRetryAfterForRateLimitedPeers(): void {
		$url = 'https://' . self::PUBLIC_IP . '/busy';
		$this->client->method('getAsync')->willReturn(
			$this->promiseOf($this->answer('{}', 429, 'application/json', ['retry-after' => '240']))
		);
		$statuses = null;
		$failed = null;
		$retryAfters = null;

		$this->service()->retrieveJsonMany([$url], [], [], $statuses, $failed, $retryAfters);

		$this->assertSame([$url => 429], $statuses);
		$this->assertSame([$url], $failed);
		$this->assertSame([$url => 240], $retryAfters);
	}

	/** @return iterable<string, array{int, string, bool}> */
	public static function followedBatchStatuses(): iterable {
		yield 'missing' => [404, '', false];
		yield 'rate limited' => [429, '240', true];
		yield 'unavailable' => [503, '300', true];
		yield 'successful' => [200, '', false];
	}

	#[DataProvider('followedBatchStatuses')]
	public function testBatchReportsFinalStatusAndBackoffAfterRedirect(int $status, string $retryAfter, bool $failedRequest): void {
		$base = 'https://' . self::PUBLIC_IP;
		$url = $base . '/nodeinfo';
		$target = $base . '/nodeinfo/2.0';
		$other = $base . '/other';
		$this->client->method('getAsync')->willReturnCallback(fn (string $asked) => $this->promiseOf(
			$asked === $url ? $this->redirect($target) : $this->answer('{"other":true}')
		));
		$asked = $this->answerPerUrl([
			$url => $this->redirect($target),
			$target => $this->answer('{"ok":true}', $status, 'application/json', ['retry-after' => $retryAfter]),
		]);
		$answers = $this->service()->retrieveJsonMany([$url, $other], [], [], $statuses, $failed, $retryAfters);
		$this->assertSame([$url => $status, $other => 200], $statuses);
		$this->assertSame([$url => (int)$retryAfter, $other => 0], $retryAfters);
		$this->assertSame($failedRequest ? [$url] : [], $failed);
		$this->assertSame($status === 200 ? ['ok' => true] : null, $answers[$url]);
		$this->assertSame(['other' => true], $answers[$other]);
		$this->assertSame([$url, $target], $asked());
	}

	public function testBatchRedirectWithoutFinalResponseIsAFailure(): void {
		$base = 'https://' . self::PUBLIC_IP;
		$url = $base . '/nodeinfo';
		$target = $base . '/nodeinfo/2.0';
		$this->client->method('getAsync')->willReturn($this->promiseOf($this->redirect($target)));
		$this->client->method('request')->willReturnCallback(function (string $method, string $asked) use ($url, $target): IResponse {
			if ($asked === $url) {
				return $this->redirect($target);
			}
			$this->assertSame($target, $asked);
			throw new RuntimeException('peer did not answer after redirect');
		});
		$this->assertSame([$url => null], $this->service()->retrieveJsonMany([$url], [], [], $statuses, $failed, $retryAfters));
		$this->assertSame([], $statuses);
		$this->assertSame([], $retryAfters);
		$this->assertSame([$url], $failed);
	}

	public function testBatchRedirectCannotReachPrivateAddress(): void {
		$url = 'https://' . self::PUBLIC_IP . '/nodeinfo';
		$target = 'http://127.0.0.1/admin';
		$this->client->method('getAsync')->willReturn($this->promiseOf($this->redirect($target)));
		$asked = $this->answerPerUrl([$url => $this->redirect($target)]);
		$this->assertSame([$url => null], $this->service()->retrieveJsonMany([$url], [], [], $statuses, $failed));
		$this->assertSame([$url], $asked(), 'the private target is never sent to transport');
		$this->assertSame([], $statuses);
		$this->assertSame([$url], $failed);
	}

	public function testBatchRedirectToNonJsonIsACompletedLookup(): void {
		$url = 'https://' . self::PUBLIC_IP . '/nodeinfo';
		$target = 'https://' . self::PUBLIC_IP . '/nodeinfo/2.0';
		$this->client->method('getAsync')->willReturn($this->promiseOf($this->redirect($target)));
		$this->answerPerUrl([$url => $this->redirect($target), $target => $this->answer('<html>no</html>', 200, 'text/html')]);
		$this->assertSame([$url => null], $this->service()->retrieveJsonMany([$url], [], [], $statuses, $failed));
		$this->assertSame([$url => 200], $statuses);
		$this->assertSame([], $failed);
	}

	public function testABlockedHostIsNotReportedAsUnanswered(): void {
		$this->fediverseService->method('authorized')->willThrowException(new UnauthorizedFediverseException('blocked'));

		$failed = null;
		$this->service()->retrieveObjectsMany(['https://' . self::PUBLIC_IP . '/a'], [], failed: $failed);

		$this->assertSame([], $failed);
	}

	/** An answer that is not JSON is nothing, not a failure of the batch. */
	public function testAnAnswerThatIsNotJsonIsNothing(): void {
		$this->client->method('getAsync')->willReturnCallback(
			fn (string $url, array $options) => $this->promiseOf($this->answer('<html>no</html>'))
		);

		$answers = $this->service()->retrieveJsonMany(['https://' . self::PUBLIC_IP . '/a/following']);

		$this->assertNull($answers['https://' . self::PUBLIC_IP . '/a/following']);
	}

	/** Each ActivityPub fetch signs its own URL, batch or not. */
	public function testEachDocumentInABatchIsSignedForItsOwnUrl(): void {
		$signed = [];
		$this->httpSignatureService = $this->createMock(HttpSignatureService::class);
		$this->httpSignatureService->method('signFetch')->willReturnCallback(
			static function (string $url) use (&$signed): array {
				$signed[] = $url;

				return ['Signature' => 'keyId="' . $url . '"'];
			}
		);
		$sentHeaders = [];
		$this->client->method('getAsync')->willReturnCallback(
			function (string $url, array $options) use (&$sentHeaders) {
				$sentHeaders[$url] = $options['headers'];

				return $this->promiseOf($this->answer('{}'));
			}
		);

		$this->service()->retrieveObjectsMany([
			'https://' . self::PUBLIC_IP . '/a/following',
			'https://' . self::PUBLIC_IP . '/b/following',
		]);

		$this->assertCount(2, $signed);
		$this->assertSame(
			'keyId="https://' . self::PUBLIC_IP . '/a/following"',
			$sentHeaders['https://' . self::PUBLIC_IP . '/a/following']['Signature']
		);
		$this->assertSame(
			'application/activity+json',
			$sentHeaders['https://' . self::PUBLIC_IP . '/a/following']['Accept']
		);
	}

	/** One byte past the limit and no further, whatever the server sends. */
	public function testReadAtMostStopsOneBytePastTheLimit(): void {
		$response = $this->createStub(IResponse::class);
		$response->method('getBody')->willReturn(EndlessStream::open());

		$this->assertSame(1025, strlen(CurlService::readAtMost($response, 1024)));
		$this->assertLessThan(64 * 1024, EndlessStream::$read);
	}

	/** @return array{method: string, url: string, options: array} */
	private function delivery(string $path): array {
		return [
			'method' => 'post',
			'url' => 'https://' . self::PUBLIC_IP . $path,
			'options' => ['headers' => ['Signature' => 'x'], 'body' => '{"type":"Create"}', 'timeout' => 30],
		];
	}

	/**
	 * Deliveries to different servers go out together, each settled as a
	 * single delivery would be: nothing where it would have returned, the
	 * exception where it would have thrown.
	 */
	public function testSeveralDeliveriesAreSentAtOnceAndEachIsSettledOnItsOwn(): void {
		$sent = [];
		$this->client->expects($this->never())->method('request');
		$this->client->method('postAsync')->willReturnCallback(
			function (string $url, array $options) use (&$sent) {
				$sent[$url] = $options;

				return $this->promiseOf(match (true) {
					str_ends_with($url, '/ok') => $this->answer('{}', 202),
					str_ends_with($url, '/html') => $this->answer('<p>thanks</p>', 200, 'text/html'),
					str_ends_with($url, '/busy') => $this->answer('', 503),
					default => new \RuntimeException('connection timed out'),
				});
			}
		);

		$outcomes = $this->service()->sendMany([
			'ok' => $this->delivery('/ok'),
			'html' => $this->delivery('/html'),
			'busy' => $this->delivery('/busy'),
			'dead' => $this->delivery('/dead'),
		]);

		$this->assertCount(4, $sent, 'all four sent before any was waited for');
		$this->assertSame('{"type":"Create"}', $sent['https://' . self::PUBLIC_IP . '/ok']['body']);
		$this->assertFalse($sent['https://' . self::PUBLIC_IP . '/ok']['allow_redirects']);
		$this->assertNull($outcomes['ok']);
		$this->assertNull($outcomes['html'], 'an answer that is not JSON is still delivered');
		$this->assertInstanceOf(RequestContentException::class, $outcomes['busy']);
		$this->assertSame(503, $outcomes['busy']->getCode());
		$this->assertInstanceOf(RequestNetworkException::class, $outcomes['dead']);
	}

	public function testADeliveryToABlockedHostIsNotSent(): void {
		$this->fediverseService->method('authorized')->willThrowException(new UnauthorizedFediverseException());
		$this->client->expects($this->never())->method('postAsync');

		$outcomes = $this->service()->sendMany(['a' => $this->delivery('/inbox')]);

		$this->assertInstanceOf(UnauthorizedFediverseException::class, $outcomes['a']);
	}

	public function testADeliveryToALocalAddressIsNotSent(): void {
		$this->client->expects($this->never())->method('postAsync');

		$outcomes = $this->service()->sendMany([
			'a' => ['method' => 'post', 'url' => 'https://127.0.0.1/inbox', 'options' => ['body' => '{}']],
		]);

		$this->assertInstanceOf(RequestServerException::class, $outcomes['a']);
	}

	/**
	 * The client is told not to follow redirects, so each hop can be checked
	 * against the block list; a delivery that is redirected is finished by
	 * the single-request path, which does that.
	 */
	public function testARedirectedDeliveryIsFinishedOneHopAtATime(): void {
		$from = 'https://' . self::PUBLIC_IP . '/inbox';
		$to = 'https://' . self::PUBLIC_IP . '/users/bob/inbox';
		$this->client->method('postAsync')->willReturn($this->promiseOf($this->redirect('/users/bob/inbox', 308)));
		$asked = $this->answerPerUrl([
			$from => $this->redirect('/users/bob/inbox', 308),
			$to => $this->answer('', 202),
		]);

		$outcomes = $this->service()->sendMany(['a' => $this->delivery('/inbox')]);

		$this->assertNull($outcomes['a']);
		$this->assertSame([$from, $to], $asked());
	}

	public function testAnAnswerOverTheSizeLimitIsAFailureOfItsOwnKind(): void {
		$this->client->method('postAsync')
			->willReturn($this->promiseOf($this->answer(str_repeat('a', 10 * 1048576 + 1), 200, 'text/html')));

		$outcomes = $this->service()->sendMany(['a' => $this->delivery('/inbox')]);

		$this->assertInstanceOf(RequestResultSizeException::class, $outcomes['a']);
	}

	/** Each request goes out with its own method, whatever its case. */
	public function testEachDeliveryIsSentWithItsOwnMethod(): void {
		$called = [];
		foreach (['getAsync', 'putAsync', 'deleteAsync'] as $call) {
			$this->client->method($call)->willReturnCallback(
				function (string $url) use ($call, &$called) {
					$called[$url] = $call;

					return $this->promiseOf($this->answer('{}'));
				}
			);
		}
		$this->client->expects($this->never())->method('postAsync');

		$requests = [];
		foreach (['get', 'PUT', 'delete'] as $method) {
			$requests[$method] = ['method' => $method] + $this->delivery('/' . strtolower($method));
		}
		$outcomes = $this->service()->sendMany($requests);

		$this->assertSame([null, null, null], array_values($outcomes));
		$this->assertSame([
			'https://' . self::PUBLIC_IP . '/get' => 'getAsync',
			'https://' . self::PUBLIC_IP . '/put' => 'putAsync',
			'https://' . self::PUBLIC_IP . '/delete' => 'deleteAsync',
		], $called);
	}

	public function testAPromiseThatSettlesWithoutAResponseIsANetworkFailure(): void {
		$promise = $this->createStub(\OCP\Http\Client\IPromise::class);
		$promise->method('wait')->willReturn(null);
		$this->client->method('postAsync')->willReturn($promise);

		$outcomes = $this->service()->sendMany(['a' => $this->delivery('/inbox')]);

		$this->assertInstanceOf(RequestNetworkException::class, $outcomes['a']);
	}

	/** @return array<string, array{string}> */
	public static function nonHttpUrls(): array {
		return [
			'gopher' => ['gopher://' . self::PUBLIC_IP . ':70/_stats'],
			'dict' => ['dict://' . self::PUBLIC_IP . ':11211/stat'],
			'ftp' => ['ftp://' . self::PUBLIC_IP . '/users/bob'],
			'file' => ['file:///etc/passwd'],
		];
	}

	/**
	 * A redirect is where a peer chooses the next URL, and only `http` and
	 * `https` are followed: anything else is refused before the hop is sent.
	 */
	#[DataProvider('nonHttpUrls')]
	public function testARedirectToANonHttpSchemeIsNeverFollowed(string $target): void {
		$from = 'https://' . self::PUBLIC_IP . '/@bob';
		$asked = $this->answerPerUrl([$from => $this->redirect($target)]);

		try {
			$this->service()->doRequest('get', $from);
			$this->fail('a redirect to ' . $target . ' was followed');
		} catch (RequestServerException $e) {
			$this->assertStringContainsString('non-http', $e->getMessage());
		}
		$this->assertSame([$from], $asked());
	}

	#[DataProvider('nonHttpUrls')]
	public function testAStreamRedirectedToANonHttpSchemeIsNeverFollowed(string $target): void {
		$from = 'https://' . self::PUBLIC_IP . '/video.mp4';
		$asked = [];
		$this->client->method('get')->willReturnCallback(function (string $url) use ($from, $target, &$asked): IResponse {
			$asked[] = $url;

			return $this->redirect($target);
		});

		$this->expectException(RequestServerException::class);

		try {
			$this->service()->openStream($from);
		} finally {
			$this->assertSame([$from], $asked);
		}
	}

	/**
	 * `openStream()` proxies remote video to the reader: it is the outbound
	 * request whose target a remote post decides most directly, so every
	 * guard of a single fetch is pinned on it too.
	 */
	#[DataProvider('refusedHostProvider')]
	public function testAStreamFromALocalHostIsRefusedBeforeAnythingIsSent(string $host): void {
		$this->client->expects($this->never())->method('get');

		$this->expectException(RequestServerException::class);

		$this->service()->openStream('https://' . $host . '/video.mp4');
	}

	public function testAStreamRedirectedToALocalAddressIsRefused(): void {
		$from = 'https://' . self::PUBLIC_IP . '/video.mp4';
		$asked = [];
		$this->client->method('get')->willReturnCallback(function (string $url) use (&$asked): IResponse {
			$asked[] = $url;

			return $this->redirect('http://169.254.169.254/latest/meta-data/');
		});

		$this->expectException(RequestServerException::class);

		try {
			$this->service()->openStream($from);
		} finally {
			$this->assertSame([$from], $asked, 'the local hop is never requested');
		}
	}

	public function testAStreamRedirectedToABlockedInstanceIsRefused(): void {
		$from = 'https://' . self::PUBLIC_IP . '/video.mp4';
		$this->fediverseService->method('authorized')->willReturnCallback(
			static function (string $host): bool {
				if ($host === 'blocked.example') {
					throw new UnauthorizedFediverseException($host);
				}

				return true;
			}
		);
		$asked = [];
		$this->client->method('get')->willReturnCallback(function (string $url) use (&$asked): IResponse {
			$asked[] = $url;

			return $this->redirect('https://blocked.example/video.mp4');
		});

		$this->expectException(UnauthorizedFediverseException::class);

		try {
			$this->service()->openStream($from);
		} finally {
			$this->assertSame([$from], $asked);
		}
	}

	/** Five hops, as the server's own client would follow, and not a sixth. */
	public function testAStreamIsGivenUpOnAfterFiveRedirects(): void {
		$asked = [];
		$this->client->method('get')->willReturnCallback(function (string $url) use (&$asked): IResponse {
			$asked[] = $url;

			return $this->redirect('https://' . self::PUBLIC_IP . '/hop' . count($asked));
		});

		$this->expectException(RequestServerException::class);

		try {
			$this->service()->openStream('https://' . self::PUBLIC_IP . '/video.mp4');
		} finally {
			$this->assertCount(6, $asked, 'the first request and five redirects');
		}
	}

	public function testAStreamAfterFiveRedirectsIsServed(): void {
		$asked = [];
		$this->client->method('get')->willReturnCallback(function (string $url) use (&$asked): IResponse {
			$asked[] = $url;

			return (count($asked) <= 5)
				? $this->redirect('https://' . self::PUBLIC_IP . '/hop' . count($asked))
				: $this->answer('bytes', 200, 'video/mp4');
		});

		$opened = $this->service()->openStream('https://' . self::PUBLIC_IP . '/video.mp4');

		$this->assertSame(200, $opened['status']);
		$this->assertSame('bytes', stream_get_contents($opened['stream']));
	}

	/**
	 * A video of a post is served from wherever the post says, which is not
	 * always the post's own host. The instance that named it is asked about
	 * too, on the first request and on every hop.
	 */
	public function testAStreamIsAuthorizedOnBehalfOfTheInstanceThatNamedIt(): void {
		$from = 'https://' . self::PUBLIC_IP . '/video.mp4';
		$to = 'https://1.2.3.5/video.mp4';
		$authorized = [];
		$this->fediverseService->method('authorized')->willReturnCallback(
			static function (string $host, string $onBehalfOf = '') use (&$authorized): bool {
				$authorized[] = [$host, $onBehalfOf];

				return true;
			}
		);
		$this->client->method('get')->willReturnCallback(
			fn (string $url): IResponse => ($url === $from) ? $this->redirect($to) : $this->answer('bytes', 200, 'video/mp4')
		);

		$this->service()->openStream($from, [], 'peertube.example');

		$this->assertSame([[self::PUBLIC_IP, 'peertube.example'], ['1.2.3.5', 'peertube.example']], $authorized);
	}

	public function testABatchOfDocumentsNeverAsksALocalHost(): void {
		$this->client->expects($this->never())->method('getAsync');

		$answers = $this->service()->retrieveJsonMany([
			'https://127.0.0.1/users/bob/following',
			'https://169.254.169.254/latest/meta-data/',
		]);

		$this->assertSame([
			'https://127.0.0.1/users/bob/following' => null,
			'https://169.254.169.254/latest/meta-data/' => null,
		], $answers);
	}

	/** @return array<string, array{string}> */
	public static function nonHttpUrlProvider(): array {
		return [
			'gopher' => ['gopher://' . self::PUBLIC_IP . ':70/_x'],
			'dict' => ['dict://' . self::PUBLIC_IP . ':2628/d:x'],
			'ftp' => ['ftp://' . self::PUBLIC_IP . '/file'],
			'file with a host' => ['file://' . self::PUBLIC_IP . '/etc/passwd'],
			'no scheme' => ['//' . self::PUBLIC_IP . '/users/bob'],
		];
	}

	/**
	 * Only http(s) goes out: the scheme is checked with the host, before the
	 * server's HTTP client is handed the URL, on every entry point.
	 */
	#[DataProvider('nonHttpUrlProvider')]
	public function testANonHttpUrlIsRefusedBeforeASingleRequestIsSent(string $url): void {
		$this->client->expects($this->never())->method('request');

		$this->expectException(RequestServerException::class);
		$this->service()->doRequest('get', $url);
	}

	#[DataProvider('nonHttpUrlProvider')]
	public function testANonHttpUrlIsRefusedBeforeAStreamIsOpened(string $url): void {
		$this->client->expects($this->never())->method('get');

		$this->expectException(RequestServerException::class);
		$this->service()->openStream($url);
	}

	#[DataProvider('nonHttpUrlProvider')]
	public function testANonHttpUrlInABatchIsNotAsked(string $url): void {
		$this->client->expects($this->never())->method('getAsync');

		$this->assertSame([$url => null], $this->service()->retrieveJsonMany([$url]));
	}

	#[DataProvider('nonHttpUrlProvider')]
	public function testADeliveryToANonHttpUrlIsNotSent(string $url): void {
		$this->client->expects($this->never())->method('postAsync');
		$delivery = $this->delivery('/inbox');
		$delivery['url'] = $url;

		$outcomes = $this->service()->sendMany(['a' => $delivery]);

		$this->assertInstanceOf(RequestServerException::class, $outcomes['a']);
	}

	/**
	 * A host-meta template is the peer's word for where WebFinger lives; one
	 * that is not http(s) is not adopted, and the host and schemes asked for
	 * stay as they were.
	 */
	public function testHostMetaRefusesATemplateThatIsNotHttp(): void {
		$service = $this->serviceAnsweringWith(fn () => $this->hostMetaJson('gopher://wf.mastodon.example/wf?resource={uri}'));
		$host = 'mastodon.example';
		$protocols = ['https', 'http'];

		try {
			$service->hostMeta($host, $protocols);
			$this->fail('a gopher template was adopted');
		} catch (HostMetaException) {
		}

		$this->assertSame('mastodon.example', $host);
		$this->assertSame(['https', 'http'], $protocols);
	}

	public function testWebfingerDoesNotRepeatAFailedEndpointWhenTheLegacyTemplateIsNotHttp(): void {
		$service = $this->serviceAnsweringWith(function (string $method, array $urls): string {
			if (str_contains($urls[0], 'host-meta')) {
				return $this->hostMetaJson('gopher://wf.mastodon.example/wf?resource={uri}');
			}
			throw new RequestContentException($urls[0], 404);
		});
		$account = 'bob@mastodon.example';
		$this->expectException(RequestContentException::class);
		try {
			$service->webfingerAccount($account);
		} finally {
			$this->assertSame([
				'https://mastodon.example/.well-known/webfinger?resource=acct%3Abob%40mastodon.example',
				'https://mastodon.example/.well-known/host-meta',
			], array_column($this->requests, 'url'));
		}
	}

	/** @return array{url: string, path: string, max: int, on_behalf_of: string} */
	private function mediaDownload(string $path, int $max = 16, string $file = '/media/a.png'): array {
		return ['url' => 'https://' . self::PUBLIC_IP . $file, 'path' => $path, 'max' => $max, 'on_behalf_of' => 'mastodon.example'];
	}

	public function testAFileOnAnInternationalHostIsDownloadedInPunycode(): void {
		$this->internationalHosts();
		$path = $this->tempPath();
		$sent = [];
		$this->sinkingTransport(['https://media.xn--bcher-kva.example/a.png' => 'bytes'], $sent);

		$outcomes = $this->service()->downloadMany([
			'a' => ['url' => 'https://media.bücher.example/a.png', 'path' => $path, 'max' => 16],
		]);

		$this->assertSame(['a' => null], $outcomes);
		$this->assertSame('bytes', file_get_contents($path));
	}

	private function tempPath(): string {
		$path = tempnam(sys_get_temp_dir(), 'social-download-');
		$this->assertIsString($path);
		$this->downloads[] = $path;

		return $path;
	}

	/** @var list<string> the files the download tests wrote */
	private array $downloads = [];

	#[\PHPUnit\Framework\Attributes\After]
	public function removeDownloads(): void {
		foreach ($this->downloads as $path) {
			@unlink($path);
		}
		$this->downloads = [];
	}

	/**
	 * A transport that writes `$bodies[$url]` into the sink it is handed, as
	 * Guzzle does, and answers with `$status`.
	 *
	 * @param array<string, string> $bodies
	 * @param list<array{url: string, options: array}> $sent
	 */
	private function sinkingTransport(array $bodies, array &$sent, int $status = 200): void {
		$this->client->method('getAsync')->willReturnCallback(
			function (string $url, array $options) use ($bodies, &$sent, $status) {
				$sent[] = ['url' => $url, 'options' => $options];
				$options['sink']->write($bodies[$url] ?? '');

				return $this->promiseOf($this->answer('', $status, 'image/png'));
			}
		);
	}

	/**
	 * Media files are downloaded together, each straight into its own file:
	 * not streamed back unread, not buffered, and never redirected by the
	 * client, which would skip the checks on the next hop.
	 */
	public function testSeveralFilesAreDownloadedTogetherIntoTheirPaths(): void {
		$a = $this->tempPath();
		$b = $this->tempPath();
		$sent = [];
		$this->sinkingTransport([
			'https://' . self::PUBLIC_IP . '/media/a.png' => 'first',
			'https://' . self::PUBLIC_IP . '/media/b.png' => 'second',
		], $sent);
		$this->fediverseService->expects($this->exactly(2))->method('authorized')
			->with(self::PUBLIC_IP, 'mastodon.example');

		$outcomes = $this->service()->downloadMany([
			'a' => $this->mediaDownload($a),
			'b' => $this->mediaDownload($b, 16, '/media/b.png'),
		]);

		$this->assertSame(['a' => null, 'b' => null], $outcomes);
		$this->assertSame('first', file_get_contents($a));
		$this->assertSame('second', file_get_contents($b));
		$this->assertCount(2, $sent);
		$this->assertArrayNotHasKey('stream', $sent[0]['options']);
		$this->assertFalse($sent[0]['options']['allow_redirects']);
	}

	/** A file past its ceiling is cut off one byte past it, and said to be too large. */
	public function testAFileLargerThanItsCeilingIsCutOffAndRefused(): void {
		$path = $this->tempPath();
		$sent = [];
		$this->sinkingTransport(['https://' . self::PUBLIC_IP . '/media/a.png' => str_repeat('x', 100)], $sent);

		$outcomes = $this->service()->downloadMany(['a' => $this->mediaDownload($path, 16)]);

		$this->assertInstanceOf(RequestResultSizeException::class, $outcomes['a']);
		$this->assertSame(17, filesize($path));
	}

	public function testATransferEndedByTheCeilingIsRefusedAsTooLarge(): void {
		$path = $this->tempPath();
		$this->client->method('getAsync')->willReturnCallback(
			function (string $url, array $options) {
				$options['sink']->write(str_repeat('x', 100));

				return $this->promiseOf(new \RuntimeException('cURL error 23: Failure writing output'));
			}
		);

		$outcomes = $this->service()->downloadMany(['a' => $this->mediaDownload($path, 16)]);

		$this->assertInstanceOf(RequestResultSizeException::class, $outcomes['a']);
	}

	public function testAnErrorStatusAndAFailedTransferAreReportedPerFile(): void {
		$gone = $this->tempPath();
		$down = $this->tempPath();
		$this->client->method('getAsync')->willReturnCallback(
			fn (string $url, array $options) => str_contains($url, '/gone')
				? $this->promiseOf($this->answer('', 410, 'text/html'))
				: $this->promiseOf(new \RuntimeException('cURL error 7: Failed to connect'))
		);

		$outcomes = $this->service()->downloadMany([
			'gone' => $this->mediaDownload($gone, 16, '/gone.png'),
			'down' => $this->mediaDownload($down, 16, '/down.png'),
		]);

		$this->assertInstanceOf(RequestContentException::class, $outcomes['gone']);
		$this->assertSame(410, $outcomes['gone']->getCode());
		$this->assertInstanceOf(RequestNetworkException::class, $outcomes['down']);
	}

	public function testAFileOnABlockedHostIsNotAskedFor(): void {
		$this->fediverseService->method('authorized')->willThrowException(new UnauthorizedFediverseException());
		$this->client->expects($this->never())->method('getAsync');

		$outcomes = $this->service()->downloadMany(['a' => $this->mediaDownload($this->tempPath())]);

		$this->assertInstanceOf(UnauthorizedFediverseException::class, $outcomes['a']);
	}

	/** A redirect is followed one checked hop at a time, outside the batch. */
	public function testARedirectedFileIsFinishedHopByHop(): void {
		$path = $this->tempPath();
		$this->client->method('getAsync')->willReturn(
			$this->promiseOf($this->redirect('https://' . self::PUBLIC_IP . '/cdn/a.png'))
		);
		$asked = [];
		$this->client->method('get')->willReturnCallback(
			function (string $url) use (&$asked): IResponse {
				$asked[] = $url;

				return str_contains($url, '/cdn/')
					? $this->answer('moved bytes', 200, 'image/png')
					: $this->redirect('https://' . self::PUBLIC_IP . '/cdn/a.png');
			}
		);

		$outcomes = $this->service()->downloadMany(['a' => $this->mediaDownload($path)]);

		$this->assertNull($outcomes['a']);
		$this->assertSame('moved bytes', file_get_contents($path));
		$this->assertSame([
			'https://' . self::PUBLIC_IP . '/media/a.png',
			'https://' . self::PUBLIC_IP . '/cdn/a.png',
		], $asked);
	}

	// --- what a transfer may cost, and what a redirect is handed

	/**
	 * Curl writes the whole answer to the request's sink before the request
	 * returns, so the ceiling has to be on the sink: a sink that refuses the
	 * byte past it is what ends the transfer.
	 */
	public function testEveryRequestWritesToASinkBoundedByTheCeiling(): void {
		$sent = $this->captureRequest($this->answer('{}'));

		$this->service()->doRequest('get', 'https://' . self::PUBLIC_IP . '/users/bob');

		$sink = $sent()['options']['sink'];
		$this->assertInstanceOf(BoundedSink::class, $sink);
		$this->assertSame(10 * 1048576 + 1, $sink->write(str_repeat('a', 10 * 1048576 + 5)));
		$this->assertTrue($sink->overflowed());
	}

	public function testATransferEndedByTheSinkIsTooLargeAndNotANetworkFailure(): void {
		$this->client->method('request')->willReturnCallback(static function (string $method, string $url, array $options): IResponse {
			$options['sink']->write(str_repeat('a', 10 * 1048576 + 1));
			$options['sink']->write('a');

			throw new Exception('cURL error 23: Failure writing output to destination');
		});

		$this->expectException(RequestResultSizeException::class);

		$this->service()->doRequest('get', 'https://' . self::PUBLIC_IP . '/users/bob');
	}

	public function testAStreamIsHeldToTheCeilingItIsOpenedWith(): void {
		$this->client->method('get')->willReturnCallback(static function (string $url, array $options): IResponse {
			$options['sink']->write(str_repeat('a', 17));

			throw new Exception('cURL error 23: Failure writing output to destination');
		});

		$this->expectException(RequestResultSizeException::class);

		$this->service()->openStream('https://' . self::PUBLIC_IP . '/blob', max: 16);
	}

	public function testABatchedDeliveryEndedByTheSinkIsTooLarge(): void {
		$this->client->method('postAsync')->willReturnCallback(function (string $url, array $options) {
			$options['sink']->write(str_repeat('a', 10 * 1048576 + 2));

			return $this->promiseOf(new Exception('cURL error 23'));
		});

		$outcomes = $this->service()->sendMany(['a' => $this->delivery('/inbox')]);

		$this->assertInstanceOf(RequestResultSizeException::class, $outcomes['a']);
	}

	/** @var array<string, array> url => the options each hop was sent with */
	private array $hops = [];

	/**
	 * Answers $from with a 307 to $to and $to with a document, recording the
	 * options of each hop in `$this->hops`.
	 *
	 * @return callable(string, array): IResponse
	 */
	private function recordingHops(string $from, string $to): callable {
		RemoteAddress::resolveWith(static fn (string $host): array => ['93.184.216.34']);

		return function (string $url, array $options) use ($from, $to): IResponse {
			$this->hops[$url] = $options;

			return ($url === $from) ? $this->redirect($to, 307) : $this->answer('{}');
		};
	}

	/**
	 * A bearer token or cookie is for the origin it was written for. A
	 * redirect to another one is followed without it, as the server's own
	 * client would.
	 */
	public function testCredentialsAreNotSentOnToAnotherOrigin(): void {
		$from = 'https://pds.example/xrpc/a';
		$to = 'https://elsewhere.example/xrpc/a';
		$answer = $this->recordingHops($from, $to);
		$this->client->method('request')->willReturnCallback(
			static fn (string $method, string $url, array $options): IResponse => $answer($url, $options)
		);

		$this->service()->doRequest('get', $from, ['headers' => ['Authorization' => 'Bearer t', 'Cookie' => 'c=1', 'Accept' => 'x']]);

		$this->assertSame('Bearer t', $this->hops[$from]['headers']['Authorization']);
		$this->assertArrayNotHasKey('Authorization', $this->hops[$to]['headers']);
		$this->assertArrayNotHasKey('Cookie', $this->hops[$to]['headers']);
		$this->assertSame('x', $this->hops[$to]['headers']['Accept']);
	}

	public function testCredentialsAreKeptOnARedirectWithinTheOrigin(): void {
		$from = 'https://pds.example/xrpc/a';
		$to = 'https://PDS.example:443/xrpc/b';
		$answer = $this->recordingHops($from, $to);
		$this->client->method('request')->willReturnCallback(
			static fn (string $method, string $url, array $options): IResponse => $answer($url, $options)
		);

		$this->service()->doRequest('get', $from, ['headers' => ['Authorization' => 'Bearer t']]);

		$this->assertSame('Bearer t', $this->hops[$to]['headers']['Authorization']);
	}

	public function testAStreamSendsNoCredentialsToAnotherOrigin(): void {
		$from = 'https://pds.example/xrpc/getRepo';
		$to = 'https://cdn.example/repo.car';
		$answer = $this->recordingHops($from, $to);
		$this->client->method('get')->willReturnCallback(
			static fn (string $url, array $options): IResponse => $answer($url, $options)
		);

		$this->service()->openStream($from, ['Authorization' => 'Bearer t']);

		$this->assertArrayNotHasKey('Authorization', $this->hops[$to]['headers']);
	}

	public function testABodyIsNotSentOnToAnotherOrigin(): void {
		$from = 'https://pds.example/xrpc/createSession';
		$answer = $this->recordingHops($from, 'https://elsewhere.example/xrpc/createSession');
		$asked = [];
		$this->client->method('request')->willReturnCallback(
			static function (string $method, string $url, array $options) use ($answer, &$asked): IResponse {
				$asked[] = $url;

				return $answer($url, $options);
			}
		);

		try {
			$this->service()->doRequest('post', $from, ['body' => '{"password":"p"}']);
			$this->fail('a 307 took the body to another origin');
		} catch (RequestServerException $e) {
			$this->assertSame([$from], $asked);
		}
	}

	public function testAStreamOpenedForOneOriginRefusesARedirectToAnother(): void {
		$from = 'https://peertube.example/hls/1/seg.ts';
		$answer = $this->recordingHops($from, 'https://elsewhere.example/r');
		$this->client->method('get')->willReturnCallback(
			static fn (string $url, array $options): IResponse => $answer($url, $options)
		);

		$this->expectException(RequestServerException::class);

		$this->service()->openStream($from, sameOrigin: true);
	}

	/**
	 * A fetched document is stored under the URL it was asked for, and that
	 * URL's host is who vouches for it. An answer that came from another
	 * host by way of a redirect is not that host's to give.
	 */
	public function testAnObjectRedirectedToAnotherHostIsRefused(): void {
		$id = 'https://victim.example/out?u=https://evil.example/actor';
		$answer = $this->recordingHops($id, 'https://evil.example/actor');
		$this->client->method('request')->willReturnCallback(
			static fn (string $method, string $url, array $options): IResponse => $answer($url, $options)
		);

		$this->expectException(RequestServerException::class);

		$this->service()->retrieveObject($id);
	}

	public function testAnObjectRedirectedWithinItsHostIsFetched(): void {
		$id = 'http://victim.example/users/bob';
		$answer = $this->recordingHops($id, 'https://victim.example/users/bob');
		$this->client->method('request')->willReturnCallback(
			static fn (string $method, string $url, array $options): IResponse => $answer($url, $options)
		);

		$this->assertSame('victim.example', $this->service()->retrieveObject($id)['_host']);
	}
}
