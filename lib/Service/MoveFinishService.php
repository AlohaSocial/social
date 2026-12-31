<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\AppInfo\Application;
use OCA\Social\Atproto\Move\BlueskyAfterMoveOut;
use OCA\Social\Exceptions\InvalidResourceException;
use OCA\Social\Exceptions\MoveErrorException;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCP\IConfig;
use OCP\IURLGenerator;
use OCP\Security\ISecureRandom;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Finishes a move from the new side when the old server is this app too:
 * Mastodon has no API for it, but between two instances of this app this one
 * registers itself on the old one as an OAuth application asking only for
 * `write:migration`, sends the person there to consent, and with the token
 * calls the old instance's move route naming this account.
 *
 * The old instance grants that scope only to a registration asking for it
 * alone with this callback, moves only to an account on the callback's host
 * (`ClientService::migrationScopeProblem()`, `MigrationApiController`), and
 * checks the target's `alsoKnownAs`, which the move-in here set.
 */
class MoveFinishService {
	public const SCOPE = 'write:migration';
	/** how long a started finish waits for the person to come back, in seconds */
	public const TTL = 900;

	/** Mastodon and the forks that kept its settings, as NodeInfo names them. */
	private const MASTODON = ['mastodon', 'hometown', 'glitch-soc'];
	private const PENDING = 'move_finish';
	private const TIMEOUT = 15;
	/** The code of a finish that failed for a reason the person cannot act on. */
	private const FAILED = 'move-failed';

	public function __construct(
		private MigrationService $migrationService,
		private FediverseDirectoryService $directoryService,
		private CurlService $curlService,
		private ConfigService $configService,
		private AccountService $accountService,
		private IConfig $config,
		private IURLGenerator $urlGenerator,
		private ISecureRandom $secureRandom,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Whether the old account's server is this app, which is what makes the
	 * last step doable from here. Asked of NodeInfo, so it costs two requests,
	 * on the server's own port when it has one.
	 */
	public function canFinish(Person $old): bool {
		$authority = ConfigService::authorityOf($old->getId());
		$scheme = (string)parse_url($old->getId(), PHP_URL_SCHEME);
		if ($authority === '' || !in_array($scheme, ['https', 'http'], true)) {
			return false;
		}

		return Application::isSocialSoftwareName($this->directoryService->softwareName($authority, $scheme));
	}

	/**
	 * Where a Mastodon account is moved from: its server has no API for the
	 * step, but the form is always at the same address. '' for other software.
	 */
	public function moveUrl(Person $old): string {
		$authority = ConfigService::authorityOf($old->getId());
		$scheme = (string)parse_url($old->getId(), PHP_URL_SCHEME);
		if ($authority === '' || !in_array($scheme, ['https', 'http'], true)
			|| !in_array($this->directoryService->softwareName($authority, $scheme), self::MASTODON, true)) {
			return '';
		}

		return $scheme . '://' . $authority . '/settings/migration';
	}

	/**
	 * Registers this instance with the old one and says where to send the
	 * person: the old instance's consent page, asking for the one scope.
	 *
	 * @return string the authorize URL
	 * @throws MoveErrorException finish-not-possible when the old server is not this app,
	 *                            old-server-refused when it will not register us
	 */
	public function start(string $userId, string $handle, string $bluesky = BlueskyAfterMoveOut::DEACTIVATE): string {
		$old = $this->migrationService->resolveActor($handle);
		if (!$this->canFinish($old)) {
			throw new MoveErrorException(
				'the old account is not on an Aloha Social server; finish the move there, with its own button',
				'finish-not-possible'
			);
		}
		$base = self::baseOf($old->getId());
		$callback = $this->urlGenerator->linkToRouteAbsolute('social.Migration.moveInFinishCallback');

		$app = $this->post($base . '/api/v1/apps', [
			'client_name' => 'Aloha Social at ' . $this->configService->getSocialAddress(),
			'redirect_uris' => $callback,
			'scopes' => self::SCOPE,
			'website' => $this->configService->getSocialUrl(),
		]);
		$clientId = (string)($app['client_id'] ?? '');
		$clientSecret = (string)($app['client_secret'] ?? '');
		if ($clientId === '' || $clientSecret === '') {
			throw new MoveErrorException('the old server would not register this one as an application', 'old-server-refused');
		}

		$state = $this->secureRandom->generate(32, ISecureRandom::CHAR_ALPHANUMERIC);
		$this->store($userId, [
			'status' => 'pending',
			'state' => $state,
			'base' => $base,
			'old' => $old->getId(),
			'acct' => $old->getAccount(),
			'client_id' => $clientId,
			'client_secret' => $clientSecret,
			'callback' => $callback,
			'bluesky' => $bluesky,
			'created' => time(),
		]);

		return $base . '/oauth/authorize?' . http_build_query([
			'response_type' => 'code',
			'client_id' => $clientId,
			'redirect_uri' => $callback,
			'scope' => self::SCOPE,
			'state' => $state,
		]);
	}

	/**
	 * The person is back with a code: turns it into a token and has the old
	 * instance move the followers here. What came of it is kept for the page.
	 *
	 * @return array<string, mixed> the status afterwards
	 * @throws InvalidResourceException when nothing was started, the state is wrong or the old server refused
	 */
	public function finish(string $userId, string $code, string $state): array {
		$pending = $this->pending($userId);
		if ($pending === null || ($pending['status'] ?? '') !== 'pending') {
			throw new InvalidResourceException('no move was started from here');
		}
		if ((int)$pending['created'] < time() - self::TTL) {
			$expired = self::expired();
			$this->store($userId, ['status' => 'failed', 'acct' => $pending['acct']] + ImportQueueService::failureOf($expired));
			throw $expired;
		}
		if ($code === '' || !hash_equals((string)$pending['state'], $state)) {
			throw new InvalidResourceException('this is not the move that was started');
		}

		try {
			$token = $this->post($pending['base'] . '/oauth/token', [
				'grant_type' => 'authorization_code',
				'code' => $code,
				'client_id' => $pending['client_id'],
				'client_secret' => $pending['client_secret'],
				'redirect_uri' => $pending['callback'],
			]);
			$accessToken = (string)($token['access_token'] ?? '');
			if ($accessToken === '') {
				throw new MoveErrorException('the old server did not hand out a token', 'old-server-refused');
			}

			// by id rather than by handle: the old server parses a handle, and one on
			// a bare hostname would not be one
			$actor = $this->accountService->getActorFromUserId($userId);
			$moved = $this->post(
				$pending['base'] . '/api/v1/migration/move/authorized',
				['target' => $actor->getId(), 'bluesky' => (string)($pending['bluesky'] ?? BlueskyAfterMoveOut::DEACTIVATE)],
				['Authorization' => 'Bearer ' . $accessToken]
			);
			if (($moved['moved_to'] ?? '') === '') {
				throw new MoveErrorException(
					'the old server refused the move: ' . (string)($moved['error'] ?? 'no answer'),
					'old-server-refused'
				);
			}
		} catch (Throwable $e) {
			$this->logger->notice('[MoveFinishService] finishing a move from here failed', [
				'userId' => $userId, 'old' => $pending['old'], 'exception' => $e,
			]);
			$this->store($userId, ['status' => 'failed', 'acct' => $pending['acct']] + ImportQueueService::failureOf($e, self::FAILED));

			throw $e instanceof InvalidResourceException ? $e : new InvalidResourceException($e->getMessage(), 0, $e);
		}

		$this->store($userId, ['status' => 'done', 'acct' => $pending['acct'], 'old' => $pending['old'], 'at' => time()]);

		return $this->status($userId);
	}

	/**
	 * Where a finish started from here stands, for the page: `none`,
	 * `pending`, `done` or `failed`, with the old account, and for a failure
	 * its code with the English sentence of a refusal.
	 *
	 * @return array{status: string, acct: string, at: int, code: string, error: string}
	 */
	public function status(string $userId): array {
		$pending = $this->pending($userId);
		if ($pending === null) {
			return ['status' => 'none', 'acct' => '', 'at' => 0, 'code' => '', 'error' => ''];
		}
		$status = (string)($pending['status'] ?? 'none');
		if ($status === 'pending' && (int)($pending['created'] ?? 0) < time() - self::TTL) {
			$status = 'failed';
			$pending = ImportQueueService::failureOf(self::expired()) + $pending;
		}

		return [
			'status' => $status,
			'acct' => (string)($pending['acct'] ?? ''),
			'at' => (int)($pending['at'] ?? 0),
			'code' => (string)($pending['code'] ?? ($status === 'failed' ? self::FAILED : '')),
			'error' => (string)($pending['error'] ?? ''),
		];
	}

	private static function expired(): MoveErrorException {
		return new MoveErrorException('the move took too long to confirm; start it again', 'move-confirm-expired');
	}

	/** The app's base URL on the old server, off the actor id it serves. */
	private static function baseOf(string $actorId): string {
		$cut = strrpos($actorId, '/@');
		if ($cut === false) {
			throw new MoveErrorException('the old account does not look like one of this app', 'finish-not-possible');
		}

		return substr($actorId, 0, $cut);
	}

	/**
	 * A JSON POST to the old server through the guarded client, with its
	 * federation and local-address checks; a non-2xx answer throws.
	 *
	 * @param array<string, string> $body
	 * @param array<string, string> $headers
	 * @return array<string, mixed>
	 */
	private function post(string $url, array $body, array $headers = []): array {
		try {
			return $this->curlService->retrieveJson('post', $url, [
				'timeout' => self::TIMEOUT,
				'json_headers' => false,
				'headers' => $headers + ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
				'body' => (string)json_encode($body),
			]);
		} catch (Throwable $e) {
			$status = $e->getCode() > 0 ? ' status ' . $e->getCode() : '';
			throw new MoveErrorException(
				'the old server answered ' . (string)parse_url($url, PHP_URL_PATH) . ' with' . $status . ': ' . $e->getMessage(),
				'old-server-refused',
				$e
			);
		}
	}

	/** @return array<string, mixed>|null */
	private function pending(string $userId): ?array {
		$stored = json_decode($this->config->getUserValue($userId, Application::APP_ID, self::PENDING, ''), true);

		return is_array($stored) ? $stored : null;
	}

	/** @param array<string, mixed> $data */
	private function store(string $userId, array $data): void {
		$this->config->setUserValue($userId, Application::APP_ID, self::PENDING, (string)json_encode($data));
	}
}
