<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tools;

/**
 * The order a job that stops part way visits a list in, so that over
 * successive runs it reaches every entry rather than the head again and again.
 */
final class Rotation {
	/**
	 * The ids sorted, beginning with the first that sorts after `$after` and
	 * wrapping round to the ones up to it. An `$after` no longer in the list
	 * still marks the place; an empty one starts from the first.
	 *
	 * @param iterable<string> $ids
	 *
	 * @return list<string>
	 */
	public static function after(iterable $ids, string $after): array {
		$sorted = [];
		foreach ($ids as $id) {
			$sorted[] = $id;
		}
		sort($sorted, SORT_STRING);

		$start = 0;
		if ($after !== '') {
			$start = count($sorted);
			foreach ($sorted as $i => $id) {
				if (strcmp($id, $after) > 0) {
					$start = $i;
					break;
				}
			}
		}

		return array_merge(array_slice($sorted, $start), array_slice($sorted, 0, $start));
	}
}
