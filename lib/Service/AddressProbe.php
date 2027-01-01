<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use Exception;
use OCA\Social\Security\RemoteAddress;
use OCP\AppFramework\Http;
use OCP\IConfig;
use OCP\Security\ICrypto;
use OCP\Security\ITrustedDomainHelper;

/**
 * Whether an address leads to this very server, asked before anything is
 * built from it.
 *
 * A question carries a random token and the answer a proof that only a server
 * with the same `secret` can calculate, so a parking page, another Nextcloud
 * or a login form at the address does not pass. Nothing is stored, and no
 * account has to exist.
 */
class AddressProbe {
	/** It leads here. */
	public const OK = 'ok';
	/** The name is not in the DNS. */
	public const DNS = 'dns';
	/** The name leads into the local network, which this server may not ask. */
	public const LOCAL = 'local';
	public const CERTIFICATE = 'certificate';
	public const UNREACHABLE = 'unreachable';
	/** Something answered with an error. */
	public const STATUS = 'status';
	/** Something answered that is not this server. */
	public const OTHER = 'other';
	/** It sends on to another address, and other servers do not follow with a post. */
	public const REDIRECT = 'redirect';
	/** It leads here, but only with `/index.php` in the address. */
	public const PRETTY_URLS = 'pretty_urls';

	/** The account name a WebFinger question of this app starts with. */
	private const ACCOUNT = 'aloha-probe-';
	private const TIMEOUT = 10;

	public function __construct(
		private CurlService $curl,
		private ICrypto $crypto,
		private ITrustedDomainHelper $trustedDomains,
		private IConfig $config,
	) {
	}

	/** What this server answers to a token; '' for what is not a token. */
	public function proof(string $token): string {
		return preg_match('/^[0-9a-f]{32}$/', $token) === 1
			? bin2hex($this->crypto->calculateHMAC('social-address-probe:' . $token))
			: '';
	}

	/** The proof a WebFinger question of this app asks for, '' for any other question. */
	public function proofForAccount(string $account): string {
		return preg_match('/^' . self::ACCOUNT . '([0-9a-f]{32})@/i', $account, $match) === 1 ? $this->proof(strtolower($match[1])) : '';
	}

	/**
	 * Whether the app answers at the address every id is built from.
	 *
	 * @return array{result: string, status: int}
	 */
	public function cloud(string $address): array {
		$answer = $this->ask($address, '/apps/social/local/?probe=', maxRedirects: 0);
		if ($answer['result'] === self::OK || str_ends_with($address, '/index.php')) {
			return $answer;
		}
		if (in_array($answer['result'], [self::STATUS, self::OTHER], true)
			&& $this->ask($address . '/index.php', '/apps/social/local/?probe=', maxRedirects: 0)['result'] === self::OK) {
			return ['result' => self::PRETTY_URLS, 'status' => $answer['status']];
		}

		return $answer;
	}

	/**
	 * Whether other servers that look accounts of the domain up arrive here.
	 *
	 * @param string $origin scheme, host and port to ask, without a path
	 *
	 * @return array{result: string, status: int}
	 */
	public function webFinger(string $origin, string $domain): array {
		return $this->ask($origin, '/.well-known/webfinger?resource=acct:' . self::ACCOUNT, '@' . $domain);
	}

	/**
	 * The addresses on this machine that answer as this server over plain
	 * HTTP, which is what a proxy rule needs. Only fixed ports are asked.
	 *
	 * @param list<int> $ports
	 */
	public function localBackend(array $ports, string $host, string $webroot): string {
		foreach ($ports as $port) {
			$base = 'http://127.0.0.1' . ($port === 80 ? '' : ':' . $port);
			$token = bin2hex(random_bytes(16));
			try {
				$body = $this->curl->doRequest('get', $base . $webroot . '/index.php/apps/social/local/?probe=' . $token, [
					'allow_local_address' => true,
					'json_headers' => false,
					'accept_errors' => true,
					'federation' => false,
					'max_redirects' => 0,
					'timeout' => 3,
					'headers' => ['Host' => $host],
				]);
			} catch (Exception) {
				continue;
			}
			if (str_contains($body, $this->proof($token))) {
				return $base;
			}
		}

		return '';
	}

	/**
	 * Whether an address names this server, by its `trusted_domains`. Such a
	 * name may well lead to a local address when asked from here; to ask any
	 * other local address would let a form explore the local network.
	 */
	public function isOwn(string $base): bool {
		$port = parse_url($base, PHP_URL_PORT);

		return $this->trustedDomains->isTrustedDomain((string)parse_url($base, PHP_URL_HOST) . (is_int($port) ? ':' . $port : ''));
	}

	/** @return array{result: string, status: int} */
	private function ask(string $base, string $path, string $suffix = '', int $maxRedirects = 5): array {
		$host = (string)parse_url($base, PHP_URL_HOST);
		$own = $this->isOwn($base);
		$token = bin2hex(random_bytes(16));
		$status = 0;
		try {
			$body = $this->curl->doRequest('get', $base . $path . $token . $suffix, [
				'allow_local_address' => $own,
				'verify' => (bool)$this->config->getSystemValue('social.checkssl', true),
				'json_headers' => false,
				'accept_errors' => true,
				'federation' => false,
				'max_redirects' => $maxRedirects,
				'timeout' => self::TIMEOUT,
			], $contentType, $status);
		} catch (Exception $e) {
			return ['result' => $this->whyNot($host, $own, $e->getMessage()), 'status' => 0];
		}
		if (str_contains($body, $this->proof($token))) {
			return ['result' => self::OK, 'status' => $status];
		}

		return ['result' => $status === Http::STATUS_OK ? self::OTHER : self::STATUS, 'status' => $status];
	}

	private function whyNot(string $host, bool $own, string $message): string {
		if (str_starts_with($message, 'too many redirects')) {
			return self::REDIRECT;
		}
		if (!$this->resolves($host)) {
			return self::DNS;
		}
		if (!$own && RemoteAddress::reachableAddresses($host) === []) {
			return self::LOCAL;
		}

		return preg_match('/certificate|SSL|TLS/i', $message) === 1 ? self::CERTIFICATE : self::UNREACHABLE;
	}

	private function resolves(string $host): bool {
		return filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false
			|| $host === 'localhost'
			|| gethostbynamel($host) !== false
			|| (@dns_get_record($host, DNS_AAAA) ?: []) !== [];
	}
}
