<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Atproto\Client;

use Closure;
use OCA\Social\Atproto\Identity\CustomHandleService;
use OCA\Social\Atproto\Move\InboundMoveService;
use OCA\Social\Atproto\OAuth\AuthorizationServer;
use OCA\Social\Atproto\OAuth\OAuthException;
use OCA\Social\Atproto\Publisher\BlueskyBookmarks;
use OCA\Social\Atproto\Publisher\BlueskyMutes;
use OCA\Social\Atproto\Publisher\BlueskyThreadMutes;
use OCA\Social\Atproto\Publisher\VideoBlobService;
use OCA\Social\Atproto\Service\AtprotoConfig;
use OCA\Social\Atproto\Xrpc\XrpcBytes;
use OCA\Social\Atproto\Xrpc\XrpcException;
use OCA\Social\Exceptions\MoveErrorException;
use OCA\Social\Service\ModerationService;

/**
 * The XRPC surface for a Bluesky app signed in here (§6.2, §6.3): sessions,
 * its own account, writes and uploads, service-auth tokens for the video
 * service, PLC signatures (`PlcSignatureService`), preferences, and
 * `app.bsky.*` passed on to the AppView. Unauthenticated calls are
 * `XrpcService`'s; an account moving here is `InboundMoveService`'s.
 */
class ClientXrpc {
	public const UPLOAD = 'com.atproto.repo.uploadBlob';
	public const IMPORT = 'com.atproto.repo.importRepo';
	private const WRITES = ['com.atproto.repo.createRecord', 'com.atproto.repo.putRecord', 'com.atproto.repo.deleteRecord', 'com.atproto.repo.applyWrites'];
	/**
	 * Refused to every app: an OAuth app's password would outlive its
	 * sign-in, and a leaked app password could make or revoke the others.
	 * Bluesky's PDS takes `createAppPassword` only from a sign-in with the
	 * account password, which no app has here.
	 */
	private const APP_PASSWORD_MANAGEMENT = ['com.atproto.server.createAppPassword', 'com.atproto.server.revokeAppPassword'];
	/** what the session of an account moving here asks, beside what any session may */
	private const MOVE_QUERIES = [
		'com.atproto.server.checkAccountStatus', 'com.atproto.identity.getRecommendedDidCredentials', 'com.atproto.repo.listMissingBlobs',
	];
	private const MOVE_PROCEDURES = [
		'com.atproto.server.activateAccount', 'com.atproto.identity.submitPlcOperation',
	];
	/** what a picture upload may weigh: Bluesky takes pictures up to two megabytes, and a larger one is made to fit */
	public const MAX_BLOB = 5242880;
	/** what any upload may weigh: a video */
	public const MAX_UPLOAD = VideoBlobService::MAX_BYTES;

	public function __construct(
		private AtprotoConfig $config,
		private SessionService $sessions,
		private AppViewProxy $proxy,
		private Preferences $preferences,
		private WriteService $writes,
		private ServiceAuthGrant $grants,
		private AuthorizationServer $oauth,
		private ModerationService $moderation,
		private InboundMoveService $inbound,
		private BlueskyMutes $mutes,
		private BlueskyThreadMutes $threadMutes,
		private BlueskyBookmarks $bookmarks,
		private NotificationSettings $notificationSettings,
		private PlcSignatureService $plcSignatures,
		private CustomHandleService $customHandles,
		private AccountProcedures $account,
	) {
	}

	/**
	 * A query a signed-in app makes, or null when it is not one.
	 *
	 * @param array<string, string> $headers lower-cased names
	 * @throws XrpcException
	 */
	public function query(string $method, string $rawQuery, #[\SensitiveParameter] array $headers): array|XrpcBytes|null {
		if (!$this->config->isEnabled()) {
			return null;
		}
		$authorization = (string)($headers['authorization'] ?? '');
		parse_str($rawQuery, $params);
		if ($this->inbound->owns($authorization)) {
			return $this->isClientMethod($method) || in_array($method, self::MOVE_QUERIES, true)
				? $this->inbound->query($method, $params, $authorization)
				: null;
		}
		if (!$this->isClientMethod($method)) {
			return null;
		}
		$session = $this->signedIn($headers, $method, 'GET', $method === 'com.atproto.server.getSession');
		$permissions = $session->permissions();
		$audience = str_starts_with($method, 'com.atproto.server.') ? $this->config->serviceDid() : $this->audience($headers);
		$allowed = match ($method) {
			'com.atproto.server.getSession' => true,
			'com.atproto.server.getServiceAuth' => $permissions->mayCall(self::param($params, 'lxm'), self::param($params, 'aud')),
			// as on Bluesky's PDS, an app signed in with OAuth does not see the
			// app passwords, whatever it was granted
			'com.atproto.server.listAppPasswords' => $session->appPassword,
			default => $permissions->mayCall($method, $audience),
		};
		self::assertAllowed($allowed, 'call ' . $method);

		return match (true) {
			$method === 'com.atproto.server.getSession' => $this->sessions->describe($session),
			$method === 'com.atproto.server.listAppPasswords' => $this->sessions->listAppPasswords($session),
			$method === 'com.atproto.server.getServiceAuth' => $this->grants->grant(
				$session, self::param($params, 'aud'), self::param($params, 'lxm'), (int)self::param($params, 'exp')
			),
			$method === 'app.bsky.actor.getPreferences' => $this->preferences->get($session),
			$method === BlueskyBookmarks::LIST => $this->bookmarks->list($session, (int)self::param($params, 'limit'), self::param($params, 'cursor')),
			$method === NotificationSettings::GET => $this->notificationSettings->get($session),
			default => $this->proxy->forward($session, $method, 'get', $rawQuery, '', $headers),
		};
	}

	/**
	 * A procedure an app calls, or null when it is not one.
	 *
	 * @param array<string, string> $headers lower-cased names
	 * @throws XrpcException
	 */
	public function procedure(string $method, #[\SensitiveParameter] string $rawBody, #[\SensitiveParameter] array $headers, string $ip): array|XrpcBytes|null {
		if (!$this->config->isEnabled()) {
			return null;
		}
		$authorization = (string)($headers['authorization'] ?? '');
		if ($method === 'com.atproto.server.createAccount') {
			return $this->inbound->createAccount($authorization, self::json($rawBody), $ip);
		}
		if ($this->inbound->owns($authorization)) {
			return $this->isClientMethod($method) || in_array($method, self::MOVE_PROCEDURES, true)
				|| in_array($method, ['com.atproto.server.refreshSession', 'com.atproto.server.deleteSession'], true)
				? $this->inbound->procedure($method, $rawBody === '' ? [] : self::json($rawBody), $authorization)
				: null;
		}
		switch ($method) {
			case 'com.atproto.server.createSession':
				$body = self::json($rawBody);

				return $this->sessions->create((string)($body['identifier'] ?? ''), (string)($body['password'] ?? ''), $ip);
			case 'com.atproto.server.refreshSession':
				return $this->sessions->refresh((string)($headers['authorization'] ?? ''));
			case 'com.atproto.server.deleteSession':
				$this->sessions->delete((string)($headers['authorization'] ?? ''));

				return [];
		}
		if (in_array($method, AccountProcedures::REFUSED, true)) {
			$this->account->refuse($method);
		}
		if (in_array($method, PlcSignatureService::METHODS, true)) {
			return $this->plcSignatures->procedure($this->signedIn($headers, $method, 'POST'), $method, $rawBody === '' ? [] : self::json($rawBody));
		}
		if (!$this->isClientMethod($method)) {
			return null;
		}
		$session = $this->signedIn($headers, $method, 'POST', in_array($method, AccountProcedures::WHILE_DEACTIVATED, true));
		if (in_array($method, self::APP_PASSWORD_MANAGEMENT, true)) {
			throw new XrpcException(403, 'InsufficientScope', 'App passwords are made and revoked in the account\'s settings on this server, not by an app');
		}
		if (in_array($method, AccountProcedures::SIGNED_IN, true)) {
			return $this->account->signedIn($session, $method, $rawBody === '' ? [] : self::json($rawBody));
		}
		$body = $method === 'com.atproto.identity.updateHandle' ? self::json($rawBody) : [];
		$writes = in_array($method, self::WRITES, true) ? self::writesOf($method, self::json($rawBody)) : null;
		if ($writes !== null) {
			foreach ($writes as [$collection, $actions]) {
				$allowed = array_filter($actions, static fn (string $action): bool => $session->permissions()->mayWrite($collection, $action)) !== [];
				self::assertAllowed($allowed, implode(' or ', $actions) . ' records of ' . $collection);
			}
		} else {
			$audience = str_starts_with($method, 'com.atproto.server.') ? $this->config->serviceDid() : $this->audience($headers);
			$allowed = $method === 'com.atproto.identity.updateHandle'
				? $session->appPassword || $session->permissions()->mayUpdateHandle()
				: $session->permissions()->mayCall($method, $audience);
			self::assertAllowed($allowed, 'call ' . $method);
		}

		return match ($method) {
			'com.atproto.identity.updateHandle' => $this->updateHandle($session, self::requiredString($body, 'handle')),
			'app.bsky.actor.putPreferences' => $this->preferences->put($session, self::json($rawBody)),
			'com.atproto.repo.createRecord' => $this->writes->create($session, self::writeBody($rawBody)),
			'com.atproto.repo.putRecord' => $this->writes->put($session, self::writeBody($rawBody)),
			'com.atproto.repo.deleteRecord' => $this->writes->delete($session, self::json($rawBody)),
			'com.atproto.repo.applyWrites' => $this->writes->apply($session, self::writeBody($rawBody)),
			'com.atproto.moderation.createReport' => $this->writes->report($session, self::json($rawBody)),
			BlueskyMutes::MUTE, BlueskyMutes::UNMUTE => $this->mute($session, $method, $rawBody, $headers),
			BlueskyThreadMutes::MUTE, BlueskyThreadMutes::UNMUTE => $this->muteThread($session, $method, $rawBody, $headers),
			BlueskyBookmarks::CREATE, BlueskyBookmarks::DELETE => $this->bookmark($session, $method, $rawBody, $headers),
			NotificationSettings::PUT => $this->notificationSettings->put($session, self::json($rawBody)),
			default => $this->proxy->forward($session, $method, 'post', '', $rawBody, $headers),
		};
	}

	/**
	 * A thread mute an app makes: the AppView owns it, and the corresponding
	 * locally stored thread stops or resumes raising notifications here too.
	 *
	 * @param array<string, string> $headers
	 * @throws XrpcException
	 */
	private function muteThread(ClientSession $session, string $method, string $rawBody, #[\SensitiveParameter] array $headers): XrpcBytes {
		$answer = $this->proxy->forward($session, $method, 'post', '', $rawBody, $headers);
		if ($answer->status === 200) {
			$this->threadMutes->fromApp($session, $method, self::json($rawBody));
		}

		return $answer;
	}

	/**
	 * A bookmark an app sets or takes away: the AppView keeps it, and once it
	 * took it, it is the same here (`BlueskyBookmarks`).
	 *
	 * @param array<string, string> $headers
	 * @throws XrpcException
	 */
	private function bookmark(ClientSession $session, string $method, string $rawBody, #[\SensitiveParameter] array $headers): XrpcBytes {
		$answer = $this->proxy->forward($session, $method, 'post', '', $rawBody, $headers);
		if ($answer->status === 200) {
			$this->bookmarks->fromApp($session, $method, self::json($rawBody));
		}

		return $answer;
	}

	/**
	 * A mute an app makes: the AppView keeps it, and once it took it, it is
	 * made here too (`BlueskyMutes`).
	 *
	 * @param array<string, string> $headers
	 * @throws XrpcException
	 */
	private function mute(ClientSession $session, string $method, string $rawBody, #[\SensitiveParameter] array $headers): XrpcBytes {
		$answer = $this->proxy->forward($session, $method, 'post', '', $rawBody, $headers);
		if ($answer->status === 200) {
			$this->mutes->fromApp($session, $method, self::json($rawBody));
		}

		return $answer;
	}

	/**
	 * Whether a method is answered for a signed-in app: its session, its
	 * writes, and what goes to the AppView.
	 */
	private function isClientMethod(string $method): bool {
		return str_starts_with($method, 'app.bsky.')
			|| str_starts_with($method, 'chat.bsky.')
			|| in_array($method, [
				'com.atproto.server.getSession', 'com.atproto.server.getServiceAuth',
				'com.atproto.server.createAppPassword', 'com.atproto.server.listAppPasswords', 'com.atproto.server.revokeAppPassword',
				'com.atproto.repo.createRecord', 'com.atproto.repo.putRecord', 'com.atproto.repo.deleteRecord',
				'com.atproto.repo.applyWrites', 'com.atproto.moderation.createReport',
				'com.atproto.identity.updateHandle',
				...AccountProcedures::SIGNED_IN,
			], true);
	}

	/** @throws XrpcException */
	private function updateHandle(ClientSession $session, string $handle): array {
		try {
			$this->customHandles->set($session->identity, $handle);
		} catch (MoveErrorException $e) {
			$error = match ($e->errorCode) {
				'handle-in-use' => 'HandleNotAvailable',
				'handle-not-verified' => 'HandleNotVerified',
				'identity-inactive' => 'AccountNotActive',
				default => 'InvalidHandle',
			};

			throw new XrpcException(400, $error, $e->getMessage());
		}

		return [];
	}

	/** @throws XrpcException */
	private static function requiredString(array $body, string $name): string {
		if (!is_string($body[$name] ?? null) || trim($body[$name]) === '') {
			throw XrpcException::invalidRequest('A non-empty ' . $name . ' is required');
		}

		return $body[$name];
	}

	/**
	 * `com.atproto.repo.uploadBlob`, from a file the body was copied to, by a
	 * signed-in app or by Bluesky's video service (`getServiceAuth`). Only a
	 * video may exceed a picture's limit; the type is sniffed from the bytes,
	 * not taken from `Content-Type`.
	 *
	 * @param array<string, string> $headers lower-cased names
	 * @throws XrpcException
	 */
	public function upload(string $path, #[\SensitiveParameter] array $headers): array {
		return $this->uploader($headers)($path);
	}

	/**
	 * Who may upload, checked from the headers before the body is read. The
	 * token is verified only here, since DPoP proofs and service-auth tokens are
	 * single use. The answer takes the file the body was copied to.
	 *
	 * @param array<string, string> $headers lower-cased names
	 * @return Closure(string): array
	 * @throws XrpcException
	 */
	public function uploader(#[\SensitiveParameter] array $headers): Closure {
		if (!$this->config->isEnabled()) {
			throw XrpcException::notImplemented(self::UPLOAD);
		}
		$authorization = (string)($headers['authorization'] ?? '');
		if (trim($authorization) === '') {
			throw XrpcException::authenticationRequired();
		}
		if ($this->inbound->owns($authorization)) {
			$this->inbound->assertSession($authorization);

			return fn (string $path): array => $this->inbound->upload($path, $authorization);
		}
		$session = $this->grants->uploader($authorization);
		$granted = $session !== null;
		if ($session === null) {
			$session = $this->signedIn($headers, self::UPLOAD, 'POST');
		} else {
			$this->assertNotSuspended($session);
		}

		return function (string $path) use ($session, $granted, $headers): array {
			$size = (int)filesize($path);
			$sniffed = (string)mime_content_type($path);
			if (!$granted) {
				self::assertAllowed($session->permissions()->mayUpload($sniffed), 'upload files of this type');
			}
			if ($size > (str_starts_with($sniffed, 'video/') ? self::MAX_UPLOAD : self::MAX_BLOB)) {
				throw new XrpcException(413, 'BlobTooLarge', 'This file is too large');
			}

			return $this->writes->upload($session, $path, (string)($headers['content-type'] ?? ''));
		};
	}

	/**
	 * `com.atproto.repo.importRepo`, from a file the CAR was copied to: only
	 * for an account moving here.
	 *
	 * @param array<string, string> $headers lower-cased names
	 * @throws XrpcException
	 */
	public function importRepo(string $path, #[\SensitiveParameter] array $headers): array {
		return $this->importer($headers)($path);
	}

	/**
	 * Who may import a repository, checked from the headers alone, before
	 * the CAR is read. The answer takes the file it was copied to.
	 *
	 * @param array<string, string> $headers lower-cased names
	 * @return Closure(string): array
	 * @throws XrpcException
	 */
	public function importer(#[\SensitiveParameter] array $headers): Closure {
		if (!$this->config->isEnabled()) {
			throw XrpcException::notImplemented(self::IMPORT);
		}
		$authorization = (string)($headers['authorization'] ?? '');
		if (trim($authorization) === '') {
			throw XrpcException::authenticationRequired();
		}
		if ($this->inbound->owns($authorization)) {
			$this->inbound->assertSession($authorization);

			return fn (string $path): array => $this->inbound->importRepo($path, $authorization);
		}
		$this->signedIn($headers, self::IMPORT, 'POST');

		throw XrpcException::invalidRequest('A repository is imported here only when an account moves here');
	}

	/**
	 * The signed-in account: by an app password session's bearer token, or
	 * an OAuth session's DPoP-bound one. Anything but `getSession` needs the
	 * account-wide scope an app password has and an OAuth app may be given.
	 *
	 * @param bool $whileDeactivated whether an app password session of an
	 *                               account a Bluesky app switched off may make the call
	 * @throws XrpcException
	 */
	private function signedIn(#[\SensitiveParameter] array $headers, string $method, string $verb, bool $whileDeactivated = false): ClientSession {
		$authorization = (string)($headers['authorization'] ?? '');
		if (str_starts_with($authorization, 'DPoP ')) {
			try {
				$session = $this->oauth->authenticate($authorization, (string)($headers['dpop'] ?? ''), $verb, $this->oauth->issuer() . '/xrpc/' . $method);
			} catch (OAuthException $e) {
				throw new XrpcException($e->status, $e->error === 'use_dpop_nonce' ? 'UseDpopNonce' : 'InvalidToken', $e->getMessage(), $e->headers);
			}
		} else {
			$session = $this->sessions->authenticate($authorization, $whileDeactivated);
		}
		if ($session === null) {
			throw XrpcException::authenticationRequired();
		}
		$this->assertNotSuspended($session);

		return $session;
	}

	/**
	 * The service a call is for: what `atproto-proxy` names, else the
	 * AppView's.
	 */
	private function audience(#[\SensitiveParameter] array $headers): string {
		$proxy = trim((string)($headers['atproto-proxy'] ?? ''));

		return $proxy !== '' ? $proxy : $this->config->appViewDid() . '#bsky_appview';
	}

	/**
	 * The collections a write touches, each with the actions any one of which
	 * allows it: `putRecord` both makes and replaces.
	 *
	 * @return list<array{0: string, 1: list<string>}>
	 */
	private static function writesOf(string $method, array $body): array {
		$collection = (string)($body['collection'] ?? '');

		switch ($method) {
			case 'com.atproto.repo.createRecord':
				return [[$collection, ['create']]];
			case 'com.atproto.repo.putRecord':
				return [[$collection, ['update', 'create']]];
			case 'com.atproto.repo.deleteRecord':
				return [[$collection, ['delete']]];
		}
		$writes = [];
		foreach (is_array($body['writes'] ?? null) ? $body['writes'] : [] as $write) {
			$write = is_array($write) ? $write : [];
			$action = match ((string)($write['$type'] ?? '')) {
				'com.atproto.repo.applyWrites#create' => 'create',
				'com.atproto.repo.applyWrites#update' => 'update',
				default => 'delete',
			};
			$writes[] = [(string)($write['collection'] ?? ''), [$action]];
		}

		return $writes;
	}

	/**
	 * @throws XrpcException
	 */
	private static function assertAllowed(bool $allowed, string $what): void {
		if (!$allowed) {
			throw new XrpcException(403, 'InsufficientScope', 'This app was not allowed to ' . $what);
		}
	}

	/**
	 * @throws XrpcException
	 */
	private function assertNotSuspended(ClientSession $session): void {
		if ($this->moderation->isSuspended($session->identity->actorId)) {
			throw new XrpcException(400, 'AccountTakedown', 'This account is suspended');
		}
	}

	private static function param(array $params, string $name): string {
		return is_string($params[$name] ?? null) ? $params[$name] : '';
	}

	/**
	 * @throws XrpcException
	 */
	private static function json(string $raw): array {
		$decoded = json_decode($raw, true);
		if (!is_array($decoded)) {
			throw XrpcException::invalidRequest('A JSON body is expected');
		}

		return $decoded;
	}

	/**
	 * The body of a write, as json() reads it, except that in a record kept as
	 * written (WriteService::KEPT_AS_WRITTEN) empty or numeric-key objects stay
	 * maps (`stdClass`, see DagCbor): that record is stored as is, so its CID
	 * must be the one the app computed.
	 *
	 * @throws XrpcException
	 */
	private static function writeBody(string $raw): array {
		$body = self::json($raw);
		$objects = json_decode($raw);
		$kept = static fn (mixed $collection): bool => is_string($collection) && WriteService::keepsAsWritten($collection);
		if (isset($body['record']) && $kept($body['collection'] ?? null) && $objects instanceof \stdClass) {
			$body['record'] = self::keepingEmptyMaps($objects->record);
		}
		if (is_array($body['writes'] ?? null) && $objects instanceof \stdClass && is_array($objects->writes ?? null)) {
			foreach ($body['writes'] as $i => $write) {
				if (is_array($write) && isset($write['value']) && $kept($write['collection'] ?? null) && ($objects->writes[$i] ?? null) instanceof \stdClass) {
					$body['writes'][$i]['value'] = self::keepingEmptyMaps($objects->writes[$i]->value);
				}
			}
		}

		return $body;
	}

	private static function keepingEmptyMaps(mixed $value): mixed {
		if ($value instanceof \stdClass) {
			$value = get_object_vars($value);
			if ($value === [] || array_filter(array_keys($value), 'is_int') !== []) {
				return (object)array_map(self::keepingEmptyMaps(...), $value);
			}
		}

		return is_array($value) ? array_map(self::keepingEmptyMaps(...), $value) : $value;
	}
}
