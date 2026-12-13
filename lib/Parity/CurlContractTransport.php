<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Parity;

use RuntimeException;

/**
 * curl transport for {@see ContractTransport}: one request per call, cookies
 * passed explicitly so the runner stays the single owner of session state.
 */
final class CurlContractTransport implements ContractTransport {
	public function __construct(
		private readonly string $baseUrl,
	) {
	}

	#[\Override]
	public function request(string $method, string $path, array $options = []): array {
		$url = $this->baseUrl . $path;
		if (isset($options['query']) && $options['query'] !== []) {
			$url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($options['query']);
		}

		$headers = [];
		foreach ($options['headers'] ?? [] as $name => $value) {
			$headers[] = $name . ': ' . $value;
		}
		if (isset($options['json'])) {
			$headers[] = 'Content-Type: application/json';
			$headers[] = 'Accept: application/json';
		}
		if (isset($options['form'])) {
			$headers[] = 'Content-Type: application/x-www-form-urlencoded';
		}
		$cookieHeader = '';
		foreach ($options['cookies'] ?? [] as $name => $value) {
			$cookieHeader .= ($cookieHeader === '' ? '' : '; ') . $name . '=' . $value;
		}
		if ($cookieHeader !== '') {
			$headers[] = 'Cookie: ' . $cookieHeader;
		}

		$body = '';
		if (isset($options['json'])) {
			$body = json_encode($options['json'], JSON_THROW_ON_ERROR);
		} elseif (isset($options['form'])) {
			$body = http_build_query($options['form']);
		}

		$rawHeaders = [];
		$handle = curl_init($url);
		if ($handle === false) {
			throw new RuntimeException('curl_init failed for ' . $url);
		}
		curl_setopt_array($handle, [
			CURLOPT_CUSTOMREQUEST => $method,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => 30,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_HTTPHEADER => $headers,
			CURLOPT_POSTFIELDS => $body === '' ? null : $body,
			CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$rawHeaders): int {
				$length = strlen($line);
				$trimmed = trim($line);
				if ($trimmed !== '' && !str_starts_with($trimmed, 'HTTP/')) {
					$rawHeaders[] = $trimmed;
				}

				return $length;
			},
		]);
		$responseBody = curl_exec($handle);
		if ($responseBody === false) {
			$error = curl_error($handle);
			curl_close($handle);
			throw new RuntimeException('Request to ' . $url . ' failed: ' . $error);
		}
		$status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
		curl_close($handle);

		$parsed = [];
		foreach ($rawHeaders as $line) {
			$parts = explode(':', $line, 2);
			if (count($parts) === 2) {
				$parsed[] = ['name' => trim($parts[0]), 'value' => trim($parts[1])];
			}
		}

		return ['status' => $status, 'headers' => $parsed, 'body' => (string)$responseBody];
	}
}
