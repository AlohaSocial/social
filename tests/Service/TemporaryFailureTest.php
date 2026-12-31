<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Service\TemporaryFailure;
use OCA\Social\Tools\Exceptions\RequestContentException;
use OCA\Social\Tools\Exceptions\RequestNetworkException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TemporaryFailureTest extends TestCase {
	/** @return array<string, array{\Throwable, int|null}> */
	public static function failures(): array {
		$named = static fn (int $status, int $seconds): RequestContentException => (new RequestContentException('x', $status))->setRetryAfter($seconds);

		return [
			'no answer' => [new RequestNetworkException('timeout'), 60],
			'a rate limit that names no time, as Mastodon answers' => [$named(429, 0), 900],
			'a rate limit that does' => [$named(429, 300), 300],
			'one that asks for days' => [$named(429, 999999), 3600],
			'a fault of the server' => [$named(503, 0), 60],
			'an account that is gone' => [$named(410, 0), null],
			'a page that is not there' => [$named(404, 0), null],
			'wrapped in another exception' => [new \RuntimeException('no actor', 0, $named(502, 0)), 60],
			'anything else' => [new \RuntimeException('disk full'), null],
		];
	}

	#[DataProvider('failures')]
	public function testWhatIsWorthRepeatingAndWhen(\Throwable $failure, ?int $seconds): void {
		$this->assertSame($seconds, TemporaryFailure::secondsOf($failure));
	}
}
