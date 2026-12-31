<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use Exception;
use OCP\IConfig;
use OCP\IRequest;

/**
 * Which web server stands in front of this Nextcloud and how a rule reaches
 * it, so that the administration page can write rules that fit.
 */
class WebServerInfo {
	public const APACHE = 'apache';
	public const NGINX = 'nginx';
	public const CADDY = 'caddy';

	/** The ports a Nextcloud usually answers plain HTTP on, on its own machine. */
	private const PORTS = [80, 8080, 8081, 8000, 11000];

	public function __construct(
		private IRequest $request,
		private IConfig $config,
		private ConfigService $configService,
		private CheckService $checkService,
		private AddressProbe $probe,
		private CurlService $curl,
	) {
	}

	/**
	 * `server` runs Nextcloud and `front` is what the internet sees; both ''
	 * when unknown. `backend` is where this machine answers as this Nextcloud
	 * over plain HTTP, '' when nowhere.
	 *
	 * @return array{server: string, front: string, aio: bool, cloud: string, host: string, webroot: string, backend: string, trustsBackend: bool, nextTrustedProxy: int, handleDomain: string, path: string}
	 */
	public function describe(): array {
		$cloud = CloudAddressRules::origin((string)$this->configService->getCloudUrl(true));
		$host = $this->configService->getCloudHost();
		$webroot = rtrim((string)parse_url((string)$this->configService->getCloudUrl(true), PHP_URL_PATH), '/');
		$server = self::nameOf((string)($this->server()['SERVER_SOFTWARE'] ?? ''));
		$proxies = (array)$this->config->getSystemValue('trusted_proxies', []);

		return [
			'server' => $server,
			'front' => $this->front($cloud) ?: $server,
			'aio' => $this->checkService->isAllInOne(),
			'cloud' => $cloud,
			'host' => $host,
			'webroot' => $webroot,
			'backend' => $this->probe->localBackend($this->ports(), (string)preg_replace('#^https?://#', '', $cloud), $webroot),
			'trustsBackend' => array_intersect($proxies, ['127.0.0.1', '127.0.0.0/8']) !== [],
			'nextTrustedProxy' => $proxies === [] ? 0 : (int)max(array_map('intval', array_keys($proxies))) + 1,
			'handleDomain' => $this->checkService->separateAccountDomain(),
			'path' => \OC::$SERVERROOT,
		];
	}

	/** The web server a `Server` header or `SERVER_SOFTWARE` names. */
	public static function nameOf(string $software): string {
		return match (1) {
			preg_match('/apache|httpd/i', $software) => self::APACHE,
			// OpenResty is what Nginx Proxy Manager runs
			preg_match('/nginx|openresty|tengine/i', $software) => self::NGINX,
			preg_match('/caddy/i', $software) => self::CADDY,
			default => '',
		};
	}

	/** The web server that answers at the public address. */
	private function front(string $origin): string {
		$headers = [];
		try {
			$this->curl->doRequest('get', $origin . '/status.php', [
				'allow_local_address' => $this->probe->isOwn($origin),
				'verify' => (bool)$this->config->getSystemValue('social.checkssl', true),
				'json_headers' => false,
				'accept_errors' => true,
				'federation' => false,
				'timeout' => 5,
				'response_headers' => ['Server'],
			], $contentType, $status, $headers);
		} catch (Exception) {
			return '';
		}

		return self::nameOf((string)($headers['Server'] ?? ''));
	}

	/** @return list<int> the port of this request first, unless it speaks TLS */
	private function ports(): array {
		$server = $this->server();
		$own = (int)($server['SERVER_PORT'] ?? 0);
		$tls = !in_array(strtolower((string)($server['HTTPS'] ?? '')), ['', 'off'], true) || $own === 443;

		return array_values(array_unique($tls || $own < 1 || $own > 65535 ? self::PORTS : [$own, ...self::PORTS]));
	}

	/** @return array<string, mixed> */
	private function server(): array {
		/** @psalm-suppress NoInterfaceProperties the server's request has it, the interface does not say so */
		$server = $this->request->server ?? null;

		return is_array($server) ? $server : [];
	}
}
