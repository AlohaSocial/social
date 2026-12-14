<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use Exception;
use OCA\Social\Db\CacheDocumentsRequest;
use OCA\Social\Db\StreamCardsRequest;
use OCA\Social\Exceptions\CacheDocumentDoesNotExistException;
use OCA\Social\Exceptions\CardNotFoundException;
use OCA\Social\Model\ActivityPub\Object\Document;
use OCA\Social\Model\ActivityPub\Object\Image;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\StreamCard;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Link preview cards. A card is what a linked page says about itself
 * (OpenGraph, with the plain HTML title/description as fallback); it is never
 * federated, so every instance reads the page itself, once per post, from a
 * background job.
 *
 * Fetching goes through CurlService, which keeps the guarantees that matter
 * for a URL somebody else wrote: HTTP(S) only on the request and on every
 * redirect, no local addresses, a download size cap, and the instance access
 * list. A strict allow-list therefore also limits where previews come from.
 *
 * The card's picture is served from here like any remote media: a public
 * document hanging off the post (`social_cache_doc`), fetched by the media
 * queue or the `Cron\Cache` sweep and handed out through `/media/{uuid}`.
 * Until it is cached the card has no picture.
 */
class LinkPreviewService {
	/** Enough for the <head> of any sane page; the fetch stops when it is reached. */
	public const MAX_HTML = 512000;

	private const TIMEOUT = 5;

	public function __construct(
		private StreamCardsRequest $streamCardsRequest,
		private CurlService $curlService,
		private LoggerInterface $logger,
		private CacheDocumentsRequest $cacheDocumentsRequest,
		private IURLGenerator $urlGenerator,
	) {
	}

	/**
	 * The first link in a post's content, or '' when it carries none; the
	 * check is `Stream::firstLinkIn()`, shared with the News timeline.
	 */
	public function extractUrl(string $content): string {
		return Stream::firstLinkIn($content);
	}

	/**
	 * Reads the page a post links to and stores the card. Returns false when
	 * there is nothing worth showing, and for a post that is not public or
	 * unlisted: a private post's link may be private or single-use, and a
	 * stranger's direct message must not make this server fetch a URL.
	 */
	public function generate(Stream $post): bool {
		if (!$post->isOpenToAnyone()) {
			return false;
		}
		$url = $this->extractUrl($post->getContent());
		if ($url === '') {
			return false;
		}
		try {
			// a card for this link is there already: one the post came with,
			// such as a Bluesky feed's, or this page read before an edit
			if ($this->streamCardsRequest->getByStreamId($post->getId())->getUrl() === $url) {
				return true;
			}
		} catch (CardNotFoundException) {
		}

		try {
			$html = $this->fetch($url);
		} catch (Exception $e) {
			$this->logger->debug('could not read the linked page', ['url' => $url, 'exception' => $e]);

			return false;
		}

		$card = $this->parse($post->getId(), $url, $html);
		if ($card->isEmpty()) {
			return false;
		}

		$this->streamCardsRequest->save($card);
		$this->registerImage($card->getStreamId(), $card->getImage());

		return true;
	}

	/**
	 * Attaches the stored cards to a page of posts in one query.
	 *
	 * @param Stream[] $posts
	 */
	public function attachCards(array $posts): void {
		if ($posts === []) {
			return;
		}

		$ids = [];
		foreach ($posts as $post) {
			if ($post instanceof Stream) {
				$ids[] = $post->getId();
			}
		}

		$cards = $this->streamCardsRequest->getByStreamIds($ids);
		if ($cards === []) {
			return;
		}

		$attached = [];
		foreach ($posts as $post) {
			if (!$post instanceof Stream) {
				continue;
			}
			$prim = md5($post->getId());
			if (array_key_exists($prim, $cards)) {
				$card = $cards[$prim]->setStreamId($post->getId());
				$post->setCard($card);
				$attached[] = $card;
			}
		}
		$this->serveImages($attached);
	}

	public function attachCard(Stream $post): void {
		try {
			$card = $this->streamCardsRequest->getByStreamId($post->getId());
		} catch (CardNotFoundException $e) {
			return;
		}

		$this->serveImages([$card->setStreamId($post->getId())]);
		$post->setCard($card);
	}

	/**
	 * Gives each card the address this instance serves its picture at: the
	 * cached copy of the picture hanging off the card's post, through
	 * `/media/{uuid}`, its resized copy where there is one. A card whose
	 * picture is not cached yet has none, and a picture no document names
	 * yet -- a card stored before pictures were cached, or by a path that
	 * does not register one -- is registered for the media sweep to fetch.
	 *
	 * @param StreamCard[] $cards each naming its post by id, or by the md5
	 *                            of it as read from the database; only the
	 *                            former registers a missing picture
	 */
	public function serveImages(array $cards): void {
		$prims = [];
		foreach ($cards as $card) {
			if (Stream::isExternalLink($card->getImage())) {
				$prims[] = self::primOf($card->getStreamId());
			}
		}
		if ($prims === []) {
			return;
		}

		$known = [];
		$served = [];
		foreach ($this->cacheDocumentsRequest->getByParentPrims($prims) as $document) {
			$key = md5($document->getParentId()) . ' ' . $document->getUrl();
			$known[$key] = true;
			$url = $this->servedUrlOf($document);
			if ($url !== '') {
				$served[$key] = $url;
			}
		}

		foreach ($cards as $card) {
			$image = $card->getImage();
			if (!Stream::isExternalLink($image)) {
				continue;
			}

			$key = self::primOf($card->getStreamId()) . ' ' . $image;
			$card->setServedImage($served[$key] ?? '');
			if (!isset($known[$key]) && str_starts_with($card->getStreamId(), 'http')) {
				$this->registerImage($card->getStreamId(), $image);
			}
		}
	}

	/**
	 * Registers a card's picture as a public remote document of the post, for
	 * the media queue or the `Cron\Cache` sweep to fetch; nothing is fetched
	 * here. The id is the post's with a fragment naming the picture, so a
	 * picture already registered for the post is found by its indexed id and
	 * left as it is.
	 *
	 * @param string $streamId the post's id
	 */
	private function registerImage(string $streamId, string $image): void {
		if ($streamId === '' || !Stream::isExternalLink($image)) {
			return;
		}

		$id = $streamId . '#card-' . md5($image);
		try {
			$this->cacheDocumentsRequest->getById($id);

			return;
		} catch (CacheDocumentDoesNotExistException) {
		}

		try {
			$document = new Image();
			$document->setId($id);
			$document->setUrl($image);
			$document->setParentId($streamId);
			$document->setLocal(false);
			// the card of a public or unlisted post, which anybody may read
			$document->setPublic(true);
			$this->cacheDocumentsRequest->save($document);
		} catch (Throwable $e) {
			$this->logger->warning('could not register a link card picture', [
				'post' => $streamId, 'url' => $image, 'exception' => $e,
			]);
		}
	}

	/** The address of a cached picture here, or `''` while there is none. */
	private function servedUrlOf(Document $document): string {
		if ($document->getError() > 0 || !Document::isStoredName($document->getLocalCopy())
			|| !str_starts_with($document->getMediaType(), 'image/')) {
			return '';
		}

		return Document::isStoredName($document->getResizedCopy())
			? $document->getResizedMediaUrl($this->urlGenerator)
			: $document->getMediaUrl($this->urlGenerator);
	}

	/** A card read from the database names its post by the md5 of its id; one built here by the id. */
	private static function primOf(string $streamId): string {
		return str_starts_with($streamId, 'http') ? md5($streamId) : $streamId;
	}

	/**
	 * Reads preview cards for stream ids already returned by a query.
	 *
	 * @param string[] $streamPrims
	 * @return array<string, StreamCard> keyed by stream id prim
	 */
	public function cardsByStreamPrims(array $streamPrims): array {
		return $this->streamCardsRequest->getByStreamPrims($streamPrims);
	}

	public function deleteCard(string $streamId): void {
		$this->streamCardsRequest->deleteByStreamId($streamId);
	}

	/**
	 * @throws Exception
	 */
	private function fetch(string $url): string {
		return substr(
			$this->curlService->doRequest('get', $url, [
				'headers' => ['Accept' => 'text/html,application/xhtml+xml'],
				'timeout' => self::TIMEOUT,
			]),
			0,
			self::MAX_HTML
		);
	}

	/**
	 * OpenGraph first, then Twitter cards, then the plain HTML title and
	 * meta description. Everything read here was written by the page, so it
	 * is decoded and length-capped, never trusted as markup.
	 */
	private function parse(string $streamId, string $url, string $html): StreamCard {
		$card = new StreamCard($streamId, $url);
		if ($html === '') {
			return $card;
		}

		$meta = $this->metaTags($html);
		$card->setTitle($this->firstOf($meta, ['og:title', 'twitter:title']) ?: $this->htmlTitle($html));
		$card->setDescription($this->firstOf($meta, ['og:description', 'twitter:description', 'description']));
		$card->setProviderName($this->firstOf($meta, ['og:site_name']) ?: (string)parse_url($url, PHP_URL_HOST));

		$image = $this->firstOf($meta, ['og:image', 'og:image:url', 'twitter:image']);
		if ($image !== '') {
			$image = $this->absoluteUrl($image, $url);
			// fetched by this server (`registerImage()`), so only plain http(s)
			if (Stream::isExternalLink($image)) {
				$card->setImage($image);
			}
		}

		return $card;
	}

	/**
	 * @return array<string, string> meta name/property => content
	 */
	private function metaTags(string $html): array {
		$tags = [];
		// a quoted attribute value may hold a `>`, so the tag ends at the first
		// `>` that is not inside one
		if (preg_match_all('/<meta\s(?:"[^"]*"|\'[^\']*\'|[^>])*>/i', $html, $matches) === false) {
			return $tags;
		}

		foreach ($matches[0] as $tag) {
			$key = $this->attributeOf($tag, 'property|name');
			$content = $this->attributeOf($tag, 'content');
			if ($key === null || $content === null) {
				continue;
			}

			$name = strtolower(trim($key));
			if ($name !== '' && !array_key_exists($name, $tags)) {
				$tags[$name] = html_entity_decode($content, ENT_QUOTES | ENT_HTML5, 'UTF-8');
			}
		}

		return $tags;
	}

	/**
	 * One attribute of one tag, as it was written. The closing quote must
	 * match the opening one, so `content="Don't miss this"` is read whole.
	 *
	 * @param string $names the attribute names to accept, as a regex alternation
	 *
	 * @return ?string null when the tag does not carry it at all, which is not
	 *                 the same as carrying it empty
	 */
	private function attributeOf(string $tag, string $names): ?string {
		if (preg_match('/(?<![\w-])(?:' . $names . ')\s*=\s*(["\'])(.*?)\1/is', $tag, $match) !== 1) {
			return null;
		}

		return $match[2];
	}

	/**
	 * @param array<string, string> $meta
	 * @param string[] $names
	 */
	private function firstOf(array $meta, array $names): string {
		foreach ($names as $name) {
			$value = trim($meta[$name] ?? '');
			if ($value !== '') {
				return $value;
			}
		}

		return '';
	}

	private function htmlTitle(string $html): string {
		if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $match) !== 1) {
			return '';
		}

		return trim(html_entity_decode(
			preg_replace('/\s+/', ' ', strip_tags($match[1])) ?? '',
			ENT_QUOTES | ENT_HTML5,
			'UTF-8'
		));
	}

	private function absoluteUrl(string $url, string $base): string {
		// anything that carries a scheme of its own is left as it is, so that
		// a data: or javascript: value cannot be laundered into an http one
		if (preg_match('/^[a-z][a-z0-9+.\-]*:/i', $url) === 1) {
			return $url;
		}

		$parsed = parse_url($base);
		$root = ($parsed['scheme'] ?? 'https') . '://' . ($parsed['host'] ?? '');
		if (str_starts_with($url, '//')) {
			return ($parsed['scheme'] ?? 'https') . ':' . $url;
		}
		if (str_starts_with($url, '/')) {
			return $root . $url;
		}

		$path = $parsed['path'] ?? '/';

		return $root . substr($path, 0, (int)strrpos($path, '/') + 1) . $url;
	}
}
