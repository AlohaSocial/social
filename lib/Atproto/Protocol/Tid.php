<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Atproto\Protocol;

use InvalidArgumentException;
use OCA\Social\Tools\Nid;

/**
 * Timestamp identifiers: 53 bits of microseconds since the epoch and a
 * 10-bit clock id, written as 13 characters of base32-sortable, so that
 * record keys and commit revisions sort by time as strings.
 */
final class Tid {
	public const ALPHABET = '234567abcdefghijklmnopqrstuvwxyz';
	private const PATTERN = '/^[234567ab][234567abcdefghijklmnopqrstuvwxyz]{12}$/D';

	private const MICROS_LIMIT = '9007199254740992';
	private static string $last = '0';
	private static ?int $clockId = null;

	/**
	 * The next TID: later than every one this process has issued, so a
	 * burst of writes in one microsecond still gets distinct, ordered ids.
	 */
	public static function next(): string {
		[$fraction, $seconds] = explode(' ', microtime());
		$micros = Nid::fromPublishedTime((int)$seconds, (int)substr($fraction, 2, 6), 1000000);
		if (Nid::compare($micros, self::$last) <= 0) {
			$micros = Nid::increment(self::$last);
		}
		self::$last = $micros;
		self::$clockId ??= random_int(0, 1023);

		return self::encode($micros, self::$clockId);
	}

	/**
	 * A TID that is later than $after, for a revision that must advance a
	 * repository whose head was written by another process or a clock that
	 * went backwards.
	 */
	public static function after(string $after): string {
		$tid = self::next();
		if (strcmp($tid, $after) > 0) {
			return $tid;
		}
		[$micros, $clockId] = self::decode($after);
		self::$last = Nid::increment($micros);

		return self::encode(self::$last, $clockId);
	}

	public static function encode(int|string $micros, int $clockId): string {
		$micros = Nid::normalize($micros);
		if (Nid::compare($micros, self::MICROS_LIMIT) >= 0 || $clockId < 0 || $clockId > 1023) {
			throw new InvalidArgumentException('TID out of range');
		}
		$value = self::multiplyAdd($micros, 1024, $clockId);
		$out = '';
		for ($i = 0; $i < 13; $i++) {
			[$value, $digit] = self::divideBySmall($value, 32);
			$out = self::ALPHABET[$digit] . $out;
		}
		if ($value !== '0') {
			throw new InvalidArgumentException('TID out of range');
		}

		return $out;
	}

	/**
	 * @return array{0: string, 1: int} microseconds and clock id
	 * @throws InvalidArgumentException
	 */
	public static function decode(string $tid): array {
		if (preg_match(self::PATTERN, $tid) !== 1) {
			throw new InvalidArgumentException('Not a TID: ' . $tid);
		}
		$value = '0';
		for ($i = 0; $i < 13; $i++) {
			$value = self::multiplyAdd($value, 32, (int)strpos(self::ALPHABET, $tid[$i]));
		}
		[$micros, $clockId] = self::divideBySmall($value, 1024);
		if (Nid::compare($micros, self::MICROS_LIMIT) >= 0) {
			throw new InvalidArgumentException('TID out of range');
		}

		return [$micros, $clockId];
	}

	public static function isValid(string $tid): bool {
		return preg_match(self::PATTERN, $tid) === 1;
	}

	private static function multiplyAdd(string $value, int $multiplier, int $addend): string {
		$digits = str_split($value);
		$carry = $addend;
		for ($index = count($digits) - 1; $index >= 0; $index--) {
			$current = (int)$digits[$index] * $multiplier + $carry;
			$digits[$index] = (string)($current % 10);
			$carry = intdiv($current, 10);
		}
		while ($carry > 0) {
			array_unshift($digits, (string)($carry % 10));
			$carry = intdiv($carry, 10);
		}

		return implode('', $digits);
	}

	/** @return array{0: string, 1: int} quotient and remainder */
	private static function divideBySmall(string $value, int $divisor): array {
		$quotient = '';
		$remainder = 0;
		foreach (str_split($value) as $digit) {
			$current = $remainder * 10 + (int)$digit;
			$next = intdiv($current, $divisor);
			if ($quotient !== '' || $next > 0) {
				$quotient .= (string)$next;
			}
			$remainder = $current % $divisor;
		}

		return [$quotient === '' ? '0' : $quotient, $remainder];
	}
}
