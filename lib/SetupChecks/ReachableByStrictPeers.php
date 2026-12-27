<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\SetupChecks;

use OCA\Social\Service\ConfigService;
use OCP\IL10N;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;

/**
 * Whether the peers that are strict about it will talk to this instance at
 * all. Pixelfed refuses any scheme but `https` and any host that resolves
 * through DNS to a private address, before checking a signature; Mastodon
 * refuses plain HTTP in practice. Reported, not enforced: a LAN development
 * instance is fine, and this says what it costs.
 *
 * The lookup uses this server's own DNS, which on a home network often answers
 * with the local address while public DNS gives a public one. A private answer
 * therefore says nothing about what a peer sees, and is not called a problem.
 */
class ReachableByStrictPeers implements ISetupCheck {
	public const DOC = Docs::ADMIN_GUIDE . '#the-setup-checks';

	public function __construct(
		private IL10N $l10n,
		private ConfigService $configService,
	) {
	}

	#[\Override]
	public function getCategory(): string {
		return 'network';
	}

	#[\Override]
	public function getName(): string {
		return $this->l10n->t('Aloha Social: reachable by other servers');
	}

	#[\Override]
	public function run(): SetupResult {
		$url = (string)$this->configService->getAppValue(ConfigService::SOCIAL_URL);
		if ($url === '') {
			return SetupResult::info(
				$this->l10n->t('Aloha Social has not been set up yet.'), self::DOC
			);
		}

		$host = (string)parse_url($url, PHP_URL_HOST);
		$secure = str_starts_with(strtolower($url), 'https://');
		$isIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
		$addresses = $isIp || $host === '' ? [$host] : $this->lookUp($host);
		$public = $host === '' || array_filter($addresses, $this->isPublic(...)) !== [];
		$onlyLocalAnswer = !$public && !$isIp && $addresses !== [];

		if ($secure && $public) {
			return SetupResult::success(
				$this->l10n->t('This server is at %1$s, which every other fediverse server will accept.', [$host])
			);
		}

		if ($secure && $onlyLocalAnswer) {
			return SetupResult::info(
				$this->l10n->t('The local DNS gives a private address for %1$s. This is normal for a server at home. Use a public DNS service to check that other servers get a public address.', [$host]),
				self::DOC
			);
		}

		$problems = [];
		if (!$secure) {
			$problems[] = $this->l10n->t('it does not use HTTPS');
		}
		if (!$public && !$onlyLocalAnswer) {
			$problems[] = $this->l10n->t('%1$s has no public IP address', [$host]);
		}

		return SetupResult::warning(
			$this->l10n->t(
				'Some servers, such as Pixelfed, do not accept posts from %1$s: %2$s. They require HTTPS and a public domain name. This is fine for a test or internal server.',
				[$url, implode($this->l10n->t(', and '), $problems)]
			),
			self::DOC
		);
	}

	private function isPublic(string $ip): bool {
		return filter_var(
			$ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
		) !== false;
	}

	/**
	 * The addresses this server's own DNS gives for a name; empty when it has none.
	 *
	 * @return list<string>
	 */
	protected function lookUp(string $host): array {
		$records = @dns_get_record($host . '.', DNS_A | DNS_AAAA);
		if (!is_array($records)) {
			return [];
		}

		return array_values(array_filter(array_map(
			static fn (array $record): string => (string)($record['ip'] ?? $record['ipv6'] ?? ''),
			$records
		)));
	}
}
