<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Migration;

/**
 * Tells whoever sits in front of `occ upgrade` that it is still going on.
 * What a migration step writes to its output only ends up in the log, so this
 * goes to the terminal itself, and nowhere when there is none.
 */
class UpgradeProgress {
	/** Seconds between two lines. */
	private const EVERY = 5;

	private int $last;

	/** @var ?resource */
	private $terminal;

	/**
	 * @param string $what what is counted, such as `posts`
	 * @param int $total how many there are, 0 when that is not known
	 * @param ?resource $terminal where to write instead, for a test
	 */
	public function __construct(
		private string $what,
		private int $total = 0,
		$terminal = null,
	) {
		$this->last = time();
		$this->terminal = $terminal ?? self::terminal();
	}

	/** Writes one line, and answers whether there was somebody to read it. */
	public static function say(string $text): bool {
		$terminal = self::terminal();

		return $terminal !== null && fwrite($terminal, 'Aloha Social: ' . $text . "\n") !== false;
	}

	/** @return ?resource */
	private static function terminal() {
		return PHP_SAPI === 'cli' && defined('STDERR') && stream_isatty(STDERR) ? STDERR : null;
	}

	public function at(int $done, ?int $now = null): void {
		$now ??= time();
		if ($this->terminal === null || $now - $this->last < self::EVERY) {
			return;
		}
		$this->last = $now;
		fwrite($this->terminal, $this->total > 0
			? sprintf("Aloha Social: %s of %s %s\n", number_format($done), number_format($this->total), $this->what)
			: sprintf("Aloha Social: %s %s\n", number_format($done), $this->what));
	}
}
