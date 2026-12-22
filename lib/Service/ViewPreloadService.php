<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\AppInfo\Application;
use OCP\App\IAppManager;

/**
 * Which files the page can have the browser fetch while the app's entry is
 * still on its way: those of the view the client-side router opens on, which it
 * would otherwise ask for only once the entry has run.
 *
 * The files come from `js/social-views.json`, which the build writes
 * (tools/webpack/ViewChunksPlugin.js) with the addresses webpack uses, so that
 * the browser takes the file it already has when webpack asks for it.
 */
class ViewPreloadService {
	/**
	 * The view for a path below the app's root, for the pages most visits start
	 * on; the names are those of the components in `src/router.js`. The saved
	 * lists' old addresses open the profile instead and are left out.
	 */
	private const VIEWS = [
		'Timeline' => '~^(?:timeline(?!/(?:favourites|bookmarks)(?:/|$))(?:/.*)?)?$~',
		'TimelineSinglePost' => '~^@[^/]+/\d+$~',
		'Profile' => '~^@[^/]+(?:/[a-z]+)?$~',
		'Discover' => '~^discover$~',
		'VideoShorts' => '~^shorts$~',
		'Settings' => '~^settings$~',
	];

	public function __construct(
		private IAppManager $appManager,
		private string $manifest = __DIR__ . '/../../js/social-views.json',
	) {
	}

	/**
	 * @param string $pathInfo the request's path, `/apps/social/…`
	 *
	 * @return list<string> addresses to preload, none for a path without a known view
	 */
	public function forPath(string $pathInfo): array {
		$path = trim(preg_replace('~^/apps/' . Application::APP_ID . '(?=/|$)~', '', $pathInfo) ?? '', '/');
		foreach (self::VIEWS as $view => $pattern) {
			if (preg_match($pattern, $path) === 1) {
				return $this->filesOf($view);
			}
		}

		return [];
	}

	/** @return list<string> */
	private function filesOf(string $view): array {
		if (!is_file($this->manifest)) {
			return [];
		}

		$views = json_decode((string)file_get_contents($this->manifest), true);
		$files = is_array($views) ? ($views[$view] ?? []) : [];
		$root = $this->appManager->getAppWebPath(Application::APP_ID) . '/js/';

		return array_map(static fn (string $file): string => $root . $file, array_values((array)$files));
	}
}
