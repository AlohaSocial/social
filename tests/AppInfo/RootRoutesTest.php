<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\AppInfo;

use Exception;
use OCA\Social\AppInfo\RootRoutes;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RootRoutesTest extends TestCase {
	private const LAST = [
		['name' => 'ActivityPub#displayPost', 'url' => '/@{username}/{token}', 'verb' => 'GET'],
		['name' => 'ClientApiPreflight#notFound', 'url' => '/api/{path}', 'verb' => 'GET', 'postfix' => 'get'],
	];

	/** @return array<string, array{string, bool}> */
	public static function paths(): array {
		return [
			'the client API' => ['/api/v1/instance', true],
			'sign-in' => ['/oauth/authorize', true],
			'AT Protocol' => ['/xrpc/_health', true],
			'discovery' => ['/.well-known/oauth-authorization-server', true],
			'the app, below its own path' => ['/apps/social/api/v1/instance', false],
			'another page of Nextcloud' => ['/login', false],
			'a name that only begins like one' => ['/apiary', false],
			'no request' => ['', false],
		];
	}

	#[DataProvider('paths')]
	public function testOnlyARequestForTheRootCostsAllItsRoutes(string $path, bool $covered): void {
		$routes = RootRoutes::for($path, self::LAST);

		$this->assertSame($covered, RootRoutes::covers($path));
		if ($covered) {
			$this->assertGreaterThan(400, count($routes));
		} else {
			$this->assertCount(1, $routes);
		}
		// what the server is recognised by is there either way
		$markers = array_filter($routes, static fn (array $route): bool
			=> strtolower('social.' . str_replace('#', '.', $route['name']) . $route['postfix']) === strtolower(RootRoutes::MARKER));
		$this->assertSame([RootRoutes::MARKER_URL], array_values(array_column($markers, 'url')));
	}

	public function testEveryRouteIsACopyAtTheRootUnderANameOfItsOwn(): void {
		$routes = RootRoutes::for('/api/v1/instance', self::LAST);

		$names = [];
		foreach ($routes as $route) {
			$this->assertSame('', $route['root'], $route['url']);
			$this->assertStringEndsWith('_root', $route['postfix'], $route['url']);
			$this->assertTrue(RootRoutes::covers($route['url']), $route['url'] . ' is not asked for at the root');
			$names[] = strtolower($route['name'] . $route['postfix']);
		}
		$this->assertSame($names, array_values(array_unique($names)), 'a name taken twice hides the first route');

		$urls = array_column($routes, 'url');
		foreach (['/api/v1/apps', '/oauth/token', '/xrpc/{method}', '/.well-known/did.json'] as $url) {
			$this->assertContains($url, $urls);
		}
		$this->assertSame('/api/{path}', end($urls), 'the catch-all comes last');
	}

	public function testARouteKeepsItsRequirements(): void {
		$routes = RootRoutes::for('/xrpc/_health', self::LAST);
		$xrpc = array_values(array_filter($routes, static fn (array $route): bool => $route['url'] === '/xrpc/{method}'));

		$this->assertSame(['GET', 'POST', 'OPTIONS'], array_column($xrpc, 'verb'));
		$this->assertSame(['method' => '[a-zA-Z0-9._-]+'], $xrpc[0]['requirements']);
	}

	public function testThePathOfARequestThatHasNoneIsEmpty(): void {
		$request = $this->createStub(IRequest::class);
		$request->method('getPathInfo')->willThrowException(new Exception('not for this script'));

		$this->assertSame('', RootRoutes::requestedPath($request));
	}
}
