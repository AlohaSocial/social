<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Atproto\Firehose;

use OCA\Social\Atproto\Firehose\WebSocketServer;
use OCA\Social\Atproto\Protocol\DagCbor;
use PHPUnit\Framework\TestCase;

/**
 * The firehose's WebSocket, driven by a raw client over the loopback: the
 * handshake, the cursor, a frame delivered, a ping answered, a close.
 */
class WebSocketServerTest extends TestCase {
	private ?WebSocketServer $server = null;
	private string $bind = '';

	#[\Override]
	protected function setUp(): void {
		[$this->bind, $this->server] = $this->openServer();
	}

	#[\Override]
	protected function tearDown(): void {
		$this->server?->shutdown();
	}

	public function testAClientUpgradesAndReceivesFrames(): void {
		$client = $this->connect('/xrpc/com.atproto.sync.subscribeRepos?cursor=41');
		$ready = $this->pump();
		$this->assertCount(1, $ready);
		$subscriber = $ready[0];
		$this->assertSame(41, $subscriber->cursor);

		$response = $this->readUntil($client, "\r\n\r\n");
		$this->assertStringStartsWith('HTTP/1.1 101', $response);
		$this->assertStringContainsString('Sec-WebSocket-Accept: s3pPLMBiTxaQ9kYGzzhZRbK+xOo=', $response);

		$payload = DagCbor::encode(['op' => 1, 't' => '#commit']) . DagCbor::encode(['seq' => 42]);
		$this->server->send($subscriber, $payload);
		$this->pump();
		$frame = $this->readBytes($client, 2 + strlen($payload));
		$this->assertSame(0x82, ord($frame[0]), 'a final binary frame');
		$this->assertSame(strlen($payload), ord($frame[1]));
		$this->assertSame($payload, substr($frame, 2));
	}

	public function testAPingIsAnsweredAndACloseEndsIt(): void {
		$client = $this->connect('/xrpc/com.atproto.sync.subscribeRepos');
		$this->pump();
		$this->readUntil($client, "\r\n\r\n");
		$this->assertCount(1, $this->server->subscribers());
		$this->server->ping($this->server->subscribers()[0]);
		$this->assertSame("\x89\x00", $this->readBytes($client, 2));

		fwrite($client, self::masked(0x9, 'hi'));
		$this->pump();
		$pong = $this->readBytes($client, 4);
		$this->assertSame("\x8a\x02hi", $pong);

		fwrite($client, self::masked(0x8, pack('n', 1000)));
		$this->pump();
		$this->assertCount(0, $this->server->subscribers());
	}

	public function testAnotherPathOrAPlainRequestIsRefused(): void {
		$client = $this->connect('/somewhere/else');
		$this->pump();
		$this->assertStringStartsWith('HTTP/1.1 404', $this->readUntil($client, "\r\n\r\n"));

		$plain = stream_socket_client('tcp://' . $this->bind, $errno, $error, 2);
		fwrite($plain, "GET /xrpc/com.atproto.sync.subscribeRepos HTTP/1.1\r\nHost: x\r\n\r\n");
		$this->pump();
		$answer = $this->readUntil($plain, 'with curl.');
		$this->assertStringStartsWith('HTTP/1.1 426', $answer);
		$this->assertStringContainsString("\r\n\r\nUpgrade Required\nThe service is running", $answer, 'the first line is what monitoring looks for');
	}

	public function testConfiguredPathCanSendTextFrames(): void {
		[$bind, $server] = $this->openServer('/api/v1/streaming', false);
		try {
			$client = stream_socket_client('tcp://' . $bind, $errno, $error, 2);
			$this->assertNotFalse($client, $error);
			fwrite($client, "GET /api/v1/streaming/?stream=user HTTP/1.1\r\nHost: social.test\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\nSec-WebSocket-Version: 13\r\n\r\n");
			$ready = [];
			for ($i = 0; $i < 5; $i++) {
				$ready = array_merge($ready, $server->serve(0.05));
			}
			$this->assertCount(1, $ready);
			$this->readUntil($client, "\r\n\r\n");
			$server->send($ready[0], '{"event":"update"}');
			for ($i = 0; $i < 5; $i++) {
				$server->serve(0.05);
			}
			$frame = $this->readBytes($client, strlen('{"event":"update"}') + 2);
			$this->assertSame(0x81, ord($frame[0]), 'a final text frame');
			$this->assertSame('{"event":"update"}', substr($frame, 2));
			fclose($client);
		} finally {
			$server->shutdown();
		}
	}

	public function testConfiguredEventStreamUsesRawEventsAndHeartbeat(): void {
		[$bind, $server] = $this->openServer(
			path: '/api/v1/streaming',
			binaryFrames: false,
			authorize: static fn ($subscriber): bool => ($subscriber->query['access_token'] ?? '') === 'valid-token',
			eventStreams: true,
		);
		try {
			$client = stream_socket_client('tcp://' . $bind, $errno, $error, 2);
			$this->assertNotFalse($client, $error);
			fwrite($client, "GET /api/v1/streaming/public/local?access_token=valid-token HTTP/1.1\r\nHost: social.test\r\nAccept: text/event-stream\r\n\r\n");
			$ready = [];
			for ($i = 0; $i < 5; $i++) {
				$ready = array_merge($ready, $server->serve(0.05));
			}
			$this->assertCount(1, $ready);
			$this->assertTrue($ready[0]->eventStream);
			$this->assertSame('/api/v1/streaming/public/local', $ready[0]->requestPath);
			$response = $this->readUntil($client, "\n\n");
			$this->assertStringStartsWith('HTTP/1.1 200 OK', $response);
			$this->assertStringContainsString('Content-Type: text/event-stream', $response);
			$this->assertStringContainsString(': connected', $response);

			$server->send($ready[0], "event: notification\ndata: {\"id\":\"42\"}\n\n");
			$this->assertSame("event: notification\ndata: {\"id\":\"42\"}\n\n", $this->readBytes($client, strlen("event: notification\ndata: {\"id\":\"42\"}\n\n")));
			$server->ping($ready[0]);
			$this->assertSame(": thump\n\n", $this->readBytes($client, strlen(": thump\n\n")));
			fclose($client);
		} finally {
			$server->shutdown();
		}
	}

	public function testConfiguredEventStreamAcceptsHashtagPathAndQuery(): void {
		[$bind, $server] = $this->openServer(
			path: '/api/v1/streaming',
			binaryFrames: false,
			authorize: static fn ($subscriber): bool => ($subscriber->query['access_token'] ?? '') === 'valid-token',
			eventStreams: true,
		);
		try {
			$client = stream_socket_client('tcp://' . $bind, $errno, $error, 2);
			$this->assertNotFalse($client, $error);
			fwrite($client, "GET /api/v1/streaming/hashtag/local?tag=social&access_token=valid-token HTTP/1.1\r\nHost: social.test\r\nAccept: text/event-stream\r\n\r\n");
			$ready = [];
			for ($i = 0; $i < 5; $i++) {
				$ready = array_merge($ready, $server->serve(0.05));
			}
			$this->assertCount(1, $ready);
			$this->assertSame('/api/v1/streaming/hashtag/local', $ready[0]->requestPath);
			$this->assertSame('social', $ready[0]->query['tag']);
			$this->assertStringStartsWith('HTTP/1.1 200 OK', $this->readUntil($client, "\n\n"));
			fclose($client);
		} finally {
			$server->shutdown();
		}
	}

	public function testConfiguredEventStreamAcceptsListPathAndQuery(): void {
		[$bind, $server] = $this->openServer(
			path: '/api/v1/streaming',
			binaryFrames: false,
			authorize: static fn ($subscriber): bool => ($subscriber->query['access_token'] ?? '') === 'valid-token',
			eventStreams: true,
		);
		try {
			$client = stream_socket_client('tcp://' . $bind, $errno, $error, 2);
			$this->assertNotFalse($client, $error);
			fwrite($client, "GET /api/v1/streaming/list?list=42&access_token=valid-token HTTP/1.1\r\nHost: social.test\r\nAccept: text/event-stream\r\n\r\n");
			$ready = [];
			for ($i = 0; $i < 5; $i++) {
				$ready = array_merge($ready, $server->serve(0.05));
			}
			$this->assertCount(1, $ready);
			$this->assertSame('/api/v1/streaming/list', $ready[0]->requestPath);
			$this->assertSame('42', $ready[0]->query['list']);
			$this->assertStringStartsWith('HTTP/1.1 200 OK', $this->readUntil($client, "\n\n"));
			fclose($client);
		} finally {
			$server->shutdown();
		}
	}

	public function testUpgradeCanBeAuthorizedFromRequestHeadersAndQuery(): void {
		[$bind, $server] = $this->openServer(
			path: '/api/v1/streaming',
			binaryFrames: false,
			authorize: static fn ($subscriber): bool => ($subscriber->headers['authorization'] ?? '') === 'Bearer valid-token'
				|| ($subscriber->query['access_token'] ?? '') === 'valid-token',
		);
		try {
			$client = stream_socket_client('tcp://' . $bind, $errno, $error, 2);
			$this->assertNotFalse($client, $error);
			fwrite($client, "GET /api/v1/streaming?access_token=valid-token HTTP/1.1\r\nHost: social.test\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\nSec-WebSocket-Version: 13\r\n\r\n");
			$ready = [];
			for ($i = 0; $i < 5; $i++) {
				$ready = array_merge($ready, $server->serve(0.05));
			}
			$this->assertCount(1, $ready);
			$this->assertSame('valid-token', $ready[0]->query['access_token']);
			$this->readUntil($client, "\r\n\r\n");
			fclose($client);

			$unauthorized = stream_socket_client('tcp://' . $bind, $errno, $error, 2);
			$this->assertNotFalse($unauthorized, $error);
			fwrite($unauthorized, "GET /api/v1/streaming HTTP/1.1\r\nHost: social.test\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\nSec-WebSocket-Version: 13\r\n\r\n");
			for ($i = 0; $i < 5; $i++) {
				$server->serve(0.05);
			}
			$this->assertStringStartsWith('HTTP/1.1 401', $this->readUntil($unauthorized, "\r\n\r\n"));
			$this->assertCount(0, $server->subscribers());
			fclose($unauthorized);
		} finally {
			$server->shutdown();
		}
	}

	public function testConfiguredHealthPathAnswersPlainHttp(): void {
		[$bind, $server] = $this->openServer('/api/v1/streaming', false);
		try {
			$client = stream_socket_client('tcp://' . $bind, $errno, $error, 2);
			$this->assertNotFalse($client, $error);
			fwrite($client, "GET /api/v1/streaming/health HTTP/1.1\r\nHost: social.test\r\n\r\n");
			for ($i = 0; $i < 5; $i++) {
				$server->serve(0.05);
			}
			$response = stream_get_contents($client);
			$this->assertStringStartsWith("HTTP/1.1 200 OK\r\n", $response);
			$this->assertStringEndsWith("\r\n\r\nOK\n", $response);
			$this->assertCount(0, $server->subscribers());
			fclose($client);
		} finally {
			$server->shutdown();
		}
	}

	public function testConfiguredPathCanAuthorizeSubprotocolAndHandleTextMessages(): void {
		[$bind, $server] = $this->openServer(
			path: '/api/v1/streaming',
			binaryFrames: false,
			authorize: static function ($subscriber): bool {
				if (($subscriber->headers['sec-websocket-protocol'] ?? '') !== 'social-token') {
					return false;
				}
				$subscriber->responseSubprotocol = 'social-token';
				return true;
			},
			onMessage: static fn ($subscriber, int $opcode, string $payload): string => $payload,
		);
		try {
			$client = stream_socket_client('tcp://' . $bind, $errno, $error, 2);
			$this->assertNotFalse($client, $error);
			fwrite($client, "GET /api/v1/streaming HTTP/1.1\r\nHost: social.test\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\nSec-WebSocket-Version: 13\r\nSec-WebSocket-Protocol: social-token\r\n\r\n");
			$ready = [];
			for ($i = 0; $i < 5; $i++) {
				$ready = array_merge($ready, $server->serve(0.05));
			}
			$this->assertCount(1, $ready);
			$response = $this->readUntil($client, "\r\n\r\n");
			$this->assertStringContainsString("Sec-WebSocket-Protocol: social-token\r\n", $response);
			fwrite($client, self::masked(0x1, '{"type":"subscribe","stream":"user"}'));
			for ($i = 0; $i < 5; $i++) {
				$server->serve(0.05);
			}
			$frame = $this->readBytes($client, 2 + strlen('{"type":"subscribe","stream":"user"}'));
			$this->assertSame(0x81, ord($frame[0]));
			$this->assertSame('{"type":"subscribe","stream":"user"}', substr($frame, 2));
			fclose($client);
		} finally {
			$server->shutdown();
		}
	}

	/** @return array{string, WebSocketServer} */
	private function openServer(
		?string $path = null,
		bool $binaryFrames = true,
		?\Closure $authorize = null,
		?\Closure $onMessage = null,
		bool $eventStreams = false,
	): array {
		for ($attempt = 0; $attempt < 20; $attempt++) {
			$bind = '127.0.0.1:' . random_int(20000, 60000);
			try {
				return [$bind, new WebSocketServer(
					$bind,
					path: $path ?? WebSocketServer::PATH,
					binaryFrames: $binaryFrames,
					authorize: $authorize,
					onMessage: $onMessage,
					eventStreams: $eventStreams,
				)];
			} catch (\RuntimeException $e) {
				if (!str_starts_with($e->getMessage(), 'Cannot listen on ')) {
					throw $e;
				}
			}
		}

		throw new \RuntimeException('Could not bind a loopback port after 20 attempts');
	}

	public function testFramesAreEncodedForEveryLength(): void {
		$this->assertSame("\x82\x05hello", WebSocketServer::frame(0x2, 'hello'));
		$long = str_repeat('x', 300);
		$this->assertSame("\x82\x7e" . pack('n', 300) . $long, WebSocketServer::frame(0x2, $long));
		$huge = str_repeat('y', 70000);
		$this->assertSame("\x82\x7f" . pack('J', 70000) . $huge, WebSocketServer::frame(0x2, $huge));
	}

	public function testAMaskedClientFrameIsRead(): void {
		$buffer = self::masked(0x9, 'ping') . 'rest';
		$frame = WebSocketServer::readFrame($buffer);
		$this->assertSame([0x9, 'ping', true], $frame);
		$this->assertSame('rest', $buffer);
		$partial = "\x89";
		$this->assertNull(WebSocketServer::readFrame($partial));
	}

	/**
	 * @return resource
	 */
	private function connect(string $path) {
		$client = stream_socket_client('tcp://' . $this->bind, $errno, $error, 2);
		$this->assertNotFalse($client, $error);
		fwrite($client, 'GET ' . $path . " HTTP/1.1\r\nHost: social.test\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\nSec-WebSocket-Version: 13\r\n\r\n");

		return $client;
	}

	private function pump(): array {
		$ready = [];
		for ($i = 0; $i < 5; $i++) {
			$ready = array_merge($ready, $this->server->serve(0.05));
		}

		return $ready;
	}

	/**
	 * @param resource $client
	 */
	private function readUntil($client, string $marker): string {
		stream_set_timeout($client, 2);
		$buffer = '';
		while (!str_contains($buffer, $marker)) {
			$chunk = fread($client, 4096);
			if ($chunk === false || $chunk === '') {
				break;
			}
			$buffer .= $chunk;
		}

		return $buffer;
	}

	/**
	 * @param resource $client
	 */
	private function readBytes($client, int $length): string {
		stream_set_timeout($client, 2);
		$buffer = '';
		while (strlen($buffer) < $length) {
			$chunk = fread($client, $length - strlen($buffer));
			if ($chunk === false || $chunk === '') {
				break;
			}
			$buffer .= $chunk;
		}

		return $buffer;
	}

	private static function masked(int $opcode, string $payload): string {
		$mask = "\x01\x02\x03\x04";
		$out = '';
		for ($i = 0, $n = strlen($payload); $i < $n; $i++) {
			$out .= $payload[$i] ^ $mask[$i % 4];
		}

		return chr(0x80 | $opcode) . chr(0x80 | strlen($payload)) . $mask . $out;
	}
}
