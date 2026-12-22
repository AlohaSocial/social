<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\AppInfo\Application;
use OCP\L10N\IFactory;
use OCP\Server;
use OCP\Util;

/**
 * The strings `@nextcloud/vue` and `@nextcloud/dialogs` bring for their own
 * components, which the build keeps out of the bundles as one script per
 * language (tools/webpack/LibraryTranslationsPlugin.js).
 */
final class LibraryTranslations {
	private const DIRECTORY = __DIR__ . '/../../js/';

	/**
	 * Puts the reader's language on the page. Called before the first bundle is
	 * added, since the libraries read their strings as they start; without it
	 * they show English.
	 */
	public static function load(): void {
		// the language the server's layout writes into `<html lang>`, which is
		// the one the libraries look for
		$script = self::scriptFor(Server::get(IFactory::class)->findLanguage());
		if ($script !== null) {
			Util::addScript(Application::APP_ID, $script);
		}
	}

	/** The script with a language's strings, null where the libraries have none for it. */
	public static function scriptFor(string $language, string $directory = self::DIRECTORY): ?string {
		$script = 'social-l10n-' . $language;

		return is_file($directory . $script . '.js') ? $script : null;
	}
}
