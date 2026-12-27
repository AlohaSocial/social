<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Atproto\Reader\Jetstream;

use OCA\Social\Atproto\Reader\Jetstream\JetstreamClient;
use OCA\Social\Exceptions\AtprotoException;
use PHPUnit\Framework\TestCase;

class JetstreamClientTest extends TestCase {
	/** A server frame, never masked. */
	private static function serverFrame(int $opcode, string $payload, bool $fin = true): string {
		$length = strlen($payload);
		$head = chr(($fin ? 0x80 : 0) | $opcode);
		if ($length < 126) {
			$head .= chr($length);
		} elseif ($length < 65536) {
			$head .= chr(126) . pack('n', $length);
		} else {
			$head .= chr(127) . pack('J', $length);
		}

		return $head . $payload;
	}

	/**
	 * @return array{0: JetstreamClient, 1: resource} the client on one end of a pair, and the other end
	 */
	private function connected(): array {
		[$ours, $theirs] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
		stream_set_blocking($ours, false);
		$client = new JetstreamClient();
		(new \ReflectionProperty(JetstreamClient::class, 'socket'))->setValue($client, $ours);

		return [$client, $theirs];
	}

	public function testAClientFrameIsMaskedAndReadsBackAsSent(): void {
		$long = str_repeat('jetstream ', 7000);
		foreach (['{}', str_repeat('x', 300), $long] as $payload) {
			$frame = JetstreamClient::frame(0x1, $payload);
			$this->assertSame(0x80, ord($frame[1]) & 0x80, 'masked');
			$this->assertStringNotContainsString($payload, $frame);

			$this->assertSame([true, 0x1, $payload], JetstreamClient::readFrame($frame));
			$this->assertSame('', $frame, 'the frame is taken off the buffer');
		}
		$partial = substr(JetstreamClient::frame(0x1, 'hello'), 0, 5);
		$this->assertNull(JetstreamClient::readFrame($partial), 'not all there yet');
	}

	/**
	 * A 64-bit length with the top bit set, as a fuzzed frame had it: refused
	 * like any frame too long, where it used to be read as a frame that took
	 * no bytes, so the reader got the same frame back on every call.
	 */
	public function testAFrameWhoseLengthHasTheTopBitSetIsRefused(): void {
		$buffer = (string)base64_decode('gf//////WbsV3Q==');

		$this->expectException(AtprotoException::class);
		JetstreamClient::readFrame($buffer);
	}

	public function testMessagesArriveWholePingsAreAnsweredAndACloseEndsIt(): void {
		[$client, $theirs] = $this->connected();
		$ping = str_repeat('p', 125);
		fwrite($theirs, self::serverFrame(0x1, '{"kind":"comm', false) . self::serverFrame(0x9, $ping)
			. self::serverFrame(0x0, 'it"}') . self::serverFrame(0x1, '{"n":2}'));

		$this->assertSame(['{"kind":"commit"}', '{"n":2}'], $client->read(1.0));
		$answer = fread($theirs, 1024);
		$this->assertSame([true, 0xA, $ping], JetstreamClient::readFrame($answer), 'the ping is answered');

		fwrite($theirs, self::serverFrame(0x8, ''));
		$this->expectException(AtprotoException::class);
		$client->read(1.0);
	}

	public function testMalformedControlFramesAreRejectedAndDisconnect(): void {
		foreach ([
			self::serverFrame(0x9, str_repeat('x', 126)),
			self::serverFrame(0x9, 'fragmented', false),
			self::serverFrame(0xB, 'reserved'),
		] as $frame) {
			[$client, $theirs] = $this->connected();
			fwrite($theirs, $frame);

			try {
				try {
					$client->read(1.0);
					$this->fail('an invalid control frame was accepted');
				} catch (AtprotoException $e) {
					$this->assertSame('Invalid Jetstream control frame', $e->getMessage());
				}
				$this->assertFalse($client->isConnected(), 'the invalid frame closes the connection');
			} finally {
				fclose($theirs);
				$client->close();
			}
		}
	}

	public function testInvalidDataFrameSequencesAreRejectedAndDisconnect(): void {
		foreach ([
			[self::serverFrame(0x0, 'orphan'), 'Unexpected Jetstream continuation frame'],
			[
				self::serverFrame(0x1, 'partial', false) . self::serverFrame(0x1, 'second'),
				'Unexpected Jetstream data frame',
			],
			[self::serverFrame(0x2, 'binary'), 'Jetstream sent a binary frame'],
			[self::serverFrame(0x3, 'reserved'), 'Invalid Jetstream data frame opcode'],
		] as [$frames, $message]) {
			[$client, $theirs] = $this->connected();
			fwrite($theirs, $frames);

			try {
				try {
					$client->read(1.0);
					$this->fail('an invalid data frame sequence was accepted');
				} catch (AtprotoException $e) {
					$this->assertSame($message, $e->getMessage());
				}
				$this->assertFalse($client->isConnected(), 'the invalid frame closes the connection');
			} finally {
				fclose($theirs);
				$client->close();
			}
		}
	}

	public function testOnlyAWebSocketAddressIsConnectedTo(): void {
		$this->expectException(AtprotoException::class);
		(new JetstreamClient())->connect('https://jetstream.example');
	}

	public function testWebSocketAddressValidationRejectsUnsafePartsAndFormatsIpv6(): void {
		$parseAddress = new \ReflectionMethod(JetstreamClient::class, 'parseWebSocketUrl');
		$this->assertSame([
			'target' => 'tls://[2001:db8::1]:8443',
			'hostHeader' => '[2001:db8::1]:8443',
			'peerName' => '2001:db8::1',
			'path' => '/subscribe?cursor=1',
		], $parseAddress->invoke(null, 'wss://[2001:db8::1]:8443/subscribe?cursor=1'));
		$this->assertSame([
			'target' => 'tls://jetstream.example:443',
			'hostHeader' => 'jetstream.example',
			'peerName' => 'jetstream.example',
			'path' => '/?cursor=1',
		], $parseAddress->invoke(null, 'wss://jetstream.example?cursor=1'));

		foreach ([
			'https://127.0.0.1:1/subscribe',
			'ws://user:pass@127.0.0.1:1/subscribe',
			'ws://127.0.0.1:1/subscribe#fragment',
			"ws://127.0.0.1:1/subscribe\r\nX-Injected: yes",
			"ws://127.0.0.1:1/subscribe?cursor=1\r\nX-Injected: yes",
			'ws://127.0.0.1:0/subscribe',
		] as $url) {
			try {
				$parseAddress->invoke(null, $url);
				$this->fail('an invalid WebSocket address was accepted');
			} catch (AtprotoException $e) {
				$this->assertSame('Not a valid WebSocket address', $e->getMessage());
			}
		}
	}

	public function testUpgradeHandshakeRequiresAllExpectedResponseFields(): void {
		$accept = 'expected-value';
		$response = "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: keep-alive, Upgrade\r\n"
			. 'Sec-WebSocket-Accept: ' . $accept . "\r\n\r\n";
		$isValidHandshakeResponse = new \ReflectionMethod(JetstreamClient::class, 'isValidHandshakeResponse');

		$this->assertTrue($isValidHandshakeResponse->invoke(null, $response, $accept));
		foreach ([
			str_replace('HTTP/1.1 101 Switching', 'HTTP/1.1 1010 Switching', $response),
			str_replace("Upgrade: websocket\r\n", '', $response),
			str_replace('Connection: keep-alive, Upgrade', 'Connection: keep-alive', $response),
			str_replace('Sec-WebSocket-Accept: ', 'X-Sec-WebSocket-Accept: ', $response),
			str_replace('Sec-WebSocket-Accept: ' . $accept, 'Sec-WebSocket-Accept: ' . $accept . '-extra', $response),
			str_replace("\r\n\r\n", "\r\nSec-WebSocket-Extensions: permessage-deflate\r\n\r\n", $response),
		] as $invalidResponse) {
			$this->assertFalse($isValidHandshakeResponse->invoke(null, $invalidResponse, $accept));
		}
	}

	public function testAnOversizedHandshakeResponseIsRefused(): void {
		[$ours, $theirs] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
		$bytes = str_repeat('x', 65537);
		$this->assertSame(strlen($bytes), fwrite($theirs, $bytes));
		stream_set_timeout($ours, 1);

		$readHandshake = new \ReflectionMethod(JetstreamClient::class, 'readHandshake');

		try {
			try {
				$readHandshake->invoke(new JetstreamClient(), $ours);
				$this->fail('an oversized response was accepted');
			} catch (AtprotoException $e) {
				$this->assertSame('Jetstream handshake response too large', $e->getMessage());
			}
			$this->assertFalse(is_resource($ours), 'the connection is closed');
		} finally {
			fclose($theirs);
			if (is_resource($ours)) {
				fclose($ours);
			}
		}
	}

	public function testAHandshakeResponseAtTheLimitIsAccepted(): void {
		[$ours, $theirs] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
		$prefix = "HTTP/1.1 101 Switching Protocols\r\nX: ";
		$suffix = "\r\n\r\n";
		$response = $prefix . str_repeat('x', 65536 - strlen($prefix) - strlen($suffix)) . $suffix;
		$this->assertSame(strlen($response), fwrite($theirs, $response));

		try {
			$readHandshake = new \ReflectionMethod(JetstreamClient::class, 'readHandshake');
			$this->assertSame($response, $readHandshake->invoke(new JetstreamClient(), $ours));
		} finally {
			fclose($theirs);
			if (is_resource($ours)) {
				fclose($ours);
			}
		}
	}
}
