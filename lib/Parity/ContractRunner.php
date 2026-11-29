<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Parity;

use RuntimeException;

/**
 * The differential behavioural contract for issue #187.
 *
 * The runner performs one fixed script of API operations against any host
 * that mounts the core contract — the standalone server, the Nextcloud
 * Social app or a Core reference — and returns a canonical document. Two
 * hosts are behaviourally equivalent for the covered surface when their
 * documents are identical after the documented normalization (timestamps,
 * instance origin, and the two post ids the run itself creates).
 *
 * Every step records the request shape, the HTTP status and the normalized
 * response body. Secrets never enter the document: session cookies stay in
 * the runner, and only JSON response bodies are recorded.
 *
 * This is a port of `AlohaSocial\Server\Parity\ContractRunner`; the step
 * script, normalization and document shape are identical so documents from
 * either producer compare. The session block is the only host-shaped part
 * and goes through {@see SessionFlow}: `Standalone` replays the standalone
 * server's form login, `Nextcloud` the `/login` requesttoken flow a
 * Nextcloud host answers.
 */
final class ContractRunner {
	public const FORMAT = 'alohasocial.parity-contract';

	public const VERSION = 1;

	/**
	 * Pinned references the document is meant to be diffed against. The
	 * Nextcloud ref matches the curated snapshot in core's parity
	 * inventory; bump both together when the reference moves.
	 */
	public const NEXTCLOUD_REPOSITORY = 'AlohaSocial/social';

	public const NEXTCLOUD_REF = '4cbec36a5f02ad46b2aae8a1d08f60f9ce02b34a';

	public const CORE_REPOSITORY = 'SchBenedikt/core';

	private const LOGIN_PATH = '/login';

	/** @var array<string, string> session cookies, name => value */
	private array $cookies = [];

	/** CSRF token for state-changing API calls, read from the bootstrap page. */
	private ?string $apiCsrf = null;

	/**
	 * @param array<string, mixed> $provenance tool/host/php/database fields
	 *                                         copied verbatim into the document's provenance block
	 */
	public function __construct(
		private readonly ContractTransport $transport,
		private readonly string $origin,
		private readonly array $provenance = [],
		private readonly SessionFlow $session = SessionFlow::Standalone,
	) {
	}

	/**
	 * @param array{
	 *     actor?: string,
	 *     password?: string,
	 *     login?: bool,
	 *     post?: string,
	 *     limit?: int,
	 *     dataset?: array<string, mixed>,
	 *     partial?: bool
	 * } $options
	 *
	 * `partial` is for hosts that do not mount every contract route: instead
	 * of aborting when the run cannot mint its own post id (or finds no
	 * seeded target), the steps that depend on the missing id are skipped
	 * and the document's provenance records `incomplete` with the reason.
	 * The default keeps the standalone semantics: a missing id is a
	 * ContractException.
	 *
	 * @return array<string, mixed> the contract document
	 */
	public function run(array $options = []): array {
		$actor = $options['actor'] ?? null;
		$password = $options['password'] ?? null;
		$login = $options['login'] ?? true;
		$limit = max(1, (int)($options['limit'] ?? 5));
		$dataset = $options['dataset'] ?? [];
		$partial = ($options['partial'] ?? false) === true;

		$origin = rtrim($this->origin, '/');
		$idMap = [];
		$steps = [];
		/** @var list<string> reasons the run could not cover every step */
		$incomplete = [];

		$request = function (string $method, string $path, array $opts = []) use (&$steps): array {
			if ($this->apiCsrf !== null
				&& !in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)
				&& !isset($opts['headers']['X-CSRF-Token'])
				&& !isset($opts['headers']['x-csrf-token'])
				&& !isset($opts['headers'][$this->session->csrfHeaderName()])
			) {
				$opts['headers'] = ($opts['headers'] ?? []) + [$this->session->csrfHeaderName() => $this->apiCsrf];
			}
			$response = $this->transport->request($method, $path, $opts + ['cookies' => $this->cookies]);
			$this->mergeCookies($response['headers']);

			return $response;
		};

		$record = function (
			string $name,
			string $method,
			string $path,
			array $response,
			?array $decodedBody = null,
			array $recordIdMap = [],
			array $recordHeaders = [],
		) use (&$steps, $origin): void {
			$entry = [
				'name' => $name,
				'method' => $method,
				'path' => $path,
				'status' => $response['status'],
			];
			if ($recordHeaders !== []) {
				$headers = [];
				foreach ($recordHeaders as $headerName) {
					foreach ($response['headers'] as $header) {
						if (strcasecmp($header['name'], $headerName) === 0) {
							$headers[$headerName] = $this->normalizeValue($header['value'], $origin, $recordIdMap);
						}
					}
				}
				if ($headers !== []) {
					$entry['headers'] = $headers;
				}
			}
			$entry['body'] = $decodedBody === null
				? null
				: $this->normalizeValue($decodedBody, $origin, $recordIdMap);
			$steps[] = $entry;
		};

		$decoded = static function (array $response): ?array {
			if ($response['body'] === '') {
				return null;
			}
			$body = json_decode($response['body'], true);

			return is_array($body) ? $body : null;
		};

		// -- Public surface -------------------------------------------------

		$response = $request('GET', '/api/v1/instance');
		$record('instance.document', 'GET', '/api/v1/instance', $response, $decoded($response));

		$response = $request('GET', '/api/v1/capabilities');
		$record('capabilities.document', 'GET', '/api/v1/capabilities', $response, $decoded($response));

		// -- Session ---------------------------------------------------------

		if ($login) {
			if (!is_string($actor) || $actor === '' || !is_string($password) || $password === '') {
				throw new ContractException('actor and password are required when login is enabled.');
			}
			$loginGet = $request('GET', self::LOGIN_PATH);
			$csrf = $this->session->loginCsrf((string)$loginGet['body']);
			$loginPost = $request('POST', self::LOGIN_PATH, [
				'form' => $this->session->loginForm($csrf, $actor, $password),
				'headers' => $this->session->loginHeaders($origin),
			]);
			// The login POST answers a redirect; only the status is contract.
			$record('auth.login', 'POST', self::LOGIN_PATH, $loginPost);

			// State-changing API calls are CSRF-guarded; the token lives in
			// the page the session bootstraps from, so read it like a
			// browser would.
			$shell = $request('GET', '/');
			$this->apiCsrf = $this->session->apiCsrf((string)$shell['body']);
			$record('session.bootstrap', 'GET', '/', $shell);
		}

		// -- Read contract ---------------------------------------------------

		$homePage1 = $request('GET', '/api/v1/timelines/home', ['query' => ['limit' => (string)$limit]]);
		$home1 = $decoded($homePage1);
		$record('timelines.home.page1', 'GET', '/api/v1/timelines/home?limit=' . $limit, $homePage1, $home1);

		$nextBefore = is_array($home1) && is_string($home1['next_before'] ?? null) ? $home1['next_before'] : null;
		$nextBeforeId = is_array($home1) && is_string($home1['next_before_id'] ?? null) ? $home1['next_before_id'] : null;
		if (($home1['has_more'] ?? false) === true && $nextBefore !== null && $nextBeforeId !== null) {
			$response = $request('GET', '/api/v1/timelines/home', [
				'query' => [
					'limit' => (string)$limit,
					'before' => $nextBefore,
					'before_id' => $nextBeforeId,
				],
			]);
			$record(
				'timelines.home.page2',
				'GET',
				'/api/v1/timelines/home?limit=' . $limit . '&before=<timestamp>&before_id=<post>',
				$response,
				$decoded($response),
				[$nextBeforeId => '<post>'],
			);
		}

		$response = $request('GET', '/api/v1/timelines/public', ['query' => ['limit' => '25']]);
		$public = $decoded($response);
		$record('timelines.public.page1', 'GET', '/api/v1/timelines/public?limit=25', $response, $public);

		$response = $request('GET', '/api/v1/social/counts');
		$record('social.counts.get', 'GET', '/api/v1/social/counts', $response, $decoded($response));

		// -- Pick the seeded target ------------------------------------------

		$targetId = is_string($options['post'] ?? null) && $options['post'] !== ''
			? $options['post']
			: $this->pickSeededPost($public, $actor);
		$seededSteps = $targetId !== null;
		if (!$seededSteps && !$partial) {
			throw new ContractException(
				'No seeded fxp-* post authored by another fixture actor was found; '
				. 'run bin/seed-fixture.php first or pass --post.',
			);
		}
		if (!$seededSteps) {
			$incomplete[] = 'no seeded fxp-* post target; pass --post or seed the fixture graph';
		}

		// -- Seeded reads -----------------------------------------------------

		if ($seededSteps) {
			$response = $request('GET', '/api/v1/posts/' . rawurlencode($targetId));
			$record('posts.get.seeded', 'GET', '/api/v1/posts/{seeded}', $response, $decoded($response), [$targetId => '{seeded}']);

			$response = $request('GET', '/api/v1/posts/' . rawurlencode($targetId) . '/replies', ['query' => ['limit' => (string)$limit]]);
			$record('posts.replies', 'GET', '/api/v1/posts/{seeded}/replies', $response, $decoded($response), [$targetId => '{seeded}']);

			$response = $request('GET', '/api/v1/posts/' . rawurlencode($targetId) . '/likes', ['query' => ['limit' => (string)$limit]]);
			$record('posts.likes', 'GET', '/api/v1/posts/{seeded}/likes', $response, $decoded($response), [$targetId => '{seeded}']);

			$response = $request('GET', '/api/v1/posts/' . rawurlencode($targetId) . '/boosts', ['query' => ['limit' => (string)$limit]]);
			$record('posts.boosts', 'GET', '/api/v1/posts/{seeded}/boosts', $response, $decoded($response), [$targetId => '{seeded}']);
		}

		// -- Write contract ---------------------------------------------------

		$created = $request('POST', '/api/v1/posts', [
			'json' => [
				'content' => 'Parity contract probe',
				'visibility' => 'public',
				'language' => 'en',
			],
		]);
		$createdBody = $decoded($created);
		$createdId = $this->postIdFrom($createdBody, $created);
		$record(
			'posts.create',
			'POST',
			'/api/v1/posts',
			$created,
			$createdBody,
			$createdId === null ? [] : [$createdId => '{created}'],
			['Location'],
		);
		$createdSteps = $createdId !== null;
		if (!$createdSteps && !$partial) {
			throw new ContractException('posts.create did not return a post id; cannot continue the contract.');
		}
		if (!$createdSteps) {
			$incomplete[] = 'posts.create returned no post id; the steps needing the created post were skipped';
		}
		if ($createdSteps) {
			$idMap[$createdId] = '{created}';
		}

		if ($createdSteps) {
			$response = $request('GET', '/api/v1/posts/' . rawurlencode($createdId));
			$record('posts.get.created', 'GET', '/api/v1/posts/{created}', $response, $decoded($response), $idMap);

			$response = $request('PATCH', '/api/v1/posts/' . rawurlencode($createdId), [
				'json' => ['content' => 'Parity contract probe (edited)'],
			]);
			$record('posts.update', 'PATCH', '/api/v1/posts/{created}', $response, $decoded($response), $idMap);

			$response = $request('GET', '/api/v1/posts/' . rawurlencode($createdId));
			$record('posts.get.created.after-edit', 'GET', '/api/v1/posts/{created}', $response, $decoded($response), $idMap);

			$response = $request('GET', '/api/v1/posts/' . rawurlencode($createdId) . '/history');
			$record('posts.history', 'GET', '/api/v1/posts/{created}/history', $response, $decoded($response), $idMap);
		}

		$replyId = null;
		if ($seededSteps) {
			$reply = $request('POST', '/api/v1/posts', [
				'json' => [
					'content' => 'Parity contract reply',
					'visibility' => 'public',
					'language' => 'en',
					'in_reply_to_id' => $targetId,
				],
			]);
			$replyBody = $decoded($reply);
			$replyId = $this->postIdFrom($replyBody, $reply);
			$record(
				'posts.reply',
				'POST',
				'/api/v1/posts',
				$reply,
				$replyBody,
				$replyId === null ? [] : [$replyId => '{reply}', $targetId => '{seeded}'],
				['Location'],
			);
			if ($replyId !== null) {
				$idMap[$replyId] = '{reply}';
			}

			$response = $request('GET', '/api/v1/posts/' . rawurlencode($targetId) . '/replies', ['query' => ['limit' => (string)$limit]]);
			$record('posts.replies.after-reply', 'GET', '/api/v1/posts/{seeded}/replies', $response, $decoded($response), [$targetId => '{seeded}'] + $idMap);
		}

		// -- Interaction contract --------------------------------------------

		if ($seededSteps) {
			$response = $request('POST', '/api/v1/posts/' . rawurlencode($targetId) . '/like', ['json' => []]);
			$record('posts.like', 'POST', '/api/v1/posts/{seeded}/like', $response, $decoded($response), [$targetId => '{seeded}']);

			$response = $request('GET', '/api/v1/posts/' . rawurlencode($targetId) . '/likes', ['query' => ['limit' => (string)$limit]]);
			$record('posts.likes.after-like', 'GET', '/api/v1/posts/{seeded}/likes', $response, $decoded($response), [$targetId => '{seeded}']);

			$response = $request('DELETE', '/api/v1/posts/' . rawurlencode($targetId) . '/like');
			$record('posts.unlike', 'DELETE', '/api/v1/posts/{seeded}/like', $response, $decoded($response), [$targetId => '{seeded}']);

			$response = $request('GET', '/api/v1/posts/' . rawurlencode($targetId) . '/likes', ['query' => ['limit' => (string)$limit]]);
			$record('posts.likes.after-unlike', 'GET', '/api/v1/posts/{seeded}/likes', $response, $decoded($response), [$targetId => '{seeded}']);

			$response = $request('POST', '/api/v1/posts/' . rawurlencode($targetId) . '/boost', ['json' => []]);
			$record('posts.boost', 'POST', '/api/v1/posts/{seeded}/boost', $response, $decoded($response), [$targetId => '{seeded}']);

			$response = $request('GET', '/api/v1/posts/' . rawurlencode($targetId) . '/boosts', ['query' => ['limit' => (string)$limit]]);
			$record('posts.boosts.after-boost', 'GET', '/api/v1/posts/{seeded}/boosts', $response, $decoded($response), [$targetId => '{seeded}']);

			$response = $request('DELETE', '/api/v1/posts/' . rawurlencode($targetId) . '/boost');
			$record('posts.unboost', 'DELETE', '/api/v1/posts/{seeded}/boost', $response, $decoded($response), [$targetId => '{seeded}']);
		}

		// -- Deletion and authorization ---------------------------------------

		if ($replyId !== null) {
			$response = $request('DELETE', '/api/v1/posts/' . rawurlencode($replyId));
			$record('posts.delete.reply', 'DELETE', '/api/v1/posts/{reply}', $response, $decoded($response), $idMap);

			$response = $request('GET', '/api/v1/posts/' . rawurlencode($targetId) . '/replies', ['query' => ['limit' => (string)$limit]]);
			$record('posts.replies.after-delete', 'GET', '/api/v1/posts/{seeded}/replies', $response, $decoded($response), [$targetId => '{seeded}'] + $idMap);
		}

		if ($createdSteps) {
			$response = $request('DELETE', '/api/v1/posts/' . rawurlencode($createdId));
			$record('posts.delete', 'DELETE', '/api/v1/posts/{created}', $response, $decoded($response), $idMap);

			$response = $request('GET', '/api/v1/posts/' . rawurlencode($createdId));
			$record('posts.get.deleted', 'GET', '/api/v1/posts/{created}', $response, $decoded($response), $idMap);
		}

		// Anonymous reads must stay closed even though the session is warm.
		$anonymous = $this->transport->request('GET', '/api/v1/timelines/home', ['query' => ['limit' => '1']]);
		$record('authz.home.anonymous', 'GET', '/api/v1/timelines/home?limit=1', $anonymous, $decoded($anonymous));

		$provenance = [
			'created_at' => gmdate('c'),
			'origin' => $origin,
			'references' => [
				'nextcloud' => [
					'repository' => self::NEXTCLOUD_REPOSITORY,
					'ref' => self::NEXTCLOUD_REF,
				],
				'core' => [
					'repository' => self::CORE_REPOSITORY,
				],
			],
		] + $this->provenance + [
			'dataset' => $dataset,
		];
		if ($incomplete !== []) {
			$provenance['incomplete'] = implode('; ', $incomplete);
		}

		return [
			'format' => self::FORMAT,
			'version' => self::VERSION,
			'provenance' => $provenance,
			'target' => ['post' => $targetId],
			'steps' => $steps,
		];
	}

	/**
	 * Canonical JSON for storage and comparison: the only field allowed to
	 * differ between two runs of the same contract is
	 * `provenance.created_at`.
	 */
	public static function canonical(array $document): string {
		unset($document['provenance']['created_at']);

		return json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
	}

	/**
	 * Structural diff between an expected and an actual document.
	 *
	 * @param list<string> $ignore dotted paths; `*` matches one segment
	 * @return list<array{path: string, expected: mixed, actual: mixed}>
	 */
	public static function diff(array $expected, array $actual, array $ignore = []): array {
		$differences = [];
		self::diffInto($expected, $actual, '', $differences, $ignore);
		usort($differences, static fn (array $a, array $b): int => $a['path'] <=> $b['path']);

		return $differences;
	}

	/**
	 * @param list<array{path: string, expected: mixed, actual: mixed}> $differences
	 * @param list<string> $ignore
	 */
	private static function diffInto(mixed $expected, mixed $actual, string $path, array &$differences, array $ignore): void {
		if (self::ignored($path, $ignore)) {
			return;
		}

		if (is_array($expected) && is_array($actual)) {
			$keys = array_keys($expected + $actual);
			sort($keys);
			foreach ($keys as $key) {
				$child = $path === '' ? (string)$key : $path . '.' . $key;
				if (self::ignored($child, $ignore)) {
					continue;
				}
				if (!array_key_exists($key, $expected)) {
					$differences[] = ['path' => $child, 'expected' => '<absent>', 'actual' => $actual[$key]];
				} elseif (!array_key_exists($key, $actual)) {
					$differences[] = ['path' => $child, 'expected' => $expected[$key], 'actual' => '<absent>'];
				} else {
					self::diffInto($expected[$key], $actual[$key], $child, $differences, $ignore);
				}
			}

			return;
		}

		if ($expected !== $actual) {
			$differences[] = ['path' => $path === '' ? '(root)' : $path, 'expected' => $expected, 'actual' => $actual];
		}
	}

	/** @param list<string> $ignore */
	private static function ignored(string $path, array $ignore): bool {
		foreach ($ignore as $pattern) {
			$regex = '#^' . str_replace('\\*', '[^.]+', preg_quote($pattern, '#')) . '$#';
			if (preg_match($regex, $path) === 1) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<array{name: string, value: string}> $headers
	 */
	private function mergeCookies(array $headers): void {
		foreach ($headers as $header) {
			if (strcasecmp($header['name'], 'set-cookie') !== 0) {
				continue;
			}
			$pair = explode(';', $header['value'], 2)[0];
			$parts = explode('=', $pair, 2);
			if (count($parts) === 2 && $parts[0] !== '') {
				$this->cookies[$parts[0]] = $parts[1];
			}
		}
	}

	/**
	 * @param array<string, mixed>|null $page decoded timeline body
	 */
	private function pickSeededPost(?array $page, ?string $actor): ?string {
		$posts = is_array($page) && is_array($page['posts'] ?? null) ? $page['posts'] : [];
		foreach ($posts as $post) {
			if (!is_array($post)) {
				continue;
			}
			$id = $post['id'] ?? null;
			$author = $post['author_id'] ?? null;
			if (is_string($id) && str_starts_with($id, 'fxp-')
				&& (!is_string($actor) || !is_string($author) || $author !== $actor)
			) {
				return $id;
			}
		}

		return null;
	}

	/**
	 * @param array<string, mixed>|null $body
	 */
	private function postIdFrom(?array $body, array $response): ?string {
		if (is_array($body)) {
			foreach (['id', 'post_id', 'postId'] as $key) {
				if (is_string($body[$key] ?? null) && $body[$key] !== '') {
					return $body[$key];
				}
			}
			if (is_array($body['post'] ?? null) && is_string($body['post']['id'] ?? null)) {
				return $body['post']['id'];
			}
		}

		foreach ($response['headers'] as $header) {
			if (strcasecmp($header['name'], 'location') === 0
				&& preg_match('#/posts/([^/?#]+)#', $header['value'], $match) === 1
			) {
				return rawurldecode($match[1]);
			}
		}

		return null;
	}

	/**
	 * Normalize one decoded value for cross-host comparison: instance origin
	 * becomes `<origin>`, timestamps become `<timestamp>`, and ids the run
	 * created become their symbolic names.
	 *
	 * @param array<string, string> $idMap real id => symbolic placeholder
	 */
	private function normalizeValue(mixed $value, string $origin, array $idMap): mixed {
		if (is_string($value)) {
			foreach ($idMap as $real => $symbolic) {
				if (str_contains($value, $real)) {
					$value = str_replace($real, $symbolic, $value);
				}
			}
			if (str_starts_with($value, $origin . '/')) {
				$value = '<origin>' . substr($value, strlen($origin));
			} elseif ($value === $origin) {
				$value = '<origin>';
			}
			if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?$/', $value) === 1) {
				return '<timestamp>';
			}

			return $value;
		}

		if (is_array($value)) {
			$normalized = [];
			foreach ($value as $key => $item) {
				if (is_string($key) && str_ends_with($key, '_at') && !is_array($item) && $item !== null) {
					$normalized[$key] = '<timestamp>';
				} else {
					$normalized[$key] = $this->normalizeValue($item, $origin, $idMap);
				}
			}

			return $normalized;
		}

		return $value;
	}
}

final class ContractException extends RuntimeException {
}
