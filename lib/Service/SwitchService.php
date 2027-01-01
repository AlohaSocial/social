<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use Exception;
use OCA\Social\Exceptions\MoveErrorException;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCP\Util;
use ZipArchive;

/**
 * Moving in from a network that is not this one: finding the people again
 * (posts are `PostImportService`'s, follow lists `MigrationService`'s).
 *
 * An Instagram export lists whom you followed there; a Threads handle is the
 * Instagram one at `threads.net`, and Threads federates, so each name is
 * worth one lookup. Nothing is followed here; the wizard asks.
 */
class SwitchService {
	/**
	 * How many names one request looks up: each is a WebFinger against another
	 * server, so the wizard asks batch by batch and shows its progress.
	 */
	public const PROBE_BATCH = 25;

	/** The most names one archive is read for. */
	private const MAX_CANDIDATES = 5000;

	/** Only follow-list JSON is decoded, never the media or the entire zip. */
	private const MAX_LIST_BYTES = 10 * 1024 * 1024;

	/** Where an Instagram name can be followed, if its owner turned it on. */
	private const THREADS = 'threads.net';

	public function __construct(
		private CacheActorService $cacheActorService,
	) {
	}

	/**
	 * @param array<mixed> $decoded
	 * @return string[]
	 */
	private function candidateHandles(array $decoded): array {
		$handles = [];
		$following = $decoded['relationships_following'] ?? $decoded;
		if (is_array($following)) {
			$this->harvest($following, $handles);
		}

		return array_keys($handles);
	}

	/**
	 * @return array<mixed>
	 * @throws MoveErrorException
	 */
	private function decodeList(string $body): array {
		$decoded = json_decode($body, true);
		if (!is_array($decoded)) {
			throw new MoveErrorException('the Instagram following JSON could not be read', 'export-unreadable');
		}
		// A standalone list or a known following wrapper, never another
		// category from the export (followers, blocked accounts, etc.).
		if (!array_is_list($decoded) && !is_array($decoded['relationships_following'] ?? null)) {
			throw new MoveErrorException('this JSON does not contain an Instagram following list', 'export-unreadable');
		}
		return $decoded;
	}

	private function listByteLimit(): int {
		$limit = Util::computerFileSize((string)ini_get('memory_limit'));
		return $limit === false || $limit <= 0
			? self::MAX_LIST_BYTES
			: max(0, min(self::MAX_LIST_BYTES, intdiv(max(0, (int)$limit - memory_get_usage(true)), 10)));
	}

	/**
	 * Read the following lists from Instagram's JSON archive or a standalone
	 * list. Do not unpack the archive or read its followers, blocked accounts
	 * or other private files. A large media archive need not fit in memory.
	 *
	 * @return string[]
	 * @throws MoveErrorException
	 */
	public function candidatesFromFile(string $path): array {
		$limit = $this->listByteLimit();
		$zip = new ZipArchive();
		if ($zip->open($path, ZipArchive::RDONLY) !== true) {
			$prefix = file_get_contents($path, false, null, 0, 4);
			if ($prefix === false || str_starts_with($prefix, 'PK')) {
				throw new MoveErrorException('the Instagram archive could not be opened', 'archive-unreadable');
			}
			$size = filesize($path);
			if ($size === false || $size > $limit) {
				throw new MoveErrorException('the follow list is larger than the server can read', 'file-too-large');
			}
			$body = file_get_contents($path, false, null, 0, $limit + 1);
			if ($body === false || strlen($body) > $limit) {
				throw new MoveErrorException('the follow list could not be read within the size limit', 'export-unreadable');
			}

			return $this->candidateHandles($this->decodeList($body));
		}

		try {
			$handles = [];
			$bytes = 0;
			for ($index = 0; $index < $zip->numFiles; $index++) {
				$stat = $zip->statIndex($index);
				if ($stat === false || in_array('__MACOSX', explode('/', $stat['name']), true) || preg_match('~(?:^|/)following(?:_\d+)?\.json$~iD', $stat['name']) !== 1) {
					continue;
				}
				$bytes += $stat['size'];
				if ($bytes > $limit) {
					throw new MoveErrorException('the follow lists in the archive are larger than ' . intdiv($limit, 1024 * 1024) . ' MB', 'file-too-large');
				}
				$body = $zip->getFromIndex($index, $limit + 1);
				if ($body === false || strlen($body) > $limit) {
					throw new MoveErrorException('the Instagram following JSON could not be read', 'export-unreadable');
				}
				foreach ($this->candidateHandles($this->decodeList($body)) as $handle) {
					$handles[$handle] = true;
					if (count($handles) >= self::MAX_CANDIDATES) {
						return array_keys($handles);
					}
				}
			}

			return array_keys($handles);
		} finally {
			$zip->close();
		}
	}

	/**
	 * Which of those accounts exist, one batch (`PROBE_BATCH`) at a time. The
	 * answer counts how many were checked, not found, so the caller's cursor
	 * always moves.
	 *
	 * @param string[] $handles what to look up
	 *
	 * @return array{checked: int, found: array<array{handle: string, name: string, url: string, avatar: string}>}
	 */
	public function probe(array $handles): array {
		$batch = array_slice(array_values($handles), 0, self::PROBE_BATCH);
		$found = [];

		foreach ($batch as $handle) {
			$handle = ltrim(trim((string)$handle), '@');
			if ($handle === '' || !str_contains($handle, '@')) {
				continue;
			}

			try {
				$actor = $this->cacheActorService->getFromAccount($handle);
			} catch (Exception) {
				// not there, or not federating: the common answer, and not a
				// failure worth telling anybody about
				continue;
			}

			$found[] = [
				'handle' => $actor->getAccount(),
				'name' => ($actor->getName() !== '') ? $actor->getName() : $actor->getPreferredUsername(),
				'url' => $actor->getId(),
				'avatar' => $actor->getIcon()?->getUrl() ?? '',
			];
		}

		return ['checked' => count($batch), 'found' => $found];
	}

	/**
	 * The card to post where you used to be: the handle this server publishes,
	 * which may differ from the Nextcloud user id, and an address to copy.
	 *
	 * @param Person $actor whose
	 *
	 * @return array{handle: string, url: string, text: string}
	 */
	public function announcement(Person $actor): array {
		$handle = '@' . $actor->getAccount();
		$url = $actor->getId();

		return [
			'handle' => $handle,
			'url' => $url,
			'text' => sprintf(
				"I've moved to the fediverse. You can find me at %s — %s",
				$handle,
				$url
			),
		];
	}

	/**
	 * The following list may wrap the entries in different keys. Newer exports
	 * put the account name in the entry's title instead of string_list_data.value.
	 *
	 * @param array<mixed> $node
	 * @param array<string, true> $into unique handles
	 */
	private function harvest(array $node, array &$into): void {
		foreach ($node as $key => $value) {
			if (count($into) >= self::MAX_CANDIDATES) {
				return;
			}
			if (!is_array($value)) {
				continue;
			}
			if ($key === 'string_list_data') {
				foreach ($value as $entry) {
					$name = is_array($entry) ? ($entry['value'] ?? '') : '';
					if ($name === '' && is_array($entry)) {
						$name = $node['title'] ?? '';
					}
					if (is_string($name) && preg_match('/^[A-Za-z0-9._]{1,30}$/', trim($name)) === 1) {
						$into[strtolower(trim($name)) . '@' . self::THREADS] = true;
						if (count($into) >= self::MAX_CANDIDATES) {
							return;
						}
					}
				}
				continue;
			}
			$this->harvest($value, $into);
		}
	}
}
