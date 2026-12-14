<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Model\ActivityPub\Activity;

use JsonSerializable;
use OCA\Social\Model\ActivityPub\ACore;

/**
 * "I watched this", in one of two shapes.
 *
 * Pixelfed's receipt to a story's author wraps the object,
 * `{"type": "Story", "object": "<address>"}`, as its `StoryViewDeliver` builds
 * it and its inbox insists (`storyId`). PeerTube's view of a video names the
 * video itself as `object` (`objectId`), the only shape its validator takes,
 * and a view with `expires` is its presence ping for the viewer count rather
 * than a view (`buildViewActivity()` in PeerTube's
 * server/core/lib/activitypub/send/send-view.ts). Addressed to the author
 * alone.
 */
class View extends ACore implements JsonSerializable {
	public const TYPE = 'View';

	/** The address of the story that was watched, for the wrapped shape. */
	private string $storyId = '';

	/** Until when the viewer is counted as watching, for PeerTube's presence ping; '' for a view. */
	private string $expires = '';

	public function __construct($parent = null) {
		parent::__construct($parent);

		$this->setType(self::TYPE);
	}

	public function getStoryId(): string {
		return $this->storyId;
	}

	public function setStoryId(string $storyId): self {
		$this->storyId = $storyId;

		return $this;
	}

	public function getExpires(): string {
		return $this->expires;
	}

	/**
	 * @param array $data
	 */
	#[\Override]
	public function import(array $data) {
		parent::import($data);

		$expires = $data['expires'] ?? '';
		$this->expires = is_string($expires) ? trim($expires) : '';

		// `object` is a wrapper, not an id: read out of the array it arrived
		// as rather than out of `objectId`, which a nested object leaves empty
		$object = $this->getArray('object', $data, []);
		if ($this->get('type', $object, '') === 'Story') {
			$this->setStoryId($this->validate(ACore::AS_ID, 'object', $object, ''));
		}
	}

	/**
	 * @return array
	 */
	#[\Override]
	public function jsonSerialize(): array {
		if ($this->getStoryId() === '') {
			return parent::jsonSerialize();
		}

		return array_merge(
			parent::jsonSerialize(),
			[
				'object' => [
					'type' => 'Story',
					'object' => $this->getStoryId(),
				],
			]
		);
	}
}
