<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Atproto\Service;

use OCA\Social\Atproto\AppView\AppViewClient;
use OCA\Social\Atproto\Firehose\EventService;
use OCA\Social\Atproto\Firehose\FirehoseDaemon;
use OCA\Social\Atproto\Identity\HandleMapper;
use OCA\Social\Atproto\Identity\IdentityService;
use OCA\Social\Atproto\Identity\InstanceKeyService;
use OCA\Social\Atproto\Identity\KeySealService;
use OCA\Social\Atproto\Model\Identity;
use OCA\Social\Atproto\Moderation\Blocklist;
use OCA\Social\Atproto\Reader\Jetstream\JetstreamListener;
use OCA\Social\Controller\AtprotoWellKnownController;
use OCA\Social\Db\ActorsRequest;
use OCA\Social\Db\AtprotoRepoRequest;
use OCA\Social\Db\AtprotoWatchRequest;
use OCA\Social\Db\CoreRequestBuilder;
use OCA\Social\Exceptions\AtprotoIdentityNotFoundException;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\CurlService;
use OCA\Social\Service\DurableCache;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IL10N;
use Throwable;

/**
 * What the administrator sees of the Bluesky side: settings, numbers, the
 * daemon, and the PDS requirements. Network checks are cached so the page
 * does not probe the instance on every load.
 */
class AtprotoStatusService {
	/** The `DurableCache` namespace of the last checks, the health check job's included. */
	private const CACHE_KEY = 'social_atproto_checks';
	private const CACHE_OK = 3600;
	private const CACHE_FAILED = 300;
	private const MAX_LISTED_HANDLES = 20;
	/** seconds after which no further account address is asked */
	private const HANDLES_SECONDS = 15;

	public function __construct(
		private AtprotoConfig $config,
		private ConfigService $configService,
		private IdentityService $identities,
		private InstanceKeyService $instanceKeys,
		private EventService $events,
		private FirehoseDaemon $daemon,
		private AtprotoRepoRequest $repoRequest,
		private CurlService $curlService,
		private IConfig $systemConfig,
		private DurableCache $durableCache,
		private ITimeFactory $time,
		private IL10N $l10n,
		private ?AtprotoWatchRequest $watches = null,
		private ?Blocklist $blocklist = null,
		private ?JetstreamListener $listener = null,
		private ?KeySealService $keySeals = null,
		private ?AppViewClient $appView = null,
		private ?ActorsRequest $actors = null,
		private ?ServiceRunner $services = null,
	) {
	}

	/**
	 * Everything the admin section draws.
	 */
	public function current(): array {
		return [
			'settings' => $this->config->export(),
			'status' => [
				'handle_host' => $this->safe(fn (): string => $this->config->handleHost()),
				'pds_endpoint' => $this->safe(fn (): string => $this->config->pdsEndpoint()),
				'install' => $this->install(),
				'service_did' => $this->safe(fn (): string => $this->config->serviceDid()),
				'identities' => $this->identities->count(),
				// of those, the ones their owners switched off for Bluesky
				'identities_off' => $this->identities->countDeactivated(),
				'repositories' => $this->repoRequest->countHeads(),
				'events_in_window' => $this->events->countInWindow(),
				'head_seq' => $this->events->latestSeq(),
				'relay_crawl' => $this->relayCrawlStatus(),
				// Reading Bluesky: followed authors and notification accounts, and how far
				// behind the slowest of each is.
				'reading' => $this->reading(),
				'blocks' => $this->blocklist?->list() ?? [],
				'rotation_key_age' => $this->rotationKeyAgeDays(),
				'daemon' => $this->daemon->status(),
				// whether Nextcloud runs it, or could
				'service' => ['managed' => $this->services?->isManaged() ?? false, 'possible' => $this->services?->isPossible() ?? false],
				// the Jetstream listener, where one is configured
				'listener' => $this->config->jetstream() === '' ? null : $this->listener?->status(),
			],
			'checks' => $this->checks(),
		];
	}

	/**
	 * Where Nextcloud is installed and which system user it runs as, for the
	 * commands the card offers to copy.
	 *
	 * @return array{path: string, user: string, config_writable: bool, handles: list<string>} '' for what cannot be told
	 */
	private function install(): array {
		$user = function_exists('posix_getpwuid') ? posix_getpwuid(posix_geteuid()) : false;

		return [
			'path' => \OC::$SERVERROOT,
			'user' => is_array($user) ? $user['name'] : '',
			'config_writable' => !(bool)$this->systemConfig->getSystemValue('config_is_read_only', false),
			'handles' => $this->safe(fn (): array => $this->listedHandles(), []),
		];
	}

	/**
	 * The address of every local account, for a certificate that lists them.
	 *
	 * @return list<string> empty with more than MAX_LISTED_HANDLES accounts,
	 *                      where only a wildcard certificate makes sense
	 */
	private function listedHandles(): array {
		$handles = $this->accountHandles(self::MAX_LISTED_HANDLES + 1);

		return count($handles) > self::MAX_LISTED_HANDLES ? [] : $handles;
	}

	/** @return list<string> the addresses of the first local accounts, whether they are on Bluesky or would be */
	private function accountHandles(int $limit): array {
		$handles = [];
		foreach ($this->actors?->getPage($limit) ?? [] as $actor) {
			try {
				// a name on a person's own domain has a certificate of theirs
				$handles[] = $this->identities->getByActorId($actor->getId())->assignedHandle();
			} catch (AtprotoIdentityNotFoundException) {
				$handles[] = HandleMapper::handle($actor->getPreferredUsername(), $this->config->handleHost(), fn (string $handle): bool => in_array($handle, $handles, true) || $this->identities->handleTaken($handle));
			}
		}

		return $handles;
	}

	/** The last automatic request and whether any relay accepted it. */
	private function relayCrawlStatus(): array {
		$results = json_decode((string)$this->configService->getAppValue(ConfigService::ATPROTO_CRAWL_RESULTS), true);

		return [
			'attempted_at' => (int)$this->configService->getAppValue(ConfigService::ATPROTO_CRAWL_ATTEMPTED),
			'accepted_at' => (int)$this->configService->getAppValue(ConfigService::ATPROTO_CRAWL_ACCEPTED),
			'results' => is_array($results) ? $results : [],
		];
	}

	/**
	 * The requirements of §14.1, each with a state and what to do: `ok`,
	 * `error` for what keeps Bluesky from being switched on, `warning` for what
	 * is worth a look, and `waiting` for what has nothing to judge yet and
	 * needs nothing done.
	 *
	 * @return array<int, array{id: string, state: string, detail: string}>
	 */
	public function checks(bool $fresh = false): array {
		if (!$fresh) {
			$cached = $this->durableCache->getBuffer(self::CACHE_KEY, 'checks');
			// the details are translated: checks cached in another language are run again
			if (is_array($cached) && ($cached['language'] ?? '') === $this->l10n->getLanguageCode()) {
				return $cached['checks'];
			}
		}

		if (!$this->config->isEnabled() && !$fresh) {
			// nothing is probed for a switched-off instance; the switch runs the checks fresh
			return [];
		}
		$checks = [];
		$secure = $this->safe(fn (): bool => $this->config->isSecure(), false);
		$checks[] = ['id' => 'https', 'state' => $secure ? 'ok' : 'error', 'detail' => $secure ? '' : $this->l10n->t('This server does not use HTTPS. Bluesky requires it.')];
		$checks[] = $this->trustedDomainCheck();
		$checks[] = $this->rootCheck();
		$checks[] = $this->oauthReachabilityCheck();
		$checks[] = $this->wellKnownCheck();
		$daemon = $this->daemon->status();
		$checks[] = [
			'id' => 'daemon',
			'state' => ($daemon['running'] ?? false) ? 'ok' : 'error',
			'detail' => ($daemon['running'] ?? false) ? '' : $this->l10n->t('The Bluesky service is not running on this server. Set it up once, so that it always runs.'),
		];
		$checks[] = $this->firehoseCheck($daemon['running'] ?? false);
		$checks[] = $this->relayCheck();
		$identity = $this->identities->latestActive();
		$checks[] = $this->relayRepoCheck($identity);
		$checks[] = $this->didResolutionCheck($identity);
		$checks[] = $this->appViewProfileCheck($identity);
		$checks[] = $this->appViewPostCheck();
		if ($this->keySeals !== null) {
			$checks[] = $this->keysCheck();
		}

		$failed = count(array_filter($checks, static fn (array $check): bool => $check['state'] === 'error')) > 0;
		$this->durableCache->setBuffer(self::CACHE_KEY, 'checks', ['language' => $this->l10n->getLanguageCode(), 'checks' => $checks], $failed ? self::CACHE_FAILED : self::CACHE_OK);

		return $checks;
	}

	/** whether every requirement is met, for the switch */
	public function ready(bool $fresh = false): bool {
		foreach ($this->checks($fresh) as $check) {
			if ($check['state'] === 'error') {
				return false;
			}
		}

		return true;
	}

	/** Whether an active repository is still missing from configured relays or the public AppView. */
	public function hasRelayIndexingGap(): bool {
		if ($this->identities->latestActive() === null) {
			return false;
		}
		$watched = ['relay_repo', 'appview_profile', 'appview_post'];
		foreach ($this->checks() as $check) {
			if (in_array($check['id'] ?? '', $watched, true) && ($check['state'] ?? '') !== 'ok') {
				return true;
			}
		}

		return false;
	}

	private function trustedDomainCheck(): array {
		$host = $this->safe(fn (): string => $this->config->handleHost());
		$domains = $this->systemConfig->getSystemValue('trusted_domains', []);
		$wanted = '*.' . $host;
		$ok = is_array($domains) && in_array($wanted, $domains, true);

		return [
			'id' => 'trusted_domains',
			'state' => $ok ? 'ok' : 'error',
			'detail' => $ok ? '' : $this->l10n->t('Add %1$s to trusted_domains, so that addresses like %2$s work.', [$wanted, 'alice.' . $host]),
		];
	}

	/**
	 * Whether /xrpc/ reaches this app. Switched off, it answers nothing there
	 * but its health, so that is what is asked for then.
	 */
	private function rootCheck(): array {
		$endpoint = $this->safe(fn (): string => $this->config->pdsEndpoint());
		if ($this->config->isEnabled()) {
			$answer = $this->fetch($endpoint . '/xrpc/com.atproto.server.describeServer');
			$ok = $answer !== null && isset($answer['did']);
		} else {
			$answer = $this->fetch($endpoint . '/xrpc/_health');
			$ok = is_string($answer['version'] ?? null) && str_starts_with($answer['version'], 'aloha-social/');
		}

		return [
			'id' => 'xrpc_root',
			'state' => $ok ? 'ok' : 'error',
			'detail' => $ok ? '' : $this->l10n->t('%1$s does not reach Aloha Social. Add the proxy rules to your web server.', [$endpoint . '/xrpc/']),
		];
	}

	/** Verify the public OAuth discovery chain that Bluesky clients use to sign in. */
	private function oauthReachabilityCheck(): array {
		if (!$this->config->isEnabled()) {
			return $this->askedWhenOn('oauth_discovery');
		}
		$endpoint = rtrim($this->safe(fn (): string => $this->config->pdsEndpoint()), '/');
		$resource = $this->fetchOAuthMetadata($endpoint . '/.well-known/oauth-protected-resource');
		if ($resource === null || ($resource['resource'] ?? null) !== $endpoint || ($resource['authorization_servers'] ?? null) !== [$endpoint]) {
			return ['id' => 'oauth_discovery', 'state' => 'error', 'detail' => $this->l10n->t('%1$s does not work. Bluesky apps need it to sign in. Add the proxy rules to your web server.', [$endpoint . '/.well-known/oauth-protected-resource'])];
		}

		$metadata = $this->fetchOAuthMetadata($endpoint . '/.well-known/oauth-authorization-server');
		$valid = $metadata !== null
			&& ($metadata['issuer'] ?? null) === $endpoint
			&& ($metadata['pushed_authorization_request_endpoint'] ?? '') === $endpoint . '/oauth/par'
			&& ($metadata['authorization_endpoint'] ?? '') === $endpoint . '/oauth/authorize'
			&& ($metadata['token_endpoint'] ?? '') === $endpoint . '/oauth/token'
			&& ($metadata['require_pushed_authorization_requests'] ?? false) === true
			&& ($metadata['authorization_response_iss_parameter_supported'] ?? false) === true
			&& ($metadata['client_id_metadata_document_supported'] ?? false) === true
			&& ($metadata['require_request_uri_registration'] ?? true) !== false
			&& $this->containsAll($metadata['response_types_supported'] ?? null, ['code'])
			&& $this->containsAll($metadata['grant_types_supported'] ?? null, ['authorization_code', 'refresh_token'])
			&& $this->containsAll($metadata['code_challenge_methods_supported'] ?? null, ['S256'])
			&& $this->containsAll($metadata['token_endpoint_auth_methods_supported'] ?? null, ['none', 'private_key_jwt'])
			&& $this->containsAll($metadata['token_endpoint_auth_signing_alg_values_supported'] ?? null, ['ES256'])
			&& $this->containsAll($metadata['scopes_supported'] ?? null, ['atproto'])
			&& $this->containsAll($metadata['dpop_signing_alg_values_supported'] ?? null, ['ES256']);

		return [
			'id' => 'oauth_discovery',
			'state' => $valid ? 'ok' : 'error',
			'detail' => $valid ? '' : $this->l10n->t('%1$s does not give a correct answer. Bluesky apps need it to sign in. Check the proxy rules. Redirects do not work here.', [$endpoint . '/.well-known/oauth-authorization-server']),
		];
	}

	/** @param mixed $values */
	private function containsAll(mixed $values, array $required): bool {
		return is_array($values)
			&& array_is_list($values)
			&& count(array_filter($values, 'is_string')) === count($values)
			&& array_diff($required, $values) === [];
	}

	/** Discovery documents must be JSON responses, not redirects or HTML fallbacks. */
	private function fetchOAuthMetadata(string $url): ?array {
		$status = 0;
		try {
			$body = $this->curlService->doRequest('get', $url, [
				'timeout' => 5,
				'json_headers' => false,
				'accept_errors' => true,
				'max_redirects' => 0,
				'headers' => ['Accept' => 'application/json'],
				'allow_local_address' => !str_starts_with($url, 'https://'),
			], $contentType, $status);
		} catch (Throwable) {
			return null;
		}
		if ($status !== 200 || !is_string($contentType) || preg_match('/^application\/json(?:\s*;|$)/i', trim($contentType)) !== 1) {
			return null;
		}
		$decoded = json_decode($body, true);

		return is_array($decoded) ? $decoded : null;
	}

	/**
	 * A check of something this server only offers while Bluesky is on. The
	 * switch asks for it; until then there is no answer to judge.
	 */
	private function askedWhenOn(string $id): array {
		return ['id' => $id, 'state' => 'waiting', 'detail' => $this->l10n->t('This is checked when you switch Bluesky on.')];
	}

	/**
	 * Whether the address of every account answers from this app over a valid
	 * certificate. An account that is not on Bluesky yet, and a server where
	 * Bluesky is off, answer too, with a refusal of this app's own: so a
	 * missing certificate shows before anybody is registered.
	 */
	private function wellKnownCheck(): array {
		$host = $this->safe(fn (): string => $this->config->handleHost());
		$handles = $this->safe(fn (): array => $this->accountHandles(self::MAX_LISTED_HANDLES), []);
		$first = $this->identities->getAll(1)[0] ?? null;
		if ($handles === [] && $first !== null) {
			$handles = [$first->assignedHandle()];
		}
		if ($handles === []) {
			return ['id' => 'handle_host', 'state' => 'warning', 'detail' => $this->l10n->t('This cannot be tested before there is an account. Prepare it now: %1$s needs a DNS record, a certificate and a web server rule.', ['*.' . $host])];
		}

		$problems = [];
		$until = $this->time->getTime() + self::HANDLES_SECONDS;
		$asked = 0;
		foreach ($handles as $handle) {
			if ($asked > 0 && $this->time->getTime() >= $until) {
				break;
			}
			$asked++;
			$problem = $this->handleProblem($handle);
			if ($problem !== '') {
				$problems[$handle] = $problem;
			}
		}
		if ($problems === []) {
			return ['id' => 'handle_host', 'state' => 'ok', 'detail' => ''];
		}
		$detail = reset($problems);
		if (count($problems) > 1) {
			$detail .= ' ' . $this->l10n->t('The same goes for: %1$s.', [implode(', ', array_slice(array_keys($problems), 1))]);
		}

		// one account that cannot be found does not keep the others off Bluesky
		return ['id' => 'handle_host', 'state' => count($problems) === $asked ? 'error' : 'warning', 'detail' => $detail];
	}

	/** What keeps the address of an account from answering, '' for nothing. */
	private function handleProblem(string $handle): string {
		$scheme = $this->safe(fn (): bool => $this->config->isSecure(), false) ? 'https' : 'http';
		$status = 0;
		try {
			$body = trim($this->curlService->doRequest('get', $scheme . '://' . $handle . '/.well-known/atproto-did', ['timeout' => 5, 'json_headers' => false, 'accept_errors' => true, 'allow_local_address' => $scheme === 'http'], $contentType, $status));
		} catch (Throwable $e) {
			return $this->handleHostProblem($handle, 0, $e->getMessage());
		}
		$known = $status === 200 ? str_starts_with($body, 'did:') : in_array($body, AtprotoWellKnownController::REFUSALS, true);

		return $known ? '' : $this->handleHostProblem($handle, (int)$status, '');
	}

	/** Which of DNS, certificate and web server rule keeps a handle from answering. */
	private function handleHostProblem(string $handle, int $status, string $failure): string {
		return match (true) {
			preg_match('/cURL error (51|60)\b/', $failure) === 1 => $this->l10n->t('The certificate of this server is not valid for %1$s. It has to include this name, or it has expired.', [$handle]),
			preg_match('/cURL error 6\b|does not resolve/', $failure) === 1 => $this->l10n->t('There is no public DNS record for %1$s. Add one that points to this server.', [$handle]),
			$failure !== '' => $this->l10n->t('%1$s cannot be reached: %2$s', [$handle, $failure]),
			$status === 200 => $this->l10n->t('%1$s answers, but not with the identifier of the account. The web server rule for this address is missing or leads somewhere else.', [$handle]),
			default => $this->l10n->t('%1$s answers with HTTP %2$s. The web server rule for this address is missing or leads somewhere else.', [$handle, (string)$status]),
		};
	}

	private function firehoseCheck(bool $daemonRunning): array {
		if (!$this->config->isEnabled()) {
			return $this->askedWhenOn('firehose');
		}
		if (!$daemonRunning) {
			return ['id' => 'firehose', 'state' => 'error', 'detail' => $this->l10n->t('This cannot work while the Bluesky service is not running. Start the service first, then press Re-check.')];
		}
		$endpoint = $this->safe(fn (): string => $this->config->pdsEndpoint());
		$status = 0;
		$upgraded = false;
		try {
			$upgraded = $this->curlService->doWebSocketHandshake($endpoint . '/xrpc/com.atproto.sync.subscribeRepos', $status);
		} catch (Throwable) {
		}
		// Relays need the firehose, so without a working upgrade posts never
		// reach Bluesky. 426 is an answer from the service, or from the app when
		// the general /xrpc/ rule took the request.

		return [
			'id' => 'firehose',
			'state' => $upgraded ? 'ok' : 'error',
			'detail' => $upgraded ? '' : match ($status) {
				426 => $this->l10n->t('The web server passes the request on, but not as a WebSocket connection (HTTP 426). The WebSocket rule is missing, or it is below the other /xrpc/ rule.'),
				502, 503, 504 => $this->l10n->t('The service is running, but the web server does not reach it (HTTP %1$s). Check that the WebSocket rule uses the address of the service, normally 127.0.0.1:8787.', [(string)$status]),
				0 => $this->l10n->t('%1$s does not answer. Check that this server can open its own public address.', [$endpoint . '/xrpc/com.atproto.sync.subscribeRepos']),
				default => $this->l10n->t('The web server does not pass WebSocket connections on to the Bluesky service (HTTP %1$s). Add the WebSocket rule.', [(string)$status]),
			},
		];
	}

	/**
	 * What each relay says of this server (`com.atproto.sync.getHostStatus`):
	 * whether it crawls it, how many accounts it carries, whether it throttles
	 * or bans it. Past a relay's limits for a new server, posts stop reaching
	 * Bluesky. Never an error.
	 */
	private function relayCheck(): array {
		$host = (string)parse_url($this->safe(fn (): string => $this->config->pdsEndpoint()), PHP_URL_HOST);
		$relays = $this->config->relays();
		if ($host === '' || $relays === []) {
			return ['id' => 'relay_host', 'state' => 'warning', 'detail' => $this->l10n->t('No relay is configured, so posts do not reach Bluesky.')];
		}
		$nonPublicReason = $this->nonPublicHostReason($host);
		if ($nonPublicReason === null && !$this->config->isEnabled()) {
			return $this->askedWhenOn('relay_host');
		}
		$state = 'ok';
		$details = [];
		foreach ($relays as $relay) {
			$name = (string)parse_url($relay, PHP_URL_HOST);
			$answer = $this->fetchAnswer($relay . '/xrpc/com.atproto.sync.getHostStatus?hostname=' . rawurlencode($host));
			$status = (string)($answer['status'] ?? '');
			$accounts = (int)($answer['accountCount'] ?? 0);
			[$ok, $detail] = match (true) {
				($answer['error'] ?? '') === 'HostNotFound' && $nonPublicReason !== null => [false, $this->l10n->t('%1$s cannot reach this server, because %2$s is %3$s. Bluesky needs a public domain name with HTTPS.', [$name, $host, $nonPublicReason])],
				($answer['error'] ?? '') === 'HostNotFound' => [false, $this->l10n->t('%1$s does not know this server yet. Fix any errors in this list first. Then press “Tell the relays now”.', [$name])],
				$status === 'active', $status === 'idle' => [true, $this->l10n->n('%1$s: %2$s, %n account.', '%1$s: %2$s, %n accounts.', $accounts, [$name, $status])],
				$status === 'throttled' => [false, $this->l10n->n('%1$s limits this server to %n account. Ask the relay operator for a higher limit.', '%1$s limits this server to %n accounts. Ask the relay operator for a higher limit.', $accounts, [$name])],
				$status === 'banned' => [false, $this->l10n->t('%1$s has blocked this server. Posts do not reach Bluesky through this relay.', [$name])],
				$status === 'offline' => [false, $this->l10n->t('%1$s cannot connect to this server. Check that it can be reached from the internet.', [$name])],
				default => [false, $this->l10n->t('%1$s did not give a clear answer about this server.', [$name])],
			};
			$state = $ok ? $state : 'warning';
			$details[] = $detail;
		}

		return ['id' => 'relay_host', 'state' => $state, 'detail' => implode(' ', $details)];
	}

	private function nonPublicHostReason(string $host): ?string {
		if (filter_var($host, FILTER_VALIDATE_IP) !== false
			&& filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
			return $this->l10n->t('a private or reserved IP address');
		}

		$host = strtolower(rtrim($host, '.'));
		if (in_array($host, ['localhost', 'ip6-localhost'], true)
			|| preg_match('/\.(?:localhost|local|test|invalid|example|internal)$/D', $host) === 1
			|| str_ends_with($host, '.home.arpa')) {
			return $this->l10n->t('a local or reserved hostname');
		}

		return null;
	}

	private function didResolutionCheck(?Identity $identity): array {
		if ($identity === null) {
			return ['id' => 'did_resolution', 'state' => 'waiting', 'detail' => $this->l10n->t('This is checked once an account here is on Bluesky.')];
		}
		$document = $this->fetch($this->config->plcDirectory() . '/' . rawurlencode($identity->did));
		$services = is_array($document['service'] ?? null) ? $document['service'] : [];
		$pds = null;
		foreach ($services as $service) {
			if (is_array($service) && ($service['id'] ?? '') === '#atproto_pds') {
				$pds = $service['serviceEndpoint'] ?? null;
				break;
			}
		}
		$ok = ($document['id'] ?? '') === $identity->did && is_string($pds) && rtrim($pds, '/') === rtrim($this->config->pdsEndpoint(), '/');

		return ['id' => 'did_resolution', 'state' => $ok ? 'ok' : 'warning', 'detail' => $ok ? '' : $this->l10n->t('The Bluesky directory does not list an account of this server yet.')];
	}

	/** Whether each configured relay has synchronized an actual local repository. */
	private function relayRepoCheck(?Identity $identity): array {
		if ($identity === null) {
			return ['id' => 'relay_repo', 'state' => 'waiting', 'detail' => $this->l10n->t('This is checked once an account here is on Bluesky.')];
		}
		$relays = $this->config->relays();
		if ($relays === []) {
			return ['id' => 'relay_repo', 'state' => 'warning', 'detail' => $this->l10n->t('No relay is configured.')];
		}

		$state = 'ok';
		$details = [];
		foreach ($relays as $relay) {
			$name = (string)parse_url($relay, PHP_URL_HOST);
			$answer = $this->fetchAnswer($relay . '/xrpc/com.atproto.sync.getRepoStatus?did=' . rawurlencode($identity->did));
			if (($answer['did'] ?? '') === $identity->did && ($answer['active'] ?? false) === true) {
				$details[] = isset($answer['rev']) && is_string($answer['rev'])
					? $this->l10n->t('%1$s: repository active, revision %2$s.', [$name, $answer['rev']])
					: $this->l10n->t('%1$s: repository active.', [$name]);
				continue;
			}

			$state = 'warning';
			if (($answer['error'] ?? '') === 'RepoNotFound') {
				$details[] = $this->l10n->t('%1$s has not read the account %2$s yet. This is normal until the account writes its next public post.', [$name, $identity->handle]);
			} elseif (($answer['did'] ?? '') === $identity->did && ($answer['active'] ?? null) === false) {
				$details[] = $this->l10n->t('%1$s reports the account %2$s as %3$s.', [$name, $identity->handle, (string)($answer['status'] ?? 'inactive')]);
			} else {
				$details[] = $this->l10n->t('%1$s gave no clear answer about the account %2$s.', [$name, $identity->handle]);
			}
		}

		return ['id' => 'relay_repo', 'state' => $state, 'detail' => implode(' ', $details)];
	}

	private function appViewProfileCheck(?Identity $identity): array {
		if ($identity === null || $this->appView === null) {
			return ['id' => 'appview_profile', 'state' => 'waiting', 'detail' => $this->l10n->t('This is checked once an account here is on Bluesky.')];
		}
		try {
			$profile = $this->appView->query('app.bsky.actor.getProfile', ['actor' => $identity->did]);
			$ok = ($profile['did'] ?? '') === $identity->did;
		} catch (Throwable) {
			$profile = [];
			$ok = false;
		}
		if ($ok && ($profile['handle'] ?? '') === 'handle.invalid') {
			return ['id' => 'appview_profile', 'state' => 'warning', 'detail' => $this->l10n->t('Bluesky knows the account %1$s, but has not confirmed its name yet and shows “Invalid handle”. The next public post of the account makes Bluesky look again.', [$identity->handle])];
		}

		return ['id' => 'appview_profile', 'state' => $ok ? 'ok' : 'warning', 'detail' => $ok ? '' : $this->l10n->t('Bluesky does not show the account %1$s yet. It appears a few minutes after the next public post of the account.', [$identity->handle])];
	}

	private function appViewPostCheck(): array {
		$record = $this->repoRequest->latestActivePost();
		if ($record === null || $this->appView === null) {
			return ['id' => 'appview_post', 'state' => 'waiting', 'detail' => $this->l10n->t('This is checked after the first public post.')];
		}
		try {
			$answer = $this->appView->query('app.bsky.feed.getPostThread', ['uri' => $record->uri(), 'depth' => 0]);
			$post = $answer['thread']['post']['uri'] ?? '';
			$ok = $post === $record->uri();
		} catch (Throwable) {
			$ok = false;
		}

		return ['id' => 'appview_post', 'state' => $ok ? 'ok' : 'warning', 'detail' => $ok ? '' : $this->l10n->t('Bluesky does not show the newest post yet. This can take a while. If it does not change, check the relay and firehose lines.')];
	}

	/**
	 * A JSON answer whatever its status: an XRPC error is an object too.
	 */
	private function fetchAnswer(string $url): array {
		$status = 0;
		try {
			$body = $this->curlService->doRequest('get', $url, ['timeout' => 5, 'json_headers' => false, 'accept_errors' => true, 'headers' => ['Accept' => 'application/json'], 'allow_local_address' => !str_starts_with($url, 'https://')], $contentType, $status);
		} catch (Throwable) {
			return [];
		}
		$decoded = json_decode($body, true);

		return is_array($decoded) ? $decoded : [];
	}

	private function fetch(string $url): ?array {
		$status = 0;
		try {
			$body = $this->curlService->doRequest('get', $url, ['timeout' => 5, 'json_headers' => false, 'headers' => ['Accept' => 'application/json'], 'allow_local_address' => !str_starts_with($url, 'https://')], $contentType, $status);
		} catch (Throwable) {
			return null;
		}
		if ($status !== 200) {
			return null;
		}
		$decoded = json_decode($body, true);

		return is_array($decoded) ? $decoded : null;
	}

	/**
	 * Whether every sealed key still opens: after a change of the instance
	 * secret none does, and nothing can be signed until they are re-sealed.
	 */
	private function keysCheck(): array {
		$sealed = $this->safe(fn (): int => $this->keySeals?->countSealed() ?? 0, 0);

		return [
			'id' => 'keys',
			'state' => $sealed === 0 ? 'ok' : 'error',
			'detail' => $sealed === 0 ? '' : $this->l10n->n('%n key cannot be read, because the secret in config.php has changed. Run occ social:atproto:keys:reseal with the old secret in OC_OLD_SECRET.', '%n keys cannot be read, because the secret in config.php has changed. Run occ social:atproto:keys:reseal with the old secret in OC_OLD_SECRET.', $sealed),
		];
	}

	private function rotationKeyAgeDays(): int {
		$made = $this->instanceKeys->rotationKeyAge();

		return $made === 0 ? 0 : (int)floor(($this->time->getTime() - $made) / 86400);
	}

	/**
	 * @template T
	 * @param callable(): T $read
	 * @param T $fallback
	 * @return T
	 */
	private function safe(callable $read, mixed $fallback = ''): mixed {
		try {
			return $read();
		} catch (Throwable) {
			return $fallback;
		}
	}
	/**
	 * @return array{watches: int, lag: int, accounts: int, lag_notifications: int}
	 */
	private function reading(): array {
		if ($this->watches === null) {
			return ['watches' => 0, 'lag' => 0, 'accounts' => 0, 'lag_notifications' => 0];
		}
		$now = $this->time->getTime();

		return [
			'watches' => $this->watches->count(),
			'lag' => $this->watches->lag($now),
			'accounts' => $this->watches->count(CoreRequestBuilder::TABLE_ATPROTO_NOTIFY_CURSOR),
			'lag_notifications' => $this->watches->lag($now, CoreRequestBuilder::TABLE_ATPROTO_NOTIFY_CURSOR),
		];
	}

}
