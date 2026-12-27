<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Atproto\Reader\Jetstream;

use OCA\Social\Exceptions\AtprotoException;

/**
 * One WebSocket to a Jetstream instance, as a client: the opening handshake,
 * text messages in (fragments joined, pings answered), text messages out —
 * masked, as a client's must be. No compression is asked for, so every
 * message is JSON.
 */
class JetstreamClient {
	/** the longest message accepted; Jetstream's are a record and its envelope */
	public const MAX_MESSAGE = 4 * 1024 * 1024;
	private const MAX_HANDSHAKE_BYTES = 64 * 1024;
	private const OP_CONTINUATION = 0x0;
	private const OP_TEXT = 0x1;
	private const OP_BINARY = 0x2;
	private const OP_CLOSE = 0x8;
	private const OP_PING = 0x9;
	private const OP_PONG = 0xA;

	/** @var resource|null */
	private $socket = null;
	private string $buffer = '';
	private ?string $fragments = null;

	/**
	 * @return array{target: string, hostHeader: string, peerName: string, path: string}
	 */
	private static function parseWebSocketUrl(string $url): array {
		$parts = parse_url($url);
		if (!is_array($parts)) {
			throw new AtprotoException('Not a valid WebSocket address');
		}

		$scheme = strtolower($parts['scheme'] ?? '');
		$host = $parts['host'] ?? '';
		$port = $parts['port'] ?? ($scheme === 'wss' ? 443 : 80);
		$path = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
		if (!in_array($scheme, ['ws', 'wss'], true) || $host === '' || $port < 1 || $port > 65535
			|| isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
			|| preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
			throw new AtprotoException('Not a valid WebSocket address');
		}

		$peerName = $host;
		if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
			$peerName = substr($host, 1, -1);
		}

		return [
			'target' => ($scheme === 'wss' ? 'tls://' : 'tcp://') . $host . ':' . $port,
			'hostHeader' => $host . (isset($parts['port']) ? ':' . $port : ''),
			'peerName' => $peerName,
			'path' => $path,
		];
	}

	/**
	 * @throws AtprotoException the server could not be reached or refused the upgrade
	 */
	public function connect(string $url, float $timeout = 10.0): void {
		$address = self::parseWebSocketUrl($url);
		$target = $address['target'];
		$context = stream_context_create(['ssl' => ['peer_name' => $address['peerName'], 'SNI_enabled' => true]]);
		$socket = @stream_socket_client($target, $errno, $error, $timeout, STREAM_CLIENT_CONNECT, $context);
		if ($socket === false) {
			throw new AtprotoException('Jetstream not reached at ' . $target . ': ' . $error);
		}
		$path = $address['path'];
		$key = base64_encode(random_bytes(16));
		fwrite($socket, "GET $path HTTP/1.1\r\nHost: {$address['hostHeader']}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
			. "Sec-WebSocket-Key: $key\r\nSec-WebSocket-Version: 13\r\nUser-Agent: aloha-social\r\n\r\n");
		stream_set_timeout($socket, (int)ceil($timeout));
		$response = $this->readHandshake($socket);
		$accept = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
		if (!self::isValidHandshakeResponse($response, $accept)) {
			fclose($socket);
			throw new AtprotoException('Jetstream refused the upgrade: ' . strtok($response, "\r\n"));
		}
		stream_set_blocking($socket, false);
		$this->socket = $socket;
		$this->buffer = '';
		$this->fragments = null;
	}

	/** @param resource $socket */
	private function readHandshake($socket): string {
		$response = '';
		while (!str_contains($response, "\r\n\r\n")) {
			$remaining = self::MAX_HANDSHAKE_BYTES - strlen($response);
			if ($remaining <= 0) {
				fclose($socket);
				throw new AtprotoException('Jetstream handshake response too large');
			}

			$line = fgets($socket, min(8192, $remaining + 1));
			if ($line === false) {
				fclose($socket);
				throw new AtprotoException('Jetstream closed the connection during the handshake');
			}
			$response .= $line;
		}

		return $response;
	}

	private static function isValidHandshakeResponse(string $response, string $expectedAccept): bool {
		if (!str_ends_with($response, "\r\n\r\n")) {
			return false;
		}

		$lines = explode("\r\n", substr($response, 0, -4));
		$status = array_shift($lines);
		if (!is_string($status) || preg_match('/^HTTP\/1\.1 101(?:[ \t].*)?$/D', $status) !== 1) {
			return false;
		}

		$headers = [];
		foreach ($lines as $line) {
			$separator = strpos($line, ':');
			if ($line === '' || $line[0] === ' ' || $line[0] === "\t" || $separator === false || $separator === 0) {
				return false;
			}
			$name = substr($line, 0, $separator);
			if (preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/D', $name) !== 1) {
				return false;
			}
			$headers[strtolower($name)][] = trim(substr($line, $separator + 1), " \t");
		}

		$upgradeTokens = array_map('trim', explode(',', strtolower(implode(',', $headers['upgrade'] ?? []))));
		$connectionTokens = array_map('trim', explode(',', strtolower(implode(',', $headers['connection'] ?? []))));
		$acceptHeaders = $headers['sec-websocket-accept'] ?? [];

		return in_array('websocket', $upgradeTokens, true)
			&& in_array('upgrade', $connectionTokens, true)
			&& count($acceptHeaders) === 1
			&& hash_equals($expectedAccept, $acceptHeaders[0])
			&& !isset($headers['sec-websocket-extensions'])
			&& !isset($headers['sec-websocket-protocol']);
	}

	public function isConnected(): bool {
		return is_resource($this->socket) && !feof($this->socket);
	}

	/**
	 * The text messages that arrived within the timeout, in order.
	 *
	 * @return list<string>
	 * @throws AtprotoException the connection is gone
	 */
	public function read(float $timeout): array {
		if (!is_resource($this->socket)) {
			throw new AtprotoException('Not connected');
		}
		$read = [$this->socket];
		$write = $except = null;
		$seconds = (int)$timeout;
		$micro = (int)(($timeout - (float)$seconds) * 1000000.0);
		if (@stream_select($read, $write, $except, $seconds, $micro) > 0) {
			$chunk = fread($this->socket, 65536);
			if ($chunk === false || ($chunk === '' && feof($this->socket))) {
				$this->close();
				throw new AtprotoException('Jetstream closed the connection');
			}
			$this->buffer .= $chunk;
		}

		$messages = [];
		while (true) {
			try {
				$frame = self::readFrame($this->buffer);
			} catch (AtprotoException $e) {
				$this->close();
				throw $e;
			}
			if ($frame === null) {
				break;
			}

			[$fin, $opcode, $payload] = $frame;
			switch ($opcode) {
				case self::OP_PING:
					$this->sendFrame(self::OP_PONG, $payload);
					break;
				case self::OP_PONG:
					break;
				case self::OP_CLOSE:
					$this->close();
					throw new AtprotoException('Jetstream closed the connection');
				case self::OP_TEXT:
					if ($this->fragments !== null) {
						$this->close();
						throw new AtprotoException('Unexpected Jetstream data frame');
					}
					if ($fin) {
						$messages[] = $payload;
						break;
					}
					$this->fragments = $payload;
					break;
				case self::OP_CONTINUATION:
					if ($this->fragments === null) {
						$this->close();
						throw new AtprotoException('Unexpected Jetstream continuation frame');
					}
					$this->fragments .= $payload;
					if (strlen($this->fragments) > self::MAX_MESSAGE) {
						$this->close();
						throw new AtprotoException('A Jetstream message too long');
					}
					if ($fin) {
						$messages[] = $this->fragments;
						$this->fragments = null;
					}
					break;
				case self::OP_BINARY:
					$this->close();
					throw new AtprotoException('Jetstream sent a binary frame');
			}
		}

		return $messages;
	}

	public function send(string $text): void {
		$this->sendFrame(self::OP_TEXT, $text);
	}

	public function close(): void {
		$socket = $this->socket;
		$this->socket = null;
		if (is_resource($socket)) {
			@fwrite($socket, self::frame(self::OP_CLOSE, ''));
			fclose($socket);
		}
	}

	private function sendFrame(int $opcode, string $payload): void {
		if (!is_resource($this->socket)) {
			return;
		}
		$frame = self::frame($opcode, $payload);
		stream_set_blocking($this->socket, true);
		for ($written = 0; $written < strlen($frame);) {
			$sent = fwrite($this->socket, substr($frame, $written));
			if ($sent === false || $sent === 0) {
				break;
			}
			$written += $sent;
		}
		stream_set_blocking($this->socket, false);
	}

	/**
	 * A client frame: always masked.
	 */
	public static function frame(int $opcode, string $payload): string {
		$length = strlen($payload);
		$head = chr(0x80 | $opcode);
		if ($length < 126) {
			$head .= chr(0x80 | $length);
		} elseif ($length < 65536) {
			$head .= chr(0x80 | 126) . pack('n', $length);
		} else {
			$head .= chr(0x80 | 127) . pack('J', $length);
		}
		$mask = random_bytes(4);
		$masked = '';
		for ($i = 0; $i < $length; $i++) {
			$masked .= $payload[$i] ^ $mask[$i % 4];
		}

		return $head . $mask . $masked;
	}

	/**
	 * One server frame off the front of $buffer, or null when it is not all
	 * there yet.
	 *
	 * @return array{0: bool, 1: int, 2: string}|null whether it is the last fragment, its opcode, its payload
	 * @throws AtprotoException an invalid frame or a frame longer than any message
	 */
	public static function readFrame(string &$buffer): ?array {
		if (strlen($buffer) < 2) {
			return null;
		}
		$first = ord($buffer[0]);
		$second = ord($buffer[1]);
		$length = $second & 0x7f;
		$offset = 2;
		if ($length === 126) {
			if (strlen($buffer) < 4) {
				return null;
			}
			$length = unpack('n', substr($buffer, 2, 2))[1];
			$offset = 4;
		} elseif ($length === 127) {
			if (strlen($buffer) < 10) {
				return null;
			}
			$length = unpack('J', substr($buffer, 2, 8))[1];
			$offset = 10;
		}
		// a 64-bit length with its top bit set unpacks negative, and is no
		// length at all: read as one, it took nothing off the buffer and the
		// same frame came back for ever
		if ($length < 0 || $length > self::MAX_MESSAGE) {
			throw new AtprotoException('A Jetstream frame too long');
		}
		$opcode = $first & 0x0f;
		if ($opcode > self::OP_BINARY && $opcode < self::OP_CLOSE) {
			throw new AtprotoException('Invalid Jetstream data frame opcode');
		}
		if ($opcode >= self::OP_CLOSE && (!in_array($opcode, [self::OP_CLOSE, self::OP_PING, self::OP_PONG], true)
			|| (($first & 0x80) === 0) || $length > 125)) {
			throw new AtprotoException('Invalid Jetstream control frame');
		}
		$masked = ($second & 0x80) !== 0;
		$maskLength = $masked ? 4 : 0;
		if (strlen($buffer) < $offset + $maskLength + $length) {
			return null;
		}
		$payload = substr($buffer, $offset + $maskLength, $length);
		if ($masked) {
			$mask = substr($buffer, $offset, 4);
			for ($i = 0; $i < $length; $i++) {
				$payload[$i] = $payload[$i] ^ $mask[$i % 4];
			}
		}
		$buffer = substr($buffer, $offset + $maskLength + $length);

		return [($first & 0x80) !== 0, $opcode, $payload];
	}
}
