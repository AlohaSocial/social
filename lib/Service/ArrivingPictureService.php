<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\Db\CacheDocumentsRequest;
use OCA\Social\Exceptions\CacheDocumentDoesNotExistException;
use OCA\Social\Exceptions\MediaNotArrivedException;
use OCA\Social\Model\ActivityPub\Object\Document;
use OCP\Files\NotFoundException;
use OCP\ICacheFactory;
use OCP\IMemcache;

/**
 * Fetches a remote picture at the moment somebody looks at it, for the time
 * between a post arriving and the background fetch reaching its files
 * (`RemoteMediaPrefetcher`, whose limits, checks and circuit breaker apply).
 *
 * The reader's request holds a PHP worker while the origin answers, so a fetch
 * has `SECONDS` and only `SLOTS` run at once on one web server: a timeline
 * full of pictures from a slow server must not take every worker there is.
 */
class ArrivingPictureService {
	/** How many pictures readers may have fetched at the same time. */
	public const SLOTS = 8;

	/** Seconds one fetch may take; what needs longer is left to the background. */
	public const SECONDS = ConfigService::DEFAULT_REQUEST_TIMEOUT;

	/** Seconds after which a slot is free again, should its request have died. */
	private const SLOT_SECONDS = 60;

	private ?IMemcache $slots = null;

	public function __construct(
		private ArrivingPictureLink $link,
		private CacheDocumentsRequest $cacheDocumentsRequest,
		private RemoteMediaPrefetcher $prefetcher,
		ICacheFactory $cacheFactory,
	) {
		// local on purpose: the workers to spare are this web server's own
		$cache = $cacheFactory->createLocal('social.arriving_pictures');
		if ($cache instanceof IMemcache) {
			$this->slots = $cache;
		}
	}

	/**
	 * The document behind an `ArrivingPictureLink`, with its copy.
	 *
	 * @throws NotFoundException when there is no such picture, or there never will be a copy
	 * @throws MediaNotArrivedException when it is worth asking again in a moment
	 */
	public function open(string $nid, string $key): Document {
		if (!ctype_digit($nid) || !$this->link->accepts($nid, $key)) {
			throw new NotFoundException('unknown picture');
		}

		try {
			$document = $this->cacheDocumentsRequest->getByNid($nid);
		} catch (CacheDocumentDoesNotExistException) {
			throw new NotFoundException('unknown picture');
		}

		if ($document->getLocalCopy() !== '') {
			return $document;
		}
		if ($document->getError() > 0 || !str_starts_with($document->getMediaType(), 'image/')) {
			throw new NotFoundException('no copy of this picture is kept here');
		}

		$slot = $this->takeSlot();
		try {
			$result = $this->prefetcher->fetchNow($document, self::SECONDS);
		} finally {
			$this->slots?->remove($slot);
		}

		return match ($result) {
			DocumentService::STORED => $document,
			DocumentService::SETTLED => throw new NotFoundException('no copy of this picture is kept here'),
			default => throw new MediaNotArrivedException('the picture is still on its way'),
		};
	}

	/** @throws MediaNotArrivedException when all are taken */
	private function takeSlot(): string {
		for ($number = 0; $number < self::SLOTS; $number++) {
			$slot = 'slot-' . $number;
			if ($this->slots === null || $this->slots->add($slot, 1, self::SLOT_SECONDS)) {
				return $slot;
			}
		}

		throw new MediaNotArrivedException('too many pictures are being fetched');
	}
}
