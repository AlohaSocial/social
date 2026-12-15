<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Model;

use OCA\Social\Model\ActivityPub\Object\Document;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Service\EmojiService;
use OCP\IURLGenerator;

/**
 * A custom emoji of another server, as Mastodon's `custom_emojis` keeps one:
 * one per shortcode and domain, the address of its picture there, and the
 * copy this instance serves. The copy is a public document of the media cache
 * (`social_cache_doc`), found by `documentId()`, so it is fetched, limited,
 * purged and served (`/media/{uuid}`) like any other remote picture.
 */
class RemoteEmoji {
	/** What a remote shortcode may be: Mastodon's alphabet, as long as a local one. */
	public const SHORTCODE = '/^[A-Za-z0-9_]{1,64}$/D';

	/** what marks the id of the document caching an emoji's picture */
	private const DOCUMENT_FRAGMENT = '/#emoji-';

	public function __construct(
		private string $domain,
		private string $shortcode,
		private string $imageUrl,
		private string $uri = '',
		private int $updated = 0,
		private bool $disabled = false,
		private int $id = 0,
		private string $localCopy = '',
		private string $mediaType = '',
		private int $error = 0,
	) {
		$this->domain = strtolower($domain);
		$this->shortcode = strtolower($shortcode);
	}

	/**
	 * The emoji an `Emoji` tag of an object from `$domain` describes, or null
	 * for a tag that is not one: no usable shortcode, or a picture that is not
	 * a web address.
	 *
	 * @param array<array-key, mixed> $tag
	 */
	public static function fromTag(array $tag, string $domain): ?self {
		if (($tag['type'] ?? '') !== 'Emoji' || $domain === '') {
			return null;
		}

		$name = $tag['name'] ?? '';
		$shortcode = is_string($name) ? trim($name, ':') : '';
		$icon = $tag['icon'] ?? [];
		if (is_array($icon) && array_is_list($icon)) {
			$icon = $icon[0] ?? [];
		}
		$url = is_array($icon) ? ($icon['url'] ?? '') : '';
		if (!is_string($url) || preg_match(self::SHORTCODE, $shortcode) !== 1 || !Stream::isExternalLink($url)) {
			return null;
		}

		$uri = $tag['id'] ?? '';
		$updated = $tag['updated'] ?? '';
		$updated = is_string($updated) ? strtotime($updated) : false;

		return new self(
			$domain,
			$shortcode,
			$url,
			(is_string($uri) && Stream::isExternalLink($uri)) ? $uri : '',
			($updated === false) ? 0 : $updated,
		);
	}

	/** @param array<string, mixed> $row */
	public static function fromRow(array $row): self {
		return new self(
			(string)($row['domain'] ?? ''),
			(string)($row['shortcode'] ?? ''),
			(string)($row['image_url'] ?? ''),
			(string)($row['uri'] ?? ''),
			(int)($row['updated_at'] ?? 0),
			(bool)($row['disabled'] ?? false),
			(int)($row['id'] ?? 0),
			(string)($row['local_copy'] ?? ''),
			(string)($row['media_type'] ?? ''),
			(int)($row['error'] ?? 0),
		);
	}

	/**
	 * The id of the document caching a picture: the emoji's domain with a
	 * fragment naming the shortcode and the picture, so a new picture is a new
	 * document and the instance it is fetched on behalf of is the emoji's.
	 */
	public static function documentId(string $domain, string $shortcode, string $imageUrl): string {
		return 'https://' . strtolower($domain) . self::DOCUMENT_FRAGMENT . strtolower($shortcode) . '-' . md5($imageUrl);
	}

	public static function isDocumentId(string $id): bool {
		return preg_match('~^https://[^/#]+/#emoji-[a-z0-9_]{1,64}-[0-9a-f]{32}$~D', $id) === 1;
	}

	/** The key a shortcode of a domain is known by. */
	public static function keyOf(string $domain, string $shortcode): string {
		return strtolower($domain) . ' ' . strtolower($shortcode);
	}

	public function getKey(): string {
		return self::keyOf($this->domain, $this->shortcode);
	}

	public function getDocumentId(): string {
		return self::documentId($this->domain, $this->shortcode, $this->imageUrl);
	}

	public function getId(): int {
		return $this->id;
	}

	public function getDomain(): string {
		return $this->domain;
	}

	/** Lower-cased: a post's own spelling is what a client is given. */
	public function getShortcode(): string {
		return $this->shortcode;
	}

	public function getImageUrl(): string {
		return $this->imageUrl;
	}

	public function getUri(): string {
		return $this->uri;
	}

	/** When the origin says the emoji last changed, as a Unix time; 0 when it did not say. */
	public function getUpdated(): int {
		return $this->updated;
	}

	public function isDisabled(): bool {
		return $this->disabled;
	}

	public function getMediaType(): string {
		return $this->mediaType;
	}

	/**
	 * Whether a tag describes this emoji with another picture that is not
	 * older than the one stored: an object fetched late must not bring back a
	 * picture the emoji has since replaced.
	 */
	public function isReplacedBy(self $tag): bool {
		return $tag->imageUrl !== $this->imageUrl
			&& ($tag->updated === 0 || $tag->updated >= $this->updated);
	}

	/**
	 * Where this instance serves the picture, or `''` while it serves none:
	 * not fetched yet, refused, not a picture an emoji may be, or disabled.
	 * Never the address on the emoji's own server.
	 */
	public function servedUrl(IURLGenerator $urlGenerator): string {
		if ($this->disabled || $this->error > 0 || !Document::isStoredName($this->localCopy)
			|| !in_array($this->mediaType, EmojiService::ALLOWED_TYPES, true)) {
			return '';
		}

		return $urlGenerator->linkToRouteAbsolute('social.MediaApi.mediaOpen', ['uuid' => $this->localCopy]);
	}
}
