<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Atproto\Client;

use OCA\Social\Atproto\OAuth\AuthorizationServer;
use OCA\Social\Atproto\Protocol\Syntax;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * The account a Bluesky app's access token names, so that its requests are
 * counted against the account rather than the address it comes from
 * (`RateLimitService`): many people can share one address. An app password
 * session's token and an OAuth one are checked by this server's signature,
 * scope and expiry; whether the session behind it still stands is checked
 * when the call is answered. The services that check are resolved only for
 * a request that carries such a token.
 */
class XrpcCaller {
	/** an access token of this server's: a JWT, three base64url parts */
	private const JWT = '/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/';

	public function __construct(
		private ContainerInterface $container,
	) {
	}

	/**
	 * The DID the token in an `Authorization` header signs in as, or '' for
	 * none.
	 */
	public function didOf(#[\SensitiveParameter] string $authorization): string {
		$authorization = trim($authorization);
		$scheme = strtolower(substr($authorization, 0, 5));
		$token = trim(substr($authorization, $scheme === 'dpop ' ? 5 : 7));
		if (preg_match(self::JWT, $token) !== 1) {
			return '';
		}
		try {
			if ($scheme === 'dpop ') {
				$did = $this->container->get(AuthorizationServer::class)->subjectOf($token);
			} elseif (strtolower(substr($authorization, 0, 7)) === 'bearer ') {
				$did = (string)($this->container->get(SessionService::class)->claims($authorization, SessionService::ACCESS_SCOPE)['sub'] ?? '');
			} else {
				return '';
			}
		} catch (Throwable) {
			return '';
		}

		return Syntax::isDid($did) ? $did : '';
	}
}
