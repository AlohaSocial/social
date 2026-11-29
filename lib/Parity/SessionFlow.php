<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Parity;

/**
 * The login and CSRF shapes a host answers the contract's session steps
 * with (#187).
 *
 * The step script is identical on every host — same names, methods, paths
 * and recorded fields — so only the session acquisition differs: the
 * standalone server takes a `_csrf`/`handle` form post and reads
 * `data-csrf` from its app shell, while a Nextcloud host takes the
 * `requesttoken`/`user` form post its `/login` route expects and reads
 * `data-requesttoken`, sending the token back as the `requesttoken`
 * header its CSRF check honours.
 */
enum SessionFlow: string {
	case Standalone = 'standalone';
	case Nextcloud = 'nextcloud';

	/**
	 * The form fields the login POST carries; none of them are recorded in
	 * the document, only the response status is.
	 *
	 * @return array<string, string>
	 */
	public function loginForm(?string $csrf, string $actor, string $password): array {
		return match ($this) {
			self::Standalone => [
				'_csrf' => $csrf ?? '',
				'handle' => $actor,
				'password' => $password,
			],
			self::Nextcloud => [
				'user' => $actor,
				'password' => $password,
				'requesttoken' => $csrf ?? '',
			],
		};
	}

	/**
	 * Extra headers the login POST needs beyond the form body. Nextcloud's
	 * `/login` refuses a post whose Origin is missing or untrusted.
	 *
	 * @return array<string, string>
	 */
	public function loginHeaders(string $origin): array {
		return match ($this) {
			self::Standalone => [],
			self::Nextcloud => ['Origin' => $origin],
		};
	}

	/**
	 * The CSRF token the login GET page carries, for the login POST.
	 */
	public function loginCsrf(string $html): ?string {
		return match ($this) {
			self::Standalone => self::hiddenInput($html, '_csrf'),
			self::Nextcloud => self::requestToken($html),
		};
	}

	/**
	 * The CSRF token guarding state-changing API calls, read from the page
	 * the session bootstrap step fetches.
	 */
	public function apiCsrf(string $html): ?string {
		return match ($this) {
			self::Standalone => self::dataAttribute($html, 'data-csrf') ?? self::hiddenInput($html, '_csrf'),
			self::Nextcloud => self::requestToken($html) ?? self::dataAttribute($html, 'data-csrf') ?? self::hiddenInput($html, '_csrf'),
		};
	}

	/**
	 * The header state-changing API calls carry the token in.
	 */
	public function csrfHeaderName(): string {
		return match ($this) {
			self::Standalone => 'X-CSRF-Token',
			self::Nextcloud => 'requesttoken',
		};
	}

	private static function hiddenInput(string $html, string $name): ?string {
		if (preg_match('/name="' . preg_quote($name, '/') . '" value="([^"]+)"/', $html, $match) === 1) {
			return html_entity_decode($match[1], ENT_QUOTES);
		}

		return null;
	}

	private static function dataAttribute(string $html, string $name): ?string {
		if (preg_match('/' . preg_quote($name, '/') . '="([^"]+)"/', $html, $match) === 1) {
			return html_entity_decode($match[1], ENT_QUOTES);
		}

		return null;
	}

	/**
	 * Nextcloud prints its request token as `data-requesttoken` on the
	 * document head of every page; a `requesttoken` form field or the
	 * `oc_requesttoken` script variable are accepted as fallbacks.
	 */
	private static function requestToken(string $html): ?string {
		return self::dataAttribute($html, 'data-requesttoken')
			?? self::hiddenInput($html, 'requesttoken')
			?? self::scriptVariable($html, 'oc_requesttoken');
	}

	private static function scriptVariable(string $html, string $name): ?string {
		if (preg_match('/' . preg_quote($name, '/') . '\s*=\s*[\'"]([^\'"]+)[\'"]/', $html, $match) === 1) {
			return html_entity_decode($match[1], ENT_QUOTES);
		}

		return null;
	}
}
