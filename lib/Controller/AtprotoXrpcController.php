<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Controller;

use OCA\Social\AppInfo\Application;
use OCA\Social\Atproto\Client\ClientXrpc;
use OCA\Social\Atproto\OAuth\DpopNonce;
use OCA\Social\Atproto\Repository\BlobNotFoundException;
use OCA\Social\Atproto\Service\AtprotoConfig;
use OCA\Social\Atproto\Xrpc\XrpcBytes;
use OCA\Social\Atproto\Xrpc\XrpcException;
use OCA\Social\Atproto\Xrpc\XrpcService;
use OCA\Social\Exceptions\AtprotoKeysSealedException;
use OCA\Social\Middleware\AnonymousRateLimit;
use OCA\Social\Response\StreamedPiecesResponse;
use OCA\Social\Response\StreamedRemoteResponse;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * `/xrpc/<method>`: the AT Protocol surface of this instance as a PDS.
 *
 * Reached at the root through the web-server rules in contrib/webserver; the
 * firehose (`subscribeRepos`) is served by the daemon behind a proxy. Answers
 * are JSON (`{error, message}` on failure), a CAR or a blob, always with
 * CORS headers.
 *
 * A Bluesky app's calls are limited per account, by the DID of its access
 * token (`XrpcCaller`), everybody else's per address; a refusal is
 * `rateLimited()`.
 */
class AtprotoXrpcController extends Controller {
	public function __construct(
		IRequest $request,
		private XrpcService $xrpc,
		private ClientXrpc $client,
		private DpopNonce $dpopNonce,
		private LoggerInterface $logger,
		private AtprotoConfig $config,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * `GET /xrpc/{method}`: a query.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonymousRateLimit(limit: 600, period: 60)]
	#[UserRateLimit(limit: 600, period: 60)]
	#[FrontpageRoute(verb: 'GET', url: '/xrpc/{method}', requirements: ['method' => '[a-zA-Z0-9._-]+'])]
	public function query(string $method): Response {
		try {
			$answer = $this->client->query($method, $_SERVER['QUERY_STRING'] ?? '', $this->headers());

			return $this->answer($answer ?? $this->xrpc->query($method, self::repeated($_SERVER['QUERY_STRING'] ?? '') + $this->request->getParams()));
		} catch (XrpcException $e) {
			return $this->refuse($e);
		} catch (AtprotoKeysSealedException $e) {
			// an administrator's to put right; the app shows the message
			return $this->refuse(new XrpcException(503, 'KeysSealed', $e->getMessage()));
		} catch (Throwable $e) {
			$this->logger->error('XRPC query failed', ['method' => $method, 'exception' => $e]);

			return $this->refuse(new XrpcException(500, 'InternalServerError', 'Internal server error'));
		}
	}

	/**
	 * `POST /xrpc/{method}`: a procedure.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonymousRateLimit(limit: 300, period: 60)]
	#[UserRateLimit(limit: 300, period: 60)]
	#[FrontpageRoute(verb: 'POST', url: '/xrpc/{method}', requirements: ['method' => '[a-zA-Z0-9._-]+'], postfix: 'procedure')]
	public function procedure(string $method): Response {
		try {
			if ($method === ClientXrpc::UPLOAD) {
				return $this->upload();
			}
			if ($method === ClientXrpc::IMPORT) {
				return $this->importRepo();
			}
			$raw = file_get_contents('php://input', false, null, 0, ClientXrpc::MAX_BLOB + 1);
			$raw = $raw === false ? '' : $raw;
			$answer = $this->client->procedure($method, $raw, $this->headers(), $this->request->getRemoteAddress());
			if ($answer !== null) {
				return $this->answer($answer);
			}
			$body = json_decode($raw, true);

			return $this->answer($this->xrpc->procedure($method, is_array($body) ? $body : []));
		} catch (XrpcException $e) {
			return $this->refuse($e);
		} catch (BlobNotFoundException $e) {
			return $this->refuse(new XrpcException(400, 'BlobNotFound', $e->getMessage()));
		} catch (AtprotoKeysSealedException $e) {
			// an administrator's to put right; the app shows the message
			return $this->refuse(new XrpcException(503, 'KeysSealed', $e->getMessage()));
		} catch (Throwable $e) {
			$this->logger->error('XRPC procedure failed', ['method' => $method, 'exception' => $e]);

			return $this->refuse(new XrpcException(500, 'InternalServerError', 'Internal server error'));
		}
	}

	/**
	 * `com.atproto.repo.uploadBlob`: the token is checked first, then the
	 * body is copied to a file as it arrives, never held in memory, and
	 * refused past the largest blob a record may name.
	 *
	 * @throws XrpcException
	 */
	private function upload(): Response {
		$accept = $this->client->uploader($this->headers());
		$path = $this->received(ClientXrpc::MAX_UPLOAD, new XrpcException(413, 'BlobTooLarge', 'This file is too large'));
		try {
			return $this->answer($accept($path));
		} finally {
			@unlink($path);
		}
	}

	/**
	 * `com.atproto.repo.importRepo`: the token is checked first, then the
	 * CAR is copied to a file as it arrives, and refused past the largest
	 * repository taken.
	 *
	 * @throws XrpcException
	 */
	private function importRepo(): Response {
		$accept = $this->client->importer($this->headers());
		$path = $this->received($this->config->moveRepoMaxBytes(), new XrpcException(413, 'PayloadTooLarge', 'This repository is larger than this server takes (atproto_move_repo_mb)'));
		try {
			return $this->answer($accept($path));
		} finally {
			@unlink($path);
		}
	}

	/**
	 * The request body, in a temporary file the caller removes.
	 *
	 * @throws XrpcException $tooLarge past $limit bytes
	 */
	private function received(int $limit, XrpcException $tooLarge): string {
		$path = tempnam(sys_get_temp_dir(), 'social-atproto-upload-');
		if ($path === false) {
			throw new XrpcException(500, 'InternalServerError', 'No room for the upload');
		}
		$in = fopen('php://input', 'rb');
		$out = fopen($path, 'wb');
		if ($in === false || $out === false) {
			@unlink($path);
			throw new XrpcException(500, 'InternalServerError', 'No room for the upload');
		}
		$copied = stream_copy_to_stream($in, $out, self::copyLength($limit));
		fclose($in);
		fclose($out);
		if ($copied === false || $copied > $limit) {
			@unlink($path);
			throw $tooLarge;
		}

		return $path;
	}

	private static function copyLength(int $limit): int {
		return $limit === PHP_INT_MAX ? PHP_INT_MAX : $limit + 1;
	}

	/**
	 * `OPTIONS /xrpc/{method}`: the preflight a browser sends.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'OPTIONS', url: '/xrpc/{method}', requirements: ['method' => '[a-zA-Z0-9._-]+'], postfix: 'preflight')]
	public function preflight(string $method): Response {
		return $this->cors(new DataResponse(null, Http::STATUS_NO_CONTENT));
	}

	/**
	 * The headers a signed-in call and the AppView proxy read.
	 *
	 * @return array<string, string>
	 */
	private function headers(): array {
		$headers = [];
		foreach ([
			'authorization', 'dpop', 'atproto-proxy', 'atproto-accept-labelers', 'accept-language', 'content-type',
			'x-atproto-session-id', 'x-atproto-device-id', 'x-atproto-bsky-topics', 'x-bsky-topics',
		] as $name) {
			$value = $this->request->getHeader($name);
			if ($value !== '') {
				$headers[$name] = $value;
			}
		}

		return $headers;
	}

	/**
	 * The parameters a query string gives more than once (`cids=a&cids=b`,
	 * as XRPC spells an array), each as the list of its values; PHP keeps
	 * the last one only.
	 *
	 * @return array<string, list<string>>
	 */
	public static function repeated(string $queryString): array {
		$seen = [];
		foreach (explode('&', $queryString) as $pair) {
			if ($pair === '') {
				continue;
			}
			[$name, $value] = explode('=', $pair, 2) + [1 => ''];
			$name = urldecode($name);
			if ($name === '' || str_ends_with($name, '[]')) {
				continue;
			}
			$seen[$name][] = urldecode($value);
		}

		return array_filter($seen, static fn (array $values): bool => count($values) > 1);
	}

	private function answer(array|XrpcBytes $result): Response {
		if ($result instanceof XrpcBytes && $result->pieces !== null) {
			$response = new StreamedPiecesResponse($result->pieces, $result->status, $result->headers + ['Content-Type' => $result->contentType, 'X-Content-Type-Options' => 'nosniff']);
			$response->cacheFor(60, false, true);

			return $this->cors($response);
		}
		if ($result instanceof XrpcBytes && is_resource($result->stream)) {
			$headers = ['Content-Type' => $result->contentType, 'X-Content-Type-Options' => 'nosniff'];
			if ($result->length >= 0) {
				$headers['Content-Length'] = (string)$result->length;
			}
			$response = new StreamedRemoteResponse($result->stream, $result->status, $result->headers + $headers);
			$response->cacheFor(60, false, true);

			return $this->cors($response);
		}
		if ($result instanceof XrpcBytes) {
			$response = new DataDisplayResponse($result->bytes, $result->status, ['Content-Type' => $result->contentType]);
			if ($result->status === Http::STATUS_OK && !isset($result->headers['Cache-Control'])) {
				$response->cacheFor(60, false, true);
			}
			foreach ($result->headers as $name => $value) {
				$response->addHeader($name, $value);
			}

			return $this->cors($response);
		}

		return $this->cors(new DataResponse($result));
	}

	/**
	 * A caller past its budget, answered as the reference PDS answers it:
	 * an XRPC error with the `RateLimit-*` headers, readable by a browser app.
	 *
	 * @param int $resetAt when the next budget starts, in seconds since the epoch
	 */
	public static function rateLimited(int $limit, int $period, int $resetAt, int $now): Response {
		$response = new DataResponse(['error' => 'RateLimitExceeded', 'message' => 'Rate Limit Exceeded'], Http::STATUS_TOO_MANY_REQUESTS);
		foreach (self::rateLimitHeaders($limit, 0, $resetAt, $period) + ['Retry-After' => (string)max(1, $resetAt - $now)] as $name => $value) {
			$response->addHeader($name, $value);
		}

		return self::corsHeaders($response);
	}

	/**
	 * The `RateLimit-*` headers of the reference PDS (`@atproto/xrpc-server`):
	 * the reset in seconds since the epoch, the policy as `limit;w=seconds`.
	 *
	 * @return array<string, string>
	 */
	public static function rateLimitHeaders(int $limit, ?int $remaining, int $resetAt, int $period): array {
		return ['RateLimit-Limit' => (string)$limit]
			+ ($remaining === null ? [] : ['RateLimit-Remaining' => (string)max(0, $remaining), 'RateLimit-Reset' => (string)$resetAt])
			+ ['RateLimit-Policy' => $limit . ';w=' . $period];
	}

	private function refuse(XrpcException $e): Response {
		$response = new DataResponse($e->toArray(), $e->status);
		foreach ($e->headers as $name => $value) {
			$response->addHeader($name, $value);
		}

		return $this->cors($response);
	}

	/**
	 * The CORS headers a browser app needs, and the DPoP nonce on every
	 * answer to a request that carried a proof, so the app always has the
	 * current one.
	 */
	private function cors(Response $response): Response {
		self::corsHeaders($response);
		if ($this->request->getHeader('DPoP') !== '' && !isset($response->getHeaders()['DPoP-Nonce'])) {
			$response->addHeader('DPoP-Nonce', $this->dpopNonce->current());
		}

		return $response;
	}

	private static function corsHeaders(Response $response): Response {
		$response->addHeader('Access-Control-Allow-Origin', '*');
		$response->addHeader('Access-Control-Allow-Methods', 'GET, POST, OPTIONS');
		$response->addHeader('Access-Control-Allow-Headers', 'Authorization, Content-Type, DPoP, X-Atproto-Session-Id, X-Atproto-Device-Id, X-Atproto-Bsky-Topics, X-Bsky-Topics, atproto-accept-labelers, atproto-proxy');
		$response->addHeader('Access-Control-Expose-Headers', 'DPoP-Nonce, WWW-Authenticate, atproto-content-labelers, atproto-repo-rev, Content-Language, RateLimit-Limit, RateLimit-Remaining, RateLimit-Reset, RateLimit-Policy, Retry-After');
		$response->addHeader('Access-Control-Max-Age', '600');

		return $response;
	}
}
