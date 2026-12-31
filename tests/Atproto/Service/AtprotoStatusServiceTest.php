<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Atproto\Service;

use OCA\Social\Atproto\AppView\AppViewClient;
use OCA\Social\Atproto\Firehose\EventService;
use OCA\Social\Atproto\Firehose\FirehoseDaemon;
use OCA\Social\Atproto\Identity\IdentityService;
use OCA\Social\Atproto\Identity\InstanceKeyService;
use OCA\Social\Atproto\Identity\KeySealService;
use OCA\Social\Atproto\Model\Identity;
use OCA\Social\Atproto\Model\StoredRecord;
use OCA\Social\Atproto\Protocol\Cid;
use OCA\Social\Atproto\Service\AtprotoConfig;
use OCA\Social\Atproto\Service\AtprotoStatusService;
use OCA\Social\Db\ActorsRequest;
use OCA\Social\Db\AtprotoRepoRequest;
use OCA\Social\Exceptions\AtprotoIdentityNotFoundException;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\CurlService;
use OCA\Social\Service\DurableCache;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class AtprotoStatusServiceTest extends TestCase {
	/** @var array<string, string> what each relay answers about this server */
	private array $relayAnswers = [];
	/** @var array<string, string> what each relay answers about the selected repository */
	private array $repoAnswers = [];
	/** how many keys do not open with the instance secret */
	private int $sealedKeys = 0;
	/** what /xrpc/_health answers, '' for a page of the web server */
	private string $health = '';
	private bool $daemonRunning = true;
	private string $handleFailure = '';
	private int $handleStatus = 404;
	/** @var array<string, string> what the address of an account answers with 404 */
	private array $handleAnswers = [];
	/** @var list<string> the accounts here */
	private array $accounts = [];
	/** @var array<string, Identity> account → its identity */
	private array $identities = [];
	/** @var list<string> handles somebody has already */
	private array $taken = [];
	/** what the web server answers a WebSocket handshake it does not upgrade */
	private int $firehoseStatus = 426;

	private function l10n(): IL10N {
		$l10n = $this->createStub(IL10N::class);
		$l10n->method('getLanguageCode')->willReturn('en');
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));
		$l10n->method('n')->willReturnCallback(static fn (string $singular, string $plural, int $count, array $parameters = []): string => vsprintf(str_replace('%n', (string)$count, $count === 1 ? $singular : $plural), $parameters));

		return $l10n;
	}

	private function service(array $relays, bool $firehoseUpgraded = false, bool $oauthReachable = false, bool $oauthMissingRefreshGrant = false, ?Identity $identity = null, string $pdsEndpoint = 'https://social.example', array $configValues = [], bool $enabled = true, ?DurableCache $cache = null): AtprotoStatusService {
		$config = $this->createMock(AtprotoConfig::class);
		$config->method('isEnabled')->willReturn($enabled);
		$config->method('pdsEndpoint')->willReturn($pdsEndpoint);
		$config->method('handleHost')->willReturn('social.example');
		$config->method('relays')->willReturn($relays);
		$relayHost = (string)parse_url($pdsEndpoint, PHP_URL_HOST);
		$curl = $this->createMock(CurlService::class);
		$curl->method('doWebSocketHandshake')->willReturnCallback(function (string $url, &$status) use ($firehoseUpgraded): bool {
			$status = $firehoseUpgraded ? 101 : $this->firehoseStatus;

			return $firehoseUpgraded;
		});
		$curl->method('doRequest')->willReturnCallback(function (string $verb, string $url, array $options, &$contentType, &$status) use ($oauthReachable, $oauthMissingRefreshGrant, $pdsEndpoint, $relayHost): string {
			if (str_ends_with($url, '/.well-known/atproto-did')) {
				$answer = $this->handleAnswers[(string)parse_url($url, PHP_URL_HOST)] ?? null;
				if ($answer !== null) {
					$status = 404;

					return $answer;
				}
				if ($this->handleFailure !== '') {
					throw new \RuntimeException($this->handleFailure);
				}
				$status = $this->handleStatus;

				return '';
			}
			if (str_ends_with($url, '/.well-known/oauth-protected-resource')) {
				if (!$oauthReachable) {
					$status = 404;
					return '';
				}
				$status = 200;
				$contentType = 'application/json; charset=utf-8';

				return json_encode(['resource' => $pdsEndpoint, 'authorization_servers' => [$pdsEndpoint]]);
			}
			if (str_ends_with($url, '/.well-known/oauth-authorization-server')) {
				if (!$oauthReachable) {
					$status = 404;
					return '';
				}
				$status = 200;
				$contentType = 'application/json';

				$metadata = [
					'issuer' => $pdsEndpoint,
					'pushed_authorization_request_endpoint' => $pdsEndpoint . '/oauth/par',
					'authorization_endpoint' => $pdsEndpoint . '/oauth/authorize',
					'token_endpoint' => $pdsEndpoint . '/oauth/token',
					'require_pushed_authorization_requests' => true,
					'authorization_response_iss_parameter_supported' => true,
					'client_id_metadata_document_supported' => true,
					'dpop_signing_alg_values_supported' => ['ES256'],
					'response_types_supported' => ['code'],
					'grant_types_supported' => $oauthMissingRefreshGrant ? ['authorization_code'] : ['authorization_code', 'refresh_token'],
					'code_challenge_methods_supported' => ['S256'],
					'token_endpoint_auth_methods_supported' => ['none', 'private_key_jwt'],
					'token_endpoint_auth_signing_alg_values_supported' => ['ES256'],
					'scopes_supported' => ['atproto'],
				];

				return json_encode($metadata);
			}
			if ($this->health !== '' && str_ends_with($url, '/xrpc/_health')) {
				$status = 200;

				return $this->health;
			}
			if (str_ends_with($url, '/xrpc/com.atproto.sync.subscribeRepos')) {
				$status = 426;

				return '';
			}
			foreach ($this->relayAnswers as $relay => $answer) {
				if (str_starts_with($url, $relay . '/xrpc/com.atproto.sync.getHostStatus?hostname=' . rawurlencode($relayHost))) {
					$status = str_contains($answer, 'HostNotFound') ? 400 : 200;

					return $answer;
				}
			}
			foreach ($this->repoAnswers as $relay => $answer) {
				if (str_starts_with($url, $relay . '/xrpc/com.atproto.sync.getRepoStatus?did=')) {
					$status = str_contains($answer, 'RepoNotFound') ? 400 : 200;

					return $answer;
				}
			}
			$status = 404;

			return '';
		});
		$daemon = $this->createMock(FirehoseDaemon::class);
		$daemon->method('status')->willReturnCallback(fn (): array => ['running' => $this->daemonRunning]);

		$keySeals = $this->createMock(KeySealService::class);
		$keySeals->method('countSealed')->willReturnCallback(fn (): int => $this->sealedKeys);
		$identities = $this->createMock(IdentityService::class);
		$identities->method('latestActive')->willReturn($identity);
		$identities->method('getAll')->willReturn($identity === null ? [] : [$identity]);
		$identities->method('getByActorId')->willReturnCallback(fn (string $id): Identity => $this->identities[$id] ?? throw new AtprotoIdentityNotFoundException());
		$identities->method('handleTaken')->willReturnCallback(fn (string $handle): bool => in_array($handle, $this->taken, true));

		$configService = $this->createMock(ConfigService::class);
		$configService->method('getAppValue')->willReturnCallback(static fn (string $key): string => $configValues[$key] ?? '0');

		$actors = $this->createMock(ActorsRequest::class);
		$actors->method('getPage')->willReturnCallback(fn (int $limit): array => array_map(static function (string $name): Person {
			$person = new Person();
			$person->setPreferredUsername($name)->setId($name);

			return $person;
		}, array_slice($this->accounts, 0, $limit)));

		return new AtprotoStatusService($config, $configService, $identities, $this->createMock(InstanceKeyService::class), $this->createMock(EventService::class), $daemon, $this->createMock(AtprotoRepoRequest::class), $curl, $this->createMock(IConfig::class), $cache ?? $this->createMock(DurableCache::class), $this->createMock(ITimeFactory::class), $this->l10n(), null, null, null, $keySeals, actors: $actors);
	}

	public function testAdminStatusShowsAutomaticRelayCrawlTimesAndResults(): void {
		$status = $this->service([], configValues: [
			ConfigService::ATPROTO_CRAWL_ATTEMPTED => '100',
			ConfigService::ATPROTO_CRAWL_ACCEPTED => '90',
			ConfigService::ATPROTO_CRAWL_RESULTS => '{"https://bsky.network":"ok"}',
		])->current()['status']['relay_crawl'];

		self::assertSame(['attempted_at' => 100, 'accepted_at' => 90, 'results' => ['https://bsky.network' => 'ok']], $status);
	}

	/** The details are translated, so a cached answer only serves its own language. */
	public function testChecksCachedInAnotherLanguageAreRunAgain(): void {
		$cached = [['id' => 'https', 'state' => 'ok', 'detail' => 'cached']];
		$buffer = ['language' => 'en', 'checks' => $cached];
		$cache = $this->createStub(DurableCache::class);
		$cache->method('getBuffer')->willReturnCallback(static function () use (&$buffer): array {
			return $buffer;
		});
		$service = $this->service([], cache: $cache);

		$this->assertSame($cached, $service->checks());
		$buffer['language'] = 'de';
		$this->assertNotSame($cached, $service->checks());
		$buffer = $cached;
		$this->assertNotSame($cached, $service->checks(), 'cached before the language was kept');
	}

	private function keysCheck(): array {
		foreach ($this->service([])->checks(true) as $check) {
			if ($check['id'] === 'keys') {
				return $check;
			}
		}
		$this->fail('no keys check');
	}

	public function testKeysThatNoLongerOpenAreAnErrorThatNamesTheCommand(): void {
		$this->assertSame(['id' => 'keys', 'state' => 'ok', 'detail' => ''], $this->keysCheck());

		$this->sealedKeys = 3;
		$check = $this->keysCheck();
		$this->assertSame('error', $check['state']);
		$this->assertSame('3 keys cannot be read, because the secret in config.php has changed. Run occ social:atproto:keys:reseal with the old secret in OC_OLD_SECRET.', $check['detail']);
	}

	private function relayCheck(array $relays, string $pdsEndpoint = 'https://social.example'): array {
		foreach ($this->service($relays, pdsEndpoint: $pdsEndpoint)->checks(true) as $check) {
			if ($check['id'] === 'relay_host') {
				return $check;
			}
		}
		$this->fail('no relay check');
	}

	public function testARelayThatCarriesThisServerSaysHowMany(): void {
		$this->relayAnswers['https://bsky.network'] = '{"hostname":"social.example","accountCount":42,"seq":7,"status":"active"}';

		$this->assertSame(['id' => 'relay_host', 'state' => 'ok', 'detail' => 'bsky.network: active, 42 accounts.'], $this->relayCheck(['https://bsky.network']));
	}

	public function testAThrottlingOrUnawareRelayIsAWarningWithWhatToDo(): void {
		$this->relayAnswers['https://bsky.network'] = '{"hostname":"social.example","accountCount":100,"status":"throttled"}';
		$this->relayAnswers['https://relay.example'] = '{"error":"HostNotFound","message":"host not found"}';

		$check = $this->relayCheck(['https://bsky.network', 'https://relay.example']);

		$this->assertSame('warning', $check['state'], 'never an error: the switch does not wait for a relay');
		$this->assertSame('bsky.network limits this server to 100 accounts. Ask the relay operator for a higher limit. relay.example cannot reach this server, because social.example is a local or reserved hostname. Bluesky needs a public domain name with HTTPS.', $check['detail']);
	}

	public function testPrivatePdsAddressExplainsWhyRelayCrawlingCannotWork(): void {
		$this->relayAnswers['https://bsky.network'] = '{"error":"HostNotFound","message":"host not found"}';

		$check = $this->relayCheck(['https://bsky.network'], 'http://192.168.178.110');

		$this->assertSame('warning', $check['state']);
		$this->assertSame('bsky.network cannot reach this server, because 192.168.178.110 is a private or reserved IP address. Bluesky needs a public domain name with HTTPS.', $check['detail']);
	}

	/**
	 * Switched off, the server offers neither the sign-in documents nor the
	 * stream, and answers only its health under /xrpc/: none of that is a
	 * failure of the web server, and Re-check must not say it is.
	 */
	public function testSwitchedOffOnlyWhatCanBeJudgedIsJudged(): void {
		$this->health = '{"version":"aloha-social/1.0.0"}';
		$checks = array_column($this->service([], enabled: false)->checks(true), null, 'id');
		$this->assertSame('ok', $checks['xrpc_root']['state']);
		$this->assertSame('waiting', $checks['oauth_discovery']['state']);
		$this->assertSame('waiting', $checks['firehose']['state']);
		$this->assertStringContainsString('when you switch Bluesky on', $checks['firehose']['detail']);

		$this->health = '';
		$checks = array_column($this->service([], enabled: false)->checks(true), null, 'id');
		$this->assertSame('error', $checks['xrpc_root']['state'], 'a missing rule still shows');
	}

	public function testNoRelayIsAWarning(): void {
		$this->assertSame('warning', $this->relayCheck([])['state']);
	}

	public function testRelayRepoCheckConfirmsThatAnAccountRepositoryIsIndexed(): void {
		$identity = new Identity(1, 'https://social.example/users/alice', 'did:plc:ewvi7nxzyoun6zhxrhs64oiz', 'alice.social.example', '', '', '', Identity::STATE_ACTIVE, '', 0);
		$this->repoAnswers['https://bsky.network'] = json_encode(['did' => $identity->did, 'active' => true, 'rev' => '3kznmn7xqxl22']);

		$check = array_column($this->service(['https://bsky.network'], identity: $identity)->checks(true), null, 'id')['relay_repo'];

		$this->assertSame(['id' => 'relay_repo', 'state' => 'ok', 'detail' => 'bsky.network: repository active, revision 3kznmn7xqxl22.'], $check);
	}

	public function testRelayRepoCheckWarnsUntilTheRepositoryIsSynchronized(): void {
		$identity = new Identity(1, 'https://social.example/users/alice', 'did:plc:ewvi7nxzyoun6zhxrhs64oiz', 'alice.social.example', '', '', '', Identity::STATE_ACTIVE, '', 0);
		$this->repoAnswers['https://bsky.network'] = '{"error":"RepoNotFound","message":"repo not found"}';

		$check = array_column($this->service(['https://bsky.network'], identity: $identity)->checks(true), null, 'id')['relay_repo'];

		$this->assertSame('warning', $check['state']);
		$this->assertSame('bsky.network has not read the account alice.social.example yet. This is normal until the account writes its next public post.', $check['detail']);
	}

	public function testHttp426BlocksEnablingThePdsUntilTheFirehoseWebsocketIsProxied(): void {
		$firehose = array_values(array_filter($this->service([])->checks(true), static fn (array $check): bool => $check['id'] === 'firehose'))[0];

		$this->assertSame('error', $firehose['state']);
		$this->assertStringContainsString('not as a WebSocket connection', $firehose['detail']);
	}

	/** One cause is not reported as two: the web server is not blamed for a service that is not there. */
	public function testAFirehoseWithoutItsServiceNamesTheService(): void {
		$this->daemonRunning = false;
		$this->firehoseStatus = 503;
		$checks = array_column($this->service([])->checks(true), null, 'id');

		$this->assertSame('error', $checks['daemon']['state']);
		$this->assertSame('error', $checks['firehose']['state']);
		$this->assertStringContainsString('Start the service first', $checks['firehose']['detail']);

		$this->daemonRunning = true;
		$firehose = array_column($this->service([])->checks(true), null, 'id')['firehose'];
		$this->assertStringContainsString('does not reach it (HTTP 503)', $firehose['detail']);
	}

	public function testWhatHasNothingToJudgeYetIsWaitingAndHoldsNothingUp(): void {
		$checks = array_column($this->service(['https://bsky.network'])->checks(true), null, 'id');
		foreach (['relay_repo', 'did_resolution', 'appview_profile', 'appview_post'] as $id) {
			$this->assertSame('waiting', $checks[$id]['state'], $id);
		}
		$this->assertSame('warning', $checks['handle_host']['state'], 'a missing certificate has to be prepared for');
		$this->assertStringContainsString('*.social.example', $checks['handle_host']['detail']);
	}

	/** @return iterable<string, array{string, int, string}> */
	public static function handleFailures(): iterable {
		yield 'certificate' => ['cURL error 60: SSL: no alternative certificate subject name matches', 0, 'certificate of this server is not valid for alice.social.example'];
		yield 'dns' => ['host does not resolve to a public address: alice.social.example', 0, 'no public DNS record for alice.social.example'];
		yield 'rule' => ['', 404, 'answers with HTTP 404'];
	}

	#[DataProvider('handleFailures')]
	public function testAFailingHandleNamesItsCause(string $failure, int $status, string $expected): void {
		$this->handleFailure = $failure;
		$this->handleStatus = $status;
		$identity = new Identity(1, 'https://social.example/users/alice', 'did:plc:ewvi7nxzyoun6zhxrhs64oiz', 'alice.social.example', '', '', '', Identity::STATE_ACTIVE, '', 0);
		$check = array_column($this->service([], identity: $identity)->checks(true), null, 'id')['handle_host'];

		$this->assertSame('error', $check['state']);
		$this->assertStringContainsString($expected, $check['detail']);
	}

	/** The certificate command lists the names this server gives, also while Bluesky is off. */
	public function testTheCertificateListsTheNamesThisServerGives(): void {
		$this->accounts = ['alice', 'bob', 'carol'];
		$this->identities['alice'] = new Identity(1, 'alice', 'did:plc:alice', 'alice.example.net', '', '', '', Identity::STATE_ACTIVE, '', 0, 'alice-1.social.example', 'alice.example.net');
		$this->taken = ['bob.social.example'];

		$handles = $this->service([], enabled: false)->current()['status']['install']['handles'];

		$this->assertSame('alice-1.social.example', $handles[0], 'not the name on a domain of her own');
		$this->assertNotSame('bob.social.example', $handles[1], 'somebody has it');
		$this->assertStringEndsWith('.social.example', $handles[1]);
		$this->assertSame('carol.social.example', $handles[2]);
	}

	/** A missing certificate shows before anybody is on Bluesky, and names the accounts it is missing for. */
	public function testTheAddressOfEveryAccountIsTestedBeforeSwitchingOn(): void {
		$this->accounts = ['alice', 'bob', 'carol'];
		$off = 'Bluesky is not enabled on this server';
		$check = fn (): array => array_column($this->service([], enabled: false)->checks(true), null, 'id')['handle_host'];

		$this->handleAnswers = ['alice.social.example' => $off, 'bob.social.example' => $off, 'carol.social.example' => $off];
		$this->assertSame(['id' => 'handle_host', 'state' => 'ok', 'detail' => ''], $check());

		$this->handleFailure = 'cURL error 60: SSL: no alternative certificate subject name matches';
		$this->handleAnswers = ['alice.social.example' => $off];
		$this->assertSame('warning', $check()['state'], 'the accounts that work may go to Bluesky');
		$this->assertStringContainsString('not valid for bob.social.example', $check()['detail']);
		$this->assertStringContainsString('The same goes for: carol.social.example.', $check()['detail']);

		$this->handleAnswers = [];
		$this->assertSame('error', $check()['state']);
	}

	public function testOnlyAFewAccountsAreListedForACertificate(): void {
		$this->accounts = array_map(static fn (int $i): string => 'user' . $i, range(1, 21));
		$service = $this->service([]);
		$this->assertSame([], $service->current()['status']['install']['handles']);
		$this->assertStringNotContainsString('cannot be tested', array_column($service->checks(true), null, 'id')['handle_host']['detail']);

		$this->accounts = ['alice'];
		$this->assertSame(['alice.social.example'], $this->service([])->current()['status']['install']['handles']);
	}

	public function testTheCardIsToldWhereNextcloudIsInstalled(): void {
		$this->assertSame(\OC::$SERVERROOT, $this->service([])->current()['status']['install']['path']);
	}

	public function testAValidFirehoseWebsocketUpgradeIsHealthy(): void {
		$firehose = array_values(array_filter($this->service([], true)->checks(true), static fn (array $check): bool => $check['id'] === 'firehose'))[0];

		$this->assertSame(['id' => 'firehose', 'state' => 'ok', 'detail' => ''], $firehose);
	}

	public function testPublicOAuthDiscoveryAdvertisesTheBlueskyLoginFlow(): void {
		$checks = array_column($this->service([], false, true)->checks(true), null, 'id');

		$this->assertSame(['id' => 'oauth_discovery', 'state' => 'ok', 'detail' => ''], $checks['oauth_discovery']);
	}

	public function testMissingPublicOAuthDiscoveryBlocksPdsReadiness(): void {
		$checks = array_column($this->service([])->checks(true), null, 'id');

		$this->assertSame('error', $checks['oauth_discovery']['state']);
		$this->assertStringContainsString('oauth-protected-resource', $checks['oauth_discovery']['detail']);
	}

	public function testAuthorizationMetadataWithoutRefreshTokensIsNotReady(): void {
		$checks = array_column($this->service([], false, true, true)->checks(true), null, 'id');

		$this->assertSame('error', $checks['oauth_discovery']['state']);
		$this->assertStringContainsString('oauth-authorization-server does not give a correct answer', $checks['oauth_discovery']['detail']);
	}

	public function testPublicDidProfileAndPostVisibilityAreChecked(): void {
		$identity = new Identity(1, 'https://social.example/users/alice', 'did:plc:ewvi7nxzyoun6zhxrhs64oiz', 'alice.social.example', '', '', '', Identity::STATE_ACTIVE, '', 0);
		$identities = $this->createMock(IdentityService::class);
		$identities->method('latestActive')->willReturn($identity);
		$record = new StoredRecord($identity->did, 'app.bsky.feed.post', '3kabc', Cid::parse('bafyreie5737gdxlw5i64vzichcalba3z2v5n6icifvx5xytvske7mr3hpm'), '', '1', 1);
		$records = $this->createMock(AtprotoRepoRequest::class);
		$records->method('latestActivePost')->willReturn($record);
		$config = $this->createMock(AtprotoConfig::class);
		$config->method('isEnabled')->willReturn(true);
		$config->method('pdsEndpoint')->willReturn('https://social.example');
		$config->method('handleHost')->willReturn('social.example');
		$config->method('plcDirectory')->willReturn('https://plc.directory');
		$config->method('relays')->willReturn([]);
		$curl = $this->createMock(CurlService::class);
		$curl->method('doRequest')->willReturnCallback(static function (string $verb, string $url, array $options, &$contentType, &$status): string {
			$status = 200;
			if ($url === 'https://plc.directory/' . rawurlencode('did:plc:ewvi7nxzyoun6zhxrhs64oiz')) {
				return json_encode(['id' => 'did:plc:ewvi7nxzyoun6zhxrhs64oiz', 'service' => [['id' => '#atproto_pds', 'serviceEndpoint' => 'https://social.example']]]);
			}
			$status = 404;

			return '';
		});
		$appView = $this->createMock(AppViewClient::class);
		$appView->expects($this->exactly(2))->method('query')->willReturnCallback(static function (string $method, array $params): array {
			if ($method === 'app.bsky.actor.getProfile') {
				return ['did' => $params['actor']];
			}
			return ['thread' => ['post' => ['uri' => $params['uri']]]];
		});
		$daemon = $this->createMock(FirehoseDaemon::class);
		$daemon->method('status')->willReturn(['running' => true]);
		$status = new AtprotoStatusService($config, $this->createMock(ConfigService::class), $identities, $this->createMock(InstanceKeyService::class), $this->createMock(EventService::class), $daemon, $records, $curl, $this->createMock(IConfig::class), $this->createMock(DurableCache::class), $this->createMock(ITimeFactory::class), $this->l10n(), null, null, null, null, $appView);
		$checks = array_column($status->checks(true), null, 'id');

		$this->assertSame('ok', $checks['did_resolution']['state']);
		$this->assertSame('ok', $checks['appview_profile']['state']);
		$this->assertSame('ok', $checks['appview_post']['state']);
	}
}
