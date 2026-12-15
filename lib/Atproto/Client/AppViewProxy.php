<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Atproto\Client;

use OCA\Social\Atproto\AppView\ServiceAuth;
use OCA\Social\Atproto\Identity\IdentityService;
use OCA\Social\Atproto\Protocol\Cid;
use OCA\Social\Atproto\Publisher\RecordMapper;
use OCA\Social\Atproto\Repository\RepositoryService;
use OCA\Social\Atproto\Service\AtprotoConfig;
use OCA\Social\Atproto\Xrpc\XrpcBytes;
use OCA\Social\Atproto\Xrpc\XrpcException;
use OCA\Social\Service\CurlService;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Passes a Bluesky app's AppView and chat (`chat.bsky.*`) calls on as the
 * signed-in account, with a token the account's key signs for the one method.
 * The app's own token never leaves here, and only the configured AppView and
 * chat service can be the target, whatever `atproto-proxy` says. Reports are
 * not proxied: they become reports here (`WriteService`).
 *
 * The AppView's answer goes back with the headers the app reads
 * (`PASSED_BACK`), and with the account's own profile as its repository
 * holds it where the AppView has not indexed the latest commit yet, as the
 * reference PDS's read-after-write does (`ownProfile()`).
 */
class AppViewProxy {
	private const TIMEOUT = 20;
	private const FORWARDED_HEADERS = [
		'atproto-accept-labelers' => 'atproto-accept-labelers',
		'accept-language' => 'accept-language',
		'content-type' => 'content-type',
		'x-atproto-device-id' => 'X-Atproto-Device-Id',
		'x-atproto-session-id' => 'X-Atproto-Session-Id',
		'x-atproto-bsky-topics' => 'X-Atproto-Bsky-Topics',
		'x-bsky-topics' => 'X-Bsky-Topics',
	];
	/** the AppView's headers an app reads, passed back under these names */
	private const PASSED_BACK = [
		'atproto-content-labelers' => 'atproto-content-labelers',
		'atproto-repo-rev' => 'atproto-repo-rev',
		'content-language' => 'Content-Language',
		'cache-control' => 'Cache-Control',
		'retry-after' => 'Retry-After',
	];
	/** the methods whose answer shows the account's own profile as it was written here */
	private const OWN_PROFILE = ['app.bsky.actor.getProfile', 'app.bsky.actor.getProfiles'];
	/** the most a request body may carry on its way through */
	public const MAX_BODY = 1048576;

	public function __construct(
		private AtprotoConfig $config,
		private IdentityService $identities,
		private ServiceAuth $serviceAuth,
		private CurlService $curlService,
		private LoggerInterface $logger,
		private RepositoryService $repositories,
	) {
	}

	/**
	 * Whether a method is one the AppView answers rather than this PDS.
	 */
	public static function isProxied(string $method): bool {
		return str_starts_with($method, 'app.bsky.') && !in_array($method, Preferences::METHODS, true);
	}

	/**
	 * @param string $verb `get` or `post`
	 * @param string $query the raw query string, passed on as it came
	 * @param string $body the raw body of a procedure
	 * @param array<string, string> $headers the caller's proxy, labeler, device/session, Bsky topics, content type and language headers
	 * @throws XrpcException
	 */
	public function forward(ClientSession $session, string $method, string $verb, string $query, string $body, #[\SensitiveParameter] array $headers): XrpcBytes {
		[$audience, $endpoint] = $this->target($method, (string)($headers['atproto-proxy'] ?? ''));
		if (strlen($body) > self::MAX_BODY) {
			throw new XrpcException(413, 'PayloadTooLarge', 'Request body too large');
		}
		$token = $this->serviceAuth->token($this->identities->signingKey($session->identity), $session->identity->did, $audience, $method);
		$outgoing = ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'];
		foreach (self::FORWARDED_HEADERS as $name => $outgoingName) {
			$value = trim((string)($headers[$name] ?? ''));
			if ($value !== '' && !str_contains($value, "\r") && !str_contains($value, "\n")) {
				$outgoing[$outgoingName] = substr($value, 0, 2048);
			}
		}
		$url = $endpoint . '/xrpc/' . $method . ($query !== '' ? '?' . $query : '');
		$status = 0;
		$contentType = '';
		$answered = [];
		try {
			$send = function (string $authorization) use ($verb, $url, $outgoing, $body, $endpoint, &$contentType, &$status, &$answered): string {
				$outgoing['Authorization'] = $authorization;

				return $this->curlService->doRequest($verb === 'post' ? 'post' : 'get', $url, [
					'headers' => $outgoing,
					'body' => $verb === 'post' ? $body : '',
					'timeout' => self::TIMEOUT,
					'json_headers' => false,
					'accept_errors' => true,
					'allow_local_address' => !str_starts_with($endpoint, 'https://'),
					'response_headers' => array_keys(self::PASSED_BACK),
				], $contentType, $status, $answered);
			};
			$answer = $send('Bearer ' . $token);
			$decoded = json_decode($answer, true);
			if ($status === 401 && str_ends_with($audience, '#bsky_appview') && ($decoded['error'] ?? '') === 'BadJwtAudience') {
				$legacyAudience = substr($audience, 0, -strlen('#bsky_appview'));
				$legacyToken = $this->serviceAuth->token($this->identities->signingKey($session->identity), $session->identity->did, $legacyAudience, $method);
				$answer = $send('Bearer ' . $legacyToken);
			}
		} catch (Throwable $e) {
			$this->logger->notice('AppView not reached through the proxy', ['method' => $method, 'exception' => $e]);

			throw new XrpcException(502, 'UpstreamFailure', 'The AppView could not be reached');
		}

		$headers = [];
		foreach (self::PASSED_BACK as $name => $outgoingName) {
			$value = (string)($answered[$name] ?? '');
			if ($value !== '' && !str_contains($value, "\r") && !str_contains($value, "\n")) {
				$headers[$outgoingName] = substr($value, 0, 2048);
			}
		}
		// an answer for one account is not kept for the next read, which may
		// follow that account's own write
		$headers['Cache-Control'] ??= 'no-cache, no-store, must-revalidate';
		if ($status === 200 && in_array($method, self::OWN_PROFILE, true)) {
			$answer = $this->ownProfile($session, $answer, (string)($answered['atproto-repo-rev'] ?? ''));
		}

		return new XrpcBytes($answer, $contentType !== '' ? $contentType : 'application/json', $status > 0 ? $status : 502, null, -1, $headers);
	}

	/**
	 * The account's own profile in a `getProfile` or `getProfiles` answer as
	 * the profile record in its repository says, when the AppView has not
	 * indexed the account's latest commit (its `atproto-repo-rev` is older
	 * than the head): the name, description, pronouns, website, avatar and
	 * banner the account wrote last. A changed picture is the blob served
	 * here, until the AppView has its own copy.
	 */
	private function ownProfile(ClientSession $session, string $answer, string $indexedRev): string {
		$did = $session->identity->did;
		$head = $this->repositories->getHead($did);
		if ($indexedRev === '' || $head === null || strcmp($indexedRev, $head->rev) >= 0) {
			return $answer;
		}
		$decoded = json_decode($answer, true);
		$record = $this->repositories->getRecord($did, RecordMapper::PROFILE, RecordMapper::PROFILE_RKEY);
		if (!is_array($decoded) || $record === null) {
			return $answer;
		}
		$written = $record->value();
		$changed = false;
		if (($decoded['did'] ?? null) === $did) {
			$decoded = $this->asWritten($did, $decoded, $written);
			$changed = true;
		}
		foreach (is_array($decoded['profiles'] ?? null) ? $decoded['profiles'] : [] as $i => $profile) {
			if (is_array($profile) && ($profile['did'] ?? null) === $did) {
				$decoded['profiles'][$i] = $this->asWritten($did, $profile, $written);
				$changed = true;
			}
		}

		return $changed ? (string)json_encode($decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : $answer;
	}

	/**
	 * @param array<string, mixed> $view the AppView's profile view
	 * @param array<string, mixed> $written the profile record
	 * @return array<string, mixed>
	 */
	private function asWritten(string $did, array $view, array $written): array {
		foreach (['displayName', 'description', 'pronouns', 'website'] as $field) {
			if (is_string($written[$field] ?? null) && $written[$field] !== '') {
				$view[$field] = $written[$field];
			} else {
				unset($view[$field]);
			}
		}
		foreach (['avatar', 'banner'] as $picture) {
			$ref = $written[$picture]['ref'] ?? null;
			if (!$ref instanceof Cid) {
				unset($view[$picture]);
				continue;
			}
			if (!str_contains((string)($view[$picture] ?? ''), $ref->toString())) {
				$view[$picture] = rtrim($this->config->pdsEndpoint(), '/') . '/xrpc/com.atproto.sync.getBlob?' . http_build_query(['did' => $did, 'cid' => $ref->toString()], '', '&', PHP_QUERY_RFC3986);
			}
		}

		return $view;
	}

	/**
	 * The audience and endpoint a call goes to.
	 *
	 * @return array{0: string, 1: string}
	 * @throws XrpcException
	 */
	private function target(string $method, string $proxy): array {
		if (str_starts_with($method, 'chat.bsky.')) {
			$chat = $this->config->chatDid();
			$service = $chat . '#bsky_chat';
			if ($chat === '') {
				throw new XrpcException(501, 'MethodNotImplemented', 'Direct messages are not offered by this server');
			}
			if ($proxy !== '' && $proxy !== $service && $proxy !== $chat) {
				throw new XrpcException(400, 'InvalidRequest', 'This server proxies direct messages to its configured chat service only');
			}

			return [$service, $this->config->chat()];
		}
		$appView = $this->config->appViewDid();
		$service = $appView . '#bsky_appview';
		if ($proxy === '') {
			return [$service, $this->config->appViewAuth()];
		}
		if ($proxy === $service || $proxy === $appView) {
			return [$service, $this->config->appViewAuth()];
		}

		throw new XrpcException(400, 'InvalidRequest', 'This server proxies to its configured AppView only');
	}
}
