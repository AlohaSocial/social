<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Security;

/**
 * Whether a host is one the internet can reach, as far as this server can
 * tell: by its name, and by the addresses its own DNS gives for it.
 */
class PublicHost {
	/** Whether $ip is the address of one machine on the internet: not private, reserved, shared by a provider's customers or multicast. */
	public static function isPublicIp(string $ip): bool {
		if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
			return false;
		}
		// PHP's flags know neither 100.64.0.0/10 nor multicast, 224.0.0.0/4 and ff00::/8
		$bytes = array_values((array)unpack('C2', (string)inet_pton($ip)));

		return str_contains($ip, ':')
			? $bytes[0] !== 0xff
			: $bytes[0] < 224 && !($bytes[0] === 100 && ($bytes[1] & 0xc0) === 64);
	}

	/** Whether $host is a name that never exists outside one machine or network. */
	public static function isReservedName(string $host): bool {
		$host = strtolower(rtrim($host, '.'));

		return in_array($host, ['localhost', 'ip6-localhost'], true)
			|| preg_match('/\.(?:localhost|local|test|invalid|example|internal)$/D', $host) === 1
			|| str_ends_with($host, '.home.arpa');
	}

	/**
	 * The addresses this server's own DNS gives for a name; empty when it has none.
	 *
	 * @return list<string>
	 */
	public function addresses(string $host): array {
		$records = @dns_get_record($host . '.', DNS_A | DNS_AAAA);
		if (!is_array($records)) {
			return [];
		}

		return array_values(array_filter(array_map(
			static fn (array $record): string => (string)($record['ip'] ?? $record['ipv6'] ?? ''),
			$records
		)));
	}

	/** Whether $host is a public name that this server's DNS gives a public address for. */
	public function isReachable(string $host): bool {
		$host = explode(':', $host)[0];
		if (!str_contains($host, '.') || filter_var($host, FILTER_VALIDATE_IP) !== false || self::isReservedName($host)) {
			return false;
		}

		return array_filter($this->addresses($host), self::isPublicIp(...)) !== [];
	}
}
