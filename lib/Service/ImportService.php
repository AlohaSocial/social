<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\AP;
use OCA\Social\Exceptions\ActivityPubFormatException;
use OCA\Social\Exceptions\InvalidOriginException;
use OCA\Social\Exceptions\InvalidResourceException;
use OCA\Social\Exceptions\ItemNotFoundException;
use OCA\Social\Exceptions\ItemUnknownException;
use OCA\Social\Exceptions\RedundancyLimitException;
use OCA\Social\Exceptions\SocialAppConfigException;
use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Activity\Add;
use OCA\Social\Model\ActivityPub\Activity\Remove;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\LinkedDataSignature;
use OCA\Social\Tools\Traits\TArrayTools;
use OCA\Social\Tools\Traits\TStringTools;

class ImportService {
	use TArrayTools;
	use TStringTools;

	public function __construct(
		private MiscService $miscService,
		private ModerationService $moderationService,
		private RelayService $relayService,
	) {
	}

	/**
	 * @param string $json
	 *
	 * @return ACore
	 * @throws ActivityPubFormatException
	 * @throws RedundancyLimitException
	 * @throws SocialAppConfigException
	 * @throws ItemUnknownException
	 */
	public function importFromJson(string $json): ACore {
		$data = json_decode($json, true);
		if (!is_array($data)) {
			throw new ActivityPubFormatException();
		}

		// the models are strictly typed, so a document with a string where an
		// object belongs is the sender's error, a 400, not a 500 that makes the
		// peer retry for two days. The files of attachments are fetched before
		// the post is stored, so it is never read without them, within one
		// budget for the post (`Stream::INLINE_DOWNLOAD_SECONDS`): the sender
		// does not choose how long this request holds a PHP worker, and what
		// is not here by then is left to the media queue.
		try {
			$activity = AP::instance()->getItemFromData($data);
		} catch (\TypeError $e) {
			throw new ActivityPubFormatException('malformed activity: ' . $e->getMessage(), 0, $e);
		}

		// what a request carries is stored only once it has been checked:
		// `parseIncomingRequest()` releases it
		Stream::holdAttachments($activity);

		return $activity;
	}

	/**
	 * The activity as read from only what its Linked Data signature covers
	 * (LinkedDataSignature::signedPart()), with the origin the signature gave
	 * it: for an activity whose origin rests on that signature alone. The
	 * activity itself when nothing is left out.
	 *
	 * @throws ActivityPubFormatException
	 * @throws ItemUnknownException
	 * @throws RedundancyLimitException
	 * @throws SocialAppConfigException
	 */
	public function readSignedPart(ACore $activity): ACore {
		$document = json_decode($activity->getSource(), true);
		if (!is_array($document) || !array_key_exists('signature', $document)) {
			return $activity;
		}

		$signature = $document['signature'];
		unset($document['signature']);
		$signed = LinkedDataSignature::signedPart($document);
		if ($signed === $document) {
			return $activity;
		}

		$read = $this->importFromJson(json_encode($signed + ['signature' => $signature], JSON_UNESCAPED_SLASHES));
		$read->setOrigin($activity->getOriginAuthority(), $activity->getOriginSource(), $activity->getOriginCreationTime());

		return $read;
	}

	/**
	 * The id whose host has to be the activity's origin: its own, or its
	 * actor's for an `Add` or `Remove` without one, as Mastodon sends them.
	 * Nothing is stored under the id of these two.
	 */
	private function originId(ACore $activity): string {
		if ($activity->getId() === '' && in_array($activity->getType(), [Add::TYPE, Remove::TYPE], true)) {
			return $activity->getActorId();
		}

		return $activity->getId();
	}

	/**
	 * @param ACore $activity
	 *
	 * @throws ItemUnknownException
	 * @throws InvalidOriginException
	 */
	public function parseIncomingRequest(ACore $activity) {
		$activity->checkOrigin($this->originId($activity));

		// a suspended account is not merely hidden here: nothing further it
		// sends is taken in, or the suspension would undo itself the next time
		// it posted
		$author = $activity->getActorId() !== '' ? $activity->getActorId() : $activity->getId();
		if ($this->moderationService->isSuspended($author)) {
			$this->miscService->log('Refusing ' . $activity->getType() . ' from a suspended account');

			return;
		}

		Stream::releaseAttachments($activity);
		$activity->setRequestToken($this->uuid());

		// A relay's `Announce` points at somebody else's post rather than
		// boosting it, and its `Accept` answers a Follow no local actor sent,
		// so both get their own handling, only for actors this instance holds
		// a relay subscription for.
		if ($this->relayService->handleIncoming($activity)) {
			return;
		}

		$interface = AP::instance()->getInterfaceForItem($activity);
		try {
			$interface->processIncomingRequest($activity);
		} catch (InvalidResourceException|ItemNotFoundException|RedundancyLimitException $e) {
			// The activity is understood but there is nothing to do with it (an
			// unresolvable resource, a missing target, a too-deep object). Tolerated,
			// like the ItemUnknownException the inbox already ignores.
			$this->miscService->log(
				'Ignoring ' . $activity->getType() . ': ' . get_class($e) . ' ' . $e->getMessage()
			);
		}
		// Anything else — a database error, an unexpected failure while storing the
		// activity — propagates, so the inbox answers 5xx and the sender retries
		// rather than the activity being lost behind a 200.
	}
}
