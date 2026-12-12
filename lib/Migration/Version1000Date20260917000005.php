<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Migration;

use Closure;
use OCA\Social\Cron\BackfillNewsKinds;
use OCP\BackgroundJob\IJobList;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Whether a post is news, in a column an index can be put on: an `Article` or
 * `Page`, or text linking somewhere else, which no database can work out on
 * read. Written when the post is stored, so `(news_kind, nid)` answers the
 * newest news posts as a descending range.
 *
 * The columns are in `Version1000Date20221118000002`, which describes the
 * whole schema and runs before this. `null` is "not looked at yet": the posts
 * already stored are worked out by `Cron\BackfillNewsKinds`, queued here
 * rather than run in maintenance mode, and until it reaches a row that row is
 * not in the News timeline, as there is no cheap SQL fallback.
 *
 * @see \OCA\Social\Model\ActivityPub\Stream::newsKindOf()
 */
class Version1000Date20260917000005 extends SimpleMigrationStep {
	public function __construct(
		private IJobList $jobList,
	) {
	}

	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		BackfillNewsKinds::queue($this->jobList);
	}
}
