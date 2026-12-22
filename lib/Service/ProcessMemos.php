<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\Db\CoreRequestBuilder;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Db\StreamRequestBuilder;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Security\RemoteAddress;

/**
 * What the app keeps in static properties for the length of a request, dropped
 * together where one process serves many: every pass of the streaming daemon,
 * every batch of `social:worker` and of the cron jobs. A block, a mute or a
 * post that arrived since is seen from there on, and nothing grows for as long
 * as the process runs. `ProcessMemosTest` fails for a static property that is
 * neither emptied here nor named there as one that may stay.
 */
final class ProcessMemos {
	public static function reset(): void {
		CoreRequestBuilder::forgetBlockedDomains();
		StreamRequestBuilder::forgetMutedRoots();
		StreamRequest::forgetForcedSensitive();
		Stream::resetReplyParentCache();
		Stream::resetQuoteCache();
		Person::forgetUserIds();
		RemoteAddress::forgetResolved();
	}
}
