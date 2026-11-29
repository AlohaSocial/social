<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Parity;

use OCA\Social\Parity\ContractException;
use OCA\Social\Parity\ContractRunner;
use OCA\Social\Parity\ContractTransport;
use OCA\Social\Parity\SessionFlow;
use PHPUnit\Framework\TestCase;

/**
 * The parity contract document is the differential fixture for #187: the
 * same seeded graph exercised through the same request script must produce
 * the same canonical document on every run, the Nextcloud session flow
 * must drive the same step names, and `--partial` must degrade to the
 * steps a host can actually answer instead of aborting.
 */
class ContractRunnerTest extends TestCase {
	private const BASE_URL = 'https://cloud.example';

	private const ACTOR = 'alice';

	private const PASSWORD = 'correct horse battery staple';

	private const SEEDED = 'fxp-fixture-0001-00-00';

	/** @var list<array{method: string, path: string, options: array<string, mixed>}> */
	private array $requests = [];

	private FakeContractTransport $transport;

	#[\Override]
	protected function setUp(): void {
		$this->transport = new FakeContractTransport();
		$this->scriptHost();
	}

	public function testNextcloudSessionFlowProducesTheContractDocument(): void {
		$document = $this->contract();

		self::assertSame(ContractRunner::FORMAT, $document['format']);
		self::assertSame(ContractRunner::VERSION, $document['version']);
		self::assertSame(self::SEEDED, $document['target']['post']);
		self::assertArrayNotHasKey('incomplete', $document['provenance']);

		$names = array_column($document['steps'], 'name');
		self::assertSame([
			'instance.document',
			'capabilities.document',
			'auth.login',
			'session.bootstrap',
			'timelines.home.page1',
			'timelines.public.page1',
			'social.counts.get',
			'posts.get.seeded',
			'posts.replies',
			'posts.likes',
			'posts.boosts',
			'posts.create',
			'posts.get.created',
			'posts.update',
			'posts.get.created.after-edit',
			'posts.history',
			'posts.reply',
			'posts.replies.after-reply',
			'posts.like',
			'posts.likes.after-like',
			'posts.unlike',
			'posts.likes.after-unlike',
			'posts.boost',
			'posts.boosts.after-boost',
			'posts.unboost',
			'posts.delete.reply',
			'posts.replies.after-delete',
			'posts.delete',
			'posts.get.deleted',
			'authz.home.anonymous',
		], $names);
	}

	public function testNextcloudLoginUsesTheRequesttokenFlow(): void {
		$this->contract();

		$loginGet = $this->request('GET', '/login');
		self::assertNotNull($loginGet);
		$loginPost = $this->request('POST', '/login');
		self::assertNotNull($loginPost);

		$form = $loginPost['options']['form'] ?? [];
		self::assertSame(self::ACTOR, $form['user'] ?? null);
		self::assertSame(self::PASSWORD, $form['password'] ?? null);
		self::assertSame('tok-login', $form['requesttoken'] ?? null);
		self::assertSame(self::BASE_URL, $loginPost['options']['headers']['Origin'] ?? null);

		// The bootstrap page's data-requesttoken guards later writes, and
		// the session cookie the login set rides every following request.
		$create = $this->request('POST', '/api/v1/posts');
		$headers = $create['options']['headers'] ?? [];
		self::assertSame('tok-shell', $headers['requesttoken'] ?? null);
		$cookies = $create['options']['cookies'] ?? [];
		self::assertSame('sess-1', $cookies['nc_session'] ?? null);
	}

	public function testDocumentNormalizesIdsTimestampsAndOrigin(): void {
		$steps = $this->stepsByName($this->contract());

		self::assertSame('{seeded}', $steps['posts.get.seeded']['body']['post']['id'] ?? null);
		self::assertSame('{created}', $steps['posts.create']['body']['post']['id'] ?? null);
		self::assertSame('{reply}', $steps['posts.reply']['body']['post']['id'] ?? null);
		self::assertSame('<timestamp>', $steps['posts.get.created.after-edit']['body']['post']['edited_at'] ?? null);
		self::assertSame('<origin>/users/alice', $steps['posts.get.created.after-edit']['body']['post']['url'] ?? null);

		// The seeded id is rewritten wherever it appears, paths included.
		self::assertSame('/api/v1/posts/{seeded}', $steps['posts.get.seeded']['path']);
		self::assertSame('/api/v1/posts/{seeded}/likes', $steps['posts.likes']['path']);
	}

	public function testCanonicalDocumentIsDeterministicAcrossRuns(): void {
		$first = $this->contract();
		// A real host answers the same script identically on every run; the
		// fake's scripted answers are consumed, so script the host again.
		$this->transport->reset();
		$this->scriptHost();
		$second = $this->contract();

		self::assertSame(
			ContractRunner::canonical($first),
			ContractRunner::canonical($second),
			'Two contract runs on the same scripted host must produce identical documents.',
		);
	}

	public function testDiffAndCanonicalSemantics(): void {
		$document = $this->contract();
		$canonical = ContractRunner::canonical($document);
		self::assertStringNotContainsString('"created_at"', $canonical);

		$decoded = json_decode($canonical, true);
		self::assertIsArray($decoded);

		$tampered = $document;
		$tampered['steps'][0]['status'] = 500;
		$differences = ContractRunner::diff($document, $tampered, ['provenance.created_at', 'provenance.origin']);
		self::assertSame('steps.0.status', $differences[0]['path']);

		self::assertSame([], ContractRunner::diff($document, $document, ['provenance.created_at']));
	}

	public function testPartialModeSkipsStepsWhoseIdsNeverArrived(): void {
		// A host without the posts contract: every post route answers the
		// client-API 404, so posts.create yields no id.
		$this->transport->reset();
		$this->scriptHostWithoutPosts();

		$runner = $this->runner();
		$document = $runner->run($this->options() + ['partial' => true]);

		$names = array_column($document['steps'], 'name');
		self::assertContains('posts.create', $names);
		self::assertContains('posts.reply', $names);
		self::assertContains('posts.like', $names);
		self::assertContains('authz.home.anonymous', $names);
		self::assertNotContains('posts.get.created', $names);
		self::assertNotContains('posts.update', $names);
		self::assertNotContains('posts.history', $names);
		self::assertNotContains('posts.delete', $names);
		self::assertSame(
			'posts.create returned no post id; the steps needing the created post were skipped',
			$document['provenance']['incomplete'] ?? null,
		);
	}

	public function testStrictModeAbortsLikeTheStandaloneProducer(): void {
		$this->transport->reset();
		$this->scriptHostWithoutPosts();

		$this->expectException(ContractException::class);
		$this->expectExceptionMessage('posts.create did not return a post id');
		$this->runner()->run($this->options() + ['partial' => false]);
	}

	public function testSessionFlowNextcloudShapes(): void {
		$flow = SessionFlow::Nextcloud;

		self::assertSame('requesttoken', $flow->csrfHeaderName());
		self::assertSame(
			['user' => 'alice', 'password' => 'pw', 'requesttoken' => 'tok'],
			$flow->loginForm('tok', 'alice', 'pw'),
		);
		self::assertSame(['Origin' => 'https://cloud.example'], $flow->loginHeaders('https://cloud.example'));

		$loginPage = '<html><head data-requesttoken="abc&quot;123"></head><body></body></html>';
		self::assertSame('abc"123', $flow->loginCsrf($loginPage));
		self::assertSame('abc"123', $flow->apiCsrf($loginPage));

		$formPage = '<form><input type="hidden" name="requesttoken" value="formtok"></form>';
		self::assertSame('formtok', $flow->loginCsrf($formPage));
		self::assertSame('formtok', $flow->apiCsrf($formPage));
	}

	public function testSessionFlowStandaloneShapes(): void {
		$flow = SessionFlow::Standalone;

		self::assertSame('X-CSRF-Token', $flow->csrfHeaderName());
		self::assertSame([], $flow->loginHeaders('https://cloud.example'));
		self::assertSame(
			['_csrf' => 'tok', 'handle' => 'alice', 'password' => 'pw'],
			$flow->loginForm('tok', 'alice', 'pw'),
		);

		$loginPage = '<input type="hidden" name="_csrf" value="csrf123">';
		self::assertSame('csrf123', $flow->loginCsrf($loginPage));

		$shellPage = '<div id="app" data-csrf="shell456"></div>';
		self::assertSame('shell456', $flow->apiCsrf($shellPage));
	}

	/**
	 * @return array<string, mixed>
	 */
	private function contract(): array {
		return $this->runner()->run($this->options());
	}

	/**
	 * @return array<string, mixed>
	 */
	private function options(): array {
		return [
			'actor' => self::ACTOR,
			'password' => self::PASSWORD,
			'login' => true,
			'limit' => 5,
			'dataset' => ['seed_fixture' => true],
		];
	}

	private function runner(): ContractRunner {
		return new ContractRunner(
			$this->transport,
			self::BASE_URL,
			[
				'tool' => 'test',
				'host' => ['label' => 'nextcloud-test'],
				'app' => ['id' => 'social', 'version' => '0.0.0-test'],
				'php' => PHP_VERSION,
			],
			SessionFlow::Nextcloud,
		);
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function stepsByName(array $document): array {
		$steps = [];
		foreach ($document['steps'] as $step) {
			$steps[$step['name']] = $step;
		}

		return $steps;
	}

	/**
	 * @return array{method: string, path: string, options: array<string, mixed>}|null
	 */
	private function request(string $method, string $path) {
		foreach ($this->transport->requests as $request) {
			if ($request['method'] === $method && $request['path'] === $path) {
				return $request;
			}
		}

		return null;
	}

	/**
	 * Script a host that answers the whole contract: the session pages in
	 * Nextcloud's shape and every `/api/v1` route the script touches.
	 */
	private function scriptHost(): void {
		$this->transport->on('GET', '/api/v1/instance', $this->json(200, ['domain' => 'cloud.example']));
		$this->transport->on('GET', '/api/v1/capabilities', $this->json(404, ['error' => 'not found']));
		$this->transport->on('GET', '/login', $this->page(200, '<html><head data-requesttoken="tok-login"></head></html>', ['Set-Cookie' => 'nc_session=sess-0; path=/']));
		$this->transport->on('POST', '/login', $this->page(303, '', ['Set-Cookie' => 'nc_session=sess-1; path=/'], ['Location' => '/']));
		$this->transport->on('GET', '/', $this->page(200, '<html><head data-requesttoken="tok-shell"></head><body>dashboard</body></html>'));

		$timeline = [
			'posts' => [
				['id' => self::SEEDED, 'author_id' => 'fx-actor-0002', 'content' => 'seeded post'],
			],
			'has_more' => false,
			'next_before' => null,
			'next_before_id' => null,
		];
		$this->transport->on('GET', '/api/v1/timelines/home', $this->json(200, $timeline));
		$this->transport->on('GET', '/api/v1/timelines/public', $this->json(200, $timeline));
		$this->transport->on('GET', '/api/v1/social/counts', $this->json(200, ['followers' => 3]));

		$this->transport->on('GET', '/api/v1/posts/' . self::SEEDED, $this->json(200, ['post' => ['id' => self::SEEDED, 'content' => 'seeded post']]));
		$this->transport->on('GET', '/api/v1/posts/' . self::SEEDED . '/replies', $this->json(200, ['replies' => []]));
		$this->transport->on('GET', '/api/v1/posts/' . self::SEEDED . '/likes', $this->json(200, ['likes' => []]));
		$this->transport->on('GET', '/api/v1/posts/' . self::SEEDED . '/boosts', $this->json(200, ['boosts' => []]));

		$this->transport->on('POST', '/api/v1/posts', $this->json(201, ['post' => ['id' => 'post-created-1']], ['Location' => '/api/v1/posts/post-created-1']));
		// Read twice before the delete: the plain get and the after-edit get.
		$createdRead = $this->json(200, [
			'post' => [
				'id' => 'post-created-1',
				'content' => 'Parity contract probe',
				'edited_at' => '2026-01-02T03:04:05Z',
				'url' => self::BASE_URL . '/users/alice',
			],
		]);
		$this->transport->on('GET', '/api/v1/posts/post-created-1', $createdRead);
		$this->transport->on('GET', '/api/v1/posts/post-created-1', $createdRead);
		$this->transport->on('PATCH', '/api/v1/posts/post-created-1', $this->json(200, ['post' => ['id' => 'post-created-1']]));
		$this->transport->on('GET', '/api/v1/posts/post-created-1/history', $this->json(200, ['history' => []]));

		// The reply POST shares the create route; script a second answer.
		$this->transport->on('POST', '/api/v1/posts', $this->json(201, ['post' => ['id' => 'post-reply-1']], ['Location' => '/api/v1/posts/post-reply-1']));
		$this->transport->on('DELETE', '/api/v1/posts/post-reply-1', $this->empty(204));

		$this->transport->on('POST', '/api/v1/posts/' . self::SEEDED . '/like', $this->json(200, ['liked' => true]));
		$this->transport->on('GET', '/api/v1/posts/' . self::SEEDED . '/likes', $this->json(200, ['likes' => []]));
		$this->transport->on('DELETE', '/api/v1/posts/' . self::SEEDED . '/like', $this->json(200, ['liked' => false]));
		$this->transport->on('POST', '/api/v1/posts/' . self::SEEDED . '/boost', $this->json(200, ['boosted' => true]));
		$this->transport->on('GET', '/api/v1/posts/' . self::SEEDED . '/boosts', $this->json(200, ['boosts' => []]));
		$this->transport->on('DELETE', '/api/v1/posts/' . self::SEEDED . '/boost', $this->json(200, ['boosted' => false]));

		$this->transport->on('DELETE', '/api/v1/posts/post-created-1', $this->empty(204));
		$this->transport->on('GET', '/api/v1/posts/post-created-1', $this->json(404, ['error' => 'gone']));
		$this->transport->on('GET', '/api/v1/timelines/home', $this->json(401, ['error' => 'unauthorized']));
	}

	/**
	 * The same host minus the posts contract: every `/api/v1/posts*` route
	 * falls through to the client-API 404.
	 */
	private function scriptHostWithoutPosts(): void {
		$this->transport->on('GET', '/api/v1/instance', $this->json(200, ['domain' => 'cloud.example']));
		$this->transport->on('GET', '/api/v1/capabilities', $this->json(404, ['error' => 'not found']));
		$this->transport->on('GET', '/login', $this->page(200, '<html><head data-requesttoken="tok-login"></head></html>', ['Set-Cookie' => 'nc_session=sess-0; path=/']));
		$this->transport->on('POST', '/login', $this->page(303, '', ['Set-Cookie' => 'nc_session=sess-1; path=/'], ['Location' => '/']));
		$this->transport->on('GET', '/', $this->page(200, '<html><head data-requesttoken="tok-shell"></head></html>'));

		$timeline = [
			'posts' => [
				['id' => self::SEEDED, 'author_id' => 'fx-actor-0002', 'content' => 'seeded post'],
			],
			'has_more' => false,
		];
		$this->transport->on('GET', '/api/v1/timelines/home', $this->json(200, $timeline));
		$this->transport->on('GET', '/api/v1/timelines/public', $this->json(200, $timeline));
		$this->transport->on('GET', '/api/v1/social/counts', $this->json(200, ['followers' => 3]));

		// Everything under /api/v1/posts answers the catch-all 404.
		foreach (['GET', 'POST', 'PATCH', 'DELETE'] as $verb) {
			$this->transport->on($verb, '/api/v1/posts', $this->json(404, ['error' => 'not found']));
			$this->transport->on($verb, '/api/v1/posts/' . self::SEEDED, $this->json(404, ['error' => 'not found']));
			$this->transport->on($verb, '/api/v1/posts/' . self::SEEDED . '/replies', $this->json(404, ['error' => 'not found']));
			$this->transport->on($verb, '/api/v1/posts/' . self::SEEDED . '/likes', $this->json(404, ['error' => 'not found']));
			$this->transport->on($verb, '/api/v1/posts/' . self::SEEDED . '/boosts', $this->json(404, ['error' => 'not found']));
			$this->transport->on($verb, '/api/v1/posts/' . self::SEEDED . '/like', $this->json(404, ['error' => 'not found']));
			$this->transport->on($verb, '/api/v1/posts/' . self::SEEDED . '/boost', $this->json(404, ['error' => 'not found']));
		}
		$this->transport->on('GET', '/api/v1/timelines/home', $this->json(401, ['error' => 'unauthorized']));
	}

	/**
	 * @param array<string, string> $headers
	 * @return array{status: int, headers: list<array{name: string, value: string}>, body: string}
	 */
	private function json(int $status, array $body, array $headers = []): array {
		return $this->respond($status, json_encode($body, JSON_THROW_ON_ERROR), $headers);
	}

	/**
	 * @param array<string, string> $headers
	 * @return array{status: int, headers: list<array{name: string, value: string}>, body: string}
	 */
	private function page(int $status, string $body, array $headers = [], array $extraHeaders = []): array {
		return $this->respond($status, $body, $headers + $extraHeaders);
	}

	/**
	 * @param array<string, string> $headers
	 * @return array{status: int, headers: list<array{name: string, value: string}>, body: string}
	 */
	private function empty(int $status, array $headers = []): array {
		return $this->respond($status, '', $headers);
	}

	/**
	 * @param array<string, string> $headers
	 * @return array{status: int, headers: list<array{name: string, value: string}>, body: string}
	 */
	private function respond(int $status, string $body, array $headers): array {
		$parsed = [];
		foreach ($headers as $name => $value) {
			$parsed[] = ['name' => $name, 'value' => $value];
		}

		return ['status' => $status, 'headers' => $parsed, 'body' => $body];
	}
}

/**
 * A scripted {@see ContractTransport}: routes are matched on method, path
 * and query, answers are consumed in the order they were scripted, and
 * every request is kept for assertions.
 */
final class FakeContractTransport implements ContractTransport {
	/** @var list<array{method: string, path: string, options: array<string, mixed>}> */
	public array $requests = [];

	/** @var array<string, list<array{status: int, headers: list<array{name: string, value: string}>, body: string}>> */
	private array $routes = [];

	/**
	 * @param array{status: int, headers: list<array{name: string, value: string}>, body: string} $response
	 */
	public function on(string $method, string $path, array $response): void {
		$this->routes[$this->key($method, $path, [])][] = $response;
	}

	public function reset(): void {
		$this->routes = [];
		$this->requests = [];
	}

	#[\Override]
	public function request(string $method, string $path, array $options = []): array {
		$this->requests[] = ['method' => $method, 'path' => $path, 'options' => $options];
		$query = $options['query'] ?? [];
		$key = $this->key($method, $path, $query);
		// Routes are scripted without a query; a scripted query wins over the
		// bare path so e.g. the anonymous `?limit=1` read can differ.
		if (!isset($this->routes[$key]) && $query !== []) {
			$key = $this->key($method, $path, []);
		}
		if (!isset($this->routes[$key]) || $this->routes[$key] === []) {
			return ['status' => 404, 'headers' => [], 'body' => ''];
		}
		$response = array_shift($this->routes[$key]);
		if ($this->routes[$key] === []) {
			// A route whose answers ran out repeats its last one.
			$this->routes[$key][] = $response;
		}

		return $response;
	}

	/**
	 * @param array<string, string> $query
	 */
	private function key(string $method, string $path, array $query): string {
		$qs = http_build_query($query);

		return $method . ' ' . $path . ($qs === '' ? '' : '?' . $qs);
	}
}
