<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\AppInfo;

use OCP\AppFramework\Http\Attribute\Route;
use OCP\IRequest;
use OCP\Server;
use ReflectionAttribute;
use ReflectionClass;
use Throwable;

/**
 * The addresses apps and other servers ask for at the root of the domain,
 * declared there a second time.
 *
 * Only a Nextcloud that lists this app in `RouteParser::rootUrlApps` honours
 * the `root` of a route. Every other one ignores it and keeps the route below
 * `/apps/social`, where the web server's rules lead to it, so declaring it is
 * safe on both. `CheckService::serverRoutesAtRoot()` tells them apart by the
 * address the server gives `MARKER`.
 */
final class RootRoutes {
	/** The route that is always declared at the root, and its address there. */
	public const MARKER = 'social.InstanceApi.instanceV2' . self::POSTFIX;
	public const MARKER_URL = '/api/v2/instance';

	private const POSTFIX = '_root';

	/** What contrib/webserver maps onto the app; `webfinger` and the like are Nextcloud's own. */
	private const PREFIXES = ['/api/', '/oauth/', '/xrpc/', '/.well-known/'];

	/**
	 * The routes to declare at the root for a request of this path: all of
	 * them where it asks for one, and only the marker otherwise, which spares
	 * every other request of the server several hundred routes.
	 *
	 * @param list<array<string, mixed>> $last the routes of `appinfo/routes.php`, matched after all others
	 * @return list<array<string, mixed>>
	 */
	public static function for(string $path, array $last): array {
		if (!self::covers($path)) {
			return [self::atRoot(['name' => 'InstanceApi#instanceV2', 'url' => self::MARKER_URL, 'verb' => 'GET'])];
		}

		$routes = array_filter(
			array_merge(self::attributeRoutes(), $last),
			static fn (array $route): bool => self::covers((string)$route['url'])
		);

		return array_map(self::atRoot(...), array_values($routes));
	}

	/** Whether the app answers this path at the root of the domain, where the server lets it. */
	public static function covers(string $path): bool {
		foreach (self::PREFIXES as $prefix) {
			if (str_starts_with($path, $prefix)) {
				return true;
			}
		}

		return false;
	}

	/** The name a route has below the app, for the copy of it at the root. */
	public static function nameBelowApp(string $name): string {
		return str_ends_with($name, self::POSTFIX) ? substr($name, 0, -strlen(self::POSTFIX)) : $name;
	}

	/** The path of the request, '' where there is none. */
	public static function requestedPath(?IRequest $request = null): string {
		try {
			return (string)($request ?? Server::get(IRequest::class))->getPathInfo();
		} catch (Throwable) {
			return '';
		}
	}

	/**
	 * @param array<string, mixed> $route
	 * @return array<string, mixed>
	 */
	private static function atRoot(array $route): array {
		return ['root' => '', 'postfix' => ($route['postfix'] ?? '') . self::POSTFIX] + $route;
	}

	/**
	 * The `#[FrontpageRoute]`s of the controllers, as the server reads them.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function attributeRoutes(): array {
		$routes = [];
		foreach (glob(__DIR__ . '/../Controller/*Controller.php') ?: [] as $file) {
			$controller = basename($file, 'Controller.php');
			/** @var class-string $class */
			$class = 'OCA\\Social\\Controller\\' . $controller . 'Controller';
			foreach ((new ReflectionClass($class))->getMethods() as $method) {
				foreach ($method->getAttributes(Route::class, ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
					$route = $attribute->newInstance();
					if ($route->getType() === Route::TYPE_FRONTPAGE) {
						$routes[] = ['name' => $controller . '#' . $method->getName()] + $route->toArray();
					}
				}
			}
		}

		return $routes;
	}
}
