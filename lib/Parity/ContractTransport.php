<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Parity;

/**
 * Minimal HTTP transport for the parity contract suite (#187).
 *
 * The runner owns session state (cookies, CSRF) and normalization; a
 * transport only has to perform one request and report what came back, so
 * the same contract can run over curl against a live host or in-process
 * against a front controller in tests.
 */
interface ContractTransport {
	/**
	 * @param array{
	 *     query?: array<string, string>,
	 *     json?: array<string, mixed>,
	 *     form?: array<string, string>,
	 *     cookies?: array<string, string>,
	 *     headers?: array<string, string>
	 * } $options
	 *
	 * @return array{
	 *     status: int,
	 *     headers: list<array{name: string, value: string}>,
	 *     body: string
	 * }
	 */
	public function request(string $method, string $path, array $options = []): array;
}
