<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\AP;
use OCA\Social\Db\ActorsRequest;
use OCA\Social\Db\CacheActorsRequest;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Exceptions\CacheActorDoesNotExistException;
use OCA\Social\Exceptions\StreamNotFoundException;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Security\AsyncRequestSigner;
use OCA\Social\Security\RemoteAddress;
use OCA\Social\Service\CacheActorService;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\CurlService;
use OCA\Social\Service\FediverseService;
use OCA\Social\Service\HashtagService;
use OCA\Social\Service\HttpSignatureService;
use OCA\Social\Service\SearchService;
use OCA\Social\Service\SearchUrlDocument;
use OCA\Social\Service\SignatureService;
use OCA\Social\Tests\Model\TActivityPubMocks;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

require_once __DIR__ . '/../Model/TActivityPubMocks.php';

/** Count real CurlService calls at the OCP HTTP transport boundary. No peer is contacted. */
class ColdUrlSearchTest extends TestCase {
	use TActivityPubMocks;

	private const AUTHOR = 'https://remote.example/users/bob';
	private const POST = 'https://remote.example/notes/1';
	private const ALIAS = 'https://remote.example/w/short';
	/** @var list<string> */
	private array $requests = [];

	protected function setUp(): void {
		$this->installActivityPub();
		\OC::$server->register(IURLGenerator::class, $this->createStub(IURLGenerator::class));
		RemoteAddress::resolveWith(static fn (): array => ['93.184.216.34']);
	}

	protected function tearDown(): void {
		RemoteAddress::resolveWith(null);
		AP::set(null);
		\OC::$server->reset();
	}

	/** @param array<string, array{body: array, type: string, status?: int, retryAfter?: string}> $documents */
	private function service(array $documents, bool $coldAuthor = false, bool $visible = true): SearchService {
		$config = $this->createStub(ConfigService::class);
		$config->method('getAppValue')->willReturn('10');
		$config->method('requestOptions')->willReturn(['timeout' => 10, 'nextcloud' => ['allow_local_address' => false]]);
		$config->method('activityPubHeaders')->willReturn([]);
		$config->method('getCloudHost')->willReturn('cloud.example');
		$fediverse = $this->createStub(FediverseService::class);
		$fediverse->method('authorized')->willReturn(true);
		$signature = $this->createStub(HttpSignatureService::class);
		$signature->method('signFetch')->willReturn(['Signature' => 'fixture-signature']);
		$client = $this->createStub(IClient::class);
		$client->method('request')->willReturnCallback(function (string $method, string $url, array $options) use ($documents): IResponse {
			$this->requests[] = $url;
			$this->assertSame('get', $method);
			$this->assertSame('application/activity+json', $options['headers']['Accept']);
			$this->assertSame('fixture-signature', $options['headers']['Signature']);
			$this->assertFalse($options['allow_redirects']);
			$this->assertArrayHasKey(CURLOPT_RESOLVE, $options['curl']);
			$this->assertArrayHasKey($url, $documents);
			$fixture = $documents[$url];
			$response = $this->createStub(IResponse::class);
			$response->method('getStatusCode')->willReturn($fixture['status'] ?? 200);
			$response->method('getHeader')->willReturnCallback(static fn (string $name): string => match (strtolower($name)) {
				'content-type' => $fixture['type'],
				'retry-after' => $fixture['retryAfter'] ?? '',
				default => '',
			});
			$response->method('getBody')->willReturnCallback(static function () use ($fixture) {
				$stream = fopen('php://memory', 'r+');
				fwrite($stream, json_encode($fixture['body']));
				rewind($stream);

				return $stream;
			});

			return $response;
		});
		$clientService = $this->createStub(IClientService::class);
		$clientService->method('newClient')->willReturn($client);
		$curl = new CurlService($config, $fediverse, $clientService, $signature, new NullLogger(), $this->createStub(AsyncRequestSigner::class));
		$cache = $this->createStub(CacheActorsRequest::class);
		$author = new Person();
		$author->setId(self::AUTHOR);
		$author->setPreferredUsername('bob');
		$cache->method('getFromId')->willReturnCallback(static function (string $id) use ($author, $coldAuthor): Person {
			if (!$coldAuthor && $id === self::AUTHOR) {
				return $author;
			}

			throw new CacheActorDoesNotExistException();
		});
		$actors = new CacheActorService($this->createStub(ActorsRequest::class), $cache, $curl, $config, new NullLogger());
		$stream = $this->createStub(StreamRequest::class);
		$stored = new Note();
		$stored->setId(self::POST);
		$calls = 0;
		$stream->method('getStreamById')->willReturnCallback(function (string $id, bool $asViewer) use (&$calls, $stored, $visible): Note {
			$this->assertTrue($asViewer);
			if ($calls++ === 0 || !$visible) {
				throw new StreamNotFoundException();
			}
			$this->assertSame(self::POST, $id);

			return $stored;
		});
		$localSignature = $this->createStub(SignatureService::class);
		$localSignature->method('isLocalActor')->willReturnCallback(static fn (string $id): bool => str_starts_with($id, 'https://cloud.example/'));

		return new SearchService($actors, $this->createStub(HashtagService::class), $stream, new NullLogger(), $curl, $localSignature);
	}

	private function postDocument(array $overrides = [], string $type = 'application/activity+json'): array {
		return ['body' => array_replace([
			'id' => self::POST, 'type' => 'Note', 'attributedTo' => self::AUTHOR, 'content' => 'hello',
			'to' => ['https://www.w3.org/ns/activitystreams#Public'],
		], $overrides), 'type' => $type];
	}

	private function authorDocument(): array {
		return ['body' => ['id' => self::AUTHOR, 'type' => 'Person', 'preferredUsername' => 'bob'], 'type' => 'application/activity+json'];
	}

	public static function coldFixtures(): array {
		return [
			'direct, known author' => [false, false, [self::POST, self::POST], [self::POST]],
			'direct, new author' => [false, true, [self::POST, self::POST, self::AUTHOR], [self::POST, self::AUTHOR]],
			'alias, known author' => [true, false, [self::ALIAS, self::ALIAS, self::POST], [self::ALIAS, self::POST]],
			'alias, new author' => [true, true, [self::ALIAS, self::ALIAS, self::POST, self::AUTHOR], [self::ALIAS, self::POST, self::AUTHOR]],
		];
	}

	#[DataProvider('coldFixtures')]
	public function testColdPostSearchSavesOneTransportRequestWithoutSkippingCanonicalOrAuthorReads(bool $alias, bool $coldAuthor, array $before, array $after): void {
		$url = $alias ? self::ALIAS : self::POST;
		$documents = [self::POST => $this->postDocument(), self::AUTHOR => $this->authorDocument()];
		if ($alias) {
			$documents[self::ALIAS] = $this->postDocument(['url' => [['type' => 'Link', 'href' => self::ALIAS]]]);
		}

		foreach ([null, new SearchUrlDocument($url)] as $scope) {
			$this->requests = [];
			$service = $this->service($documents, $coldAuthor);
			$this->assertSame([], $service->searchUri($url, true, searchDocument: $scope));
			$this->assertSame(self::POST, $service->resolveStatus($url, true, $scope)?->getId());
			$this->assertSame($scope === null ? $before : $after, $this->requests);
		}
	}

	public function testRawDocumentCannotBypassViewerVisibility(): void {
		$service = $this->service([self::POST => $this->postDocument()], visible: false);
		$scope = new SearchUrlDocument(self::POST);
		$this->assertSame([], $service->searchUri(self::POST, true, searchDocument: $scope));
		$this->assertNull($service->resolveStatus(self::POST, true, $scope));
		$this->assertSame([self::POST], $this->requests);
	}

	public function testPlainJsonAndForgedAliasAreStillRefused(): void {
		foreach ([
			$this->postDocument([], 'application/json'),
			$this->postDocument(['id' => 'https://other.example/notes/1', 'url' => self::POST]),
			$this->postDocument(['id' => 'https://cloud.example/notes/1', 'url' => self::POST]),
		] as $document) {
			$this->requests = [];
			$service = $this->service([self::POST => $document]);
			$scope = new SearchUrlDocument(self::POST);
			$this->assertSame([], $service->searchUri(self::POST, true, searchDocument: $scope));
			$this->assertNull($service->resolveStatus(self::POST, true, $scope));
			$this->assertSame([self::POST], $this->requests);
		}
	}

	public function testAliasCannotUseItsOwnDocumentToValidateTheClaimedCanonicalId(): void {
		$service = $this->service([
			self::ALIAS => $this->postDocument(['url' => self::ALIAS]),
			self::POST => $this->postDocument(['id' => 'https://remote.example/notes/unrelated']),
		]);
		$scope = new SearchUrlDocument(self::ALIAS);
		$this->assertSame([], $service->searchUri(self::ALIAS, true, searchDocument: $scope));
		$this->assertNull($service->resolveStatus(self::ALIAS, true, $scope));
		$this->assertSame([self::ALIAS, self::POST], $this->requests);
	}

	public function testColdActorUrlStillFindsItsAccountWithoutBecomingAPost(): void {
		$service = $this->service([self::AUTHOR => $this->authorDocument()], true);
		$scope = new SearchUrlDocument(self::AUTHOR);
		$accounts = $service->searchUri(self::AUTHOR, true, searchDocument: $scope);
		$this->assertCount(1, $accounts);
		$this->assertSame(self::AUTHOR, $accounts[0]->getId());
		$this->assertNull($service->resolveStatus(self::AUTHOR, true, $scope));
		$this->assertSame([self::AUTHOR], $this->requests);
	}

	public function testSeparateSearchesNeverShareRawDocuments(): void {
		foreach (range(1, 2) as $unused) {
			$service = $this->service([self::POST => $this->postDocument()]);
			$scope = new SearchUrlDocument(self::POST);
			$this->assertSame([], $service->searchUri(self::POST, true, searchDocument: $scope));
			$this->assertSame(self::POST, $service->resolveStatus(self::POST, true, $scope)?->getId());
		}
		$this->assertSame([self::POST, self::POST], $this->requests);
	}

	public function testFailedFetchIsNotMemoized(): void {
		$service = $this->service([self::POST => ['body' => [], 'type' => 'application/activity+json', 'status' => 404]]);
		$scope = new SearchUrlDocument(self::POST);
		$this->assertSame([], $service->searchUri(self::POST, true, searchDocument: $scope));
		$this->assertNull($service->resolveStatus(self::POST, true, $scope));
		$this->assertSame([self::POST, self::POST], $this->requests);
	}

	public static function backoffResponses(): array {
		return [
			'rate limited, no header' => [429, ''],
			'rate limited, backoff specified' => [429, '120'],
			'unavailable, backoff specified' => [503, '120'],
		];
	}

	#[DataProvider('backoffResponses')]
	public function testPeerBackoffIsNotImmediatelyRetriedByThePostResolver(int $status, string $retryAfter): void {
		$document = ['body' => [], 'type' => 'application/activity+json', 'status' => $status, 'retryAfter' => $retryAfter];
		foreach ([null, new SearchUrlDocument(self::POST)] as $scope) {
			$this->requests = [];
			$service = $this->service([self::POST => $document]);
			$this->assertSame([], $service->searchUri(self::POST, true, searchDocument: $scope));
			$this->assertNull($service->resolveStatus(self::POST, true, $scope));
			$this->assertSame($scope === null ? [self::POST, self::POST] : [self::POST], $this->requests);
		}
	}

	public function testPeerBackoffDoesNotPreventTheNextExplicitSearchFromFetching(): void {
		$service = $this->service([self::POST => ['body' => [], 'type' => 'application/activity+json', 'status' => 429]]);
		$scope = new SearchUrlDocument(self::POST);
		$this->assertSame([], $service->searchUri(self::POST, true, searchDocument: $scope));
		$this->assertNull($service->resolveStatus(self::POST, true, $scope));
		$nextSearch = $this->service([self::POST => $this->postDocument()]);
		$this->assertSame(self::POST, $nextSearch->resolveStatus(self::POST, true, new SearchUrlDocument(self::POST))?->getId());
		$this->assertSame([self::POST, self::POST], $this->requests);
	}

	public function testPrivateAddressIsRejectedBeforeTransport(): void {
		RemoteAddress::resolveWith(static fn (): array => ['10.0.0.5']);
		$service = $this->service([self::POST => $this->postDocument()]);
		$scope = new SearchUrlDocument(self::POST);
		$this->assertSame([], $service->searchUri(self::POST, true, searchDocument: $scope));
		$this->assertNull($service->resolveStatus(self::POST, true, $scope));
		$this->assertSame([], $this->requests);
	}
}
