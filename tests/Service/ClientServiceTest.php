<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use Exception;
use OCA\Social\Db\ClientAuthRequest;
use OCA\Social\Db\ClientRequest;
use OCA\Social\Exceptions\ClientException;
use OCA\Social\Exceptions\ClientNotFoundException;
use OCA\Social\Exceptions\InvalidGrantException;
use OCA\Social\Model\Client\SocialClient;
use OCA\Social\Security\SecretHasher;
use OCA\Social\Service\ClientService;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\EnabledUserService;
use OCA\Social\Service\PushSubscriptionService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class ClientServiceTest extends TestCase {
	private ClientRequest|MockObject $clientRequest;
	private ClientAuthRequest|MockObject $clientAuthRequest;
	private ClientService $service;
	private ConfigService $configService;
	private PushSubscriptionService|MockObject $pushSubscriptions;
	private \OCA\Social\Db\DeviceAuthorizationRequest|MockObject $deviceAuthorizations;
	/** What `token_max_days` reads as. */
	private int $maxDays = 365;
	/** What `token_idle_days` reads as. */
	private int $idleDays = 90;
	/** What `refreshed_token_hours` reads as. */
	private int $refreshedHours = 24;
	/** @var string[] the accounts an administrator disabled */
	private array $disabled = [];

	protected function setUp(): void {
		$this->clientRequest = $this->createMock(ClientRequest::class);
		$this->clientAuthRequest = $this->createMock(ClientAuthRequest::class);
		$this->configService = $this->createStub(ConfigService::class);
		$this->pushSubscriptions = $this->createMock(PushSubscriptionService::class);
		$this->deviceAuthorizations = $this->createMock(\OCA\Social\Db\DeviceAuthorizationRequest::class);
		$this->disabled = [];
		$enabledUsers = $this->createStub(EnabledUserService::class);
		$enabledUsers->method('isEnabled')->willReturnCallback(fn (string $userId): bool => !in_array($userId, $this->disabled, true));
		$this->configService->method('getAppValueInt')
			->willReturnCallback(fn (string $key): int => match ($key) {
				ConfigService::SOCIAL_TOKEN_MAX_DAYS => $this->maxDays,
				ConfigService::SOCIAL_TOKEN_IDLE_DAYS => $this->idleDays,
				ConfigService::SOCIAL_REFRESHED_TOKEN_HOURS => $this->refreshedHours,
				default => 0,
			});
		$this->service = new ClientService(
			$this->clientRequest,
			new SecretHasher(),
			$this->clientAuthRequest,
			$this->configService,
			$this->pushSubscriptions,
			$this->deviceAuthorizations,
			new \Psr\Log\NullLogger(),
			$enabledUsers,
		);
	}

	private function registeredClient(): SocialClient {
		$client = new SocialClient();
		$client->setAppName('Tusky');
		$client->setAppRedirectUris(['urn:ietf:wg:oauth:2.0:oob', 'https://app.example/callback']);
		$client->setAppScopes(['read', 'write']);
		// stored the way ClientRequest::saveApp() stores it
		$client->setAppClientSecret((new SecretHasher())->hash('s3cret'));
		$client->setAuthCode('c0de');

		return $client;
	}

	/**
	 * Expired authorizations used to go only when somebody presented one, and
	 * registrations nobody signed in with never went at all.
	 */
	public function testTheSweepTakesExpiredAuthorizationsAndUnusedRegistrations(): void {
		$idle = $this->registeredClient()->setAuthUserId('alice')->setToken('sha256:' . str_repeat('a', 64));
		$this->clientAuthRequest->method('getIdleSince')->willReturn([$idle]);
		$this->clientAuthRequest->expects($this->once())->method('deprecate')
			->with($this->callback(static fn (int $before): bool
				=> abs($before - (time() - 90 * 86400)) <= 5));
		$this->clientAuthRequest->expects($this->once())->method('pruneSpentRefreshTokens');
		$this->pushSubscriptions->expects($this->once())->method('delete')->with('alice', str_repeat('a', 64));
		$this->clientRequest->expects($this->once())->method('deleteNeverAuthorized')
			->with($this->callback(static fn (int $before): bool
				=> abs($before - (time() - ClientService::TIME_UNUSED_APP_TTL)) <= 5))
			->willReturn(3);

		$this->assertSame(3, $this->service->sweep());
	}

	/**
	 * A changed password signs every app out of the account: the
	 * authorizations with their tokens and codes, the device codes it
	 * approved, and the push subscriptions bound to the tokens.
	 */
	public function testRevokingEverythingOfAnAccountTakesTokensDeviceCodesAndPush(): void {
		$this->clientAuthRequest->method('getByUser')->with('alice')
			->willReturn([$this->registeredClient(), $this->registeredClient()]);
		$this->clientAuthRequest->expects($this->once())->method('deleteRelatedId')->with('alice');
		$this->deviceAuthorizations->expects($this->once())->method('deleteByUser')->with('alice');
		$this->pushSubscriptions->expects($this->once())->method('deleteAll')->with('alice');

		$this->assertSame(2, $this->service->revokeAllOf('alice'));
	}

	public function testAPushFailureDoesNotKeepTheTokens(): void {
		$this->clientAuthRequest->method('getByUser')->willReturn([]);
		$this->pushSubscriptions->method('deleteAll')->willThrowException(new Exception('crypto'));
		$this->clientAuthRequest->expects($this->once())->method('deleteRelatedId')->with('alice');

		$this->assertSame(0, $this->service->revokeAllOf('alice'));
	}

	public function testRevokingForNobodyTouchesNothing(): void {
		$this->clientAuthRequest->expects($this->never())->method('deleteRelatedId');
		$this->deviceAuthorizations->expects($this->never())->method('deleteByUser');

		$this->assertSame(0, $this->service->revokeAllOf(''));
	}

	public function testCreateAppGeneratesCredentialsAndSaves(): void {
		$client = $this->registeredClient();
		$this->clientRequest->expects($this->once())
			->method('saveApp')
			->with($this->identicalTo($client));

		$this->service->createApp($client);

		$this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}$/', $client->getAppClientId());
		$this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}$/', $client->getAppClientSecret());
		$this->assertNotSame($client->getAppClientId(), $client->getAppClientSecret());
	}

	public function testCreateAppRequiresAName(): void {
		$client = $this->registeredClient();
		$client->setAppName('');
		$this->clientRequest->expects($this->never())->method('saveApp');

		$this->expectException(ClientException::class);
		$this->expectExceptionMessage('missing client_name');
		$this->service->createApp($client);
	}

	public function testCreateAppRequiresRedirectUris(): void {
		$client = $this->registeredClient();
		$client->setAppRedirectUris([]);
		$this->clientRequest->expects($this->never())->method('saveApp');

		$this->expectException(ClientException::class);
		$this->expectExceptionMessage('missing redirect_uris');
		$this->service->createApp($client);
	}

	/** @return array<string, array{string}> */
	public static function refusedWebsiteProvider(): array {
		return [
			'javascript' => ['javascript:alert(1)'],
			'data' => ['data:text/html,<script>alert(1)</script>'],
			'a custom scheme' => ['tusky://about'],
			'no host' => ['https:///about'],
			'not a url' => ['the best app'],
			'a space inside' => ['https://app.example/a b'],
		];
	}

	#[DataProvider('refusedWebsiteProvider')]
	public function testCreateAppRefusesAWebsiteThatIsNotAWebAddress(string $website): void {
		$client = $this->registeredClient();
		$client->setAppWebsite($website);
		$this->clientRequest->expects($this->never())->method('saveApp');

		$this->expectException(ClientException::class);
		$this->expectExceptionMessage('invalid website');
		$this->service->createApp($client);
	}

	public function testCreateAppTakesAWebAddressOrNoWebsite(): void {
		foreach (['https://tusky.app', 'http://localhost:8080/', ''] as $website) {
			$client = $this->registeredClient();
			$client->setAppWebsite($website);
			$this->service->createApp($client);
		}
		$this->addToAssertionCount(1);
	}

	/** @return array<string, array{string}> */
	public static function acceptableRedirectUriProvider(): array {
		return [
			'out of band' => ['urn:ietf:wg:oauth:2.0:oob'],
			'https' => ['https://app.example/callback'],
			'http, for a client on localhost' => ['http://127.0.0.1:8080/cb'],
			'with a query string' => ['https://elk.example/cb?instance=cloud.example'],
			'a custom scheme' => ['tusky://oauth'],
			'a scheme and nothing else' => ['icecubesapp://'],
			'a reverse-domain scheme' => ['com.example.app://callback'],
			'an IPv6 address' => ['http://[::1]:8080/cb'],
			'an internationalised host' => ['https://bücher.example/cb'],
			'its punycode form' => ['https://xn--bcher-kva.example/cb'],
		];
	}

	#[DataProvider('acceptableRedirectUriProvider')]
	public function testCreateAppAcceptsTheRedirectUrisAClientMayRegister(string $uri): void {
		$client = $this->registeredClient();
		$client->setAppRedirectUris([$uri]);
		$this->clientRequest->expects($this->once())->method('saveApp');

		$this->service->createApp($client);
	}

	/** @return array<string, array{string}> */
	public static function refusedRedirectUriProvider(): array {
		return [
			// a browser runs these in the account's session rather than
			// navigating to them
			'javascript' => ['javascript://%0aalert(1)'],
			'data' => ['data://text/html,<script>alert(1)</script>'],
			'vbscript' => ['vbscript://msgbox'],
			'file' => ['file:///etc/passwd'],
			'a scheme in upper case' => ['HTTPS://app.example/cb'],
			'https with no host' => ['https:///cb'],
			'a host with a space' => ['https://app.example https://other.example/cb'],
			'a host with a semicolon' => ['https://app.example;script-src/cb'],
			'a wildcard host' => ['https://*.example/cb'],
			'a quoted host' => ["https://'unsafe-inline'/cb"],
			'a host over two lines' => ["https://app.example\n.evil.example/cb"],
			'brackets around no address' => ['https://[app.example]/cb'],
			'a relative path' => ['/callback'],
			'not a uri at all' => ['callback'],
			'a urn that is not the out-of-band one' => ['urn:ietf:wg:oauth:2.0:oob:auto'],
			'javascript without the slashes' => ['javascript:alert(1)'],
		];
	}

	#[DataProvider('refusedRedirectUriProvider')]
	public function testCreateAppRefusesARedirectUriABrowserWouldRunOrCannotFollow(string $uri): void {
		$client = $this->registeredClient();
		$client->setAppRedirectUris(['https://app.example/callback', $uri]);
		$this->clientRequest->expects($this->never())->method('saveApp');

		$this->expectException(ClientException::class);
		$this->expectExceptionMessage('invalid redirect_uri');
		$this->service->createApp($client);
	}

	/**
	 * The app registration used to hold the authorization in its own row, so
	 * the second person to sign in with a client signed the first one out.
	 * What is written now is a row of that account's own.
	 */
	private const MOVE_IN_CALLBACK = 'https://new.example/index.php/apps/social/migration/move-in/callback';

	/** What `MoveFinishService::start()` registers at the old server. */
	private function moveInClient(): SocialClient {
		$client = new SocialClient();
		$client->setAppName('Aloha Social at new.example');
		$client->setAppRedirectUris([self::MOVE_IN_CALLBACK]);
		$client->setAppScopes(['write:migration']);

		return $client;
	}

	public function testAnAlohaSocialServerFinishingAMoveMayRegisterForTheMigrationScope(): void {
		$client = $this->moveInClient();
		$this->clientRequest->expects($this->once())->method('saveApp');

		$this->service->createApp($client);

		$this->assertSame(['write:migration'], $client->getAppScopes());
	}

	public static function migrationScopeRegistrations(): array {
		return [
			'beside other scopes' => [['read', 'write:migration'], [self::MOVE_IN_CALLBACK], 'cannot be combined'],
			'with write' => [['write', 'write:migration'], [self::MOVE_IN_CALLBACK], 'cannot be combined'],
			'for an ordinary app' => [['write:migration'], ['https://app.example/callback'], 'move-in callback'],
			'out of band' => [['write:migration'], ['urn:ietf:wg:oauth:2.0:oob'], 'move-in callback'],
			'for a phone app' => [['write:migration'], ['tusky://oauth'], 'move-in callback'],
			'with a second redirect' => [['write:migration'], [self::MOVE_IN_CALLBACK, 'https://app.example/callback'], 'move-in callback'],
			'with a query string' => [['write:migration'], [self::MOVE_IN_CALLBACK . '?x=1'], 'move-in callback'],
		];
	}

	/** @param string[] $scopes @param string[] $redirectUris */
	#[DataProvider('migrationScopeRegistrations')]
	public function testNoOtherRegistrationMayHoldTheMigrationScope(array $scopes, array $redirectUris, string $why): void {
		$client = $this->moveInClient();
		$client->setAppScopes($scopes)->setAppRedirectUris($redirectUris);
		$this->clientRequest->expects($this->never())->method('saveApp');

		$this->expectException(ClientException::class);
		$this->expectExceptionMessage($why);
		$this->service->createApp($client);
	}

	/** The scopes Mastodon defines register, its admin and `profile` scopes included. */
	public function testTheScopesMastodonDefinesAreRegistered(): void {
		$client = $this->registeredClient();
		$client->setAppScopes(['read', 'write', 'follow', 'push', 'admin:read', 'admin:write:reports', 'profile', 'read:statuses']);
		$this->clientRequest->expects($this->once())->method('saveApp');

		$this->service->createApp($client);

		$this->assertSame(['read', 'write', 'follow', 'push', 'admin:read', 'admin:write:reports', 'profile', 'read:statuses'], $client->getAppScopes());
	}

	/**
	 * A client written for a newer Mastodon asks for scopes this server does
	 * not define. It still registers, and keeps only the scopes that mean
	 * something here: what the consent page shows is never text the app chose.
	 */
	public function testUnknownScopesAreDroppedAndDoNotBreakTheRegistration(): void {
		$client = $this->registeredClient();
		$client->setAppScopes(['read', 'write:something-new', 'Approved by your administrator', 'push']);
		$this->clientRequest->expects($this->once())->method('saveApp')
			->with($this->callback(static fn (SocialClient $saved): bool => $saved->getAppScopes() === ['read', 'push']));

		$this->service->createApp($client);

		$this->assertSame(['read', 'push'], $client->getAppScopes());
	}

	/** With no scope left that this server defines, the app gets `read`, as for a blank value. */
	public function testARegistrationWithOnlyUnknownScopesGetsRead(): void {
		$client = $this->registeredClient();
		$client->setAppScopes(['write:something-new']);
		$this->clientRequest->expects($this->once())->method('saveApp');

		$this->service->createApp($client);

		$this->assertSame(['read'], $client->getAppScopes());
	}

	/** @return array<string, array{callable(SocialClient): void, string}> */
	public static function overlongRegistrationProvider(): array {
		return [
			'a name' => [static fn (SocialClient $client) => $client->setAppName(str_repeat('n', ClientService::APP_NAME_LIMIT + 1)), 'Name is too long'],
			'a website' => [static fn (SocialClient $client) => $client->setAppWebsite('https://app.example/' . str_repeat('w', ClientService::APP_WEBSITE_LIMIT)), 'Website is too long'],
			'one redirect URI' => [static fn (SocialClient $client) => $client->setAppRedirectUris(['https://app.example/' . str_repeat('r', ClientService::APP_REDIRECT_URI_LIMIT)]), 'Redirect URI is too long'],
			'many redirect URIs' => [static fn (SocialClient $client) => $client->setAppRedirectUris(array_map(static fn (int $i): string => 'https://app.example/cb' . $i, range(1, 100))), 'Redirect URI is too long'],
		];
	}

	/**
	 * Longer than its column, a registration made the database refuse the
	 * insert and the client got a 500; it is a validation failure, as on
	 * Mastodon.
	 *
	 * @param callable(SocialClient): void $overlong
	 */
	#[DataProvider('overlongRegistrationProvider')]
	public function testAnOverlongRegistrationIsRefused(callable $overlong, string $message): void {
		$client = $this->registeredClient();
		$overlong($client);
		$this->clientRequest->expects($this->never())->method('saveApp');

		$this->expectException(ClientException::class);
		$this->expectExceptionMessage($message);
		$this->service->createApp($client);
	}

	public function testARegistrationAtTheLimitsIsTaken(): void {
		$client = $this->registeredClient();
		$client->setAppName(str_repeat('n', ClientService::APP_NAME_LIMIT))
			->setAppWebsite('https://app.example/' . str_repeat('w', ClientService::APP_WEBSITE_LIMIT - 20))
			->setAppRedirectUris(['https://app.example/' . str_repeat('r', ClientService::APP_REDIRECT_URI_LIMIT - 20)]);
		$this->clientRequest->expects($this->once())->method('saveApp');

		$this->service->createApp($client);
	}

	public static function moveInCallbacks(): array {
		return [
			'with index.php' => [self::MOVE_IN_CALLBACK, true],
			'pretty URLs' => ['https://new.example/apps/social/migration/move-in/callback', true],
			'in a subdirectory' => ['https://example.org/cloud/index.php/apps/social/migration/move-in/callback', true],
			'plain http' => ['http://new.example/apps/social/migration/move-in/callback', true],
			'another path' => ['https://new.example/apps/social/migration/move-in/callback/x', false],
			'a query string' => ['https://new.example/apps/social/migration/move-in/callback?x=1', false],
			'a fragment' => ['https://new.example/apps/social/migration/move-in/callback#x', false],
			'credentials' => ['https://u:p@new.example/apps/social/migration/move-in/callback', false],
			'a custom scheme' => ['tusky://new.example/apps/social/migration/move-in/callback', false],
			'no host' => ['https:///apps/social/migration/move-in/callback', false],
			'out of band' => ['urn:ietf:wg:oauth:2.0:oob', false],
		];
	}

	#[DataProvider('moveInCallbacks')]
	public function testWhatCountsAsAMoveInCallback(string $uri, bool $expected): void {
		$this->assertSame($expected, ClientService::isMoveInCallback($uri));
	}

	public function testTheMigrationScopeIsConfirmedForItsCallback(): void {
		$this->service->confirmData($this->moveInClient(), ['app_scopes' => 'write:migration', 'redirect_uri' => self::MOVE_IN_CALLBACK]);

		$this->addToAssertionCount(1);
	}

	/** The device flow names no redirect: the token would go to whoever polls. */
	public function testTheMigrationScopeIsNotConfirmedWithoutARedirect(): void {
		$this->expectException(ClientException::class);
		$this->expectExceptionMessage('authorization code flow');
		$this->service->confirmData($this->moveInClient(), ['app_scopes' => 'write:migration']);
	}

	/** A registration stored before the rules is held to them when it asks. */
	public function testAnOlderRegistrationHoldingTheMigrationScopeCannotUseIt(): void {
		$client = $this->registeredClient();
		$client->setAppScopes(['read', 'write:migration']);

		foreach (['write:migration', 'read write:migration'] as $scope) {
			try {
				$this->service->confirmData($client, ['app_scopes' => $scope, 'redirect_uri' => 'https://app.example/callback']);
				$this->fail($scope . ' was confirmed');
			} catch (ClientException $e) {
				$this->assertStringContainsString('write:migration', $e->getMessage());
			}
		}
	}

	public function testAuthClientRecordsTheAuthorizationOfOneAccount(): void {
		$client = $this->registeredClient();
		$client->setId(7)->setAuthUserId('alice')->setAuthAccount('alice')
			->setAuthScopes(['read', 'write']);

		$recorded = [];
		$this->clientAuthRequest->expects($this->once())->method('authorize')
			->willReturnCallback(
				function (int $clientId, string $userId, string $account, array $scopes, string $code) use (&$recorded): void {
					$recorded = compact('clientId', 'userId', 'account', 'scopes', 'code');
				}
			);

		$this->service->authClient($client);

		$this->assertSame(7, $recorded['clientId']);
		$this->assertSame('alice', $recorded['userId']);
		$this->assertSame(['read', 'write'], $recorded['scopes']);
		$this->assertMatchesRegularExpression('/^[A-Za-z0-9]{60}$/', $client->getAuthCode());
		$this->assertSame($client->getAuthCode(), $recorded['code']);
	}

	public function testAuthClientRecordsTheRedirectUriTheCodeIsSentTo(): void {
		$client = $this->registeredClient();
		$client->setId(7)->setAuthUserId('alice')->setAuthAccount('alice')
			->setAuthRedirectUri('https://app.example/callback');

		$recorded = null;
		$this->clientAuthRequest->expects($this->once())->method('authorize')
			->willReturnCallback(
				function (
					int $clientId, string $userId, string $account, array $scopes, string $code,
					string $challenge = '', string $method = '', string $redirectUri = '',
				) use (&$recorded): void {
					$recorded = $redirectUri;
				}
			);

		$this->service->authClient($client);

		$this->assertSame('https://app.example/callback', $recorded);
	}

	/**
	 * RFC 6749 §4.1.3: the exchange has to present the redirect_uri the code
	 * was issued for. A code intercepted on its way to one registered URI is
	 * of no use to a client that only knows another.
	 */
	public function testExchangingACodeNeedsTheRedirectUriItWasIssuedFor(): void {
		$client = $this->registeredClient();
		$client->setId(7);
		$authorized = (new SocialClient())->setId(7)->setAuthUserId('alice')
			->setAuthRedirectUri('https://app.example/callback');
		$authorized->setLastUpdate(time() - 10);
		$this->clientAuthRequest->method('getByCode')->willReturn($authorized);
		$this->clientAuthRequest->method('exchange')
			->willReturnCallback(fn (): SocialClient => $authorized->setToken('tok'));

		$token = $this->service->exchangeCode($client, 'the-code', '', 'https://app.example/callback')->getToken();

		$this->assertSame('tok', $token);
	}

	public function testExchangingACodeUnderAnotherRedirectUriIsAnInvalidGrant(): void {
		$client = $this->registeredClient();
		$client->setId(7);
		$authorized = (new SocialClient())->setId(7)
			->setAuthRedirectUri('https://app.example/callback');
		$authorized->setLastUpdate(time() - 10);
		$this->clientAuthRequest->method('getByCode')->willReturn($authorized);
		$this->clientAuthRequest->expects($this->never())->method('exchange');

		$this->expectException(InvalidGrantException::class);
		// the out-of-band urn is registered too, and is still not where this code went
		$this->service->exchangeCode($client, 'the-code', '', 'urn:ietf:wg:oauth:2.0:oob');
	}

	public function testExchangingACodeMintsATokenOnThatAuthorization(): void {
		$client = $this->registeredClient();
		$client->setId(7);
		$authorized = (new SocialClient())->setId(7)->setAuthUserId('alice');
		$authorized->setLastUpdate(time() - 10);
		$this->clientAuthRequest->method('getByCode')->with(7, 'the-code')->willReturn($authorized);

		$minted = '';
		$this->clientAuthRequest->expects($this->once())->method('exchange')
			->willReturnCallback(
				function (int $clientId, string $code, string $token) use (&$minted, $authorized): SocialClient {
					$minted = $token;

					return $authorized->setToken($token);
				}
			);

		$result = $this->service->exchangeCode($client, 'the-code');

		$this->assertMatchesRegularExpression('/^[A-Za-z0-9]{80}$/', $minted);
		$this->assertSame('alice', $result->getAuthUserId());
	}

	public function testAuthClientRecordsThePkceChallengeWithTheAuthorization(): void {
		$client = $this->registeredClient();
		$client->setId(7)->setAuthUserId('alice')->setAuthAccount('alice')
			->setAuthCodeChallenge('the-challenge')->setAuthCodeChallengeMethod('S256');

		$recorded = [];
		$this->clientAuthRequest->expects($this->once())->method('authorize')
			->willReturnCallback(
				function (
					int $clientId, string $userId, string $account, array $scopes, string $code,
					string $challenge = '', string $method = '',
				) use (&$recorded): void {
					$recorded = [$challenge, $method];
				}
			);

		$this->service->authClient($client);

		$this->assertSame(['the-challenge', 'S256'], $recorded);
	}

	/**
	 * RFC 7636: a code bound to a challenge is worth nothing on its own, which
	 * is what protects a redirect to a custom scheme another application can
	 * claim.
	 */
	public function testACodeBoundToAChallengeNeedsTheVerifierThatMatchesIt(): void {
		$verifier = str_repeat('a', 43);
		$client = $this->registeredClient();
		$client->setId(7);
		$authorized = (new SocialClient())->setId(7)->setAuthUserId('alice')
			->setAuthCodeChallenge(ClientService::codeChallenge($verifier));
		$authorized->setLastUpdate(time() - 10);
		$this->clientAuthRequest->method('getByCode')->willReturn($authorized);
		$this->clientAuthRequest->method('exchange')
			->willReturnCallback(fn (): SocialClient => $authorized->setToken('tok'));

		$this->assertSame('tok', $this->service->exchangeCode($client, 'the-code', $verifier)->getToken());
	}

	/** @return array<string, array{string}> */
	public static function wrongVerifierProvider(): array {
		return [
			'none at all' => [''],
			'another verifier' => [str_repeat('b', 43)],
			// the challenge is the digest; presenting it is not knowing the
			// verifier it was made from
			'the challenge itself' => [ClientService::codeChallenge(str_repeat('a', 43))],
			'too short to be one' => ['short'],
		];
	}

	#[DataProvider('wrongVerifierProvider')]
	public function testACodeBoundToAChallengeIsRefusedWithoutIt(string $presented): void {
		$client = $this->registeredClient();
		$client->setId(7);
		$authorized = (new SocialClient())->setId(7)
			->setAuthCodeChallenge(ClientService::codeChallenge(str_repeat('a', 43)));
		$authorized->setLastUpdate(time() - 10);
		$this->clientAuthRequest->method('getByCode')->willReturn($authorized);
		$this->clientAuthRequest->expects($this->never())->method('exchange');

		$this->expectException(ClientException::class);
		$this->expectExceptionMessage('invalid code_verifier');
		$this->service->exchangeCode($client, 'the-code', $presented);
	}

	/** A verifier sent against an authorization that carries no challenge is ignored. */
	public function testAnAuthorizationWithoutAChallengeIgnoresAVerifier(): void {
		$client = $this->registeredClient();
		$client->setId(7);
		$authorized = (new SocialClient())->setId(7);
		$authorized->setLastUpdate(time() - 10);
		$this->clientAuthRequest->method('getByCode')->willReturn($authorized);
		$this->clientAuthRequest->expects($this->once())->method('exchange')
			->willReturnCallback(fn (): SocialClient => $authorized->setToken('tok'));

		$this->assertSame('tok', $this->service->exchangeCode($client, 'the-code', 'whatever')->getToken());
	}

	public function testTheS256ChallengeIsTheUnpaddedBase64UrlOfTheDigest(): void {
		// RFC 7636 appendix B
		$challenge = ClientService::codeChallenge('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk');

		$this->assertSame('E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', $challenge);
	}

	/** A code is short-lived, and an expired one is not exchangeable. */
	public function testExchangingAnExpiredCodeIsRefused(): void {
		$client = $this->registeredClient();
		$authorized = new SocialClient();
		$authorized->setLastUpdate(time() - ClientService::TIME_CODE_TTL - 1);
		$this->clientAuthRequest->method('getByCode')->willReturn($authorized);
		$this->clientAuthRequest->expects($this->never())->method('exchange');

		$this->expectException(ClientException::class);
		$this->expectExceptionMessage('code expired');

		$this->service->exchangeCode($client, 'stale');
	}

	public function testExchangingACodeNobodyGrantedIsRefused(): void {
		$this->clientAuthRequest->method('getByCode')
			->willThrowException(new ClientNotFoundException('unknown code'));

		$this->expectException(ClientNotFoundException::class);

		$this->service->exchangeCode($this->registeredClient(), 'nope');
	}

	public function testGetFromClientIdDelegates(): void {
		$client = $this->registeredClient();
		$this->clientRequest->expects($this->once())
			->method('getFromClientId')
			->with('client-id')
			->willReturn($client);

		$this->assertSame($client, $this->service->getFromClientId('client-id'));
	}

	public function testGetFromTokenDoesNotRewriteAFreshlyRefreshedToken(): void {
		$client = $this->registeredClient();
		$client->setLastUpdate(time() - 60);
		$this->clientAuthRequest->method('getByToken')->with('tok')->willReturn($client);
		$this->clientAuthRequest->expects($this->never())->method('touch');
		$this->clientAuthRequest->expects($this->never())->method('deprecate');

		$this->assertSame($client, $this->service->getFromToken('tok'));
	}

	public function testGetFromTokenRefreshesATokenInUse(): void {
		// last_update follows usage (at most one write per TIME_TOKEN_REFRESH), so an
		// actively used token never ages into the TTL. The old inverted comparison
		// only rewrote recently-written rows, so real usage never refreshed anything.
		$client = $this->registeredClient();
		$client->setLastUpdate(time() - ClientService::TIME_TOKEN_REFRESH - 60);
		$this->clientAuthRequest->method('getByToken')->willReturn($client);
		$client->setAuthId(11);
		$this->clientAuthRequest->expects($this->once())->method('touch')->with(11);

		$this->assertSame($client, $this->service->getFromToken('tok'));
	}

	public function testGetFromTokenRejectsAnIdleTokenAndRevokesIt(): void {
		$client = $this->registeredClient();
		$client->setAuthId(11);
		$client->setLastUpdate(time() - 90 * 86400 - 1);
		$this->clientAuthRequest->method('getByToken')->willReturn($client);
		$this->clientAuthRequest->expects($this->once())->method('revoke')->with(11);

		$this->expectException(ClientNotFoundException::class);
		$this->service->getFromToken('tok');
	}

	public function testGetFromTokenStillRejectsWhenPurgingFails(): void {
		$client = $this->registeredClient();
		$client->setLastUpdate(0);
		$this->clientAuthRequest->method('getByToken')->willReturn($client);
		$this->clientAuthRequest->method('revoke')->willThrowException(new Exception('db'));

		$this->expectException(ClientNotFoundException::class);
		$this->service->getFromToken('tok');
	}

	/**
	 * Use kept a token alive for ever: the sliding TTL is refreshed by every
	 * request, so a copied token lived as long as whoever held it used it.
	 */
	public function testATokenInUseStillStopsAtItsAbsoluteLifetime(): void {
		$client = $this->registeredClient();
		$client->setAuthId(11);
		$client->setLastUpdate(time() - 60);
		$client->setAuthCreation(time() - 365 * 86400 - 1);
		$this->clientAuthRequest->method('getByToken')->willReturn($client);
		$this->clientAuthRequest->expects($this->once())->method('revoke')->with(11);

		$this->expectException(ClientNotFoundException::class);
		$this->service->getFromToken('tok');
	}

	public function testATokenInsideItsLifetimeIsAccepted(): void {
		$client = $this->registeredClient();
		$client->setLastUpdate(time() - 60);
		$client->setAuthCreation(time() - 364 * 86400);
		$this->clientAuthRequest->method('getByToken')->willReturn($client);
		$this->clientAuthRequest->expects($this->never())->method('revoke');

		$this->assertSame($client, $this->service->getFromToken('tok'));
	}

	public function testZeroDaysLetsATokenInUseLiveForEver(): void {
		$this->maxDays = 0;
		$client = $this->registeredClient();
		$client->setLastUpdate(time() - 60);
		$client->setAuthCreation(time() - 10 * 365 * 86400);
		$this->clientAuthRequest->method('getByToken')->willReturn($client);

		$this->assertSame($client, $this->service->getFromToken('tok'));
		$this->assertSame(0, $this->service->expiresAt($client));
	}

	public function testTheLifetimeIsCountedFromTheGrant(): void {
		$client = $this->registeredClient();
		$client->setAuthCreation(1_700_000_000);

		$this->assertSame(1_700_000_000 + 365 * 86400, $this->service->expiresAt($client));
	}

	public function testATokenOfADisabledAccountIsRefusedAndKept(): void {
		$client = $this->registeredClient();
		$client->setAuthId(11)->setAuthUserId('alice');
		$client->setLastUpdate(time() - ClientService::TIME_TOKEN_REFRESH - 60);
		$this->clientAuthRequest->method('getByToken')->willReturn($client);
		$this->disabled = ['alice'];
		$this->clientAuthRequest->expects($this->never())->method('revoke');
		$this->clientAuthRequest->expects($this->never())->method('touch');
		$this->pushSubscriptions->expects($this->never())->method('delete');

		$this->expectException(ClientNotFoundException::class);
		$this->service->getFromToken('tok');
	}

	public function testATokenOfAnEnabledAccountIsAccepted(): void {
		$client = $this->registeredClient();
		$client->setAuthUserId('alice');
		$client->setLastUpdate(time() - 60);
		$this->clientAuthRequest->method('getByToken')->willReturn($client);
		$this->disabled = ['bob'];

		$this->assertSame($client, $this->service->getFromToken('tok'));
	}

	public function testGetFromTokenPropagatesUnknownToken(): void {
		$this->clientAuthRequest->method('getByToken')->willThrowException(new ClientNotFoundException());

		$this->expectException(ClientNotFoundException::class);
		$this->service->getFromToken('nope');
	}

	/** @return array<string, array{array}> */
	public static function validDataProvider(): array {
		return [
			'nothing to check' => [[]],
			'known redirect' => [['redirect_uri' => 'https://app.example/callback']],
			'right secret' => [['client_secret' => 's3cret']],
			'registered app scopes as array' => [['app_scopes' => ['read']]],
			'registered app scopes as string' => [['app_scopes' => 'read write']],
			// an app row carries no granted scopes, so a token call that names
			// one is not compared against it — the scopes a token really has
			// are the ones on the authorization its code names
			'a scope on the app row is not consulted' => [['auth_scopes' => ['read', 'write', 'follow']]],
			'everything at once' => [[
				'redirect_uri' => 'urn:ietf:wg:oauth:2.0:oob',
				'client_secret' => 's3cret',
				'app_scopes' => 'write',
			]],
		];
	}

	#[DataProvider('validDataProvider')]
	public function testConfirmDataAcceptsMatchingData(array $data): void {
		$this->service->confirmData($this->registeredClient(), $data);
		$this->addToAssertionCount(1);
	}

	/** @return array<string, array{array, string}> */
	public static function invalidDataProvider(): array {
		return [
			'unknown redirect' => [['redirect_uri' => 'https://evil.example/'], 'unknown redirect_uri'],
			'wrong secret' => [['client_secret' => 'nope'], 'wrong client_secret'],
			'more app scopes than registered' => [['app_scopes' => 'read write follow'], 'invalid scope'],
		];
	}

	#[DataProvider('invalidDataProvider')]
	public function testConfirmDataRejectsMismatches(array $data, string $message): void {
		$this->expectException(ClientException::class);
		$this->expectExceptionMessage($message);
		$this->service->confirmData($this->registeredClient(), $data);
	}

	/** A secret still stored bare is one the hashing migration missed. */
	public function testConfirmDataRefusesASecretStoredInPlaintext(): void {
		$client = $this->registeredClient();
		$client->setAppClientSecret('s3cret');

		$this->expectException(ClientException::class);
		$this->expectExceptionMessage('wrong client_secret');
		$this->service->confirmData($client, ['client_secret' => 's3cret']);
	}

	public function testConfirmDataAcceptsSecretsStoredHashed(): void {
		$hasher = new SecretHasher();
		$client = $this->registeredClient();
		$client->setAppClientSecret($hasher->hash('s3cret'));
		$client->setAuthCode($hasher->hash('c0de'));
		$client->setLastUpdate(time() - 60);

		$this->service->confirmData($client, ['client_secret' => 's3cret']);
		$this->addToAssertionCount(1);
	}

	public function testConfirmDataRejectsTheStoredHashAsThePresentedSecret(): void {
		$hasher = new SecretHasher();
		$client = $this->registeredClient();
		$client->setAppClientSecret($hasher->hash('s3cret'));

		// a database leak must not hand out a working credential
		$this->expectException(ClientException::class);
		$this->service->confirmData($client, ['client_secret' => $hasher->hash('s3cret')]);
	}

	/**
	 * `code` is not among what confirmData checks any more: an app row no
	 * longer carries one, because it no longer carries one authorization. A
	 * code handed here is ignored rather than silently accepted as valid —
	 * exchangeCode() is what checks one, against the row it names.
	 */
	public function testConfirmDataNoLongerTakesACode(): void {
		$client = $this->registeredClient();
		$client->setLastUpdate(time() - ClientService::TIME_CODE_TTL - 60);

		$this->service->confirmData($client, ['code' => 'whatever']);
		$this->addToAssertionCount(1);
	}

	/**
	 * One authorization goes, not the app row: revoking on one device must not
	 * sign out everybody else who authorized the same client.
	 */
	public function testRevokeTokenTakesBackOneAuthorization(): void {
		$client = $this->registeredClient();
		$client->setId(7)->setAuthId(11)->setAuthUserId('alice')->setToken('sha256:' . hash('sha256', 'tok'));
		$this->clientAuthRequest->method('getByToken')->with('tok')->willReturn($client);
		$this->clientAuthRequest->expects($this->once())->method('revoke')->with(11);
		$this->pushSubscriptions->expects($this->once())->method('delete')->with('alice', hash('sha256', 'tok'));

		$this->service->revokeToken($client, 'tok');
	}

	public function testRevokeTokenRefusesAnotherClientsToken(): void {
		$owner = $this->registeredClient();
		$owner->setId(7);
		$caller = $this->registeredClient();
		$caller->setId(8);
		$this->clientAuthRequest->method('getByToken')->willReturn($owner);

		$this->expectException(ClientException::class);
		$this->service->revokeToken($caller, 'tok');
	}

	// taking one authorization back

	public function testRevokingOneOfTheAccountsOwnAuthorizationsTakesItBack(): void {
		$mine = new SocialClient();
		$mine->setAuthId(4)->setAppName('Tusky')->setToken('sha256:' . hash('sha256', 'tok'));
		$this->clientAuthRequest->method('getByUser')->with('alice')->willReturn([$mine]);
		$this->clientAuthRequest->expects($this->once())->method('revoke')->with(4);
		$this->pushSubscriptions->expects($this->once())->method('delete')->with('alice', hash('sha256', 'tok'));

		$this->assertTrue($this->service->revokeAuthorizationOf('alice', 4));
	}

	/**
	 * The id is a number a caller can count upwards, so the authorization is
	 * looked up among the account's own rather than deleted by the id it was
	 * handed: signing a stranger's phone out has to be impossible rather than
	 * unlikely.
	 */
	public function testRevokingAnAuthorizationThatIsNotTheAccountsDoesNothing(): void {
		$mine = new SocialClient();
		$mine->setAuthId(4);
		$this->clientAuthRequest->method('getByUser')->with('alice')->willReturn([$mine]);
		$this->clientAuthRequest->expects($this->never())->method('revoke');

		$this->assertFalse($this->service->revokeAuthorizationOf('alice', 5));
	}

	// refresh tokens

	/** An authorization of app 7 by alice, as the row reads back. */
	private function stored(int $lastUse = 60): SocialClient {
		$stored = $this->registeredClient();
		$stored->setId(7)->setAuthId(11)->setAuthUserId('alice')
			->setAuthScopes(['read', 'write', 'follow'])
			->setToken('sha256:' . hash('sha256', 'old-access'))
			->setRefreshToken('sha256:' . hash('sha256', 'old-refresh'))
			->setLastUpdate(time() - $lastUse);

		return $stored;
	}

	private function app(int $id = 7): SocialClient {
		return $this->registeredClient()->setId($id);
	}

	public function testExchangingACodeAlsoMintsARefreshToken(): void {
		$authorized = (new SocialClient())->setId(7)->setAuthUserId('alice');
		$authorized->setLastUpdate(time() - 10);
		$this->clientAuthRequest->method('getByCode')->willReturn($authorized);
		$this->clientAuthRequest->expects($this->once())->method('exchange')
			->willReturnCallback(function (int $clientId, string $code, string $token, string $refresh) use ($authorized): SocialClient {
				$this->assertMatchesRegularExpression('/^[A-Za-z0-9]{80}$/', $refresh);
				$this->assertNotSame($token, $refresh);

				return $authorized->setToken($token)->setRefreshToken($refresh);
			});

		$this->assertNotSame('', $this->service->exchangeCode($this->app(), 'the-code')->getRefreshToken());
	}

	public function testARefreshRotatesBothTokensAndMovesThePushSubscription(): void {
		$this->clientAuthRequest->method('getByRefreshToken')->with('old-refresh')->willReturn($this->stored());
		$issued = [];
		$this->clientAuthRequest->expects($this->once())->method('rotate')
			->willReturnCallback(function (int $authId, string $presented, string $token, string $refresh, array $scopes) use (&$issued): bool {
				$this->assertSame(11, $authId);
				$this->assertSame('old-refresh', $presented);
				$this->assertSame(['read', 'write', 'follow'], $scopes);
				$issued = [$token, $refresh];

				return true;
			});
		$this->pushSubscriptions->expects($this->once())->method('rebind')
			->willReturnCallback(function (string $userId, string $old, string $new, string $access) use (&$issued): bool {
				$this->assertSame('alice', $userId);
				$this->assertSame(hash('sha256', 'old-access'), $old);
				$this->assertSame(hash('sha256', $issued[0]), $new);
				$this->assertSame($issued[0], $access);

				return true;
			});

		$refreshed = $this->service->refresh($this->app(), 'old-refresh');

		$this->assertSame($issued, [$refreshed->getToken(), $refreshed->getRefreshToken()]);
		$this->assertSame(1, $refreshed->getRefreshCount());
		$this->assertEqualsWithDelta(24 * 3600, $this->service->expiresIn($refreshed), 5, 'a refreshed token lives refreshed_token_hours');
	}

	/** The copy and the original cannot be told apart, so the whole authorization goes. */
	public function testASpentRefreshTokenPresentedAgainRevokesTheAuthorization(): void {
		$this->clientAuthRequest->method('getByRefreshToken')->willThrowException(new ClientNotFoundException());
		$this->clientAuthRequest->method('spentOn')->with('spent-refresh')->willReturn(11);
		$this->clientAuthRequest->method('getByAuthId')->with(11)->willReturn($this->stored());
		$this->clientAuthRequest->expects($this->once())->method('revoke')->with(11);
		$this->pushSubscriptions->expects($this->once())->method('delete')->with('alice', hash('sha256', 'old-access'));
		$this->clientAuthRequest->expects($this->never())->method('rotate');

		$this->expectException(InvalidGrantException::class);
		$this->service->refresh($this->app(), 'spent-refresh');
	}

	public function testAnUnknownRefreshTokenRevokesNothing(): void {
		$this->clientAuthRequest->method('getByRefreshToken')->willThrowException(new ClientNotFoundException());
		$this->clientAuthRequest->method('spentOn')->willReturn(null);
		$this->clientAuthRequest->expects($this->never())->method('revoke');

		$this->expectException(InvalidGrantException::class);
		$this->service->refresh($this->app(), 'made-up');
	}

	/** Two requests with one token at once: the loser is refused, nobody is signed out. */
	public function testLosingARaceForTheSameRefreshTokenRevokesNothing(): void {
		$this->clientAuthRequest->method('getByRefreshToken')->willReturn($this->stored());
		$this->clientAuthRequest->method('rotate')->willReturn(false);
		$this->clientAuthRequest->expects($this->never())->method('revoke');
		$this->pushSubscriptions->expects($this->never())->method('rebind');

		$this->expectException(InvalidGrantException::class);
		$this->expectExceptionMessage('already used');
		$this->service->refresh($this->app(), 'old-refresh');
	}

	public function testAnotherClientCannotRefresh(): void {
		$this->clientAuthRequest->method('getByRefreshToken')->willReturn($this->stored());
		$this->clientAuthRequest->expects($this->never())->method('rotate');

		$this->expectException(InvalidGrantException::class);
		$this->service->refresh($this->app(8), 'old-refresh');
	}

	public function testAnAuthorizationIdlePastItsLimitCannotBeRefreshed(): void {
		$this->clientAuthRequest->method('getByRefreshToken')->willReturn($this->stored(90 * 86400 + 1));
		$this->clientAuthRequest->expects($this->once())->method('revoke')->with(11);
		$this->clientAuthRequest->expects($this->never())->method('rotate');

		$this->expectException(InvalidGrantException::class);
		$this->service->refresh($this->app(), 'old-refresh');
	}

	public function testADisabledAccountCannotRefresh(): void {
		$this->disabled = ['alice'];
		$this->clientAuthRequest->method('getByRefreshToken')->willReturn($this->stored());
		$this->clientAuthRequest->expects($this->never())->method('rotate');
		$this->clientAuthRequest->expects($this->never())->method('revoke');

		$this->expectException(InvalidGrantException::class);
		$this->service->refresh($this->app(), 'old-refresh');
	}

	public function testARefreshMayNarrowTheScopes(): void {
		$this->clientAuthRequest->method('getByRefreshToken')->willReturn($this->stored());
		$this->clientAuthRequest->expects($this->once())->method('rotate')
			->with(11, 'old-refresh', $this->anything(), $this->anything(), ['read'])
			->willReturn(true);

		$this->assertSame(['read'], $this->service->refresh($this->app(), 'old-refresh', 'read')->getAuthScopes());
	}

	public function testARefreshMayNotWidenTheScopes(): void {
		$this->clientAuthRequest->method('getByRefreshToken')->willReturn($this->stored());
		$this->clientAuthRequest->expects($this->never())->method('rotate');

		$this->expectException(\OCA\Social\Exceptions\InvalidScopeException::class);
		$this->service->refresh($this->app(), 'old-refresh', 'read admin:write');
	}

	/** Past its lifetime the access token is refused, and the refresh token still works. */
	public function testAnAgedTokenWithARefreshTokenIsRefusedButKept(): void {
		$client = $this->stored();
		$client->setTokenCreation(time() - 365 * 86400 - 1);
		$this->clientAuthRequest->method('getByToken')->willReturn($client);
		$this->clientAuthRequest->expects($this->never())->method('revoke');
		$this->pushSubscriptions->expects($this->never())->method('delete');

		$this->expectException(ClientNotFoundException::class);
		$this->expectExceptionMessage('the access_token has expired');
		$this->service->getFromToken('old-access');
	}

	public function testTheLifetimeIsCountedFromTheLastIssueNotTheGrant(): void {
		$client = $this->registeredClient();
		$client->setAuthCreation(1_600_000_000)->setTokenCreation(1_700_000_000);

		$this->assertSame(1_700_000_000 + 365 * 86400, $this->service->expiresAt($client));

		$client->setRefreshCount(3);
		$this->assertSame(1_700_000_000 + 24 * 3600, $this->service->expiresAt($client));

		$this->refreshedHours = 0;
		$this->assertSame(1_700_000_000 + 365 * 86400, $this->service->expiresAt($client), 'at 0 a refreshed token counts token_max_days');
	}

	public function testAnAppThatRefreshesIsNotSaidToSignOutByItself(): void {
		$client = $this->registeredClient()->setTokenCreation(1_700_000_000);
		$this->assertSame(1_700_000_000 + 365 * 86400, $this->service->signsOutAt($client));

		$client->setRefreshCount(1);
		$this->assertSame(0, $this->service->signsOutAt($client));
	}

	public function testTheIdleLimitIsTheSetting(): void {
		$this->assertSame(90 * 86400, $this->service->idleSeconds());

		$this->idleDays = 30;
		$this->assertSame(30 * 86400, $this->service->idleSeconds());

		$this->idleDays = 0;
		$this->assertSame(ClientService::DEFAULT_TOKEN_IDLE_DAYS * 86400, $this->service->idleSeconds(), 'never 0: an unset value is the default');
	}

	public function testAnAppTokenHasNoExpiryToReport(): void {
		$this->maxDays = 0;

		$this->assertNull($this->service->expiresIn($this->registeredClient()->setAuthCreation(time())));
	}

	public function testRevokingARefreshTokenTakesTheWholeAuthorization(): void {
		$this->clientAuthRequest->method('getByToken')->willThrowException(new ClientNotFoundException());
		$this->clientAuthRequest->method('getByRefreshToken')->with('old-refresh')->willReturn($this->stored());
		$this->clientAuthRequest->expects($this->once())->method('revoke')->with(11);

		$this->service->revokeToken($this->app(), 'old-refresh');
	}
}
