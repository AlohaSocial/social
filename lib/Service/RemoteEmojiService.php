<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\Db\CacheDocumentsRequest;
use OCA\Social\Db\RemoteEmojisRequest;
use OCA\Social\Exceptions\CacheDocumentDoesNotExistException;
use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Object\Image;
use OCA\Social\Model\RemoteEmoji;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Other servers' custom emoji, served from here.
 *
 * A remote post or account names its emoji in `Emoji` tags, each with the
 * address of the picture on its own server. That address is never handed to
 * a client: the web interface's content policy will not load it, and a
 * Mastodon client loading it would tell that server who is reading. Each emoji
 * is a row of `social_emoji_remote` (one per domain and shortcode, as
 * Mastodon keeps them) whose picture is a public document of the media cache,
 * fetched by the `Cron\Cache` sweep with the usual guards and an emoji's
 * limits (`CacheDocumentService`), and served through `/media/{uuid}`.
 *
 * `register()` writes what an incoming object says; `served()` is what the
 * entities hand out, with the cached copy's address, and without an emoji
 * whose copy is not there. An emoji read that has no row yet -- from an
 * object stored before this table, or by a path that does not register -- is
 * registered then.
 */
class RemoteEmojiService {
	/** How many emoji a process remembers before it starts again. */
	private const MEMO = 2000;

	/** @var array<string, string> by `RemoteEmoji::getKey()`: the served address, `''` for none */
	private array $memo = [];

	public function __construct(
		private RemoteEmojisRequest $remoteEmojisRequest,
		private CacheDocumentsRequest $cacheDocumentsRequest,
		private MediaPurgeService $mediaPurgeService,
		private IURLGenerator $urlGenerator,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	/** The domain an object's emoji belong to: the lower-cased authority of its id. */
	public static function domainOf(string $objectId): string {
		return strtolower(ConfigService::authorityOf($objectId));
	}

	/**
	 * Stores the emoji the `Emoji` tags of an incoming object describe: a new
	 * one, or a known one whose origin now gives another picture, which
	 * replaces the cached copy. Each picture is registered for the media
	 * sweep; nothing is fetched here.
	 *
	 * @param string $objectId the id of the post or account the tags are on
	 * @param array<array-key, mixed> $wire the object as it arrived
	 */
	public function register(string $objectId, array $wire): void {
		$domain = self::domainOf($objectId);
		$tags = [];
		foreach (ACore::listOf('tag', $wire) as $tag) {
			$emoji = is_array($tag) ? RemoteEmoji::fromTag($tag, $domain) : null;
			if ($emoji !== null) {
				$tags[$emoji->getKey()] = $emoji;
			}
		}
		if ($tags === []) {
			return;
		}

		try {
			$known = $this->lookUp($tags);
			foreach ($tags as $key => $tag) {
				unset($this->memo[$key]);
				$stored = $known[$key] ?? null;
				if ($stored === null) {
					$this->add($tag);
				} elseif ($stored->isReplacedBy($tag)) {
					$this->remoteEmojisRequest->replaceImage($tag);
					$this->mediaPurgeService->purgeById($stored->getDocumentId());
					$this->registerDocument($tag);
				} elseif ($stored->servedUrl($this->urlGenerator) === '') {
					// again, should the media cache have forgotten it (its origin answered 404)
					$this->registerDocument($stored);
				}
			}
		} catch (Throwable $e) {
			$this->logger->warning('could not store the custom emoji of a remote object', [
				'object' => $objectId, 'exception' => $e,
			]);
		}
	}

	/**
	 * The `emojis` of a remote post or account as a client is given them:
	 * Mastodon's `CustomEmoji`, each pointing at the copy cached here. An
	 * emoji with no copy yet is left out, so its shortcode reads as text.
	 *
	 * @param string $objectId the post's or account's id
	 * @param array<array-key, mixed> $emojis its `emojis`, as read from its tags
	 *
	 * @return list<array{shortcode: string, url: string, static_url: string, visible_in_picker: false}>
	 */
	public function served(string $objectId, array $emojis): array {
		$this->prefetch([[$objectId, $emojis]]);

		$domain = self::domainOf($objectId);
		$served = [];
		foreach ($emojis as $emoji) {
			$shortcode = is_array($emoji) ? ($emoji['shortcode'] ?? '') : '';
			$url = is_string($shortcode) ? ($this->memo[RemoteEmoji::keyOf($domain, $shortcode)] ?? '') : '';
			if ($url !== '') {
				$served[] = ['shortcode' => (string)$shortcode, 'url' => $url, 'static_url' => $url, 'visible_in_picker' => false];
			}
		}

		return $served;
	}

	/**
	 * Reads the emoji of many objects in one query, for `served()` to answer
	 * from: a page of posts and their authors.
	 *
	 * @param list<array{0: string, 1: array<array-key, mixed>}> $objects each object's id and its `emojis`
	 */
	public function prefetch(array $objects): void {
		$wanted = [];
		foreach ($objects as [$objectId, $emojis]) {
			$domain = self::domainOf($objectId);
			foreach ($emojis as $entry) {
				$emoji = is_array($entry) ? RemoteEmoji::fromTag([
					'type' => 'Emoji', 'name' => $entry['shortcode'] ?? '', 'icon' => ['url' => $entry['url'] ?? ''],
				], $domain) : null;
				if ($emoji !== null && !array_key_exists($emoji->getKey(), $this->memo)) {
					$wanted[$emoji->getKey()] = $emoji;
				}
			}
		}
		if ($wanted === []) {
			return;
		}

		if (count($this->memo) + count($wanted) > self::MEMO) {
			$this->memo = [];
		}

		try {
			$known = $this->lookUp($wanted);
		} catch (Throwable $e) {
			$this->logger->warning('could not read the custom emoji of other servers', ['exception' => $e]);
			$known = null;
		}

		foreach ($wanted as $key => $emoji) {
			$stored = $known[$key] ?? null;
			if ($known !== null && $stored === null) {
				$this->add($emoji);
			}
			$this->memo[$key] = $stored?->servedUrl($this->urlGenerator) ?? '';
		}
	}

	/**
	 * Stops or resumes serving one emoji. A disabled emoji is left out of
	 * every entity, as one without a copy is; its row stays, so a later tag
	 * does not bring it back.
	 *
	 * @return bool whether there is such an emoji
	 */
	public function setDisabled(string $domain, string $shortcode, bool $disabled): bool {
		$this->memo = [];

		return $this->remoteEmojisRequest->setDisabled($domain, $shortcode, $disabled);
	}

	/**
	 * Removes every emoji of a domain and its cached pictures, as a domain
	 * purge removes what the domain sent.
	 *
	 * @return int how many there were
	 */
	public function purgeDomain(string $domain): int {
		$emojis = $this->remoteEmojisRequest->getByDomain($domain);
		foreach ($emojis as $emoji) {
			$this->mediaPurgeService->purgeById($emoji->getDocumentId());
		}
		$this->remoteEmojisRequest->deleteByDomain($domain);
		$this->memo = [];

		return count($emojis);
	}

	/** Drops what was read, so a long-running process sees copies stored since. */
	public function forget(): void {
		$this->memo = [];
	}

	/**
	 * @param array<string, RemoteEmoji> $emojis
	 *
	 * @return array<string, RemoteEmoji>
	 */
	private function lookUp(array $emojis): array {
		return $this->remoteEmojisRequest->getByDomainsAndShortcodes(
			array_values(array_unique(array_map(static fn (RemoteEmoji $emoji): string => $emoji->getDomain(), $emojis))),
			array_values(array_unique(array_map(static fn (RemoteEmoji $emoji): string => $emoji->getShortcode(), $emojis))),
		);
	}

	/** A new emoji, and its picture registered for the media sweep. */
	private function add(RemoteEmoji $emoji): void {
		try {
			if ($this->remoteEmojisRequest->insert($emoji, $this->time->getTime())) {
				$this->registerDocument($emoji);
			}
		} catch (Throwable $e) {
			$this->logger->warning('could not store a custom emoji of another server', [
				'domain' => $emoji->getDomain(), 'shortcode' => $emoji->getShortcode(), 'exception' => $e,
			]);
		}
	}

	/**
	 * Registers an emoji's picture as a public remote document for the
	 * `Cron\Cache` sweep to fetch, unless it is registered already.
	 */
	private function registerDocument(RemoteEmoji $emoji): void {
		$id = $emoji->getDocumentId();
		try {
			$this->cacheDocumentsRequest->getById($id);

			return;
		} catch (CacheDocumentDoesNotExistException) {
		}

		$document = new Image();
		$document->setId($id);
		$document->setUrl($emoji->getImageUrl());
		$document->setLocal(false);
		// drawn beside whatever names it, for any reader, as on its own server
		$document->setPublic(true);
		$this->cacheDocumentsRequest->save($document);
	}
}
