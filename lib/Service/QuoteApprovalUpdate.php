<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\Db\ActorsRequest;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\InstancePath;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Tells the audience of one of our quote posts that its approval changed:
 * an `Update` of the post carrying the `quoteAuthorization` it now has, or
 * none once the approval was withdrawn. FEP-044f asks for it, and Mastodon
 * 4.5 sends the same after an `Accept`: the servers that got the `Create`
 * before the approval otherwise show the quote as pending for ever.
 *
 * Not an edit: `updated` stays what it was, which Mastodon reads as a
 * refresh of the quote and the counts rather than as a new version.
 */
class QuoteApprovalUpdate {
	public function __construct(
		private StreamService $streamService,
		private ActorsRequest $actorsRequest,
		private ActivityService $activityService,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Sends the post as it is now stored to the audience an edit of it would
	 * reach. A failure is logged: the approval is recorded here either way.
	 */
	public function federate(Stream $post): void {
		if (!$post->isLocal()) {
			return;
		}

		try {
			$actor = $this->actorsRequest->getFromId($post->getAttributedTo());
			// read back, so the post carries the instance paths it was sent to
			$stored = $this->streamService->getStreamById($post->getId());
			if ($this->streamService->reachesFollowers($stored)) {
				$stored->addInstancePath(
					new InstancePath($actor->getId(), InstancePath::TYPE_FOLLOWERS, InstancePath::PRIORITY_LOW)
				);
			}
			$this->streamService->addChannelFollowers($stored);

			$this->activityService->updateActivity(
				$actor, $stored, 0, 'quote-' . (int)floor(microtime(true) * 1000.0)
			);
		} catch (Throwable $e) {
			$this->logger->warning('the changed approval of a quote could not be federated', [
				'post' => $post->getId(),
				'exception' => $e,
			]);
		}
	}
}
