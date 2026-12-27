<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Db\HostBreakerRequest;
use OCA\Social\Service\FetchHostBreaker;
use OCA\Social\Service\HostBreaker;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class HostBreakerTest extends TestCase {
	public function testHostNamesAreMatchedWithoutCase(): void {
		$request = $this->createMock(HostBreakerRequest::class);
		$request->method('failingSince')->willReturn([]);
		$request->expects($this->once())->method('open')
			->with('remote.example', 1, $this->greaterThan(time()), $this->greaterThan(0));
		$breaker = new HostBreaker($request);

		$breaker->open('Remote.Example');

		$this->assertGreaterThan(0, $breaker->openUntil('remote.example'));
		$this->assertGreaterThan(0, $breaker->openUntil('REMOTE.EXAMPLE'));
	}

	public function testClosingAHostWithAnotherSpellingClosesTheSameBreaker(): void {
		$request = $this->createMock(HostBreakerRequest::class);
		$request->method('failingSince')->willReturn([]);
		$request->expects($this->once())->method('open')->with('remote.example', 1, $this->anything(), $this->anything());
		$request->expects($this->once())->method('close')->with('remote.example');
		$breaker = new HostBreaker($request);

		$breaker->open('remote.example');
		$breaker->close('Remote.Example');

		$this->assertSame(0, $breaker->openUntil('remote.example'));
	}

	public function testStoredHostRowsAreReadWithoutCase(): void {
		$request = $this->createMock(HostBreakerRequest::class);
		$request->method('failingSince')->willReturn([
			'Remote.Example' => ['strikes' => 1, 'open_until' => time() + 600, 'last_failure' => time()],
		]);
		$breaker = new HostBreaker($request);

		$this->assertGreaterThan(0, $breaker->openUntil('remote.example'));
	}

	public function testFetchHostsKeepTheirOwnCaseInsensitiveBreaker(): void {
		$request = $this->createMock(HostBreakerRequest::class);
		$request->method('failingSince')->willReturn([]);
		$request->expects($this->once())->method('open')
			->with('fetch:remote.example', 1, $this->anything(), $this->anything());
		$breaker = new FetchHostBreaker($request);

		$breaker->open('Remote.Example');

		$this->assertGreaterThan(0, $breaker->openUntil('remote.example'));
		$this->assertSame(0, (new HostBreaker($request))->openUntil('remote.example'));
	}
}
