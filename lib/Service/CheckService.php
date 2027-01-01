<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use Exception;
use OCA\Social\AppInfo\Application;
use OCA\Social\AppInfo\RootRoutes;
use OCA\Social\Db\ActorsRequest;
use OCA\Social\Db\CacheActorsRequest;
use OCA\Social\Db\FollowsRequest;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Exceptions\AccountAlreadyExistsException;
use OCA\Social\Exceptions\ActorDoesNotExistException;
use OCA\Social\Exceptions\ItemAlreadyExistsException;
use OCA\Social\Exceptions\NoUserException;
use OCA\Social\Exceptions\SocialAppConfigException;
use OCA\Social\Exceptions\UrlCloudException;
use OCA\Social\Model\ActivityPub\Object\Follow;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Tools\Traits\TArrayTools;
use OCA\Social\Tools\Traits\TStringTools;
use OCP\AppFramework\Http;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserManager;

/**
 * Class CheckService
 *
 * @package OCA\Social\Service
 */
class CheckService {
	use TArrayTools;
	use TStringTools;

	public const CACHE_PREFIX = 'social_check_';

	/**
	 * How many rows the repair walks read at once: two queries a page, the
	 * page and the cached actors it names, instead of the whole table in
	 * memory and a query per row.
	 */
	public const REPAIR_PAGE = 200;

	/**
	 * What each client-API probe saw, in the order the bases were tried
	 * (configured address, request host, server base URL), so an
	 * administrator can tell "rules missing" from "rules pointing elsewhere".
	 *
	 * @var list<array{base: string, status: int, reason: string}>
	 */
	private array $attempts = [];

	private ?string $userId = null;
	private ICache $cache;

	public function __construct(
		private IUserManager $userManager,
		?string $userId,
		ICacheFactory $cacheFactory,
		private IConfig $config,
		private CurlService $curl,
		private IRequest $request,
		private IURLGenerator $urlGenerator,
		private FollowsRequest $followRequest,
		private ActorsRequest $actorsRequest,
		private CacheActorsRequest $cacheActorsRequest,
		private StreamRequest $streamRequest,
		private AccountService $accountService,
		private ConfigService $configService,
		private MiscService $miscService,
	) {
		// not the server's plain ICache, which is the user's file cache and
		// throws without a session; setup checks run without one
		$this->cache = $cacheFactory->createDistributed(Application::APP_ID . '/check');
		$this->userId = $userId;
	}

	/**
	 * @return array
	 */
	public function checkDefault(): array {
		$handle = $this->probeAccount();

		$checks = [];
		// null, not false: with no account on this instance there is nothing to
		// ask WebFinger about, and "not checked" is not "broken"
		$checks['wellknown'] = ($handle === null) ? null : $this->checkWellKnown($handle);
		$checks['cloudAddress'] = $this->checkCloudAddress();
		$checks['clientApi'] = $this->checkClientApiRoot();

		$success = true;
		foreach ($checks as $check) {
			if ($check === false) {
				$success = false;
			}
		}

		return [
			'success' => $success,
			'checks' => $checks,
			'addresses' => $this->cloudAddresses(),
			// what the client-API probe actually saw, so a page can say why
			// rather than only that. Empty where it succeeded.
			'clientApi' => ($checks['clientApi'] === false) ? $this->clientApiDiagnosis() : [],
			'aio' => $this->isAllInOne(),
			'rootRoutes' => $this->serverRoutesAtRoot(),
		];
	}

	/**
	 * Whether this is Nextcloud AIO, whose own web server cannot be configured.
	 * AIO writes this link to `config.php` on every start.
	 */
	public function isAllInOne(): bool {
		return str_contains($this->config->getSystemValueString('one-click-instance.link'), 'nextcloud.com/all-in-one');
	}

	/**
	 * Whether the address the app builds its ids from still matches the one the
	 * server says it is reachable at.
	 *
	 * The address is taken from `overwrite.cli.url` once, at setup, and every
	 * id and the WebFinger answer are built from it, so a later URL change
	 * makes them drift apart. Only reported, never corrected: changing it is
	 * `occ social:reset` territory. With or without `/index.php` counts as the
	 * same address.
	 */
	public function checkCloudAddress(): bool {
		$expected = $this->derivedCloudAddress();
		$configured = $this->configuredCloudAddress();

		// nothing to compare against, or nothing configured yet: the setup
		// screen deals with the second case and there is no first case to fix
		if ($expected === '' || $configured === '') {
			return true;
		}

		return $this->sameAddress($configured, $expected);
	}

	/**
	 * The address the app would derive from the server's configuration if it
	 * were being set up right now.
	 */
	public function derivedCloudAddress(): string {
		$address = rtrim((string)$this->config->getSystemValue('overwrite.cli.url', ''), '/');

		return $address === '' ? '' : $this->withFrontController($address);
	}

	/**
	 * What the setup proposes: the address from the server's configuration, or
	 * else the one this request was made to.
	 *
	 * @return array{address: string, from: string}
	 */
	public function proposedCloudAddress(): array {
		$derived = $this->derivedCloudAddress();

		return $derived !== ''
			? ['address' => $derived, 'from' => 'overwrite.cli.url']
			: ['address' => $this->withFrontController(rtrim($this->urlGenerator->getBaseUrl(), '/')), 'from' => 'request'];
	}

	/** An address as the server builds links from it: with `/index.php` unless pretty URLs are on. */
	private function withFrontController(string $address): string {
		$active = $this->config->getSystemValue('htaccess.IgnoreFrontController', false) === true
			|| getenv('front_controller_active') === 'true';

		return $active ? $address : $address . '/index.php';
	}

	/**
	 * The address the app builds ids from, and the one the server reports.
	 *
	 * @return array{configured: string, expected: string}
	 */
	public function cloudAddresses(): array {
		return [
			'configured' => $this->configuredCloudAddress(),
			'expected' => $this->derivedCloudAddress(),
		];
	}

	/** The base URL every id is minted from, or '' before it is set. */
	public function configuredSocialUrl(): string {
		return (string)$this->configService->getAppValue(ConfigService::SOCIAL_URL);
	}

	/**
	 * Whether `social_url`, which every id is minted from, is on the scheme,
	 * host and port of `cloud_url`. Older instances took it from the first
	 * request that opened the app, which may have used an internal hostname or
	 * lost the scheme behind a proxy. Reported, never corrected.
	 */
	public function checkSocialUrl(): bool {
		$configured = $this->configuredCloudAddress();
		$socialUrl = $this->configuredSocialUrl();
		if ($configured === '' || $socialUrl === '') {
			return true;
		}

		return $this->origin($configured) === $this->origin($socialUrl);
	}

	private function origin(string $url): string {
		$parts = parse_url($url);
		if (!is_array($parts)) {
			return strtolower($url);
		}

		$scheme = strtolower($parts['scheme'] ?? '');
		$port = $parts['port'] ?? (($scheme === 'https') ? 443 : 80);

		return $scheme . '://' . strtolower($parts['host'] ?? '') . ':' . $port;
	}

	private function configuredCloudAddress(): string {
		try {
			// getCloudUrl() predates return types and can hand back anything
			return (string)$this->configService->getCloudUrl();
		} catch (SocialAppConfigException $e) {
			return '';
		}
	}

	private function sameAddress(string $one, string $other): bool {
		return CloudAddressRules::sameAddress($one, $other);
	}

	/**
	 * The account the WebFinger probe asks about: any one that exists, as the
	 * WebFinger setup check does, since the reader may have no account and a
	 * handle need not match the user id.
	 */
	private function probeAccount(): ?string {
		try {
			$actor = $this->actorsRequest->getAny();
		} catch (Exception $e) {
			return null;
		}

		return $actor?->getPreferredUsername();
	}

	/**
	 * Whether `/.well-known/webfinger` answers for a local account, probed at
	 * the configured address, then the request's host, then the server's base
	 * URL. A success is remembered for an hour.
	 *
	 * @param string|null $username the local account to ask about; the
	 *                              current user's when not given. A setup
	 *                              check runs for an administrator who may
	 *                              never have opened the app, so it passes an
	 *                              account that is known to exist.
	 */
	public function checkWellKnown(?string $username = null): bool {
		$state = (bool)($this->cache->get(self::CACHE_PREFIX . 'wellknown') === 'true');
		if ($state === true) {
			return true;
		}

		$username ??= (string)$this->userId;

		$address = $this->configuredSocialBase();
		if ($address !== '' && $this->requestWellKnown($address, $username)) {
			return true;
		}

		if ($this->requestWellKnown(
			$this->request->getServerProtocol() . '://' . $this->request->getServerHost(), $username
		)) {
			return true;
		}

		if ($this->requestWellKnown($this->urlGenerator->getBaseUrl(), $username)) {
			return true;
		}

		return false;
	}

	/**
	 * The domain the accounts are named after when it is not the host of the
	 * cloud address (`social_address`), or ''.
	 */
	public function separateAccountDomain(): string {
		try {
			$domain = parse_url($this->configuredSocialBase(), PHP_URL_HOST);
			if (!is_string($domain) || strcasecmp($domain, $this->configService->getCloudHost()) === 0) {
				return '';
			}

			return $domain;
		} catch (SocialAppConfigException $e) {
			return '';
		}
	}

	/**
	 * Whether the account domain itself answers WebFinger, which is where
	 * other servers ask; `checkWellKnown()` is content with any address of
	 * this instance. True without a separate one. A success is remembered for
	 * an hour.
	 */
	public function checkAccountDomain(string $username): bool {
		$domain = $this->separateAccountDomain();
		if ($domain === '' || $this->cache->get(self::CACHE_PREFIX . 'accountdomain') === $domain) {
			return true;
		}

		if (!$this->requestWellKnown($this->configuredSocialBase(), $username)) {
			return false;
		}

		$this->cache->set(self::CACHE_PREFIX . 'accountdomain', $domain, 3600);

		return true;
	}

	/**
	 * The address other servers ask about this instance's accounts at, as a
	 * base URL: `social_address` when the admin set one, otherwise the host
	 * of the cloud URL.
	 */
	private function configuredSocialBase(): string {
		try {
			$host = trim($this->configService->getSocialAddress());
		} catch (SocialAppConfigException $e) {
			return '';
		}

		if ($host === '') {
			return '';
		}

		if (parse_url($host, PHP_URL_SCHEME) !== null) {
			return rtrim($host, '/');
		}

		$scheme = 'https';
		try {
			$cloudScheme = parse_url((string)$this->configService->getCloudUrl(), PHP_URL_SCHEME);
			if (is_string($cloudScheme) && $cloudScheme !== '') {
				$scheme = strtolower($cloudScheme);
			}
		} catch (SocialAppConfigException $e) {
			// no cloud URL yet: https is what a public instance answers on
		}

		return $scheme . '://' . $host;
	}

	/**
	 * The repairs `occ social:check:install --repair` runs: the follows and
	 * notes whose account is no longer cached are deleted, and every local
	 * account follows itself, which its Home timeline needs. `$light` runs
	 * only the second, which writes nothing that is already there.
	 *
	 * @return array{invalidFollows?: int, invalidNotes?: int}
	 */
	public function checkInstallationStatus(bool $light = false): array {
		$result = [];
		if (!$light) {
			$result = [
				'invalidFollows' => $this->removeInvalidFollows(),
				'invalidNotes' => $this->removeInvalidNotes()
			];
		}

		//		$this->checkStatusTableFollows();
		//		$this->checkStatusTableStreamDest();
		try {
			$this->checkLocalAccountFollowingItself();
		} catch (Exception $e) {
		}

		return $result;
	}

	/**
	 * create a fake follow entry. Mandatory to have Home Stream working.
	 */
	public function checkStatusTableFollows() {
		if ($this->followRequest->countFollows() > 0) {
			return;
		}

		$follow = new Follow();
		$follow->setId($this->uuid());
		$follow->setType('Unknown');
		$follow->setActorId($this->uuid());
		$follow->setObjectId($this->uuid());
		$follow->setFollowId($this->uuid());

		$this->followRequest->save($follow);
	}

	/**
	 * create entries in follows so that user follows itself.
	 *
	 * @throws AccountAlreadyExistsException
	 * @throws NoUserException
	 * @throws SocialAppConfigException
	 * @throws UrlCloudException
	 * @throws ItemAlreadyExistsException
	 */
	public function checkLocalAccountFollowingItself() {
		$users = $this->userManager->search('');

		foreach ($users as $user) {
			try {
				$actor = $this->accountService->getActorFromUserId($user->getUID());
			} catch (ActorDoesNotExistException $e) {
				continue;
			}

			$this->followRequest->generateLoopbackAccount($actor);
		}
	}

	/**
	 * Deletes the follows whose follower or followed account is no longer
	 * cached, a page at a time; with `$dryRun` only counts them.
	 *
	 * @return int how many were deleted, or would be
	 */
	public function removeInvalidFollows(bool $dryRun = false): int {
		$count = 0;
		$after = '';
		do {
			$page = $this->followRequest->getKeyPage(self::REPAIR_PAGE, $after);
			$cached = $this->cacheActorsRequest->getFromIds(array_merge(
				array_column($page, 'actor_id'), array_column($page, 'object_id')
			));
			foreach ($page as $prim => $follow) {
				$after = (string)$prim;
				if (!isset($cached[$follow['actor_id']], $cached[$follow['object_id']])) {
					if (!$dryRun) {
						$this->followRequest->deleteById($follow['id']);
					}
					$count++;
				}
			}
		} while (count($page) === self::REPAIR_PAGE);

		if (!$dryRun) {
			$this->miscService->log('removeInvalidFollows removed ' . $count . ' entries', 1);
		}

		return $count;
	}

	/**
	 * Deletes the notes whose author is no longer cached, a page at a time;
	 * with `$dryRun` only counts them.
	 *
	 * @return int how many were deleted, or would be
	 */
	public function removeInvalidNotes(bool $dryRun = false): int {
		$count = 0;
		$after = '';
		do {
			$page = $this->streamRequest->getAuthorPage(Note::TYPE, self::REPAIR_PAGE, $after);
			$cached = $this->cacheActorsRequest->getFromIds(array_column($page, 'attributed_to'));
			foreach ($page as $prim => $note) {
				$after = (string)$prim;
				if (!isset($cached[$note['attributed_to']])) {
					if (!$dryRun) {
						$this->streamRequest->deleteById($note['id'], Note::TYPE);
					}
					$count++;
				}
			}
		} while (count($page) === self::REPAIR_PAGE);

		if (!$dryRun) {
			$this->miscService->log('removeInvalidNotes removed ' . $count . ' entries', 1);
		}

		return $count;
	}

	/**
	 * Whether a base address is the one the admin configured. Only that one
	 * may be fetched when it resolves locally; the others come from the
	 * caller's `Host` header and would let outsiders probe the local network.
	 */
	private function isConfiguredBase(string $base): bool {
		$configured = rtrim((string)$this->config->getSystemValue('overwrite.cli.url', ''), '/');
		if ($configured === '') {
			return false;
		}

		return $this->sameAddress($base, $configured)
			|| $this->sameAddress($base, $this->derivedCloudAddress());
	}

	/**
	 * Whether this Nextcloud lets the app answer at the root of the domain, so
	 * that the web server needs no rules for it. A Nextcloud that does not
	 * keeps the route below `/apps/social`; one in a folder can only offer the
	 * root of that folder, where no client asks.
	 */
	public function serverRoutesAtRoot(): bool {
		return in_array(
			$this->urlGenerator->linkToRoute(RootRoutes::MARKER),
			[RootRoutes::MARKER_URL, '/index.php' . RootRoutes::MARKER_URL], true
		);
	}

	/** The same, and the addresses there need no `index.php`, as far as Nextcloud knows. */
	public function serverAnswersAtRoot(): bool {
		return $this->urlGenerator->linkToRoute(RootRoutes::MARKER) === RootRoutes::MARKER_URL;
	}

	/**
	 * Whether the Mastodon client API answers at the root of this instance.
	 * Clients build `https://<domain>/api/v1/...` and cannot be told the
	 * `/index.php/apps/social` prefix, so where Nextcloud does not let the app
	 * answer there (`serverRoutesAtRoot()`), no account can be added without a
	 * web-server rewrite. `/api/v1/instance` is probed as the first, token-free
	 * request a client makes.
	 */
	public function checkClientApiRoot(): bool {
		$known = (string)$this->cache->get(self::CACHE_PREFIX . 'clientapi');
		if ($known !== '') {
			return $known === 'true';
		}

		$this->attempts = [];

		$address = $this->configuredSocialBase();
		if ($address !== '' && $this->requestClientApi($address)) {
			return true;
		}

		if ($this->requestClientApi(
			$this->request->getServerProtocol() . '://' . $this->request->getServerHost()
		)) {
			return true;
		}

		if ($this->requestClientApi($this->urlGenerator->getBaseUrl())) {
			return true;
		}

		// a server that cannot open its own address has found nothing wrong,
		// and no rule is missing where Nextcloud answers there itself
		if ($this->serverAnswersAtRoot() && array_diff(array_column($this->attempts, 'reason'), ['unreachable']) === []) {
			$this->cache->set(self::CACHE_PREFIX . 'clientapi', 'true', 3600);
			$this->configService->setAppValue(ConfigService::CLIENT_API_ROOT, '1');

			return true;
		}

		$this->cache->set(
			self::CACHE_PREFIX . 'clientapi_why', (string)json_encode($this->attempts), 300
		);
		$this->configService->setAppValue(ConfigService::CLIENT_API_ROOT, '0');

		// Failures are cached too, but briefly: this runs on every app page
		// load for an administrator, who should see a fixed web server soon.
		$this->cache->set(self::CACHE_PREFIX . 'clientapi', 'false', 300);

		return false;
	}

	/**
	 * One probe of `<base>/api/v1/instance`. The body is checked too, so a
	 * login page or catch-all index at the root does not pass.
	 */
	private function requestClientApi(string $base): bool {
		try {
			$scheme = strtolower((string)parse_url($base, PHP_URL_SCHEME));
			if (!in_array($scheme, ['http', 'https'], true)) {
				// not recorded: a base that is not a URL is this app having
				// nothing to try, not something an administrator can act on
				return false;
			}

			$status = 0;
			$raw = $this->curl->doRequest('get', rtrim($base, '/') . '/api/v1/instance', [
				'allow_local_address' => $this->isConfiguredBase($base),
				'verify' => (bool)$this->config->getSystemValue('social.checkssl', true),
				'json_headers' => false,
				'accept_errors' => true,
			], $contentType, $status);
			if ($status !== Http::STATUS_OK) {
				// 404 is what both a missing rule and a rule pointing at the
				// wrong document root produce
				$this->noted($base, $status, 'status');

				return false;
			}

			$body = json_decode($raw, true);
			if (!is_array($body) || !array_key_exists('uri', $body)) {
				// something answered, and it was not this app: a login page, a
				// catch-all index, another server's error page
				$this->noted($base, $status, 'not-social');

				return false;
			}

			$this->cache->set(self::CACHE_PREFIX . 'clientapi', 'true', 3600);
			$this->configService->setAppValue(ConfigService::CLIENT_API_ROOT, '1');
			$this->configService->setAppValue(
				ConfigService::CLIENT_API_SCHEME, $this->answeredInScheme($scheme, $raw) ? '1' : '0'
			);

			return true;
		} catch (Exception $e) {
			// nothing was reachable there at all -- a refused connection or a
			// name that does not resolve -- or the certificate is one that
			// clients will not accept either
			$why = str_replace($base, '', $e->getMessage());
			$this->noted($base, 0, preg_match('/certificate|SSL|TLS/i', $why) === 1 ? 'certificate' : 'unreachable');
		}

		return false;
	}

	/**
	 * Whether the web server hands `/api/v1/streaming` at the root of the
	 * domain to the streaming daemon, asked of the daemon's health address.
	 * Only meaningful while the daemon runs.
	 */
	public function checkStreamingRoot(): bool {
		$base = $this->configuredSocialBase();
		if ($base === '') {
			return false;
		}
		try {
			$status = 0;
			$body = $this->curl->doRequest('get', $base . '/api/v1/streaming/health', [
				'allow_local_address' => $this->isConfiguredBase($base),
				'verify' => (bool)$this->config->getSystemValue('social.checkssl', true),
				'json_headers' => false,
				'accept_errors' => true,
				'timeout' => 5,
			], $contentType, $status);

			return $status === Http::STATUS_OK && trim($body) === 'OK';
		} catch (Exception $e) {
			return false;
		}
	}

	/**
	 * Whether the answer's own addresses use the scheme it was asked over. A
	 * proxy that does not pass the scheme (Apache's `mod_proxy` without
	 * `RequestHeader set X-Forwarded-Proto`) makes Nextcloud build http URLs
	 * on an https site, which iOS clients refuse without explanation.
	 */
	private function answeredInScheme(string $scheme, string $body): bool {
		if ($scheme !== 'https') {
			// asked over plain HTTP, so http:// in the answer is the truth
			return true;
		}

		return !str_contains($body, '"http://') && !str_contains($body, '"http:\\/\\/');
	}

	/** Makes the next checks ask again, for an administrator who has just changed something. */
	public function forgetResults(): void {
		foreach (['wellknown', 'accountdomain', 'clientapi', 'clientapi_why'] as $result) {
			$this->cache->remove(self::CACHE_PREFIX . $result);
		}
	}

	/** Records one probe, without its body: a page may show this to anybody. */
	private function noted(string $base, int $status, string $reason): void {
		$this->attempts[] = ['base' => $base, 'status' => $status, 'reason' => $reason];
	}

	/**
	 * Whether the last successful probe came back with addresses in the scheme
	 * it was asked over. False only once a probe has found otherwise, so an
	 * instance nobody has checked does not accuse its own web server.
	 */
	public function clientApiSchemeIsWrong(): bool {
		return $this->configService->getAppValue(ConfigService::CLIENT_API_SCHEME) === '0';
	}

	/**
	 * Whether the root is known to work, without probing: the probe makes
	 * outbound requests, which an unauthenticated route must not trigger.
	 * The conclusion is stored as an app value, since a local APCu fallback
	 * cache is not shared between the web server and `occ`. A request Nextcloud
	 * itself was asked at the root needs no probe to say so; one that came
	 * through the web server's rules carries the app's own path.
	 */
	public function clientApiRootIsKnownGood(): bool {
		return $this->configService->getAppValue(ConfigService::CLIENT_API_ROOT) === '1'
			|| (RootRoutes::covers(RootRoutes::requestedPath($this->request)) && $this->serverAnswersAtRoot());
	}

	/**
	 * What the last failed run of the client-API probe saw.
	 *
	 * @return list<array{base: string, status: int, reason: string}>
	 */
	public function clientApiDiagnosis(): array {
		$raw = (string)$this->cache->get(self::CACHE_PREFIX . 'clientapi_why');
		if ($raw === '') {
			return $this->attempts;
		}

		$attempts = json_decode($raw, true);

		return is_array($attempts) ? array_values($attempts) : [];
	}

	private function requestWellKnown(string $base, string $username): bool {
		try {
			$scheme = strtolower((string)parse_url($base, PHP_URL_SCHEME));
			if (!in_array($scheme, ['http', 'https'], true)) {
				return false;
			}

			$url = $base . '/.well-known/webfinger?resource=acct:' . $username . '@' . parse_url($base, PHP_URL_HOST);
			$status = 0;
			$this->curl->doRequest('get', $url, [
				'allow_local_address' => $this->isConfiguredBase($base),
				'verify' => (bool)$this->config->getSystemValue('social.checkssl', true),
				'json_headers' => false,
				'accept_errors' => true,
			], $contentType, $status);
			if ($status === Http::STATUS_OK) {
				$this->cache->set(self::CACHE_PREFIX . 'wellknown', 'true', 3600);

				return true;
			}
		} catch (Exception $e) {
			// a 4xx from the peer, a refused connection, a bad URL: all of them
			// mean the same thing here, which is that the well-known endpoint
			// did not answer
		}

		return false;
	}
}
