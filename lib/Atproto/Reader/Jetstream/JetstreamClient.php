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
	public const MAX_FRAGMENTS = 1024;
	public const MAX_INCOMPLETE_SECONDS = 120;
	private const WRITE_TIMEOUT = 10.0;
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
	private int $fragmentCount = 0;
	private ?float $frameStartedAt = null;
	private ?float $fragmentStartedAt = null;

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
		$this->close();
		$this->buffer = '';
		$this->fragments = null;
		$this->fragmentCount = 0;
		$this->frameStartedAt = null;
		$this->fragmentStartedAt = null;
		$target = $address['target'];
		$context = stream_context_create(['ssl' => ['peer_name' => $address['peerName'], 'SNI_enabled' => true]]);
		$deadline = microtime(true) + $timeout;
		$socket = @stream_socket_client($target, $errno, $error, $timeout, STREAM_CLIENT_CONNECT, $context);
		if ($socket === false) {
			throw new AtprotoException('Jetstream not reached at ' . $target . ': ' . $error);
		}
		$path = $address['path'];
		$key = base64_encode(random_bytes(16));
		$request = "GET $path HTTP/1.1\r\nHost: {$address['hostHeader']}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
			. "Sec-WebSocket-Key: $key\r\nSec-WebSocket-Version: 13\r\nUser-Agent: aloha-social\r\n\r\n";
		$this->writeHandshake($socket, $request, $deadline);
		$response = $this->readHandshake($socket, $deadline);
		$accept = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
		if (!self::isValidHandshakeResponse($response, $accept)) {
			fclose($socket);
			throw new AtprotoException('Jetstream refused the upgrade: ' . strtok($response, "\r\n"));
		}
		stream_set_blocking($socket, false);
		$this->socket = $socket;
	}

	/** @param resource $socket */
	private function writeHandshake($socket, string $request, float $deadline): void {
		stream_set_blocking($socket, false);
		for ($written = 0, $length = strlen($request); $written < $length;) {
			$remaining = $deadline - microtime(true);
			if ($remaining <= 0) {
				fclose($socket);
				throw new AtprotoException('Jetstream handshake timed out');
			}
			$seconds = (int)$remaining;
			$microseconds = (int)(($remaining - (float)$seconds) * 1000000.0);
			$write = [$socket];
			$read = $except = null;
			$ready = @stream_select($read, $write, $except, $seconds, $microseconds);
			if ($ready === false) {
				fclose($socket);
				throw new AtprotoException('Could not write the Jetstream handshake');
			}
			if ($ready === 0) {
				fclose($socket);
				throw new AtprotoException('Jetstream handshake timed out');
			}

			$sent = @fwrite($socket, substr($request, $written));
			if ($sent === false) {
				fclose($socket);
				throw new AtprotoException('Could not write the Jetstream handshake');
			}
			$written += $sent;
		}
	}

	/** @param resource $socket */
	private function readHandshake($socket, ?float $deadline = null): string {
		$response = '';
		$deadline ??= microtime(true) + 10.0;
		stream_set_blocking($socket, false);
		while (true) {
			$headerEnd = strpos($response, "\r\n\r\n");
			if ($headerEnd !== false) {
				$headerEnd += 4;
				if ($headerEnd > self::MAX_HANDSHAKE_BYTES) {
					fclose($socket);
					throw new AtprotoException('Jetstream handshake response too large');
				}
				$this->buffer = substr($response, $headerEnd);
				return substr($response, 0, $headerEnd);
			}
			$remaining = self::MAX_HANDSHAKE_BYTES - strlen($response);
			if ($remaining <= 0) {
				fclose($socket);
				throw new AtprotoException('Jetstream handshake response too large');
			}
			$wait = $deadline - microtime(true);
			if ($wait <= 0) {
				fclose($socket);
				throw new AtprotoException('Jetstream handshake timed out');
			}
			$seconds = (int)$wait;
			$microseconds = (int)(($wait - (float)$seconds) * 1000000.0);
			$read = [$socket];
			$write = $except = null;
			$ready = @stream_select($read, $write, $except, $seconds, $microseconds);
			if ($ready === false) {
				fclose($socket);
				throw new AtprotoException('Could not read the Jetstream handshake');
			}
			if ($ready === 0) {
				fclose($socket);
				throw new AtprotoException('Jetstream handshake timed out');
			}

			$chunk = @fread($socket, min(8192, $remaining + 1));
			if ($chunk === false || ($chunk === '' && feof($socket))) {
				fclose($socket);
				throw new AtprotoException('Jetstream closed the connection during the handshake');
			}
			$response .= $chunk;
		}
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
		$this->enforceReadDeadlines();
		$readTimeout = max(0.0, $timeout);
		if ($this->frameStartedAt !== null) {
			$readTimeout = min($readTimeout, max(0.0, (float)self::MAX_INCOMPLETE_SECONDS - (microtime(true) - $this->frameStartedAt)));
		}
		if ($this->fragmentStartedAt !== null) {
			$readTimeout = min($readTimeout, max(0.0, (float)self::MAX_INCOMPLETE_SECONDS - (microtime(true) - $this->fragmentStartedAt)));
		}
		$read = [$this->socket];
		$write = $except = null;
		$seconds = (int)$readTimeout;
		$micro = (int)(($readTimeout - (float)$seconds) * 1000000.0);
		$ready = @stream_select($read, $write, $except, $seconds, $micro);
		if ($ready === false) {
			$this->close();
			throw new AtprotoException('Could not read the Jetstream connection');
		}
		$this->enforceReadDeadlines();
		if ($ready > 0) {
			$chunk = fread($this->socket, 65536);
			if ($chunk === false || ($chunk === '' && feof($this->socket))) {
				$this->close();
				throw new AtprotoException('Jetstream closed the connection');
			}
			$this->buffer .= $chunk;
			if ($chunk !== '' && $this->frameStartedAt === null) {
				$this->frameStartedAt = microtime(true);
			}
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
				if ($this->buffer !== '' && $this->frameStartedAt === null) {
					$this->frameStartedAt = microtime(true);
				}
				$this->enforceReadDeadlines();
				break;
			}
			$this->frameStartedAt = $this->buffer === '' ? null : microtime(true);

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
						if (!self::isValidUtf8($payload)) {
							$this->close();
							throw new AtprotoException('Invalid Jetstream text message');
						}
						$messages[] = $payload;
						break;
					}
					$this->fragments = $payload;
					$this->fragmentCount = 1;
					$this->fragmentStartedAt = microtime(true);
					break;
				case self::OP_CONTINUATION:
					if ($this->fragments === null) {
						$this->close();
						throw new AtprotoException('Unexpected Jetstream continuation frame');
					}
					$this->fragmentCount++;
					if ($this->fragmentCount > self::MAX_FRAGMENTS) {
						$this->close();
						throw new AtprotoException('A Jetstream message has too many fragments');
					}
					if (strlen($this->fragments) + strlen($payload) > self::MAX_MESSAGE) {
						$this->close();
						throw new AtprotoException('A Jetstream message too long');
					}
					$this->fragments .= $payload;
					if ($fin) {
						if (!self::isValidUtf8($this->fragments)) {
							$this->close();
							throw new AtprotoException('Invalid Jetstream text message');
						}
						$messages[] = $this->fragments;
						$this->fragments = null;
						$this->fragmentCount = 0;
						$this->fragmentStartedAt = null;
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
		$this->buffer = '';
		$this->fragments = null;
		$this->fragmentCount = 0;
		$this->frameStartedAt = null;
		$this->fragmentStartedAt = null;
		if (is_resource($socket)) {
			@fwrite($socket, self::frame(self::OP_CLOSE, ''));
			fclose($socket);
		}
	}

	private function enforceReadDeadlines(): void {
		$now = microtime(true);
		if ($this->frameStartedAt !== null && $now - $this->frameStartedAt >= self::MAX_INCOMPLETE_SECONDS) {
			$this->close();
			throw new AtprotoException('Jetstream frame timed out');
		}
		if ($this->fragmentStartedAt !== null && $now - $this->fragmentStartedAt >= self::MAX_INCOMPLETE_SECONDS) {
			$this->close();
			throw new AtprotoException('Jetstream message timed out');
		}
	}

	private function sendFrame(int $opcode, string $payload): void {
		if (!is_resource($this->socket)) {
			return;
		}
		$frame = self::frame($opcode, $payload);
		$socket = $this->socket;
		$deadline = microtime(true) + self::WRITE_TIMEOUT;
		for ($written = 0, $length = strlen($frame); $written < $length;) {
			$remaining = $deadline - microtime(true);
			if ($remaining <= 0) {
				$this->close();
				throw new AtprotoException('Jetstream write timed out');
			}
			$seconds = (int)$remaining;
			$microseconds = (int)(($remaining - (float)$seconds) * 1000000.0);
			$write = [$socket];
			$read = $except = null;
			$ready = @stream_select($read, $write, $except, $seconds, $microseconds);
			if ($ready === false) {
				$this->close();
				throw new AtprotoException('Could not write the Jetstream connection');
			}
			if ($ready === 0) {
				$this->close();
				throw new AtprotoException('Jetstream write timed out');
			}
			$sent = @fwrite($socket, substr($frame, $written));
			if ($sent === false) {
				$this->close();
				throw new AtprotoException('Could not write the Jetstream connection');
			}
			$written += $sent;
		}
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
		if (($first & 0x70) !== 0) {
			throw new AtprotoException('Invalid Jetstream reserved bits');
		}
		if (($second & 0x80) !== 0) {
			throw new AtprotoException('Jetstream server frame is masked');
		}
		$length = $second & 0x7f;
		$offset = 2;
		if ($length === 126) {
			if (strlen($buffer) < 4) {
				return null;
			}
			$length = unpack('n', substr($buffer, 2, 2))[1];
			if ($length < 126) {
				throw new AtprotoException('Non-canonical Jetstream frame length');
			}
			$offset = 4;
		} elseif ($length === 127) {
			if (strlen($buffer) < 10) {
				return null;
			}
			$length = unpack('J', substr($buffer, 2, 8))[1];
			if ($length >= 0 && $length < 65536) {
				throw new AtprotoException('Non-canonical Jetstream frame length');
			}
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
			|| (($first & 0x80) === 0) || $length > 125 || ($opcode === self::OP_CLOSE && $length === 1))) {
			throw new AtprotoException('Invalid Jetstream control frame');
		}
		if (strlen($buffer) < $offset + $length) {
			return null;
		}
		$payload = substr($buffer, $offset, $length);
		if ($opcode === self::OP_CLOSE && $length >= 2) {
			$code = unpack('n', substr($payload, 0, 2))[1];
			if ((!($code >= 1000 && $code <= 1014) && !($code >= 3000 && $code <= 4999))
				|| in_array($code, [1004, 1005, 1006, 1010], true)) {
				throw new AtprotoException('Invalid Jetstream close code');
			}
			if (!self::isValidUtf8(substr($payload, 2))) {
				throw new AtprotoException('Invalid Jetstream close reason');
			}
		}
		$buffer = substr($buffer, $offset + $length);

		return [($first & 0x80) !== 0, $opcode, $payload];
	}

	private static function isValidUtf8(string $text): bool {
		return preg_match('//u', $text) === 1;
	}
}
