<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Atproto\Firehose;

use RuntimeException;

/**
 * An address for a server a test starts. The kernel names the port, so it is
 * one nobody holds; a port drawn at random sometimes is not.
 */
final class LoopbackPort {
	/** @return string `127.0.0.1:<port>` */
	public static function free(): string {
		$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
		if ($socket === false) {
			throw new RuntimeException('no free port: ' . $error);
		}
		$bind = (string)stream_socket_get_name($socket, false);
		fclose($socket);

		return $bind;
	}
}
