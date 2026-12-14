<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Atproto\Client;

use OCA\Social\Atproto\Client\SessionService;
use OCA\Social\Atproto\Client\XrpcCaller;
use OCA\Social\Atproto\OAuth\AuthorizationServer;
use OCA\Social\Atproto\OAuth\OAuthException;
use OCA\Social\Atproto\Xrpc\XrpcException;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

class XrpcCallerTest extends TestCase {
	private const TOKEN = 'eyJhbGciOiJFUzI1NksifQ.eyJzdWIiOiJkaWQ6cGxjOmFsaWNlIn0.c2ln';

	private function caller(SessionService $sessions, AuthorizationServer $oauth, ?bool &$resolved = null): XrpcCaller {
		$resolved = false;
		$container = $this->createStub(ContainerInterface::class);
		$container->method('get')->willReturnCallback(static function (string $id) use ($sessions, $oauth, &$resolved): object {
			$resolved = true;

			return $id === SessionService::class ? $sessions : $oauth;
		});

		return new XrpcCaller($container);
	}

	public function testAnAppPasswordSessionsTokenNamesItsDid(): void {
		$sessions = $this->createMock(SessionService::class);
		$sessions->expects($this->once())->method('claims')->with('Bearer ' . self::TOKEN, SessionService::ACCESS_SCOPE)->willReturn(['sub' => 'did:plc:alice']);

		$this->assertSame('did:plc:alice', $this->caller($sessions, $this->createStub(AuthorizationServer::class))->didOf('Bearer ' . self::TOKEN));
	}

	public function testAnOAuthTokenNamesItsDid(): void {
		$oauth = $this->createMock(AuthorizationServer::class);
		$oauth->expects($this->once())->method('subjectOf')->with(self::TOKEN)->willReturn('did:plc:alice');

		$this->assertSame('did:plc:alice', $this->caller($this->createStub(SessionService::class), $oauth)->didOf('DPoP ' . self::TOKEN));
	}

	public function testATokenThatIsNotThisServersNamesNobody(): void {
		$sessions = $this->createStub(SessionService::class);
		$sessions->method('claims')->willThrowException(new XrpcException(401, 'InvalidToken', 'Token could not be verified'));
		$oauth = $this->createStub(AuthorizationServer::class);
		$oauth->method('subjectOf')->willThrowException(new OAuthException('invalid_token', 'The token is not one of this server\'s', 401));

		$caller = $this->caller($sessions, $oauth);
		$this->assertSame('', $caller->didOf('Bearer ' . self::TOKEN));
		$this->assertSame('', $caller->didOf('DPoP ' . self::TOKEN));
	}

	/** A Mastodon app's token is no JWT, and nothing is resolved to look at it. */
	public function testAnythingButAJwtIsNotLookedAt(): void {
		$caller = $this->caller($this->createStub(SessionService::class), $this->createStub(AuthorizationServer::class), $resolved);

		$this->assertSame('', $caller->didOf('Bearer 4f1c2a9b0d'));
		$this->assertSame('', $caller->didOf('Basic ' . self::TOKEN));
		$this->assertSame('', $caller->didOf(''));
		$this->assertFalse($resolved);
	}
}
