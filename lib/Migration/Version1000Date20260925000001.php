<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Migration;

use Closure;
use OCA\Social\Cron\BackfillHashtags;
use OCP\BackgroundJob\IJobList;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * `social_stream_tag.hashtag` in the one form a hashtag is compared in
 * (`FollowedTagsRequest::normalise()`), so the hashtag timeline and the
 * followed-tags join can use the index rather than `LOWER()`. New rows are
 * written in that form; the rows stored before are rewritten by
 * `Cron\BackfillHashtags`, queued here rather than run in maintenance mode.
 */
class Version1000Date20260925000001 extends SimpleMigrationStep {
	public function __construct(
		private IJobList $jobList,
	) {
	}

	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		BackfillHashtags::queue($this->jobList);
	}
}
